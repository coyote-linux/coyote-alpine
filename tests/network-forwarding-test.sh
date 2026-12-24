#!/usr/bin/env bash
# Exercise complete nftables rules on private links. Never run a command in the
# host network namespace, even when unprivileged namespaces are unavailable.
set -euo pipefail
cd "$(dirname "$0")/../rootfs/opt/coyote"
unshare --user --map-root-user --net -- bash -euo pipefail <<'NET'
tmp=$(mktemp -d)
pids=()
trap 'for pid in "${pids[@]}"; do kill "$pid" 2>/dev/null || true; done; rm -rf "$tmp"' EXIT
ip link set lo up
sysctl -qw net.ipv4.ip_forward=1
for role in client backend; do
    unshare --net -- sh -c 'touch "$1"; exec sleep 60' sh "$tmp/$role" &
    pid=$!
    pids+=("$pid")
    for i in {1..100}; do test -e "$tmp/$role" && break; sleep 0.02; done
    test -e "$tmp/$role"
    printf -v "$role" '%s' "$pid"
    nsenter -t "$pid" -n ip link set lo up
done

link_peer() {
    local name=$1 subnet=$2 pid=$3
    ip link add "$name" type veth peer name "p$name"
    ip link set "p$name" netns "$pid"
    ip addr add "$subnet.1/24" dev "$name"
    ip link set "$name" up
    nsenter -t "$pid" -n ip addr add "$subnet.2/24" dev "p$name"
    nsenter -t "$pid" -n ip link set "p$name" up
}
link_peer wan0 198.51.100 "$client"
link_peer other0 203.0.113 "$client"
link_peer lan0 192.0.2 "$backend"
nsenter -t "$client" -n ip addr add 198.51.100.3/24 dev pwan0
ip addr add 198.51.100.11/24 dev wan0
for host in 1 11; do
    ip addr add "2001:db8:1::$host/64" dev wan0 nodad
done
for host in 2 3; do
    nsenter -t "$client" -n ip addr add "2001:db8:1::$host/64" dev pwan0 nodad
done
nsenter -t "$client" -n ip route add default via 198.51.100.1
nsenter -t "$backend" -n ip route add default via 192.0.2.1

# Keep the target reachable through the same sockets while changing rulesets.
nsenter -t "$backend" -n python3 - "$tmp/ready" <<'PY' &
import pathlib, select, socket, sys
tcp = socket.socket()
udp = socket.socket(type=socket.SOCK_DGRAM)
for server in (tcp, udp):
    server.bind(('192.0.2.2', 9080))
tcp.listen()
pathlib.Path(sys.argv[1]).touch()
while True:
    for server in select.select([tcp, udp], [], [])[0]:
        if server is udp:
            data, addr = udp.recvfrom(64)
            udp.sendto(data, addr)
        else:
            conn, _ = tcp.accept()
            with conn:
                conn.sendall(conn.recv(64))
PY
pids+=("$!")
for i in {1..100}; do test -e "$tmp/ready" && break; sleep 0.02; done
test -e "$tmp/ready"

# Listen on both local addresses and ports so a missing listener cannot
# accidentally pass a negative INPUT test.
python3 - "$tmp/local-ready" <<'PY' &
import pathlib, select, socket, sys
servers = []
for host in ('198.51.100.1', '198.51.100.11', '2001:db8:1::1', '2001:db8:1::11'):
    for port in (1194, 1195):
        server = socket.socket(socket.AF_INET6 if ':' in host else socket.AF_INET, socket.SOCK_DGRAM)
        server.bind((host, port))
        servers.append(server)
pathlib.Path(sys.argv[1]).touch()
while True:
    for server in select.select(servers, [], [])[0]:
        data, addr = server.recvfrom(64)
        server.sendto(data, addr)
PY
pids+=("$!")
for i in {1..100}; do test -e "$tmp/local-ready" && break; sleep 0.02; done
test -e "$tmp/local-ready"

for state in enabled deleted; do
    STATE=$state php > "$tmp/rules" <<'PHP'
<?php
require 'lib/autoload.php';
$config = (new Coyote\Config\ConfigManager())->getDefaults();
$config['network']['interfaces'] = [['name' => 'wan0', 'role' => 'wan']];
if (getenv('STATE') === 'enabled') {
    $config['firewall']['port_forwards'] = [[
        'protocol' => 'both', 'interface' => 'wan', 'external_port' => 8080,
        'internal_ip' => '192.0.2.2', 'internal_port' => 9080,
        'source' => ['198.51.100.2', '203.0.113.0/24'],
    ]];
}
$settings = new Coyote\Config\RunningConfig($config);
foreach (['198.51.100.2/32' => '198.51.100.1', '2001:db8:1::2/128' => '2001:db8:1::1'] as $source => $destination) {
    Coyote\Config\ServiceAccess::saveGrant($settings, null, [
        'interface' => 'wan0', 'source' => $source, 'destination' => $destination,
        'protocol' => 'udp', 'destination_port' => '1194',
    ]);
}
if (getenv('STATE') === 'deleted') {
    Coyote\Config\ServiceAccess::removeGrant($settings, 1);
    Coyote\Config\ServiceAccess::removeGrant($settings, 0);
}
$config = $settings->toArray();
$manager = new Coyote\Firewall\FirewallManager();
$rules = (new ReflectionMethod($manager, 'buildRuleset'))->invoke($manager, $config);
Coyote\System\ApplyPolicy::decode(json_encode(['nft-check', [], $rules]));
echo $rules;
PHP
    nft --check --file "$tmp/rules"
    nft --file "$tmp/rules"
    nsenter -t "$client" -n python3 - "$state" <<'PY'
import socket, sys

def probe(source, dest, port, allowed, kinds=(socket.SOCK_STREAM, socket.SOCK_DGRAM)):
    for kind in kinds:
        with socket.socket(socket.AF_INET6 if ':' in source else socket.AF_INET, kind) as sock:
            sock.settimeout(0.35)
            sock.bind((source, 0))
            try:
                sock.connect((dest, port))
                sock.sendall(b'test')
                received = sock.recv(64) == b'test'
            except (TimeoutError, ConnectionRefusedError):
                received = False
            if received != allowed:
                raise SystemExit(f'{kind!r} {source} -> {dest}:{port} expected allowed={allowed}')

enabled = sys.argv[1] == 'enabled'
probe('198.51.100.2', '198.51.100.1', 8080, enabled)
if enabled:
    probe('198.51.100.3', '198.51.100.1', 8080, False)  # wrong source
    probe('203.0.113.2', '203.0.113.1', 8080, False)    # wrong interface
    probe('198.51.100.2', '192.0.2.2', 9080, False)     # direct access
    probe('198.51.100.2', '192.0.2.2', 8080, False)     # transit traffic
print(f'TCP and UDP forwarding checks passed ({sys.argv[1]})')
for prefix in ('198.51.100.', '2001:db8:1::'):
    udp = (socket.SOCK_DGRAM,)
    probe(prefix + '2', prefix + '1', 1194, enabled, udp)
    if enabled:
        probe(prefix + '3', prefix + '1', 1194, False, udp)
        probe(prefix + '2', prefix + '11', 1194, False, udp)
        probe(prefix + '2', prefix + '1', 1195, False, udp)
print(f'IPv4 and IPv6 UDP router service checks passed ({sys.argv[1]})')
PY
done
NET
