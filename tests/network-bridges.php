<?php
// Invoked by network-routes-test.sh inside its private link and sysfs namespace.
use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;
use Coyote\Config\ServiceAccess;
use Coyote\System\ApplyPolicy;
use Coyote\System\BridgeLinks;
use Coyote\System\ConfigLock;
use Coyote\System\Subsystem\SubsystemManager;
use Coyote\WebAdmin\Controller\NetworkController;
use Coyote\WebAdmin\Service\ApplyService;
use Coyote\WebAdmin\Service\ConfigService;

if (!isset($apply, $initial, $network, $executor)) {
    throw new RuntimeException('Run via network-routes-test.sh');
}
define('COYOTE_WEBADMIN_ROOT', dirname(__DIR__) . '/rootfs/opt/coyote/webadmin');
define('COYOTE_WORKING_CONFIG', COYOTE_RUNNING_CONFIG . '/working');
define('COYOTE_CONFIG_PATH', COYOTE_RUNNING_CONFIG . '/saved');
foreach (['Service/ConfigService', 'Service/ApplyService', 'Controller/BaseController', 'Controller/NetworkController'] as $file) {
    require COYOTE_WEBADMIN_ROOT . "/src/{$file}.php";
}
foreach (['port1', 'port2', 'port3', 'foreign', 'brTaken'] as $port) {
    runIp("link add name {$port} type dummy");
}
runIp('link add name brOther type bridge');
runIp('link set dev foreign master brOther');

$base = $initial + ['system' => ['hostname' => 'router']];
$bridge = ['name' => 'br0', 'type' => 'bridge', 'members' => ['port1', 'port2'],
    'addresses' => ['203.0.113.1/24', '2001:db8:3::1/64']];
$candidate = $base;
$candidate['network']['interfaces'][] = $bridge;
$validator = new ConfigValidator();
check(!$validator->validate($candidate), 'Valid bridge refused');
$refuse = function (array $invalid, bool $schema = true) use ($base, $network, $executor, $validator): void {
    $executor->calls = [];
    check(!$schema || $validator->validate($invalid), 'Invalid bridge schema accepted');
    check(!$network->apply($invalid, $base)['success'] && !$executor->calls, 'Invalid bridge mutated the network');
};
foreach ([
    ['name' => 'port3'], ['name' => 'br0.42'], ['name' => 'br-1234567890123'], ['members' => null],
    ['members' => 'port1'], ['members' => []], ['members' => ['bad' => 'port1']], ['members' => [['port1']]],
    ['members' => ['port1', 'port1']], ['members' => ['br0']], ['members' => ['lo']], ['members' => ['test0.42']],
    ['members' => ['test0']], ['members' => ['port1;id']], ['enabled' => false], ['vlans' => [1]],
    ['dhcp_hostname' => 'router'], ['addresses' => ['192.0.2.1/32']], ['addresses' => ['2001:db8::1/129']],
] as $bad) {
    $invalid = $base;
    $invalid['network']['interfaces'][] = $bad + $bridge;
    $refuse($invalid);
}
foreach ([
    ['name' => 'br1', 'type' => 'bridge', 'members' => ['port1']],
    ['name' => 'port1', 'type' => 'dhcp'], ['name' => 'port2', 'type' => 'disabled'],
    ['name' => 'port3', 'type' => 'disabled', 'bridge' => 'br0'],
] as $other) {
    $invalid = $candidate;
    $invalid['network']['interfaces'][] = $other;
    $refuse($invalid);
}
$invalid = $candidate;
$invalid['network']['routes'][] = ['destination' => 'default', 'device' => 'port1'];
$refuse($invalid);
$refuse($candidate + ['services' => ['dns' => ['enabled' => true, 'interfaces' => ['port1']]]]);
$refuse($candidate + ['firewall' => ['applied' => [['in_interface' => 'port1']]]]);
$invalid = $candidate;
$invalid['network']['interfaces'][2]['addresses'] = [];
$refuse($invalid + ['services' => ['dns' => ['enabled' => true, 'interfaces' => ['br0']]]]);
$refuse($invalid + ['services' => ['dhcpd' => ['enabled' => true, 'interface' => 'br0',
    'range_start' => '203.0.113.10', 'range_end' => '203.0.113.20']]]);
