"""Run real traffic across a Coyote appliance without touching host networking."""

import base64
import json
import logging
import os
import re
import secrets
import socket
import ssl
import subprocess
import time
from contextlib import ExitStack, contextmanager
from copy import deepcopy
from pathlib import Path
from urllib.parse import urlsplit

from qemu_console import acceleration, boot

LAN_MAC = '52:54:00:00:02:01'
LAN = '192.0.2.1'
CLIENT = '192.0.2.20'
WAN = '198.51.100.1'
SERVER = '198.51.100.2'
OTHER = '198.51.100.3'


def peer_image(work):
    # Reuse the candidate's Alpine userland. Only the peers use this initrd.
    # The appliance always boots the unmodified installed disk.
    image = work / 'peer.cpio'
    with image.open('wb') as output:
        for tree in (Path(os.environ['ROOTFS_DIR']), Path(__file__).with_name('qemu-peer')):
            # The optional .NET SDK can exceed the RAM of a diskless peer.
            files = subprocess.check_output(['find', '.', '-name', 'dotnet', '-prune', '-o', '-print0'],
                                            cwd=tree, timeout=30)
            subprocess.run(['cpio', '--null', '--quiet', '-o', '-H', 'newc', '--owner=0:0'],
                           cwd=tree, input=files, stdout=output, check=True, timeout=60)
    return image


class Peer:
    def __init__(self, role, channel):
        self.role = role
        self.channel = channel
        self.reader = channel.makefile('rb')
        self.read_until('PEER-READY', 90)

    def read_until(self, marker, timeout, sensitive=False):
        end = time.monotonic() + timeout
        lines = []
        while time.monotonic() < end:
            self.channel.settimeout(max(0.1, end - time.monotonic()))
            try:
                data = self.reader.readline()
            except TimeoutError:
                break
            if not data:
                break
            line = data.decode(errors='replace').rstrip()
            if line.startswith(marker):
                return line[len(marker):], '\n'.join(lines).strip()
            lines.append(line)
        details = '' if sensitive else f': {lines[-5:]}'
        raise RuntimeError(f'{self.role} did not reach {marker}{details}')

    def run(self, command, timeout=20, *, sensitive=False):
        self.channel.sendall((command + '\n').encode())
        status, output = self.read_until('PEER-EXIT ', timeout, sensitive)
        if status != '0':
            if sensitive:
                raise RuntimeError(f'{self.role} could not install private test material')
            raise RuntimeError(f'{self.role} command failed ({status}): {command}\n{output}')
        return output

    def probe(self, protocol, source, host, port, expected, receiver=None):
        nonce = secrets.token_hex(8)
        result = self.run(f'php /traffic.php {protocol} {source} {host} {port} {nonce} {expected}')
        want = expected if expected in ('blocked', 'open') else 'ok'
        if result != want:
            raise RuntimeError(f'{self.role} {protocol} {source} -> {host}:{port} expected {expected}, got {result!r}')
        if receiver and expected == 'blocked':
            # A missing return route must not hide delivery in the forward direction.
            if nonce in receiver.run('cat /tmp/received').splitlines():
                raise RuntimeError(f'{receiver.role} received a blocked {protocol} packet')

    def traffic(self, receiver, source, host, port, expected):
        for protocol in ('tcp', 'udp'):
            self.probe(protocol, source, host, port, expected, receiver)


@contextmanager
def peer(role, kernel, image, mac, link, spare):
    args = [
        'qemu-system-x86_64', '-machine', 'pc', '-m', '768', *acceleration(),
        '-display', 'none', '-monitor', 'none', '-no-reboot', '-serial', 'stdio',
        '-kernel', kernel, '-initrd', image, '-append', 'quiet loglevel=0 console=ttyS0 rdinit=/peer-init',
        '-netdev', f'socket,id=link,fd={link.fileno()}',
        '-device', f'virtio-net-pci,netdev=link,mac={mac}',
        '-netdev', f'socket,id=spare,fd={spare.fileno()}',
        '-device', f'virtio-net-pci,netdev=spare,mac={mac.replace(":02:", ":03:")}',
    ]
    host, guest = socket.socketpair()
    with host, guest, subprocess.Popen(args, stdin=guest, stdout=guest, pass_fds=(link.fileno(), spare.fileno())) as proc:
        guest.close()
        try:
            client = Peer(role, host)
            with client.reader:
                yield client
        finally:
            if proc.poll() is None:
                proc.kill()


