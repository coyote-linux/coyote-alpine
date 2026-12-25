#!/usr/bin/env python3
"""Exercise signed installers and the full update/rollback path on disposable disks."""

import argparse
import hashlib
import json
import logging
import os
import re
import secrets
import ssl
import subprocess
import tempfile
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import urlsplit

import requests
import urllib3

import qemu_network
from qemu_console import boot


def check(ok, message):
    if not ok:
        raise RuntimeError(message)


def report(message):
    logging.info(message)


def install(work, media):
    threading.current_thread().name = work.name
    report(f'Installing {media.name}')
    work.mkdir()
    disk = work / 'disk.raw'
    with disk.open('xb') as image:
        image.truncate(8 << 30)
    with boot(disk, media=media) as vm:
        welcome = vm.expect('Welcome to Coyote Linux')
        version = re.search(r'Coyote Linux (\d+\.\d+\.\d+) - Installation Wizard', welcome)
        check(version, 'Installer did not identify its version')
        vm.key('ret')
        targets = vm.expect('Select Target Disk')
        check(re.findall(r'/dev/\w+', targets) == ['/dev/vda'], 'Unexpected installer target list')
        # Enter on the initial row must return to the welcome screen.
        vm.key('ret')
        vm.expect('Welcome to Coyote Linux')
        vm.key('ret')
        vm.expect('Select Target Disk')
        vm.key('down')
        vm.key('ret')
        for prompt in ('Select Network Interface', 'Network Configuration Method',
                       'DHCP Configuration for eth0', 'Confirm Network Configuration'):
            vm.expect(prompt)
            vm.key('ret')
        confirm = vm.expect('Confirm Installation')
        check('/dev/vda' in confirm and 'Signed and verified' in confirm, 'Unexpected install confirmation')
        vm.key('left')
        vm.key('ret')
        vm.expect('Installation Complete', 180)
        vm.key('ret')
        vm.wait_reboot()
    report(f'Installed {version[1]} to a blank disk, media detached')
    return disk, version[1]


def enroll_and_login(vm, admin, version):
    root = secrets.token_hex(12)
    vm.sensitive = True
    for account, password in [('WebAdmin admin', admin), ('local root', root)]:
        vm.expect(f'New {account} password:')
        vm.line(password)
        vm.expect(f'Confirm {account} password:')
        vm.line(password)
    vm.expect('login:', 180)
    vm.line('root')
    vm.expect('Password:')
    vm.line(root)
    vm.expect('root#')
    vm.sensitive = False
    vm.line('coyote-cli version')
    vm.expect('Built on Alpine Linux')
    vm.expect('Coyote Linux ' + version)
    vm.line('coyote-cli config validate')
    vm.expect('Configuration is valid.')
    vm.line('rc-service coyote-boot-success status')
    vm.expect('status: started')
    vm.line('coyote-config')


def choose(vm, name, next_page):
    menu = vm.expect('Select option:')
    choice = re.search(r'(\d+)\. ' + re.escape(name), menu)
    check(choice, f'Console missing {name}')
    vm.line(choice[1])
    return vm.expect(next_page)


def enroll(vm, admin, version):
    enroll_and_login(vm, admin, version)
    for name, next_page in [('Firewall Settings', 'View Rules'), ('Web Admin Hosts', 'Manage Web Admin Access'),
                            ('Add Host/Network', 'IP address or network:')]:
        choose(vm, name, next_page)
    vm.line('10.0.2.2')
    vm.expect('Apply and save these changes?')
    vm.line('y')
    vm.expect('Keep these settings?')
    vm.line('y')
    vm.expect('Configuration applied and saved.')
    report('Local enrollment and confirmed management ACL passed')


