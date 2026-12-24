#!/bin/sh
# No host service, interface or mount operations. Only dnsmasq --test runs.
set -eu
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/running"
DHCP_TEST_DIR="$work" php tests/dhcp-web.php
image=${ROOTFS_DIR:-"$PWD/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$image/usr/sbin/dnsmasq" ]; then
    echo 'SKIP packaged DHCP tests require bwrap and an Alpine rootfs with dnsmasq'
    exit 0
fi

cp -a "$image/etc" "$work/etc"
cp rootfs/etc/init.d/coyote-config "$work/etc/init.d/"
printf '%s\n' '#!/bin/sh' 'exit 0' > "$work/no-op"
chmod +x "$work/no-op"
mkdir "$work/sbin"
cat > "$work/sbin/rc-service" <<'STUB'
#!/bin/sh
set -eu
if [ "$*" != 'coyote-config status' ]; then
    [ "$1" = --nodeps ] && [ "$2" = dnsmasq ] || exit 1
    shift
fi
printf '%s\n' "$*" >> /tmp/calls
[ ! -f "/tmp/fail-$2" ] || exit 1
case "$*" in
    'coyote-config status') [ -f /tmp/booted ] ;;
    'dnsmasq status') [ -f /tmp/started ] || exit 3 ;;
    'dnsmasq checkconfig') exec /usr/sbin/dnsmasq --test --conf-file=/etc/dnsmasq.conf ;;
    'dnsmasq start') [ ! -f /tmp/started ] && touch /tmp/started ;;
    'dnsmasq restart') [ -f /tmp/started ] ;;
    'dnsmasq stop') rm /tmp/started ;;
    *) exit 1 ;;
esac
STUB
cat > "$work/sbin/mount" <<'STUB'
#!/bin/sh
echo "$*" >> /tmp/mounts
case $2 in
    remount,rw,*) [ ! -f /tmp/fail-rw ] ;;
    remount,ro,*) [ ! -f /tmp/fail-ro ] ;;
    *) exit 1 ;;
esac
STUB
printf '%s\n' '#!/bin/sh' '[ ! -f /tmp/not-mounted ]' > "$work/sbin/mountpoint"
chmod +x "$work/sbin/"*
echo 'test /mnt/config ext4 ro,nodev,nosuid,noexec 0 0' > "$work/mounts"

timeout 30s bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$image" / --dev /dev \
    --tmpfs /tmp --tmpfs /mnt/config --tmpfs /var --bind "$work/etc" /etc \
    --tmpfs /sys --dir /sys/class/net/eth1 --ro-bind "$work/sbin" /sbin \
    --tmpfs /proc --ro-bind "$work/mounts" /proc/mounts --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --ro-bind "$work/no-op" /opt/coyote/bin/coyote-enroll --ro-bind "$work/no-op" /opt/coyote/bin/apply-config \
    -- /bin/sh -eu <<'ALPINE'
php <<'PHP'
<?php
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\DhcpSubsystem;
require '/opt/coyote/lib/autoload.php';
function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
$service = new DhcpSubsystem();
$path = '/etc/dnsmasq.d/dhcp.conf';
$config = ['services' => ['dhcpd' => [
    'enabled' => true, 'interface' => 'eth1', 'range_start' => '192.0.2.10', 'range_end' => '192.0.2.20',
    'subnet_mask' => '255.255.255.0', 'domain' => 'lan.example', 'gateway' => '192.0.2.1',
    'dns_servers' => ['192.0.2.1', '192.0.2.2'], 'lease_time' => 900,
    'reservations' => [['mac' => 'AA-BB-CC-DD-EE-FF', 'ip' => '192.0.2.60', 'hostname' => 'printer']],
]]];
function applyDhcp(array $config, string $calls, bool $expected = true): void {
    global $service;
    file_put_contents('/tmp/calls', '');
    $result = $service->apply($config);
    check($result['success'] === $expected, $result['message']);
    $recorded = trim(str_replace('dnsmasq ', '', file_get_contents('/tmp/calls')));
    check(str_replace("\n", ' ', $recorded) === $calls, "Expected $calls, got $recorded");
}
$bad = $config;
$bad['services']['dhcpd']['range_end'] = 'bad';
applyDhcp($bad, '', false);
$bad['services']['dhcpd'] = ['interface' => 'eth2'] + $config['services']['dhcpd'];
applyDhcp($bad, '', false);
applyDhcp($config, 'status checkconfig start status');
$expected = "interface=eth1\ndhcp-range=192.0.2.10,192.0.2.20,255.255.255.0,900s\nport=0\n"
    . "dhcp-option=option:router,192.0.2.1\ndhcp-option=option:dns-server,192.0.2.1,192.0.2.2\n"
    . "domain=lan.example\ndhcp-host=aa:bb:cc:dd:ee:ff,192.0.2.60,printer\n";