@contextmanager
def topology(kernel, image):
    with ExitStack() as stack:
        links, spares, clients = [], [], []
        for role, mac in [('LAN', LAN_MAC), ('WAN', '52:54:00:00:02:02')]:
            router, client = socket.socketpair()
            links.append(stack.enter_context(router))
            stack.enter_context(client)
            router_spare, spare = socket.socketpair()
            spares.append(stack.enter_context(router_spare))
            stack.enter_context(spare)
            clients.append(stack.enter_context(peer(role, kernel, image, mac, client, spare)))
        yield links + spares, *clients


def saved(web):
    return web.request('/system/backup/download', data={}).json()


def post(web, path, **kwargs):
    reply = web.request(path, 302, **kwargs)
    location = reply.headers['Location']
    if not location.startswith('/') or location.startswith('//'):
        raise RuntimeError(f'Unexpected redirect from {path}')
    page = web.request(location).text
    errors = re.findall(r'class="alert alert-error"[^>]*>\s*([^<]+)', page)
    if errors:
        raise RuntimeError(f'{path}: {errors[0].strip()}')
    return page


def apply(web, config, *, trial=False):
    # Use the authenticated restore and Apply flows, including the watchdog.
    # Never inject files, addresses or nft rules into the appliance.
    page = post(web, '/system/restore/upload', files={'config_file': ('lab.json', json.dumps(config))})
    if 'Backup staged' not in page:
        raise RuntimeError('Configuration was not staged')
    return apply_draft(web, config, trial=trial)


def apply_draft(web, config, *, trial=False):
    post(web, '/apply', data={})
    status = web.request('/apply/status').json()
    if trial:
        if not status['pending'] or not status['transaction']:
            raise RuntimeError('Expected a guarded live change')
        return status['transaction']
    if status['pending']:
        post(web, '/apply/confirm', data={'transaction': status['transaction']})
    if saved(web) != config:
        raise RuntimeError('Saved settings did not match the confirmed configuration')


def stage_form(web, path, fields):
    page = web.request(path).text
    revision = re.search(r'name="revision" value="([a-f0-9]{64})"', page)
    if not revision or 'name="_csrf_token"' not in page:
        raise RuntimeError(f'Missing draft revision or CSRF token on {path}')
    page = post(web, path, data=dict(fields, revision=revision[1]))
    if 'Draft saved' not in page:
        raise RuntimeError(f'Form save failed on {path}')


def set_dns(web, config, enabled):
    stage_form(web, '/dns', {'enabled': int(enabled), 'interfaces[]': ['eth1'], 'forwarders': SERVER})
    config['services'].setdefault('dns', {}).update(
        enabled=enabled, interfaces=['eth1'], forwarders=[SERVER], allow_all=False)
    apply_draft(web, config)


def service_grant(port, source=SERVER):
    return dict(chain='input', action='accept', interface='eth2', source=source, destination=WAN,
                protocol='tcp', destination_port=port)


def grant_form(web, operation, grant=None, index=None):
    fields = {'operation': operation}
    if grant:
        fields.update({k: v for k, v in grant.items() if k not in ('chain', 'action')})
    if index is not None:
        fields['index'] = index
    stage_form(web, '/firewall/services', fields)


def setup_peers(lan, wan):
    wan.run(f'ip addr add {SERVER}/24 dev eth0; ip addr add {OTHER}/24 dev eth0; '
            f'ip route add default via {WAN}; dnsmasq -C /dev/null --no-hosts --no-resolv '
            '--address=/lab.test/203.0.113.42 --log-queries --log-facility=/tmp/dns.log')
    for peer in (lan, wan):
        peer.run('php /traffic.php serve >/tmp/traffic.log 2>&1 & '
                 'until test -f /tmp/ready; do kill -0 $! || { cat /tmp/traffic.log; exit 1; }; sleep 0.05; done')
        peer.traffic(None, '127.0.0.1', '127.0.0.1', 9080, '127.0.0.1')


