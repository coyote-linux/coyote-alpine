#!/bin/sh
# Exercise packaged PHP and the real privileged helper against read-only fakes.
set -eu
cd "$(dirname "$0")/.."
root=${ROOTFS_DIR:-"$PWD/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/bin/php" ]; then
    echo "SKIP console status requires bwrap and a packaged Alpine rootfs"
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/sbin"
echo 'VERSION=4.0.789' >"$work/os-release"
os_release=/etc/os-release
if [ -L "$root/etc/os-release" ]; then os_release=/usr/lib/os-release; fi
cat > "$work/sbin/fixture" <<'STUB'
#!/bin/sh
case "$*" in
    '-v') echo 'nftables fixture' ;;
    '-j list ruleset') cat /tmp/rules || exit 1 ;;
    '-j list set inet filter blocked_hosts') echo '{"nftables":[]}' ;;
    'list ruleset') echo 'fixture ruleset' ;;
    '--list-sas'|'--list-sas --ike office'|'--list-sas --ike backup') [ -f /tmp/stopped ] && exit 1
        echo "office: #1, ESTABLISHED, IKEv2"
        echo "  in  012345, 40 bytes, 1 packets"
        echo "backup: #2, CONNECTING, IKEv2" ;;
    '--list-conns') [ -f /tmp/stopped ] && exit 1
        echo 'office: IKEv2'
        echo 'backup: IKEv2' ;;
    'show wg0') [ -f /tmp/stopped ] && exit 1
        echo 'interface: wg0' ;;
    'link show dev wg0') echo '3: wg0: <POINTOPOINT,UP,LOWER_UP> state UNKNOWN' ;;
    'show interfaces') [ -f /tmp/stopped ] || echo wg0 ;;
    'coyote-webadmin status'|'haproxy status'|'openvpn.client status'|'--nodeps haproxy status'|'strongswan status')
        [ ! -f /tmp/stopped ] || exit 3 ;;
    *) echo "$*" >>/tmp/unexpected; exit 1 ;;
esac
exit 0
STUB
chmod +x "$work/sbin/fixture"
for name in nft rc-service haproxy swanctl openvpn ipsec ip; do
    ln -s fixture "$work/sbin/$name"
done
bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$root" / --dev /dev \
    --tmpfs /tmp --tmpfs /run --tmpfs /sys --tmpfs /proc --tmpfs /mnt/config \
    --ro-bind "$work/os-release" "$os_release" --tmpfs /etc/coyote --tmpfs /etc/init.d --ro-bind "$work/sbin" /sbin \
    --ro-bind "$work/sbin" /usr/sbin --ro-bind "$work/sbin/fixture" /usr/bin/wg \
    --ro-bind "$work/sbin/fixture" /usr/bin/wg-quick --ro-bind "$work/sbin/fixture" /bin/bash \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote -- /bin/sh -eu <<'ALPINE'
export PATH=/sbin:/usr/sbin:/bin:/usr/bin
cd /opt/coyote
for service in haproxy strongswan openvpn openvpn.client; do
    ln -s /sbin/fixture "/etc/init.d/$service"
