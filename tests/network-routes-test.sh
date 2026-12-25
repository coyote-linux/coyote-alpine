#!/usr/bin/env bash
# Exercise the real network renderer with disposable links and a private sysfs.
set -euo pipefail
cd "$(dirname "$0")/../rootfs/opt/coyote"
unshare --user --map-root-user --net --mount -- bash -euo pipefail <<'NET'
mount --make-rprivate /
mount -t sysfs sysfs /sys
mount -t tmpfs tmpfs /var/log
# Apply the same namespace defaults when the host has br_netfilter loaded.
source ../../etc/init.d/coyote-init
prepare_bridge_filter
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
ip link add test0 type dummy
ip link add test1 type dummy
export TEST_RUNNING_DIR="$tmp"
php <<'PHP'
<?php
require 'lib/autoload.php';

use Coyote\Config\ConfigLoader;
use Coyote\System\ApplyPolicy;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\NetworkSubsystem;

define('COYOTE_RUNNING_CONFIG', getenv('TEST_RUNNING_DIR'));

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function runIp(string $args): string
{
    exec("ip {$args} 2>&1", $output, $status);
    check(!$status, "ip {$args} failed: " . implode(' ', $output));
    return implode("\n", $output);
}

// Route all helper requests through the real policy. Execute only ip and
// sysctl in this disposable namespace. No daemons or module management.
$executor = new class extends PrivilegedExecutor {
    public array $calls = [];
    public ?array $failBridge = null;
    public function execute(string $command, array $args = [], string $content = ''): array
    {
        ApplyPolicy::decode(json_encode([$command, $args, $content]));
        $this->calls[] = implode(' ', [$command, ...$args]);
        if ($command === 'bridge') {
            if ($this->failBridge === $args) {
                $this->failBridge = null;
                return ['success' => false, 'output' => 'injected failure', 'code' => 1];
            }
            $args = Coyote\System\BridgeLinks::command($args);
            $command = 'ip';
        }
        $status = 0;
        $output = [];
        if (in_array($command, ['ip', 'sysctl'], true)) {
            exec($command . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $status);
        } elseif (!in_array($command, ['dhcpcd', 'stop-pppoe', 'modprobe'], true)) {
            throw new RuntimeException("Unexpected helper operation {$command}");
        }
        return ['success' => !$status, 'output' => implode(' ', $output), 'code' => $status];
    }
};
$network = new class($executor) extends NetworkSubsystem {
    public function __construct(private PrivilegedExecutor $executor) {}
    protected function getPrivilegedExecutor(): PrivilegedExecutor { return $this->executor; }
};
$apply = function (array $to, array $from = []) use ($network): void {
    $result = $network->apply($to, $from);
    check($result['success'], implode(' ', $result['errors']));
};

$mac = trim(file_get_contents('/sys/class/net/test0/address'));
$initial = (new ConfigLoader())->loadFromString(json_encode(['network' => [
    'interfaces' => [
        ['name' => 'test0', 'type' => 'static', 'address' => '192.0.2.1/24', 'vlans' => [42],
            'mac_override' => '02:00:00:00:00:42', 'mtu' => 1440],
        ['name' => 'test1', 'type' => 'static', 'addresses' => ['2001:db8:1::1/64']],
    ],
    'routes' => [
        ['destination' => 'default', 'interface' => 'test0', 'gateway' => '192.0.2.254'],
        NetworkSubsystem::parseRoute('default', '2001:db8:1::ff', 'test1', '40'),
        NetworkSubsystem::parseRoute('198.51.100.0/24', '192.0.2.10', 'test0', '50'),
        NetworkSubsystem::parseRoute('2001:db8:2::/64', '2001:db8:1::2', 'test1', '70'),
    ],
]]));
$apply($initial);
check(str_contains(runIp('addr show test0'), '192.0.2.1/24'), 'Legacy address missing');
check(str_contains(runIp('addr show test1'), '2001:db8:1::1/64'), 'IPv6 address missing');
check(str_contains(runIp('link show test0'), 'mtu 1440'), 'MTU missing');
check(str_contains(runIp('link show test0'), '02:00:00:00:00:42'), 'MAC override missing');
check(str_contains(runIp('link show test0.42'), 'UP'), 'VLAN missing');
$verifyRoutes = function (): void {
    $visible = (new Coyote\System\Network())->getRoutes();
    $defaults = array_column(array_filter($visible, fn($route) => $route['destination'] === 'default'), null, 'family');
    check(($defaults['ipv4']['gateway'] ?? null) === '192.0.2.254', 'IPv4 gateway missing in overview');
    check(($defaults['ipv6']['metric'] ?? null) === 40, 'IPv6 metric missing in overview');
    check(str_contains(runIp('-4 route show default'), 'via 192.0.2.254 dev test0'), 'Installer default missing');
    check(str_contains(runIp('-6 route show default'), 'via 2001:db8:1::ff dev test1 metric 40'), 'IPv6 default missing');
    check(str_contains(runIp('-4 route show 198.51.100.0/24'), 'via 192.0.2.10 dev test0 metric 50'), 'IPv4 route missing');
    check(str_contains(runIp('-6 route show 2001:db8:2::/64'), 'via 2001:db8:1::2 dev test1 metric 70'), 'IPv6 route missing');
};
$verifyRoutes();
$next = $initial;
$next['network']['routes'] = [
    NetworkSubsystem::parseRoute('default', '192.0.2.253', 'test0', '25'),
    NetworkSubsystem::parseRoute('default', '2001:db8:1::ff', 'test1', '99'),
];
$executor->calls = [];
$apply($next, $initial);
check(!str_contains(implode("\n", $executor->calls), 'addr flush'), 'A route edit flushed addresses');
check(str_contains(runIp('-4 route show default'), 'via 192.0.2.253 dev test0 metric 25'), 'IPv4 gateway not replaced');
check(!str_contains(runIp('-6 route show default'), 'metric 40'), 'Stale IPv6 metric');
check(str_contains(runIp('-6 route show default'), 'metric 99'), 'New IPv6 metric missing');
check(runIp('-4 route show 198.51.100.0/24') === '', 'Removed IPv4 route still live');
check(runIp('-6 route show 2001:db8:2::/64') === '', 'Removed IPv6 route still live');
$empty = $next;
$empty['network']['routes'] = [];
$apply($empty, $next);
check(runIp('-4 route show default') === '' && runIp('-6 route show default') === '', 'Last routes survived');
$apply($empty, $next); // Interrupted removal is safe to retry.
$apply($initial, $empty);
$verifyRoutes();
$without = ['network' => ['interfaces' => [$initial['network']['interfaces'][1]], 'routes' => []]];
$apply($without, $initial);
check(!is_dir('/sys/class/net/test0.42'), 'VLAN survived removal');
check(!str_contains(runIp('addr show test0'), '192.0.2.1/24'), 'Removed address survived');
check(str_contains(runIp('link show test0'), 'state DOWN'), 'Removed link still up');
check(str_contains(runIp('link show test0'), $mac), 'Original MAC not restored');
$apply($initial, $without);
$verifyRoutes();
check(str_contains(runIp('link show test0.42'), 'UP'), 'Rollback omitted VLAN');
echo "Route, link, VLAN, metric, MAC restoration and rollback checks passed\n";
require '../../../tests/network-bridges.php';
PHP
NET