def lease(lan, expected):
    lan.run('echo > /etc/resolv.conf')
    output = lan.run('udhcpc -i eth0 -q -n -t 4 -T 1; ip -4 addr show dev eth0; ip route; cat /etc/resolv.conf')
    for value in (f'inet {expected}/24 ', f'default via {LAN} ', f'nameserver {LAN}'):
        if value not in output:
            raise RuntimeError(f'DHCP result missing {value}: {output}')


def dns(lan, wan):
    name = f'{secrets.token_hex(6)}.lab.test'
    reply = lan.run(f'nslookup -type=A {name}')
    if '203.0.113.42' not in reply:
        raise RuntimeError(f'Wrong DNS answer: {reply}')
    wan.run(f"grep -F 'query[A] {name} from {WAN}' /tmp/dns.log")


def deny_dns(peer, host):
    output = peer.run(f'nslookup -type=A -retry=1 -timeout=1 blocked.lab.test {host} || true')
    if 'no servers could be reached' not in output or '203.0.113.42' in output:
        raise RuntimeError(f'{peer.role} DNS should be blocked: {output}')


def configure(web, lan, wan):
    config = saved(web)
    config['network']['interfaces'].extend([
        dict(name='eth1', type='static', enabled=True, addresses=[f'{LAN}/24']),
        dict(name='eth2', type='static', enabled=True, addresses=[f'{WAN}/24']),
    ])
    services = config.setdefault('services', {})
    dhcp = services['dhcpd'] = dict(enabled=True, interface='eth1', range_start='192.0.2.10',
                                    range_end='192.0.2.10', gateway=LAN, subnet_mask='255.255.255.0',
                                    dns_servers=[LAN], lease_time=900, reservations=[])
    services['ssh'] = dict(enabled=True, port=22, allowed_hosts=[CLIENT])
    logging.info('Applying LAN, WAN, DHCP and DNS configuration')
    apply(web, config)
    set_dns(web, config, True)
    lease(lan, '192.0.2.10')
    dns(lan, wan)
    dhcp['reservations'] = [dict(mac=LAN_MAC, ip=CLIENT, hostname='client')]
    apply(web, config)
    lease(lan, CLIENT)
    logging.info('Dynamic lease, reservation, default route and upstream DNS passed')
    dhcp['range_start'] = dhcp['range_end'] = '192.0.2.11'
    dhcp['reservations'] = []
    apply(web, config)
    lease(lan, '192.0.2.11')
    dhcp['reservations'] = [dict(mac=LAN_MAC, ip=CLIENT, hostname='client')]
    apply(web, config)
    lease(lan, CLIENT)
    renewal = lan.run('timeout 10 sh /renew.sh || { cat /tmp/dhcp.log; exit 1; }')
    if renewal.split() != [CLIENT, LAN, LAN]:
        raise RuntimeError(f'Wrong address, gateway or DNS after DHCP renewal: {renewal}')
    logging.info('Changed pool, last reservation removal, recreation and DHCP renewal passed')
    lan.traffic(wan, CLIENT, SERVER, 9080, 'blocked')
    wan.traffic(lan, SERVER, CLIENT, 9080, 'blocked')
    logging.info('Default-deny forwarding in both directions passed')

    firewall = config.setdefault('firewall', {})
    firewall['enabled'] = True
    firewall['acls'] = [dict(name='outbound', rules=[
        dict(action='permit', protocol=proto, source=CLIENT, destination=SERVER, destination_port='9080')
        for proto in ('tcp', 'udp')
    ])]
    firewall['applied'] = [dict(acl='outbound', in_interface='eth1', out_interface='eth2')]
    firewall['nat'] = dict(masquerade=[dict(interface='eth2', source='192.0.2.0/24')])
    firewall['port_forwards'] = [dict(protocol='both', interface='eth2', external_port='8080',
                                     internal_ip=CLIENT, internal_port='9080', source=SERVER)]
    apply(web, config)
    logging.info('Confirmed outbound ACL, masquerade and restricted inbound port forward')