done
echo '{"features":{"load_balancer":true,"vpn":{"ipsec":true,"openvpn":true,"wireguard":true}}}' >/etc/coyote/features.json
echo 4.0.789 >/etc/coyote/version
mkdir -p /tmp/running-config /tmp/working-config
echo '{"system":{"hostname":"persistent"}}' >/mnt/config/system.json
echo '{"system":{"hostname":"draft"}}' >/tmp/working-config/system.json
cat >/tmp/running-config/system.json <<'CONFIG'
{
  "firewall":{"enabled":true,"port_forwards":[{"external_port":8080,"internal_ip":"192.0.2.1","internal_port":80}]},
  "vpn":{
    "ipsec":{"enabled":true,"tunnels":{"office":{"psk":"TEST-SECRET"},"backup":{"start_action":"trap"}}},
    "openvpn":{"enabled":true,"instances":{"client":{"mode":"client"}}},
    "wireguard":{"enabled":true,"interfaces":{"wg0":{"private_key":"TEST-SECRET"}}}
  },
  "loadbalancer":{"enabled":true,"frontends":{"web":{"bind":"*:443","backend":"app"}},
    "backends":{"app":{"servers":[{"address":"192.0.2.5"},{"name":"fallback","address":"192.0.2.6","backup":true}]}}}
}
CONFIG
sha256sum /mnt/config/system.json /tmp/*-config/system.json >/tmp/before
cat >/tmp/rules <<'RULES'
{"nftables":[
 {"table":{"family":"inet","name":"filter"}},
 {"chain":{"family":"inet","table":"filter","type":"filter","hook":"input","name":"input","policy":"drop"}},
 {"chain":{"family":"inet","table":"filter","type":"filter","hook":"forward","name":"forward","policy":"drop"}},
 {"rule":{"family":"inet","table":"filter","chain":"input","expr":[{"counter":{"packets":3,"bytes":64}},{"jump":{"target":"coyote-local-acls"}}]}},
 {"rule":{"family":"inet","table":"filter","chain":"input","expr":[{"counter":{"packets":2,"bytes":80}}]}},
 {"rule":{"family":"inet","table":"filter","chain":"forward","expr":[{"jump":{"target":"coyote-user-acls"}}]}},
 {"rule":{"family":"inet","table":"nat","chain":"port-forward","expr":[{"dnat":{"addr":"192.0.2.1","port":80}}]}}
]}
RULES
check() {
    expected=$1
    shift
    code=0
    php "$@" >/tmp/report 2>&1 || code=$?
    if [ "$code" != "$expected" ] || grep -Eq 'TEST-SECRET|Warning:|Fatal error:|^#!' /tmp/report; then
        cat /tmp/report
        echo "Unexpected output or exit code $code for $*"
        exit 1
    fi
}
has() {
    grep -Fq "$1" /tmp/report || { cat /tmp/report; echo "Missing $1"; exit 1; }
}
check 0 bin/coyote-cli version
has 'Coyote Linux 4.0.789'
check 0 bin/coyote-cli firewall status -v
has 'State: active'
has '4 rules'
has '5 packets, 144 bytes'
has 'fixture ruleset'
check 0 bin/fw-status -j
php -r '$fw = json_decode(file_get_contents("/tmp/report"), true, 512, JSON_THROW_ON_ERROR)["firewall"];
    exit($fw["active"] && $fw["configured"] && $fw["object_counts"]["rules"] === 4
        && $fw["counters"]["inet filter/input"]["packets"] === 5 && $fw["nat"]["dnat"] === 1
        && $fw["connections"]["count"] === null ? 0 : 1);'
check 0 bin/coyote-cli vpn status -v
has 'office: active'
has '40 bytes in'
has 'backup: idle'
has 'wg0: active'
has 'client (client service): active'
check 1 bin/lb-status
has 'HAProxy runtime statistics unavailable'
has 'web  *:443  unavailable'
has 'fallback  unavailable backup'

# One Unix socket sample for the entire report, including named and implicit servers.
php -r '
    $socket = stream_socket_server("unix:///var/run/haproxy.sock");
    $client = stream_socket_accept($socket, 5);
    if (!$client || fgets($client) !== "show stat\n") exit(1);
    fwrite($client, "# pxname,svname,status,scur,stot,type,\nweb,FRONTEND,OPEN,5,42,0,\napp,BACKEND,UP,5,42,1,\napp,srv1,UP,1,5,2,\napp,fallback,UP,0,0,2,\n");
    fclose($client);' &
server=$!
for i in $(seq 1 50); do [ ! -S /var/run/haproxy.sock ] || break; sleep 0.02; done
check 0 bin/coyote-cli lb status -v
wait "$server"
has 'web  *:443  OPEN  sessions: 5'
has 'srv1  UP'
has 'fallback  UP backup'
has '5 current, 42 total'
printf '4\n\n5\n\n6\n\n3\n1\n\n0\n0\ny\n' | timeout 5 php tui/menu.php >/tmp/report 2>&1
has 'Coyote Linux 4.0.789'
has 'edit in WebAdmin'
has '8080 -> 192.0.2.1:80'
has '1 DNAT'
has '/nat'
has '/vpn'
has '/loadbalancer'
has 'State: active'
! grep -Eq 'TEST-SECRET|Warning:|Fatal error:|not yet implemented' /tmp/report || exit 1
# Menu navigation and both direct CLI shortcuts are read-only until confirmed.
printf '3\n5\n0\n0\n7\n4\n0\n0\n0\ny\n' | timeout 5 php tui/menu.php >/tmp/report 2>&1
has 'Router Service Access (INPUT)'
has 'DNS Forwarding - disabled'
printf '0\n' | check 0 bin/coyote-cli dns
has 'Enable forwarding'
printf '0\n' | check 0 bin/coyote-cli firewall services
has 'Add permission'
sha256sum -c /tmp/before
touch /tmp/stopped
check 1 bin/vpn-status
has 'office: failed'
has 'wg0: failed'
has 'client (client service): failed'
check 1 bin/coyote-cli lb status
has 'HAProxy: failed'
has 'web  *:443  stopped'
sed -i 's/"policy":"drop"/"policy":"accept"/' /tmp/rules
check 1 bin/fw-status
has 'State: failed'
has 'Active: yes'
has 'input accept'
echo '{"nftables":[{"table":{"family":"inet","name":"foreign"}}]}' >/tmp/rules
check 1 bin/fw-status
has 'State: failed'
has 'Active: no'
echo '{"firewall":{"enabled":false}}' >/tmp/running-config/system.json
echo '{"nftables":[]}' >/tmp/rules
check 3 bin/fw-status
has 'State: disabled'
check 0 bin/lb-status
has 'HAProxy: disabled'
check 0 bin/vpn-status
has 'IPsec (strongSwan): disabled'
rm /tmp/rules
check 1 bin/fw-status
has 'State: unavailable'
echo 'bad JSON' >/tmp/rules
check 1 bin/fw-status
has 'State: unavailable'
has 'Active: unavailable'
echo '{"features":{"load_balancer":false,"vpn":{"ipsec":false,"openvpn":false,"wireguard":false}}}' >/etc/coyote/features.json
check 1 bin/vpn-status
has 'IPsec (strongSwan): unavailable'
check 1 bin/lb-status
has 'HAProxy: unavailable'
printf '0\ny\n' | timeout 5 php tui/menu.php >/tmp/report
! grep -Eq 'VPN Status|Load Balancer Status' /tmp/report || exit 1
rm /tmp/running-config/system.json
check 1 bin/lb-status
has 'Running configuration unavailable'
[ ! -f /tmp/running-config/system.json ]
[ ! -f /tmp/unexpected ] || { cat /tmp/unexpected; exit 1; }
echo 'Console status tests passed'
ALPINE