class Web:
    """Use only the isolated slirp forward, with the guest's self-signed certificate."""

    def __init__(self, vm, admin, version, hostname='coyote', *, baseline=False):
        self.base = vm.https()
        self.http = requests.Session()
        self.http.trust_env = False
        self.http.verify = False
        self.request('/api/config/status', 401)
        self.request('/login', 302, data={'username': 'admin', 'password': admin})
        dashboard = self.request('/').text
        token = re.search(r'name="csrf-token" content="([^"]+)"', dashboard)
        check(token, 'Missing authenticated dashboard or CSRF token')
        self.request('/api/config', 403, json={'system': {'hostname': 'must-fail'}})
        self.http.headers['X-CSRF-Token'] = token[1]
        status = self.request('/api/status/system').json()
        # Older WebAdmin APIs hardcoded 4.0.0. The firmware page already read
        # the installed version. Never accept that fallback on the candidate.
        if baseline:
            check(f'<dd>{version}</dd>' in self.request('/firmware').text, 'Wrong baseline firmware')
        else:
            check(status['version'] == version, f'Expected installed version {version}, got {status["version"]}')
        check(status['hostname'] == hostname, 'Wrong running hostname')
        check(not self.request('/api/config/status').json()['pending'], 'Unexpected pending configuration')
        report(f'HTTPS authentication, CSRF and running identity passed ({version}, {hostname})')

    def request(self, path, expected=200, **kwargs):
        method = 'POST' if kwargs else 'GET'
        response = self.http.request(method, self.base + path, allow_redirects=False, timeout=90, **kwargs)
        check(response.status_code == expected, f'{method} {path} returned {response.status_code}, expected {expected}')
        return response

    def change(self, **settings):
        self.request('/api/config', json={'system': settings})
        return self.request('/api/config/apply', json={}).json()

    def check_features(self):
        # ROOTFS_DIR is extracted from this candidate's verified SquashFS.
        manifest = Path(os.environ['ROOTFS_DIR']) / 'etc/coyote/features.json'
        features = json.loads(manifest.read_text())['features']
        vpn = {name: features['vpn'][name] for name in ('ipsec', 'openvpn', 'wireguard')}
        balancer = features['load_balancer']
        dashboard = self.request('/dashboard').text
        services = self.request('/services').text
        network = self.request('/network').text
        check('<td>10.0.2.0/24</td>' in network, 'Missing connected slirp route in WebAdmin')
        for path, title, page in [('dashboard', 'Dashboard', dashboard), ('services', 'Services', services),
                                  ('network', 'Network', network)]:
            check(f'<title>{title}</title>' in page and f'<h1>{title}</h1>' in page,
                  f'Incorrect title or heading on {path}')
            check(f'href="/{path}" class="active"' in page, f'Incorrect active menu on {path}')
        for page in (dashboard, services):
            check(('href="/vpn"' in page) == any(vpn.values()), 'Wrong VPN navigation')
            check(('href="/loadbalancer"' in page) == balancer, 'Wrong load balancer navigation')
        check(('>haproxy<' in services) == balancer, 'Wrong HAProxy service visibility')
        check(('>strongswan<' in services) == vpn['ipsec'], 'Wrong IPsec service visibility')
        overview = self.request('/vpn', 200 if any(vpn.values()) else 404).text
        for name, enabled in vpn.items():
            check((f'href="/vpn/{name}"' in overview) == enabled, f'Wrong {name} navigation')
            self.request(f'/vpn/{name}', 200 if enabled else 404)
            if not enabled:
                self.request(f'/vpn/{name}/new', 404, data={})
        self.request('/loadbalancer', 200 if balancer else 404)
        if not balancer:
            self.request('/loadbalancer/settings', 404, data={})
            self.request('/services/haproxy/start', 404, data={})
        self.request('/debug', 404)
        page = self.request('/certificates').text
        check('Test staging' in page and 'Automatic renewal is off.' in page, 'ACME controls unavailable')
        self.request('/certificates/acme', 302, data={'action': 'issue', 'domain': 'router.test', 'agree': '1'})
        check('Complete a staging test' in self.request('/certificates').text, 'Issued without staging')
        self.request('/certificates/acme', 404)
        self.request('/certificates/acme/register', 404, data={})
        self.request('/api/loadbalancer/stats', 410)
        check(not self.request('/api/config/status').json()['hasChanges'], 'Feature checks left a draft')
        report('WebAdmin navigation and direct requests match the installed feature set')

    def reboot(self, vm, path='/system/reboot'):
        try:
            self.request(path, 302, data={})
        except requests.ConnectionError:
            # The firmware handler can lose the connection as OpenRC stops.
            # Require QEMU to exit and the caller to inspect the next boot.
            pass
        vm.wait_reboot()

    def upgrade(self, vm, archive):
        files = {
            'firmware_file': (archive.name, archive.read_bytes()),
            'firmware_checksum': (archive.name + '.sha256', Path(str(archive) + '.sha256').read_bytes()),
            'firmware_signature': (archive.name + '.sig', Path(str(archive) + '.sig').read_bytes()),
        }
        self.request('/firmware/upload', 302, files=files)
        page = self.request('/firmware').text
        check('action="/firmware/apply"' in page and archive.name in page, 'Signed upload did not stage')
        report('Signed update staged through WebAdmin')
        self.reboot(vm, '/firmware/apply')