def check_traffic(lan, wan):
    dns(lan, wan)
    lan.traffic(wan, CLIENT, SERVER, 9080, WAN)
    lan.traffic(wan, CLIENT, OTHER, 9080, 'blocked')
    wan.traffic(lan, SERVER, WAN, 8080, SERVER)
    wan.traffic(lan, OTHER, WAN, 8080, 'blocked')
    wan.traffic(lan, SERVER, CLIENT, 9080, 'blocked')
    logging.info('TCP and UDP masquerade, ACL, restricted DNAT and blocked direct traffic passed')
    lan.probe('tcp', CLIENT, LAN, 22, 'open')
    lan.probe('tcp', CLIENT, LAN, 443, 'blocked')
    for port in (22, 443, 53):
        wan.probe('tcp', SERVER, WAN, port, 'blocked')
    deny_dns(wan, WAN)
    logging.info('Management isolation, SSH allowlist and LAN-only DNS passed')


def disable_services(web, lan):
    config = saved(web)
    set_dns(web, config, False)
    lease(lan, CLIENT)
    lan.probe('tcp', CLIENT, LAN, 53, 'blocked')
    deny_dns(lan, LAN)
    config['services']['dhcpd']['enabled'] = False
    apply(web, config)
    result = lan.run('udhcpc -i eth0 -q -n -t 3 -T 1 || true')
    if 'no lease' not in result or 'obtained' in result:
        raise RuntimeError(f'Expected no lease after DHCP shutdown: {result}')
    logging.info('DNS shutdown, DHCP-only mode and DHCP shutdown passed')


def vpn_peers(wan, features):
    # The appliance initiates both tunnels. The remote peer never needs
    # access to the management link. All keys live only in this test.
    vpn = {}
    if features['vpn']['wireguard']:
        key = wan.run('umask 077; wg genkey >/tmp/local; wg genkey >/tmp/remote; cat /tmp/local', sensitive=True)
        public = wan.run('wg pubkey </tmp/local')
        remote = wan.run('wg pubkey </tmp/remote')
        wan.run(f'ip link add wg0 type wireguard; ip addr add 10.70.0.2/24 dev wg0; '
                f'wg set wg0 private-key /tmp/remote listen-port 51820 peer {public} allowed-ips 10.70.0.1/32; '
                'ip link set wg0 up')
        wg = dict(address='10.70.0.1/24', private_key=key, public_key=public, peers=[
            dict(public_key=remote, allowed_ips='10.70.0.2/32', endpoint=f'{SERVER}:51820', persistent_keepalive=5)
        ])
        vpn['wireguard'] = dict(enabled=True, interfaces={'wg0': wg})
    if features['vpn']['ipsec']:
        psk = wan.run('umask 077; openssl rand -hex 32 >/tmp/secret; cat /tmp/secret', sensitive=True)
        wan.run('/usr/lib/strongswan/charon >/tmp/charon.log 2>&1 & '
                'until swanctl --list-conns >/dev/null 2>&1; do kill -0 $! || { tail /tmp/charon.log; exit 1; }; sleep 0.1; done')
        wan.run('sh /ipsec.sh psk')
        tunnel = dict(local_address=WAN, remote_address=SERVER, local_ts=LAN + '/32', remote_ts=OTHER + '/32',
                      local_id=WAN, remote_id=SERVER, psk=psk, start_action='start')
        vpn['ipsec'] = dict(enabled=True, tunnels={'lab': tunnel})
    return vpn


def ipsec_packets(wan):
    status = wan.run('swanctl --list-sas')
    counts = {}
    for direction, packets in re.findall(r'\b(in|out)\s+\w+,\s+\d+ bytes,\s+(\d+) packets', status):
        counts[direction] = int(packets)
    if len(counts) != 2:
        raise RuntimeError(f'Could not read IPsec counters: {status}')
    return counts


