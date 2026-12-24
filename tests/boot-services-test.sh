#!/bin/sh
# Private filesystems and network namespace. Exercise the packaged PHP and
# openresolv, with a stand-in for the OpenRC service manager.
set -eu
cd "$(dirname "$0")/.."
image=${ROOTFS_DIR:-output/rootfs}
if ! command -v bwrap >/dev/null || [ ! -x "$image/usr/bin/php" ]; then
    echo 'SKIP service boot tests require bwrap and a built Alpine rootfs'
    exit 0
fi
image=$(realpath "$image")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$image/etc" "$work/etc"
cat > "$work/rc-service" <<'STUB'
#!/bin/sh
set -eu
[ "$1" = --nodeps ] || exit 2
case "$2 $3" in
    'dnsmasq status'|'haproxy status') exit 3 ;;
    'syslog restart') [ ! -f /tmp/fail-syslog ] ;;
    'syslog status'|'ntpd status') exit 0 ;;
    'ntpd restart') touch /tmp/ntpd ;;
    *) echo "Unexpected service request: $*" >&2; exit 2 ;;
esac
STUB
chmod 755 "$work/rc-service"
bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$image" / --dev /dev --proc /proc \
    --tmpfs /tmp --tmpfs /run --tmpfs /var --tmpfs /mnt/config --bind "$work/etc" /etc \
    --ro-bind "$work/rc-service" /sbin/rc-service --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin /bin/sh -eu <<'ALPINE'
for pair in dhcpcd:/sbin/dhcpcd haproxy:/usr/sbin/haproxy ipsec:/usr/sbin/ipsec; do
    [ -x "${pair#*:}" ] || continue
    name="${pair%:*}"
    id "$name" >/dev/null
    grep -q "^$name:!:" /etc/shadow
done
[ -L /etc/runlevels/default/coyote-services ]
grep -q 'need .*coyote-services' /etc/init.d/coyote-boot-success
grep -qx clientid /etc/dhcpcd.conf
cd /opt/coyote
cp defaults/system.json /mnt/config/system.json
bin/start-services >/tmp/boot.log 2>&1 || { cat /tmp/boot.log; exit 1; }
[ -f /tmp/ntpd ]
rm /tmp/ntpd
touch /tmp/fail-syslog
if bin/start-services > /tmp/failed.log 2>&1; then
    echo "Ignored failed syslog startup" >&2
    exit 1
fi
grep -q 'syslog failed at boot' /tmp/failed.log
[ -f /tmp/ntpd ] # A failed service must not suppress independent services.

transfer_dns() {
php <<'PHP'
<?php
require 'lib/autoload.php';
$dns = new Coyote\System\Subsystem\DnsSubsystem();
foreach ([['192.0.2.53'], []] as $servers) {
    if (!$dns->apply(['system' => ['nameservers' => $servers]], false)['success']) {
        throw new RuntimeException('Failed to transfer resolver ownership');
    }
    if ($servers && trim(file_get_contents('/etc/resolv.conf')) !== 'nameserver 192.0.2.53') {
        throw new RuntimeException('A cached lease overrode static DNS');
    }
}
PHP
}
transfer_dns
printf 'nameserver 192.0.2.100\n' | resolvconf -a eth1.dhcp
grep -qx 'nameserver 192.0.2.100' /etc/resolv.conf
# Reusing the lease does not trigger openresolv subscribers a second time.
transfer_dns
printf 'nameserver 192.0.2.100\n' | resolvconf -a eth1.dhcp
grep -qx 'nameserver 192.0.2.100' /etc/resolv.conf
echo 'PASS packaged accounts, boot failure propagation, independent services and DHCP resolver handoff'
ALPINE