def fat(disk, tool, *args):
    # Read the boot partition in our offline raw image without mounts or loop devices.
    with disk.open('rb') as image:
        mbr = image.read(512)
    start = int.from_bytes(mbr[454:458], 'little')
    check(mbr[510:] == b'\x55\xaa' and start > 0, 'Missing installed MBR')
    return subprocess.check_output([tool, '-i', f'{disk}@@{start * 512}', *args], timeout=45)


def slot(disk, previous=False):
    paths = ('boot/vmlinuz.prev', 'boot/initramfs.gz.prev', 'firmware/previous.squashfs') if previous else (
        'boot/vmlinuz', 'boot/initramfs.gz', 'firmware/current.squashfs')
    return [hashlib.sha256(fat(disk, 'mtype', '::/' + name)).hexdigest() for name in paths]


def pending(disk):
    name = '::/firmware/.boot-pending'
    if name not in fat(disk, 'mdir', '-a', '-b', '::/firmware/').decode().splitlines():
        return None
    return fat(disk, 'mtype', name).decode().strip()


def upgrade_and_recover(work, baseline, version, archive, candidate):
    disk, old = install(work / 'baseline', baseline)
    check(tuple(map(int, old.split('.'))) < tuple(map(int, version.split('.'))), 'Baseline must be older')
    original = slot(disk)
    check(original[2] != candidate[2], 'Baseline and candidate contain identical firmware')
    admin = secrets.token_hex(12)
    with boot(disk) as vm:
        enroll(vm, admin, old)
        web = Web(vm, admin, old, baseline=True)
        check(web.change(hostname='upgrade-test')['success'], 'Could not persist baseline hostname')
        web.upgrade(vm, archive)
    # First restart installs the signed files and reboots before trying them.
    with boot(disk) as vm:
        vm.wait_reboot(180)
    check(pending(disk) == 'ready', 'Missing firmware trial marker after upgrade')
    check(slot(disk) == candidate and slot(disk, True) == original, 'Incorrect boot sets after staging')
    failed = work / 'failure' / 'disk.raw'
    failed.parent.mkdir()
    subprocess.run(['cp', '--reflink=auto', '--sparse=always', disk, failed], check=True, timeout=90)
    with boot(disk) as vm:
        vm.expect('login:')
        web = Web(vm, admin, version, 'upgrade-test')
        web.reboot(vm)
    check(pending(disk) is None, 'Healthy boot did not clear the trial marker')
    check(slot(disk) == candidate, 'Healthy trial did not keep candidate')
    report(f'Upgrade {old} to {version} confirmed, settings preserved')

    # Boot the same trial with the configured NIC absent. The failed boot
    # must not acknowledge the new firmware, even if getty still starts.
    with boot(failed, network=False) as vm:
        screen = vm.expect('login:')
        check('coyote-config failed to start' in screen, 'Missing NIC did not prevent configuration')
        vm.command('send-key', keys=[{'type': 'qcode', 'data': key} for key in ('ctrl', 'alt', 'delete')])
        vm.wait_reboot()
    check(re.fullmatch(r'[a-f0-9-]{36}', pending(failed) or ''), 'Failed boot did not retain its trial ID')
    with boot(failed) as vm:
        vm.wait_reboot(180)
    check(pending(failed) is None and slot(failed) == original, 'Rollback did not restore the full boot set')
    with boot(failed) as vm:
        vm.expect('login:')
        web = Web(vm, admin, old, 'upgrade-test', baseline=True)
        web.reboot(vm)
    report('Failed trial restored original kernel, initramfs, firmware, credentials and settings')