def check_vpn(wan, vpn):
    if 'wireguard' in vpn:
        wan.run('ping -c 2 -W 2 -I wg0 10.70.0.1; wg show wg0 latest-handshakes | grep -E "[1-9][0-9]*$"')
        logging.info('WireGuard handshake and tunnel traffic passed')
    if 'ipsec' in vpn:
        wan.run('until swanctl --list-sas | grep -q "INSTALLED, TUNNEL"; do sleep 0.2; done')
        before = ipsec_packets(wan)
        wan.run(f'ping -c 2 -W 2 -I {OTHER} {LAN}')
        after = ipsec_packets(wan)
        if any(after[direction] <= before[direction] for direction in ('in', 'out')):
            raise RuntimeError(f'IPsec packet counts did not increase in both directions: {before} -> {after}')
        auth = vpn['ipsec']['tunnels']['lab'].get('local_auth', 'psk')
        logging.info('IKEv2 %s negotiation and bidirectional ESP traffic passed', auth)


def switch_ipsec_auth(web, wan):
    wan.run('sh /ipsec.sh pubkey')
    for kind, path in [('ca', '/etc/swanctl/x509ca/lab.pem'), ('private', '/tmp/1.key'), ('server', '/tmp/1.pem')]:
        pem = wan.run(f'cat {path}', sensitive=True)
        page = post(web, '/certificates/upload', data=dict(name='ike-' + kind, type=kind, pem_content=pem))
    match = re.search(r'<option value="(cert_[0-9a-f]+)"[^>]*>\s*ike-server', page)
    if not match:
        raise RuntimeError('Missing uploaded IPsec identity')
    config = saved(web)
    tunnel = config['vpn']['ipsec']['tunnels']['lab']
    del tunnel['psk']
    tunnel.update(local_auth='pubkey', remote_auth='pubkey', certificate_id=match[1])
    apply(web, config)
    check_vpn(wan, config['vpn'])


def withdraw(web, lan, wan):
    config = saved(web)
    config['firewall']['port_forwards'] = []
    config['firewall']['applied'] = []
    transaction = apply(web, config, trial=True)
    lan.traffic(wan, CLIENT, SERVER, 9080, 'blocked')
    wan.traffic(lan, SERVER, WAN, 8080, 'blocked')
    post(web, '/apply/cancel', data={'transaction': transaction})
    lan.traffic(wan, CLIENT, SERVER, 9080, WAN)
    wan.traffic(lan, SERVER, WAN, 8080, SERVER)
    logging.info('Live ACL and DNAT withdrawal blocked new flows, cancel restored both')


def check_certificate(web, certificate):
    url = urlsplit(web.base)
    actual = ssl.get_server_certificate((url.hostname, url.port), timeout=10)
    if ssl.PEM_cert_to_DER_cert(actual) != ssl.PEM_cert_to_DER_cert(certificate):
        raise RuntimeError('WebAdmin did not serve the assigned certificate')


def certificate(work):
    # Generate before boot so a guest clock rounded down by the BIOS is
    # already past the certificate's notBefore time when we activate it.
    key = work / 'lab.key'
    cert = subprocess.check_output(['openssl', 'req', '-new', '-x509', '-newkey', 'ec',
                                    '-pkeyopt', 'ec_paramgen_curve:P-256', '-nodes', '-days', '1',
                                    '-subj', '/CN=router.lab.test', '-keyout', key], text=True, timeout=30)
    return cert, key.read_text()


def assign_certificate(web, cert, key):
    for kind, pem in [('server', cert), ('private', key)]:
        page = post(web, '/certificates/upload', data=dict(name='lab-' + kind, type=kind, pem_content=pem))
    match = re.search(r'<option value="(cert_[0-9a-f]+)"[^>]*>\s*lab-server', page)
    if not match:
        raise RuntimeError('Missing uploaded server certificate')
    post(web, '/certificates/ssl', data={'ssl_cert_id': match[1]})
    check_certificate(web, cert)
    logging.info('WebAdmin certificate and matching key activated')


def backend(lan, port):
    lan.run(f'mkdir -p /tmp/{port}; echo serving-{port} >/tmp/{port}/index.html; '
            f'php -S 0.0.0.0:{port} -t /tmp/{port} >/tmp/{port}.log 2>&1 & echo $! >/tmp/{port}.pid')


