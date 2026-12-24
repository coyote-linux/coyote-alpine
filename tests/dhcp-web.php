<?php

namespace Coyote\Tests\Integration;

use Coyote\Config\ConfigValidator;
use Coyote\Config\DhcpValidator;
use Coyote\WebAdmin\Controller\DhcpController;
use Coyote\WebAdmin\Service\ConfigService;
use RuntimeException;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$work = getenv('DHCP_TEST_DIR');
check($work && is_dir("$work/running"), 'Run via dhcp-test.sh');
define('COYOTE_RUNNING_CONFIG', "$work/running");
define('COYOTE_WORKING_CONFIG', "$work/working");
define('COYOTE_CONFIG_PATH', "$work/saved");
define('COYOTE_WEBADMIN_ROOT', dirname(__DIR__) . '/rootfs/opt/coyote/webadmin');
require __DIR__ . '/bootstrap.php';
require COYOTE_WEBADMIN_ROOT . '/src/Service/ConfigService.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/BaseController.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/DhcpController.php';

class DhcpForm extends DhcpController
{
    public string $result = '';
    public string $location = '';

    protected function flash(string $type, string $message): void
    {
        $this->result = $type;
    }

    protected function redirect(string $url): void
    {
        $this->location = $url;
    }

    protected function render(string $template, array $data = []): void
    {
        extract($data);
        require COYOTE_WEBADMIN_ROOT . "/templates/{$template}.php";
    }
}

$service = new ConfigService();
$original = $service->getDefaults();
$original['network']['interfaces'] = [
    ['name' => 'eth1', 'type' => 'static', 'addresses' => ['192.0.2.1/24']],
    ['name' => 'eth2', 'type' => 'disabled'],
];
$service->setRunning($original);
$form = new DhcpForm();
ob_start();
$form->index();
$html = ob_get_clean();
check(str_contains($html, 'value="eth1"') && !str_contains($html, 'value="eth2"'), 'wrong interface list');
check(!preg_match('/name="(?:interface|range_start|range_end)"[^>]*required/', $html), 'cannot disable DHCP');
$settings = [
    'enabled' => '1', 'interface' => 'eth1', 'range_start' => '192.0.2.10', 'range_end' => '192.0.2.50',
    'subnet_mask' => '255.255.255.0', 'gateway' => '192.0.2.1', 'domain' => 'lan.example',
    'dns1' => '192.0.2.1', 'dns2' => '192.0.2.2', 'lease_time' => '900',
];
foreach (['interface' => 'eth2', 'range_start' => '192.0.2.51', 'range_end' => '::2', 'dns1' => '::1',
          'domain' => "lan\nport=100", 'gateway' => [], 'lease_time' => '120oops', 'enabled' => 'no'] as $key => $invalid) {
    $_POST = [$key => $invalid] + $settings;
    $form->save();
    check($form->result === 'error' && !$service->hasUncommittedChanges(), "invalid form saved for $key");
}
$_POST = $settings;
$form->save();
check($form->result === 'success' && $form->location === '/dhcp', 'valid settings rejected');
$dhcp = $service->getWorkingConfig()->get('services.dhcpd');
check($dhcp['lease_time'] === 900 && $dhcp['dns_servers'] === ['192.0.2.1', '192.0.2.2'], 'wrong types');
foreach ([
    ['interface' => "eth1\n"], ['range_start' => '::1'], ['range_end' => '192.0.3.10'],
    ['subnet_mask' => '255.0.255.0'], ['gateway' => '192.0.3.1'], ['domain' => 'bad,name'],
    ['lease_time' => 119], ['lease_time' => '1 day'], ['lease_time' => 4294967296],
    ['dns_servers' => [['192.0.2.1']]], ['dns_servers' => ['bad']], ['reservations' => 'bad'],
    ['reservations' => [false]], ['reservations' => [['mac' => [], 'ip' => null]]],
] as $bad) {
    $candidate = $original;
    $candidate['services']['dhcpd'] = $bad + $dhcp;
    check((bool)DhcpValidator::validate($bad + $dhcp), 'invalid DHCP value accepted');
    check((bool)(new ConfigValidator())->validate($candidate), 'malformed import accepted for ' . key($bad));
}

$_POST = [
    'mac' => ['AA-BB-CC-DD-EE-00', '', ''], 'ip' => ['192.0.2.70', '', ''],
    'hostname' => ['printer', '', ''], 'row_count' => '3',
];
$form->saveReservations();
check($form->result === 'success' && $form->location === '/dhcp/reservations', 'cannot add reservation');
$one = $service->getWorkingConfig()->get('services.dhcpd.reservations');
check($one === [['mac' => 'aa:bb:cc:dd:ee:00', 'ip' => '192.0.2.70', 'hostname' => 'printer']], 'wrong saved reservation');
ob_start();
$form->reservations();
$html = ob_get_clean();
check(str_contains($html, 'name="remove[]" value="0"') && str_contains($html, 'name="row_count" value="4"')
    && !str_contains($html, ' required'), 'rendered form cannot delete last row');
$posted = [
    'mac' => ['aa:bb:cc:dd:ee:00', 'aa:bb:cc:dd:ee:01', '', ''],
    'ip' => ['192.0.2.71', '192.0.2.72', '', ''], 'hostname' => ['printer', '', '', ''], 'row_count' => '4',
];
foreach ([
    ['mac', 'AA-BB-CC-DD-EE-00'], ['mac', 'aa-bb:cc:dd:ee:02'], ['mac', 'bad'], ['ip', '192.0.2.71'],
    ['ip', '::1'], ['ip', '192.0.3.72'], ['ip', []], ['ip', ''], ['hostname', 'Printer'],
    ['hostname', "bad\nname"], ['hostname', 'host,ignore'], ['hostname', 'ignore'], ['hostname', '192.0.2.80'],
] as [$field, $value]) {
    $_POST = $posted;
    $_POST[$field][1] = $value;
    $form->saveReservations();
    check($form->result === 'error' && $service->getWorkingConfig()->get('services.dhcpd.reservations') === $one,
        "invalid reservation $field changed draft");
}
foreach ([[], ['row_count' => null] + $posted, ['mac' => 'bad'] + $posted, ['remove' => ['7']] + $posted,
          ['ip' => ['192.0.2.71']] + $posted] as $_POST) {
    $form->saveReservations();
    check($form->result === 'error' && $service->getWorkingConfig()->get('services.dhcpd.reservations') === $one,
        'partial form erased reservations');
}
$_POST = $posted;
$form->saveReservations();
$two = $service->getWorkingConfig()->get('services.dhcpd.reservations');
check(count($two) === 2 && $two[0]['ip'] === '192.0.2.71', 'edit/add did not save');
$_POST = ['remove' => ['0', '1'], 'row_count' => '5'];
foreach (['mac', 'ip', 'hostname'] as $field) {
    $_POST[$field] = [...$posted[$field], ''];
}
$form->saveReservations();
check($form->result === 'success' && $service->getWorkingConfig()->get('services.dhcpd.reservations') === [],
    'last reservation survived delete');
$_POST = ['interface' => '', 'range_start' => '', 'range_end' => ''];
$form->save();
check($form->result === 'success' && !$service->getWorkingConfig()->get('services.dhcpd.enabled'), 'cannot disable DHCP');
check($service->getRunningConfig()->toArray() === $original && !file_exists("$work/saved/system.json"), 'draft changed active state');
echo "PASS DHCP settings, imports, reservation edits and last-row deletion\n";
