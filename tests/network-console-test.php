<?php
/** Script the console network and service menus, substituting only prompts and the Apply boundary. */

use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;
use Coyote\Config\RunningConfig;

require __DIR__ . '/../rootfs/opt/coyote/lib/autoload.php';
require __DIR__ . '/../rootfs/opt/coyote/tui/menus/network.php';
require __DIR__ . '/../rootfs/opt/coyote/tui/menus/firewall.php';
require __DIR__ . '/../rootfs/opt/coyote/tui/menus/services.php';

define('COYOTE_RUNNING_CONFIG', sys_get_temp_dir() . '/coyote-routes-' . bin2hex(random_bytes(10)));
define('COYOTE_CONFIG_PATH', COYOTE_RUNNING_CONFIG);
const RUNNING = COYOTE_RUNNING_CONFIG . '/system.json';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function showMenu(array $items, string $title): ?string
{
    global $choices;
    check($choices !== [], 'Unexpected menu');
    $choice = array_shift($choices);
    check($choice === null || isset($items[$choice]), "Missing menu choice {$choice}");
    return $choice;
}

function prompt(string $label, string $default = ''): string
{
    global $answers;
    check($answers !== [], "Unexpected prompt {$label}");
    return array_shift($answers) ?? $default;
}

function confirm(string $message): bool
{
    global $confirmations;
    check($confirmations !== [], "Unexpected confirmation {$message}");
    return array_shift($confirmations);
}

function applyConsoleConfig(RunningConfig $candidate, ?array $original = null): bool
{
    global $applied, $section;
    if ($original !== null) {
        check($original === json_decode(file_get_contents(RUNNING), true), 'Console lost original configuration');
    }
    $errors = (new ConfigValidator())->validate($candidate->toArray());
    check(!$errors, implode(', ', $errors));
    $applied[] = $candidate->get($section);
    return (new ConfigWriter())->write(RUNNING, $candidate->toArray());
}

function showError(string $message): void { throw new RuntimeException($message); }
function showInfo(string $message): void {}
function waitForEnter(): void {}

$choices = ['add', 'route-0', 'edit', 'route-1', 'delete', 'route-0', 'delete',
    'route-0', null, 'route-0', 'delete', null];
$answers = ['default', '2001:db8::1', 'eth0', '150', null, '192.0.2.2', '-', '25'];
$confirmations = [true, true, false, true, true];
$section = 'network.routes';
$applied = [];

check(mkdir(COYOTE_RUNNING_CONFIG, 0700), 'Cannot create private test directory');
try {
    (new ConfigWriter())->write(RUNNING, [
        'system' => ['hostname' => 'test'],
        'network' => ['routes' => [['destination' => 'default', 'gateway' => '192.0.2.1', 'interface' => 'eth0']]],
    ]);
    configureRoutes();
    check(!$choices && !$answers && !$confirmations, 'Unused menu input');
    check(count($applied) === 4, 'Cancel or Back applied changes');
    check($applied[0][1]['family'] === 'ipv6' && $applied[0][1]['metric'] === 150, 'IPv6 add failed');
    check($applied[1][0]['gateway'] === '192.0.2.2' && $applied[1][0]['metric'] === 25
        && !isset($applied[1][0]['interface']), 'Editor lost fields or retained a cleared device');
    check($applied[2] === [$applied[0][1]], 'Wrong route deleted');
    check($applied[3] === [], 'Last route not deleted');
    echo "Console add, edit, cancellation and final route deletion passed\n";

    $section = 'network.interfaces';
    $applied = [];
    $choices = ['add', 'br0', 'edit', 'br0', 'delete', 'br0', 'delete', null];
    $answers = ['br0', 'eth1,eth2', '192.0.2.1/24,2001:db8::1/64', 'eth1', '-'];
    $confirmations = [true, true, false, true];
    configureBridges();
    check(!$choices && !$answers && !$confirmations && count($applied) === 3, 'Wrong bridge confirmation flow');
    check($applied[0][0]['members'] === ['eth1', 'eth2'] && count($applied[0][0]['addresses']) === 2,
        'Console bridge add failed');
    check($applied[1][0]['members'] === ['eth1'] && $applied[1][0]['addresses'] === [] && $applied[2] === [],
        'Console bridge edit or removal failed');
    echo "Console bridge creation, edit, cancellation and deletion passed\n";

    (new ConfigWriter())->write(RUNNING, [
        'system' => ['hostname' => 'test'],
        'network' => ['interfaces' => [['name' => 'eth0', 'type' => 'dhcp']]],
        'firewall' => ['rules' => [['chain' => 'forward', 'action' => 'drop']]],
    ]);
    $section = 'firewall.rules';
    $applied = [];
    $choices = ['add', 'grant-1', 'edit', 'grant-1', 'delete', 'grant-1', 'delete', null];
    $answers = ['eth0', '192.0.2.2', '192.0.2.1', 'tcp', '80', null, '192.0.2.0/24', null, 'udp', '1194'];
    $confirmations = [true, true, false, true];
    routerServiceMenu();
    check(!$choices && !$answers && !$confirmations && count($applied) === 3, 'Wrong grant confirmation flow');
    check($applied[0][1]['destination_port'] === 80, 'HTTP listener grant failed');
    check($applied[1][1]['source'] === '192.0.2.0/24' && $applied[1][1]['protocol'] === 'udp'
        && $applied[1][1]['destination_port'] === 1194, 'Grant edit failed');
    check($applied[2] === [['chain' => 'forward', 'action' => 'drop']], 'Grant removal changed another rule');
    $section = 'services.dns';
    $applied = [];
    $choices = ['edit', 'edit', 'disable', 'disable', null];
    $answers = ['eth0', '192.0.2.53,2001:db8::53', null, '-'];
    $confirmations = [true, true, false, true];
    dnsForwardingMenu();
    check(!$choices && !$answers && !$confirmations && count($applied) === 3, 'Wrong DNS confirmation flow');
    check($applied[0]['enabled'] && $applied[0]['interfaces'] === ['eth0'] && !$applied[0]['allow_all']
        && $applied[0]['forwarders'] === ['192.0.2.53', '2001:db8::53'], 'DNS enable failed');
    check($applied[1]['forwarders'] === [] && !$applied[2]['enabled'], 'DNS reset or disable failed');
    echo "Console router service permissions and DNS forwarding passed\n";
} finally {
    if (is_file(RUNNING)) {
        unlink(RUNNING);
    }
    rmdir(COYOTE_RUNNING_CONFIG);
}