runIp('link set port3 up');
foreach ([['name' => 'brTaken'], ['name' => 'brOther'], ['members' => ['missing0']],
    ['members' => ['port3']], ['members' => ['foreign']], ['members' => ['brOther']]] as $bad) {
    $invalid = $base;
    $invalid['network']['interfaces'][] = $bad + $bridge;
    $refuse($invalid, false);
}
runIp('link set port3 down');
foreach ([['create', 'eth0'], ['create', 'br0', 'extra'], ['delete', 'lo'], ['attach', 'br0', 'lo'],
    ['attach', 'br0', 'br0'], ['detach', 'br0', '../eth0'], ['detach', 'br0'], ['move', 'br0', 'eth1']] as $args) {
    try {
        ApplyPolicy::decode(json_encode(['bridge', $args, '']));
        throw new RuntimeException('Invalid helper arguments accepted');
    } catch (InvalidArgumentException $expected) {}
}
foreach ([['delete', 'brTaken'], ['delete', 'brOther'], ['detach', 'brOther', 'foreign']] as $args) {
    try {
        BridgeLinks::command($args);
    } catch (RuntimeException $expected) {
        continue;
    }
    throw new RuntimeException('Helper accepted a foreign device');
}
echo "Bridge schema, conflicting bindings, live ownership and helper checks passed\n";

// Boot, retry, address-only edits, port migration, rollback and last bridge removal.
$apply($candidate);
check(trim(file_get_contents('/sys/class/net/br0/bridge/stp_state')) === '1', 'STP is disabled');
foreach ($bridge['members'] as $port) {
    check(is_dir("/sys/class/net/br0/brif/{$port}") && str_contains(runIp("link show {$port}"), 'UP'),
        "Missing bridge member {$port}");
    check(!str_contains(runIp("addr show {$port}"), 'inet'), "Numbered member {$port}");
}
check(str_contains(runIp('addr show br0'), '203.0.113.1/24')
    && str_contains(runIp('addr show br0'), '2001:db8:3::1/64'), 'Bridge addresses missing');
$executor->calls = [];
$apply($candidate, $candidate);
check(!preg_grep('/bridge |addr flush/', $executor->calls), 'Repeated apply disrupted bridge');
$moved = $base;
$moved['network']['interfaces'][] = ['members' => ['port2'], 'addresses' => []] + $bridge;
$moved['network']['interfaces'][] = ['name' => 'br1', 'type' => 'bridge', 'members' => ['port1', 'port3']];
$apply($moved, $candidate);
check(is_dir('/sys/class/net/br1/brif/port1') && is_dir('/sys/class/net/br0/brif/port2')
    && !str_contains(runIp('addr show br0'), 'inet'), 'Bridge migration failed');
check(trim(file_get_contents('/proc/sys/net/ipv6/conf/br0/addr_gen_mode')) === '1'
    && trim(file_get_contents('/proc/sys/net/ipv6/conf/br1/addr_gen_mode')) === '1',
    'Layer 2 bridge can acquire an automatic IPv6 address');
$apply($candidate, $moved);
check(!is_dir('/sys/class/net/br1') && is_dir('/sys/class/net/br0/brif/port1')
    && str_contains(runIp('addr show br0'), '203.0.113.1/24'), 'Bridge rollback failed');
$apply($base, $candidate);
$apply($base, $candidate);
check(!is_dir('/sys/class/net/br0') && str_contains(runIp('link show port1'), 'state DOWN')
    && is_dir('/sys/class/net/brOther/brif/foreign'), 'Bridge cleanup changed unrelated links');
$standalone = $base;
$standalone['network']['interfaces'][] = ['name' => 'port1', 'type' => 'static',
    'addresses' => ['203.0.113.1/24'], 'mtu' => 1440];
$apply($standalone, $base);
$apply($candidate, $standalone);
check(!str_contains(runIp('addr show port1'), 'inet') && str_contains(runIp('addr show br0'), '203.0.113.1/24'),
    'Static address did not move to bridge');
$apply($standalone, $candidate);
check(str_contains(runIp('addr show port1'), '203.0.113.1/24') && str_contains(runIp('link show port1'), 'mtu 1440')
    && trim(file_get_contents('/proc/sys/net/ipv6/conf/port1/addr_gen_mode')) === '0',
    'Standalone settings missing after rollback');
$apply($base, $standalone);
$verifyRoutes();