check(file_get_contents($path) === $expected, 'wrong generated fragment');
$bad = (new PrivilegedExecutor())->writeFile($path, "dhcp-range=broken\n");
check(!$bad['success'] && file_get_contents($path) === $expected, 'bad fragment replaced working file');
$config['services']['dhcpd']['range_end'] = '192.0.2.44';
$config['services']['dhcpd']['reservations'] = [];
applyDhcp($config, 'status checkconfig restart status');
$fragment = file_get_contents($path);
check(str_contains($fragment, '192.0.2.44,') && !str_contains($fragment, 'dhcp-host'), 'range or host stayed stale');
file_put_contents('/etc/dnsmasq.d/other.conf', "dhcp-range=broken\n");
applyDhcp($config, 'status checkconfig', false);
unlink('/etc/dnsmasq.d/other.conf');
touch('/tmp/fail-restart');
applyDhcp($config, 'status checkconfig restart', false);
unlink('/tmp/fail-restart');
touch('/tmp/fail-status');
applyDhcp($config, 'status', false);
unlink('/tmp/fail-status');
rename($path, "$path.bak");
symlink("$path.bak", $path);
applyDhcp($config, 'status', false);
unlink($path);
rename("$path.bak", $path);
$dns = ['services' => ['dns' => ['enabled' => true]]];
check($service->hasChanges($dns, []), 'DNS-only change ignored');
applyDhcp($dns, 'status checkconfig restart status');
check(file_get_contents($path) === '', 'DHCP still configured with DNS only');
$dns['services']['dns']['forwarders'] = ['192.0.2.20', '2001:db8::123'];
check($service->hasChanges($dns, ['services' => ['dns' => ['enabled' => true]]]), 'forwarder edit ignored');
applyDhcp($dns, 'status checkconfig restart status');
check(file_get_contents($path) === "no-resolv\nserver=192.0.2.20\nserver=2001:db8::123\n", 'wrong DNS forwarders');
$config['services']['dhcpd']['dns_servers'] = [];
applyDhcp($config, 'status checkconfig restart status');
check(str_contains(file_get_contents($path), "port=0\ndhcp-option=option:router,192.0.2.1\ndhcp-option=option:dns-server\n"),
    'DHCP-only service advertised itself as a resolver');
$combined = $config;
$combined['services']['dns'] = $dns['services']['dns'];
$combined['services']['dns']['interfaces'] = ['eth1'];
applyDhcp($combined, 'status checkconfig restart status');
$fragment = file_get_contents($path);
check(!str_contains($fragment, 'port=0') && str_contains($fragment, 'server=192.0.2.20')
    && str_contains($fragment, 'dhcp-range=') && !str_contains($fragment, 'option:dns-server'), 'combined DNS and DHCP failed');
$separate = $combined;
$separate['services']['dns']['interfaces'] = ['eth2'];
check($service->hasChanges($separate, $combined), 'DNS listener edit ignored');
applyDhcp($separate, 'status checkconfig restart status');
$fragment = file_get_contents($path);
check(str_contains($fragment, "interface=eth2\nno-dhcp-interface=eth2\n")
    && str_contains($fragment, "dhcp-option=option:dns-server\n"), 'DNS-only interface changed DHCP service');