def reset_and_restore(disk, version):
    # Only after the disposable USB installation has passed its cold boot.
    with boot(disk) as vm:
        vm.expect('Rescue Mode')
        vm.key('down')
        vm.key('down')
        vm.key('ret')
        vm.expect('Select option [1-5]')
        vm.line('3')
        vm.expect('Reset to factory defaults and reboot?')
        vm.line('y')
        vm.wait_reboot()
    admin = secrets.token_hex(12)
    with boot(disk) as vm:
        enroll_and_login(vm, admin, version)
        choose(vm, 'System Settings', 'Backup Configuration')
        backups = choose(vm, 'Restore Configuration', 'Select backup number')
        backup = re.search(r'(\d+)\. backup-\d{4}-\d\d-\d\d-\d{6}', backups)
        check(backup, 'Saved backup missing after factory reset')
        vm.line(backup[1])
        vm.expect('keep current login credentials?')
        vm.line('y')
        vm.expect('Keep these settings?')
        vm.line('y')
        vm.expect('Restored and confirmed configuration')
        web = Web(vm, admin, version, 'gate-test')
        web.reboot(vm)
    with boot(disk) as vm:
        vm.expect('login:')
        web = Web(vm, admin, version, 'gate-test')
        web.reboot(vm)
    report('Rescue reset, local enrollment and backup restore retained new credentials across reboot')


def fresh_install(work, media, version, candidate):
    disk, installed = install(work, media)
    check(installed == version and slot(disk) == candidate, 'Installer produced a different release')
    admin = secrets.token_hex(12)
    with boot(disk) as vm:
        enroll(vm, admin, version)
        web = Web(vm, admin, version)
        web.check_features()
        if media.suffix == '.iso' and os.environ.get('COYOTE_TEST_BROWSER'):
            # Only the disposable VM's loopback forward. Keep credentials out of argv.
            address = urlsplit(web.base)
            certificate = ssl.get_server_certificate((address.hostname, address.port), timeout=10)
            subprocess.run(['node', Path(__file__).with_name('browser-regression.cjs')], check=True,
                           input=json.dumps([web.base, admin, certificate]), text=True, timeout=120)
        check(web.change(hostname='gate-test')['success'], 'Could not persist hostname')
        if media.suffix == '.iso':
            # DHCP -> static DNS changes the DHCP client flags and starts the
            # firewall appliance's real 60-second rollback watchdog.
            trial = web.change(hostname='unconfirmed', nameservers=['192.0.2.53'])
            check(trial['requiresCountdown'] and trial['transaction'], 'Expected a guarded Apply')
            check(web.request('/api/status/system').json()['hostname'] == 'unconfirmed', 'Trial did not go live')
            check('Confirm &amp; Save' in web.request('/apply').text, 'Missing countdown for trial')
            report('Leaving a live trial unconfirmed, with no management requests for 65 seconds')
            time.sleep(65)
            result = web.request('/apply').text
            check('Confirmation timed out' in result and 'applied and saved' not in result,
                  'WebAdmin failed to distinguish a timeout from a save')
            check('Confirmation timed out' not in web.request('/apply').text, 'Stale rollback message')
            web = Web(vm, admin, version, 'gate-test')
            config = web.request('/api/config').json()
            check(not config['status']['hasChanges'] and not config['config']['system']['nameservers'],
                  'Watchdog did not restore automatic DNS and clear draft')
            report('Watchdog restored prior configuration without client intervention')
        web.reboot(vm)
    with boot(disk) as vm:
        vm.expect('login:')
        web = Web(vm, admin, version, 'gate-test')
        if media.suffix == '.img':
            web.request('/system/backup', 302, data={})
            check('Backup created:' in web.request('/system').text, 'Unable to create saved backup')
        web.reboot(vm)
    check(pending(disk) is None and slot(disk) == candidate, 'Unexpected firmware state on cold boot')
    report('Cold boot retained credentials, ACL and hostname')
    if media.suffix == '.img':
        reset_and_restore(disk, version)