def prepare_listeners(web, lan, wan, features):
    config = saved(web)
    if features['load_balancer']:
        backend(lan, 8090)
        backend(lan, 8091)
        config['loadbalancer'] = dict(
            enabled=True, frontends={'site': dict(bind=f'{WAN}:80', backend='pool')},
            backends={'pool': dict(check_interval='200ms', servers=[
                dict(address=CLIENT, port=8090), dict(address=CLIENT, port=8091, backup=True)])})
    if features['vpn']['openvpn']:
        for action, name in [('init', ''), ('server-cert', 'server'), ('client-cert', 'client')]:
            post(web, '/vpn/openvpn/pki/' + action, data={'name': name})
        config.setdefault('vpn', {})['openvpn'] = dict(
            enabled=True, instances={'server': dict(enabled=True, public_host=WAN, protocol='tcp')})
    apply(web, config)
    if features['vpn']['openvpn']:
        profile = web.request('/vpn/openvpn/client/server/client/download').content
        if b'<key>' not in profile or b'verify-x509-name server name' not in profile:
            raise RuntimeError('Incomplete OpenVPN client export')
        # Use the private serial link, never host arguments or logs, for the credentials.
        for offset in range(0, len(profile), 600):
            chunk = base64.b64encode(profile[offset:offset + 600]).decode()
            wan.run(f'umask 077; echo {chunk} | base64 -d >>/tmp/client.ovpn', sensitive=True)


def check_listeners(web, lan, wan, features):
    # Forwarding ACLs do not grant access to the router itself. Require an
    # explicit INPUT grant for just this WAN client, interface and listener.
    ports = []
    if features['load_balancer']:
        ports.append(80)
    if features['vpn']['openvpn']:
        ports.append(1194)
    for port in ports:
        wan.probe('tcp', SERVER, WAN, port, 'blocked')
    original = saved(web)
    config = deepcopy(original)
    for port in ports:
        grant = service_grant(port)
        grant_form(web, 'add', grant)
        config['firewall'].setdefault('rules', []).append(grant)
    transaction = apply_draft(web, config, trial=True)
    try:
        for port in ports:
            wan.probe('tcp', OTHER, WAN, port, 'blocked')
        wan.probe('tcp', SERVER, WAN, 443, 'blocked')
        if features['vpn']['openvpn']:
            wan.run('openvpn --config /tmp/client.ovpn >/tmp/openvpn.log 2>&1 & echo $! >/tmp/ovpid; '
                    'until grep -q "Initialization Sequence Completed" /tmp/openvpn.log; do '
                    'kill -0 $! || { tail /tmp/openvpn.log; exit 1; }; sleep 0.2; done')
            wan.run('ping -c 2 -W 2 -I tun0 10.8.0.1; kill $(cat /tmp/ovpid)')
            logging.info('OpenVPN client export, authentication and tunnel traffic passed with scoped INPUT rules')
        if features['load_balancer']:
            def expect_backend(port):
                wan.run(f'until wget -T 2 -q -O - http://{WAN}:80/ | grep -qx serving-{port}; do sleep 0.2; done',
                        timeout=10)

            expect_backend(8090)
            lan.run('kill $(cat /tmp/8090.pid)')
            expect_backend(8091)
            backend(lan, 8090)
            expect_backend(8090)
            logging.info('HAProxy primary, backup and primary recovery passed with scoped INPUT rules')
    finally:
        post(web, '/apply/cancel', data={'transaction': transaction})
    if saved(web) != original:
        raise RuntimeError('Service trial unexpectedly persisted')
    for port in ports:
        wan.probe('tcp', SERVER, WAN, port, 'blocked')
    logging.info('Cancel restored the default denial of new WAN connections to the listeners')