// Drive the real draft, preflight and watchdog paths. Isolate the network
// subsystem from unrelated services; persistence targets the private fixture.
$config = new class extends ConfigService {
    public function persist(array $candidate): bool
    {
        $this->setRunning($candidate);
        return true;
    }
};
$config->setRunning($base);
$manager = new class extends SubsystemManager {
    public function getChangedSubsystems(array $working, array $running): array
    {
        return array_intersect_key(parent::getChangedSubsystems($working, $running), ['network' => true]);
    }
};
$manager->register($network);
$service = new ApplyService($config, $manager);
$form = new class extends NetworkController {
    public string $result = '';
    protected function flash(string $type, string $message): void { $this->result = $type; }
    protected function redirect(string $url): void {}
    protected function render(string $template, array $data = []): void
    {
        extract($data);
        require COYOTE_WEBADMIN_ROOT . "/templates/{$template}.php";
    }
};
$input = ['name' => 'br0', 'members' => ['port1', 'port2'], 'addresses' => '203.0.113.1/24, 2001:db8:3::1/64'];
foreach ([['name' => []], ['members' => []], ['members' => ['missing0']], ['members' => ['test0']],
    ['members' => ['port1', 'port1']], ['addresses' => []]] as $bad) {
    $_POST = $bad + $input;
    $form->saveBridge();
    check($form->result === 'error' && !$config->hasUncommittedChanges(), 'Bad form changed draft');
}
$_POST = $input;
$form->saveBridge();
check($form->result === 'success' && $config->getWorkingConfig()->toArray() === $candidate
    && !$config->getRunningConfig()->get('network.interfaces.2') && !is_dir('/sys/class/net/br0'), 'Bridge draft not isolated');
check(in_array('br0', ServiceAccess::interfaces($config->getWorkingConfig()), true), 'Missing service selector');
ob_start();
$form->index();
$form->editInterface(['name' => 'br0']);
$html = ob_get_clean();
check(str_contains($html, 'Port of br0') && str_contains($html, 'name="members[]"')
    && str_contains($html, '/network/interface/br0/delete'), 'Draft bridge missing from WebAdmin');
$form->saveInterface(['name' => 'port1']);
check($form->result === 'error' && $config->getWorkingConfig()->toArray() === $candidate, 'Port edited independently');
touch(COYOTE_RUNNING_CONFIG . '/watchdog');
$executor->failBridge = ['enable', 'br0', 'port2'];
$failed = $service->apply();
check(!$failed['success'] && str_contains($failed['message'], 'injected failure')
    && !$service->hasPendingApply() && !is_dir('/sys/class/net/br0'), 'Failed Apply left partial membership');
$trial = $service->apply();
check($trial['success'] && $trial['requiresCountdown'] && is_dir('/sys/class/net/br0/brif/port2'), 'Missing countdown');
check($service->cancel($trial['transaction'])['success'] && !is_dir('/sys/class/net/br0'), 'Cancel failed');
$form->saveBridge();
$trial = $service->apply();
check($service->confirm($trial['transaction'])['success'] && $config->getRunningConfig()->toArray() === $candidate,
    'Confirm failed');
$_POST = ['original' => 'br0', 'members' => ['port3'], 'addresses' => ''] + $input;
$form->saveBridge();
$trial = $service->apply();
check($trial['success'] && is_dir('/sys/class/net/br0/brif/port3'), 'Bridge edit failed');
$state = (new ConfigLoader())->load(ConfigLock::stateFile());
$state['deadline'] = 0;
(new ConfigWriter())->write(ConfigLock::stateFile(), $state);
$service->recover();
check(!$service->hasPendingApply() && is_dir('/sys/class/net/br0/brif/port1')
    && !is_dir('/sys/class/net/br0/brif/port3') && str_contains(runIp('addr show br0'), '203.0.113.1/24'),
    'Watchdog did not recover previous ports and addresses');
$form->deleteInterface(['name' => 'br0']);
$trial = $service->apply();
check($trial['success'] && !is_dir('/sys/class/net/br0'), 'Delete failed');
check($service->cancel($trial['transaction'])['success'] && is_dir('/sys/class/net/br0/brif/port1'), 'Delete rollback failed');
$verifyRoutes();
echo "Bridge boot, live edit, rollback, WebAdmin, failed Apply, confirm and removal checks passed\n";
