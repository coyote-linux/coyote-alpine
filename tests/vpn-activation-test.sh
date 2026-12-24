#!/bin/sh
# Exercise packaged PHP, Easy-RSA, OpenSSL and wg-quick in private namespaces.
# The only network and service commands available to the helper are fixtures.
set -eu
cd "$(dirname "$0")/.."
root="${ROOTFS_DIR:-output/rootfs}"
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/bin/wg-quick" ] \
    || [ ! -x "$root/usr/sbin/swanctl" ] || [ ! -x "$root/usr/sbin/openvpn" ]; then
    echo 'SKIP VPN integration requires bubblewrap and Alpine rootfs with all three VPN packages'
    exit 0
fi
root=$(realpath "$root")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$work/etc"
cat > "$work/etc/coyote/features.json" <<'JSON'
{"features":{"vpn":{"ipsec":true,"openvpn":true,"wireguard":true}}}
JSON
cat > "$work/stub" <<'STUB'
#!/bin/sh
set -eu
cmd=${0##*/}
case "$cmd" in
    wg)
        case "$1" in
            genkey|genpsk|pubkey) exec /tmp/wg-real "$@" ;;
            setconf) cat "$3" > "/tmp/$2.conf" ;;
            show)
                case "$2" in
                    interfaces) [ ! -f /tmp/wg0 ] || echo wg0 ;;
                    *) [ -f "/tmp/$2" ] || exit 1
                       [ "$#" -ne 2 ] || echo "interface: $2" ;;
                esac ;;
            *) exit 1 ;;
        esac ;;
    ip)
        case "$*" in
            'link add dev wg0 type wireguard') touch /tmp/wg0 ;;
            'link delete dev wg0') rm /tmp/wg0 ;;
            'link show dev wg0') [ -f /tmp/wg0 ] && echo "1: wg0: <UP,LOWER_UP> mtu 1420" || exit 1 ;;
        esac ;;
    rc-service)
        [ "$1" != '-D' ] || shift
        [ -x "/etc/init.d/$1" ] || exit 1
        case "$2" in
            start) [ ! -f /tmp/fail ] || exit 1
                   touch "/tmp/$1" ;;
            stop) rm -f "/tmp/$1" ;;
            status) [ -f "/tmp/$1" ] || exit 3 ;;
            *) exit 1 ;;
        esac ;;
    swanctl)
        [ -f /tmp/strongswan ] || exit 1
        case "$1" in
            --list-conns) echo 'branch: IKEv2' ;;
            --list-sas) echo 'branch: #1, CONNECTING, IKEv2' ;;
            --load-all) [ "$*" = '--load-all --clear --noprompt' ] ;;
        esac ;;
    nft) [ "$*" = 'list tables' ] ;;
    *) exit 1 ;;
esac
echo "$cmd $*" >> /tmp/calls
STUB
chmod +x "$work/stub"
bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$root" / --dev /dev --proc /proc \
    --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin --tmpfs /tmp --tmpfs /mnt/config \
    --tmpfs /run --tmpfs /var --tmpfs /sys --bind "$work/etc" /etc \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --ro-bind "$root/usr/bin/wg" /tmp/wg-real --ro-bind "$work/stub" /usr/bin/wg \
    --ro-bind "$work/stub" /sbin/ip --ro-bind "$work/stub" /sbin/rc-service \
    --ro-bind "$work/stub" /usr/sbin/swanctl --ro-bind "$work/stub" /usr/sbin/nft \
    --ro-bind "$PWD/tests/vpn-activation.php" /tmp/test.php -- /bin/sh -eu <<'ALPINE'
base=/mnt/config/certificates
mkdir -p "$base/server" "$base/private" "$base/ca" /tmp/running-config
easyrsa() {
    /usr/share/easy-rsa/easyrsa --batch --pki-dir="$base/openvpn-pki" "$@" > /tmp/easy.log 2>&1 || {
        cat /tmp/easy.log
        exit 1
    }
}
easyrsa init-pki
easyrsa --req-cn=CoyoteVPN build-ca nopass
easyrsa build-server-full first nopass
easyrsa build-server-full second nopass
easyrsa build-client-full laptop nopass
easyrsa gen-crl
php /tmp/test.php
ALPINE