def network_install(work, iso, version, candidate, kernel):
    disk, installed = install(work, iso)
    check(installed == version and slot(disk) == candidate, 'Network guest differs from the signed candidate')
    admin = secrets.token_hex(12)

    def login(vm, first):
        if first:
            enroll(vm, admin, version)
        else:
            vm.expect('login:', 180)
        web = Web(vm, admin, version)
        # Each network assertion must establish a fresh connection after rule
        # changes. Console interaction can also outlast lighttpd's idle timer.
        web.http.headers['Connection'] = 'close'
        return web

    qemu_network.exercise(disk, kernel, login)
    check(pending(disk) is None and slot(disk) == candidate, 'Unexpected firmware state after network tests')
    report('All multi-VM network checks passed')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    parser.add_argument('version')
    parser.add_argument('baseline_iso', type=Path, nargs='?')
    parser.add_argument('--network-only', action='store_true')
    parser.add_argument('--jobs', type=int, choices=range(1, 4), default=1)
    args = parser.parse_args()
    if args.network_only == bool(args.baseline_iso):
        parser.error('Specify either an older baseline ISO or --network-only')
    logging.basicConfig(level=logging.INFO, format='QEMU [%(threadName)s] %(message)s')
    out, version = args.output, args.version
    candidate = [hashlib.sha256((out / name).read_bytes()).hexdigest()
                 for name in ('vmlinuz', 'initramfs.cpio.gz', f'firmware-{version}.squashfs')]
    urllib3.disable_warnings(urllib3.exceptions.InsecureRequestWarning)
    with tempfile.TemporaryDirectory(prefix='coyote-qemu-') as tmp, ThreadPoolExecutor(args.jobs) as pool:
        work = Path(tmp)
        usb = out / f'coyote-installer-{version}.img'
        iso = out / f'coyote-installer-{version}.iso'
        installer = (out / 'initramfs-installer.cpio.gz').read_bytes()
        subprocess.run(['xorriso', '-osirrox', 'on', '-indev', iso, '-extract', '/boot/initramfs.gz',
                        work / 'iso-initramfs'], check=True, timeout=60, stdout=subprocess.DEVNULL)
        check((work / 'iso-initramfs').read_bytes() == installer, 'ISO does not match signed installer initramfs')
        if args.network_only:
            network_install(work / 'network', iso, version, candidate, out / 'vmlinuz')
            return
        check(installer == fat(usb, 'mtype', '::/boot/initramfs.gz'), 'USB does not match signed installer initramfs')
        jobs = [
            pool.submit(upgrade_and_recover, work, args.baseline_iso, version,
                        out / f'coyote-update-{version}.tar.gz', candidate),
            pool.submit(fresh_install, work / 'iso', iso, version, candidate),
            pool.submit(fresh_install, work / 'usb', usb, version, candidate),
        ]
        for job in jobs:
            job.result()
        # Keep the three-VM lab separate from the single-guest jobs to bound peak RAM.
        network_install(work / 'network', iso, version, candidate, out / 'vmlinuz')
    report('All installed-disk checks passed')


if __name__ == '__main__':
    main()
