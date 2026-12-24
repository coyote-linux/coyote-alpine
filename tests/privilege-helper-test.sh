#!/bin/sh
# The isolated root has no host devices/network and no real management utilities.
# doas -C evaluates rules without escalation. The namespace maps only one UID,
# so alias lighttpd to the mapped ID in this fixture (not a setuid test).
set -eu
cd "$(dirname "$0")/.."
php tests/privilege-policy.php
root=${ROOTFS_DIR:-"$PWD/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/bin/php" ]; then
    echo "SKIP packaged helper test requires bwrap and built Alpine rootfs"
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$work/etc"
sed -i 's/^lighttpd:x:[0-9]*:[0-9]*:/lighttpd:x:0:0:/' "$work/etc/passwd"
sed -i 's/^lighttpd:x:[0-9]*:/lighttpd:x:0:/' "$work/etc/group"
cp rootfs/etc/doas.d/coyote.conf "$work/etc/doas.d/"
mkdir "$work/sbin"
cat > "$work/sbin/fixture" <<'STUB'
#!/bin/sh
printf '%s %s\n' "${0##*/}" "$*" >>/tmp/calls
case "$*" in
    '--nodeps dropbear restart'|'--nodeps syslog restart'|'--nodeps ntpd restart')
        if [ -e /tmp/fail-restart ]; then exit 1; fi ;;
    'link set eth0 mtu 9999') exit 1 ;;
    '-f -'|'-c -f -') /bin/busybox cat >/tmp/rules ;;
    '-j list ruleset') echo '{"nftables":[]}' ;;
    'list ruleset') /bin/busybox cat /tmp/rules ;;
esac
STUB
chmod +x "$work/sbin/fixture"
for cmd in nft rc-service ip sysctl dhcpcd mount pppd tc; do
    ln -s fixture "$work/sbin/$cmd"
done

bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$root" / --dev /dev --proc /proc \
    --tmpfs /tmp --tmpfs /mnt/config --tmpfs /var --bind "$work/etc" /etc \
    --tmpfs /sys --dir /sys/class/net/eth0 --tmpfs /bin --ro-bind "$root/bin/busybox" /bin/busybox \
    --symlink busybox /bin/sh --symlink /sbin/fixture /bin/pkill \
    --ro-bind "$work/sbin" /sbin --ro-bind "$work/sbin" /usr/sbin \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote -- /bin/sh -eu <<'ALPINE'
helper=/opt/coyote/bin/coyote-apply-helper
check_access() {
    /usr/bin/doas -C /etc/doas.d/coyote.conf "$@" || :
}
[ "$(check_access "$helper")" = 'permit nopass' ]
[ "$(check_access "$helper" reboot)" = deny ]
[ "$(check_access /sbin/rc-service dnsmasq restart)" = deny ]
[ "$(check_access /usr/sbin/nft list ruleset)" = deny ]
[ "$(check_access /usr/bin/php "$helper")" = deny ]
/usr/bin/php <<'PHP'
<?php
use Coyote\Certificate\CertificateStore;
use Coyote\Firewall\FirewallManager;
use Coyote\Firewall\NftablesService;
use Coyote\Firewall\RulesetBuilder;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\NetworkSubsystem;
use Coyote\System\Subsystem\NtpSubsystem;
use Coyote\System\Subsystem\SyslogSubsystem;
use Coyote\WebAdmin\Service\ConfigService;
require '/opt/coyote/lib/autoload.php';
require '/opt/coyote/webadmin/src/Service/ConfigService.php';
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$exec = new PrivilegedExecutor();
check(!$exec->execute('ip', ['netns', 'list'])['success'], 'unsafe network command accepted');
check(!$exec->rcService('coyote-init', 'start')['success'], 'unknown service accepted');
check(!file_exists('/tmp/calls'), 'unauthorized request reached an executable');
check($exec->ip('link', 'set', 'eth0', 'up')['success'], 'link operation');
check($exec->rcService('lighttpd', 'reload')['success'], 'certificate reload');
check($exec->startPppoe('eth0', 'user', 'pass "word"')['success'], 'PPPoE');
check((fileperms('/etc/ppp/peers/pppoe-eth0') & 0777) === 0600, 'peer file mode');
check(!str_contains(file_get_contents('/tmp/calls'), 'pass'), 'credential exposed as argument');
check($exec->initFirmwareStaging()['success'], 'staging');
check((fileperms('/mnt/config/firmware-staging') & 0777) === 0700, 'staging mode');
symlink('/tmp', '/mnt/config/certificates');
check(!$exec->initCertStore()['success'], 'symlink storage');
unlink('/mnt/config/certificates');
$store = new CertificateStore();
check($store->initialize(), 'certificate storage initialization');
$id = $store->store('private', 'fixture', 'private material');
check($id && $store->getContent($id) === 'private material', 'certificate storage');
check((fileperms($store->getPath($id)) & 0777) === 0600 && $store->delete($id), 'certificate storage permissions');
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$csr = openssl_csr_new(['commonName' => 'fixture.invalid'], $key);
$cert = openssl_csr_sign($csr, null, $key, 1);
openssl_x509_export($cert, $publicPem);
openssl_pkey_export($key, $keyPem);
mkdir('/mnt/config/ssl', 0700);
check(!$exec->writeWebAdminSslPem($publicPem)['success'], 'certificate without key');
check(!$exec->writeWebAdminSslPem($publicPem . $keyPem)['success'], 'SSL assignment without a working listener');
check(!file_exists('/mnt/config/ssl/server.pem'), 'failed assignment left a PEM behind');
check(!$exec->writeFile('/etc/hostname', "bad\nline\n")['success'], 'multiline hostname accepted');
check($exec->writeFile('/etc/hostname', "gateway\n")['success'], 'hostname install');
check(file_get_contents('/etc/hostname') === "gateway\n", 'wrong hostname contents');
$config = json_decode(file_get_contents('/opt/coyote/defaults/system.json'), true);
check((new NtpSubsystem())->apply($config)['success'], 'NTP subsystem');
check((new SyslogSubsystem())->apply($config)['success'], 'syslog subsystem');
$config['services']['ssh']['port'] = 2222;
$ssh = new Coyote\System\Subsystem\SshSubsystem();
check($ssh->apply($config, true)['success'], 'SSH boot configuration');
check(file_get_contents('/etc/conf.d/dropbear') === "DROPBEAR_PORT=2222\n", 'SSH listener port');
check(!str_contains(file_get_contents('/tmp/calls'), 'dropbear restart'), 'started SSH before firewall');
check($ssh->apply($config)['success'], 'live SSH change');
$config['services']['syslog'] = ['remote_enabled' => true, 'remote_host' => '2001:db8::1', 'remote_port' => 5514];
check((new SyslogSubsystem())->apply($config)['success'], 'remote syslog');
check(file_get_contents('/etc/conf.d/syslog') === "SYSLOGD_OPTS=\"-L -R [2001:db8::1]:5514\"\n", 'UDP syslog syntax');
touch('/tmp/fail-restart');
foreach ([$ssh, new NtpSubsystem(), new SyslogSubsystem()] as $service) {
    check(!$service->apply($config)['success'], 'ignored restart failure for ' . $service->getName());
}
unlink('/tmp/fail-restart');
$network = new NetworkSubsystem();
$static = ['name' => 'eth0', 'type' => 'static', 'addresses' => ['192.0.2.1/24']];
check($network->apply(['network' => ['interfaces' => [$static]]])['success'], 'static network configuration');
$static['mtu'] = 9999; // fixture rejects this change
check(!$network->apply(['network' => ['interfaces' => [$static]]])['success'], 'ignored link failure');
check($exec->execute('qos-apply', ['eth0', '10000'])['success'], 'traffic control');