$separate['services']['dhcpd']['enabled'] = false;
applyDhcp($separate, 'status checkconfig restart status');
check(file_get_contents($path) === "interface=eth2\nno-resolv\nserver=192.0.2.20\nserver=2001:db8::123\n", 'DNS-only interfaces ignored');
touch('/tmp/fail-stop');
applyDhcp([], 'status stop', false);
unlink('/tmp/fail-stop');
applyDhcp([], 'status stop status');
applyDhcp([], 'status');
touch('/tmp/fail-start');
applyDhcp($config, 'status checkconfig start', false);
unlink('/tmp/fail-start');
applyDhcp($dns, 'status checkconfig start status');
applyDhcp($config, 'status checkconfig restart status');
echo "PASS packaged dnsmasq validation, range and reservation changes, DNS-only operation and service failures\n";
PHP

mkdir -p /mnt/config/dhcp /var/lib/misc /tmp/running-config
touch /tmp/running-config/config.lock
sync_leases=/opt/coyote/bin/dhcp-lease-sync
live=/var/lib/misc/dnsmasq.leases
saved=/mnt/config/dhcp/dnsmasq.leases
echo '2000000000 00:11:22:33:44:55 192.0.2.10 printer *' > "$saved"
cp "$saved" /tmp/original
echo '2000001111 00:11:22:33:44:55 192.0.2.11 printer *' > "$live"
"$sync_leases" # not booted
touch /tmp/booted
mv /etc/dnsmasq.d/dhcp.conf /tmp/dhcp
printf 'no-resolv\nserver=192.0.2.20\n' > /etc/dnsmasq.d/dhcp.conf
"$sync_leases" # DNS only
mv /tmp/dhcp /etc/dnsmasq.d/dhcp.conf
for guard in /tmp/not-mounted /tmp/fail-status /tmp/running-config/apply-state.json; do
    touch "$guard"
    "$sync_leases"
    rm "$guard"
done
flock /tmp/running-config/config.lock "$sync_leases"
: > "$live"
"$sync_leases"
cmp /tmp/original "$saved"
[ ! -e /tmp/mounts ]
# Exercise the appliance's restore order. A saved lease becomes visible only
# when the simulated configuration partition is mounted.
mv "$saved" /tmp/offline
(
    . /etc/init.d/coyote-config
    mount_configuration() { mv /tmp/offline "$saved"; }
    prepare_storage() { :; }
    checkpath() { :; }
    mount() { :; }
    configure_appliance
)
cmp "$live" /tmp/original
"$sync_leases"
"$sync_leases"
[ ! -e /tmp/mounts ]
echo '2000002222 00:11:22:33:44:55 192.0.2.11 printer *' > "$live"
"$sync_leases"
"$sync_leases"
cmp "$live" "$saved"
[ "$(wc -l < /tmp/mounts)" -eq 2 ]
grep -qx -- '-o remount,rw,nodev,nosuid,noexec none /mnt/config' /tmp/mounts
tail -1 /tmp/mounts | grep -qx -- '-o remount,ro,nodev,nosuid,noexec none /mnt/config'
cp "$saved" /tmp/good
echo 'partial' > "$live"
if "$sync_leases"; then exit 1; fi
cmp /tmp/good "$saved"
[ -z "$(find /mnt/config/dhcp -name '.leases.*')" ]
tail -1 /tmp/mounts | grep -q 'remount,ro'
touch /tmp/fail-rw
cp /tmp/original "$live"
if "$sync_leases"; then exit 1; fi
cmp /tmp/good "$saved"
rm /tmp/fail-rw
touch /tmp/fail-ro
if "$sync_leases"; then exit 1; fi
echo 'PASS lease startup guards, lock, restore, repeated sync, atomic replace and remount failures'
ALPINE