def check_editors(vm, web, lan, wan, features):
    # Return from the enrollment ACL menu to the authenticated root shell.
    for answer, prompt in [('', 'Manage Web Admin Access'), ('0', 'Firewall Settings'),
                           ('0', 'Main Menu'), ('0', 'Exit console menu?'), ('y', 'root#')]:
        vm.line(answer)
        vm.expect(prompt)

    # Move DNS off the DHCP interface in a guarded trial. The WAN peer is
    # isolated and runs our test upstream. Cancellation must undo both changes.
    original = saved(web)
    vm.line('coyote-cli dns')
    vm.expect('Edit forwarding')
    for answer, prompt in [('1', 'Trusted interfaces ['), ('eth2', 'Upstream IPs'),
                           (SERVER, 'Apply and save these changes?'), ('y', 'Keep these settings?')]:
        vm.line(answer)
        vm.expect(prompt)
    deny_dns(lan, LAN)
    name = f'{secrets.token_hex(6)}.lab.test'
    if '203.0.113.42' not in wan.run(f'nslookup -type=A {name} {WAN}'):
        raise RuntimeError('DNS did not move to the selected interface')
    vm.line('n')
    vm.expect('Previous configuration restored.')
    vm.line()
    vm.expect('Edit forwarding')
    vm.line('0')
    vm.expect('root#')
    if saved(web) != original:
        raise RuntimeError('Cancelled console DNS settings persisted')
    dns(lan, wan)
    deny_dns(wan, WAN)
    logging.info('CLI moved DNS independently of DHCP and cancellation restored LAN-only access')

    # Exercise the same grant across the CLI and both WebAdmin edit actions.
    config = deepcopy(original)
    rules = config['firewall'].setdefault('rules', [])
    index = len(rules)
    port = 80 if features['load_balancer'] else 1194
    listening = features['load_balancer'] or features['vpn']['openvpn']
    if listening:
        wan.probe('tcp', SERVER, WAN, port, 'blocked')
    vm.line('coyote-cli firewall services')
    vm.expect('Add permission')
    for answer, prompt in [('1', 'Incoming interface:'), ('eth2', 'Client IP or CIDR:'),
                           (SERVER, 'Router IP:'), (WAN, 'Protocol (tcp/udp)'), ('tcp', 'Listener port:'),
                           (str(port), 'Apply and save these changes?'), ('y', 'Keep these settings?'),
                           ('y', 'Configuration applied and saved.')]:
        vm.line(answer)
        vm.expect(prompt)
    rules.append(service_grant(port))
    if saved(web) != config:
        raise RuntimeError('CLI failed to save a scoped service permission')
    if listening:
        wan.probe('tcp', SERVER, WAN, port, 'open')
        wan.probe('tcp', OTHER, WAN, port, 'blocked')
    if f'value="{SERVER}"' not in web.request(f'/firewall/services/{index}').text:
        raise RuntimeError('WebAdmin did not display the CLI permission')
    rules[index] = service_grant(port, OTHER)
    grant_form(web, 'edit', rules[index], index)
    apply_draft(web, config)
    if listening:
        wan.probe('tcp', SERVER, WAN, port, 'blocked')
        wan.probe('tcp', OTHER, WAN, port, 'open')
    grant_form(web, 'delete', index=index)
    del rules[index]
    apply_draft(web, config)
    if listening:
        wan.probe('tcp', OTHER, WAN, port, 'blocked')
    logging.info('CLI grant, WebAdmin source change and deletion passed')


def expect_syslog(web, wan, protocol):
    # A read-only request emits a distinct, nonsecret helper audit record.
    # Clear both collectors so a stale record cannot satisfy the next step.
    wan.run(': >/tmp/tcp-log; : >/tmp/udp-log')
    web.request('/certificates')
    if protocol:
        wan.run(f'until grep -q webadmin-acme /tmp/{protocol}-log; do sleep 0.1; done', timeout=8)
    time.sleep(0.3)
    for other in {'tcp', 'udp'} - {protocol}:
        wan.run(f'kill -0 $(cat /tmp/{other}.pid); ! grep -q webadmin-acme /tmp/{other}-log')


def set_syslog(web, wan, protocol):
    config = saved(web)
    settings = dict(remote_enabled=bool(protocol), remote_host=SERVER,
                    remote_port=5514, remote_protocol=protocol or 'udp')
    fields = {'syslog_' + key: val for key, val in settings.items()}
    fields['syslog_remote_enabled'] = int(bool(protocol))
    post(web, '/system/syslog', data=fields)
    config['services'].setdefault('syslog', {}).update(settings)
    apply_draft(web, config)
    expect_syslog(web, wan, protocol)