$rules = (new RulesetBuilder())->buildFromConfig($config);
$nft = new NftablesService();
file_put_contents('/tmp/pending.nft', $rules);
check($nft->validateRuleset('/tmp/pending.nft'), 'ruleset check ' . $nft->getLastError());
check($nft->loadRuleset('/tmp/pending.nft') && file_get_contents('/tmp/rules') === $rules, 'ruleset transfer');
check($nft->getRulesetJson() === ['nftables' => []], 'nft output');
check($nft->saveRuleset('/tmp/previous.nft') && $nft->loadRuleset('/tmp/previous.nft'), 'ruleset rollback');
file_put_contents('/tmp/pending.nft', $rules . "\ninclude \"/tmp/other\"\n");
check(!$nft->loadRuleset('/tmp/pending.nft'), 'nft include');
$firewall = new FirewallManager();
check($firewall->applyConfig($config), 'generated firewall rules: ' . $firewall->getLastError());
$state = '/var/lib/coyote/firewall';
symlink('/etc/hostname', $state . '/previous.nft');
check($firewall->applyConfig($config), 'second firewall apply: ' . $firewall->getLastError());
check(file_get_contents('/etc/hostname') === "gateway\n", 'followed symlink in firewall state');
check($firewall->rollback(), 'firewall rollback');
mkdir('/tmp/running-config', 0700);
$config['users'] = [['username' => 'admin', 'password_hash' => password_hash('original', PASSWORD_DEFAULT)]];
file_put_contents('/mnt/config/system.json', json_encode($config));
$config['system']['hostname'] = 'changed';
$config['fixture'] = str_repeat('x', 256 * 1024); // larger than a single pipe buffer
$service = new ConfigService();
check($service->persist($config), 'persist config ' . $service->getLastError());
$users = [['username' => 'admin', 'password_hash' => password_hash('test password', PASSWORD_DEFAULT)]];
check($service->saveUserCredentials($users, $config['users']), 'credential save ' . $service->getLastError());
check($service->savedConfig()['users'] === $users, 'credential change did not persist');
check(!$service->persist($config), 'credential erasure accepted');
clearstatcache();
check((fileperms('/mnt/config/system.json') & 0777) === 0640, 'persistent config mode');
check((fileperms('/tmp/running-config/system.json') & 0777) === 0600, 'runtime config mode');
$calls = file_get_contents('/tmp/calls');
foreach (['rc-service coyote-webadmin reload', 'ip link set eth0 up', 'nft -c -f -', 'nft -f -',
    'mount -o remount,ro,nodev,nosuid,noexec none /mnt/config'] as $call) {
    check(str_contains($calls, $call), "Did not execute {$call}");
}
echo "PASS packaged doas policy and isolated helper operations\n";
PHP
ALPINE