def start_syslog(web, wan):
    for protocol in ('tcp', 'udp'):
        wan.run(f'php /syslog.php {protocol} >/tmp/{protocol}.err 2>&1 & echo $! >/tmp/{protocol}.pid; '
                f'until test -f /tmp/{protocol}-ready; do kill -0 $!; sleep 0.05; done')
    set_syslog(web, wan, 'tcp')
    logging.info('WebAdmin TCP remote log delivery passed')


def bridge_traffic(lan):
    # A separate cable from each peer to the two spare router ports. Allow
    # STP to finish listening/learning. No L3 forwarding or gateway involved.
    lan.run('until ping -I eth1 -c 1 -W 1 203.0.113.12 >/dev/null; do sleep 0.2; done', timeout=18)


def add_bridge(web, lan, wan):
    for peer, addr in [(lan, '203.0.113.11'), (wan, '203.0.113.12')]:
        peer.run(f'ip addr add {addr}/24 dev eth1; ip link set eth1 up')
    config = saved(web)
    form = web.request('/network/bridge').text
    if not all(f'value="{port}"' in form for port in ('eth3', 'eth4')):
        raise RuntimeError('Unused bridge ports missing from WebAdmin')
    post(web, '/network/bridge', data={'name': 'br0', 'original': '', 'members[]': ['eth3', 'eth4'],
                                       'addresses': '203.0.113.1/24'})
    config['network']['interfaces'].append(dict(name='br0', type='bridge', members=['eth3', 'eth4'],
                                               addresses=['203.0.113.1/24']))
    apply_draft(web, config)
    bridge_traffic(lan)
    logging.info('WebAdmin bridge joined the spare Ethernet links')


def remove_bridge(web, lan):
    bridge_traffic(lan)
    config = saved(web)
    for cancel in (True, False):
        post(web, '/network/interface/br0/delete', data={})
        transaction = apply_draft(web, config, trial=True)
        lan.run('! ping -I eth1 -c 1 -W 2 203.0.113.12')
        if cancel:
            post(web, '/apply/cancel', data={'transaction': transaction})
            bridge_traffic(lan)
        else:
            post(web, '/apply/confirm', data={'transaction': transaction})
            if any(link['name'] == 'br0' for link in saved(web)['network']['interfaces']):
                raise RuntimeError('Removed bridge persisted')
    logging.info('Cold boot, live bridge deletion, rollback and confirmed removal passed')


def exercise(disk, kernel, login):
    features = json.loads((Path(os.environ['ROOTFS_DIR']) / 'etc/coyote/features.json').read_text())['features']
    listeners = features['load_balancer'] or features['vpn']['openvpn']
    cert, key = certificate(disk.parent)
    image = peer_image(disk.parent)
    with topology(kernel, image) as (links, lan, wan):
        with boot(disk, links=links) as vm:
            setup_peers(lan, wan)
            vpn = vpn_peers(wan, features)
            web = login(vm, True)
            configure(web, lan, wan)
            check_traffic(lan, wan)
            withdraw(web, lan, wan)
            if vpn:
                apply(web, dict(saved(web), vpn=vpn))
                check_vpn(wan, vpn)
            if listeners:
                prepare_listeners(web, lan, wan, features)
            check_editors(vm, web, lan, wan, features)
            start_syslog(web, wan)
            add_bridge(web, lan, wan)
            assign_certificate(web, cert, key)
            web.reboot(vm)
        with boot(disk, links=links) as vm:
            web = login(vm, False)
            check_certificate(web, cert)
            expect_syslog(web, wan, 'tcp')
            set_syslog(web, wan, 'udp')
            set_syslog(web, wan, None)
            logging.info('Cold boot TCP logging, live UDP switch and remote log shutdown passed')
            remove_bridge(web, lan)
            lease(lan, CLIENT)
            check_traffic(lan, wan)
            check_vpn(wan, vpn)
            logging.info('Cold boot retained service configuration, access policy and TLS certificate')
            if 'ipsec' in vpn:
                switch_ipsec_auth(web, wan)
            if listeners:
                check_listeners(web, lan, wan, features)
            disable_services(web, lan)
            web.reboot(vm)
