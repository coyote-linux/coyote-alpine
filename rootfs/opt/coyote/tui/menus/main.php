<?php
/**
 * Main menu for the console TUI.
 */

use Coyote\Config\ConfigManager;
use Coyote\Firewall\NftablesService;
use Coyote\System\ConsoleStatus;
use Coyote\WebAdmin\FeatureFlags;

require_once dirname(TUI_ROOT) . '/webadmin/src/FeatureFlags.php';
require_once TUI_ROOT . '/menus/network.php';
require_once TUI_ROOT . '/menus/firewall.php';
require_once TUI_ROOT . '/menus/services.php';
require_once TUI_ROOT . '/menus/system.php';
require_once TUI_ROOT . '/menus/firmware.php';
require_once TUI_ROOT . '/menus/status.php';

/**
 * Display the main menu.
 */
function mainMenu(): void
{
    $items = [
        'status' => ['label' => 'System Status'],
        'network' => ['label' => 'Network Configuration'],
        'firewall' => ['label' => 'Firewall Settings'],
        'nat' => ['label' => 'NAT / Port Forwarding Status (edit in WebAdmin)'],
        'vpn' => ['label' => 'VPN Status (edit in WebAdmin)'],
        'loadbalancer' => ['label' => 'Load Balancer Status (edit in WebAdmin)'],
        'services' => ['label' => 'Services'],
        'system' => ['label' => 'System Settings'],
        'shell' => ['label' => 'Drop to Shell'],
        'reboot' => ['label' => 'Reboot System'],
    ];

    $features = new FeatureFlags();
    if (!$features->isVpnAvailable()) {
        unset($items['vpn']);
    }
    if (!$features->isLoadBalancerAvailable()) {
        unset($items['loadbalancer']);
    }

    while (true) {
        $choice = showMenu($items, 'Main Menu');

        if ($choice === null) {
            if (confirm('Exit console menu?')) {
                clearScreen();
                exit(0);
            }
            continue;
        }

        switch ($choice) {
            case 'status':
                statusMenu();
                break;
            case 'network':
                networkMenu();
                break;
            case 'firewall':
                firewallMenu();
                break;
            case 'nat':
                natMenu();
                break;
            case 'vpn':
                showConsoleStatus('vpn-status', '/vpn');
                break;
            case 'loadbalancer':
                showConsoleStatus('lb-status', '/loadbalancer');
                break;
            case 'services':
                servicesMenu();
                break;
            case 'system':
                systemMenu();
                break;
            case 'shell':
                clearScreen();
                echo "Type 'exit' to return to the menu.\n\n";
                passthru('/bin/sh');
                break;
            case 'reboot':
                if (confirm('Are you sure you want to reboot?')) {
                    exec('reboot');
                }
                break;
        }
    }
}

/** Run the same read-only report as coyote-cli, keeping its exit local. */
function showConsoleStatus(string $utility, string $page = ''): void
{
    clearScreen();
    showHeader();
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(TUI_ROOT) . '/bin/' . $utility));
    if ($page !== '') {
        showInfo("Edit in WebAdmin at {$page}, then apply and confirm if prompted.");
    }
    waitForEnter();
}

function natMenu(): void
{
    clearScreen();
    showHeader();
    echo "NAT / Port Forwarding Status\n\n";
    try {
        $running = (new ConfigManager())->loadRunning();
        if (!$running) {
            throw new RuntimeException('Running configuration unavailable');
        }
        $forwards = $running->get('firewall.port_forwards', []);
        $masquerade = $running->get('firewall.nat.masquerade', []);
        echo "Configured port forwards: " . count($forwards) . "\n";
        foreach ($forwards as $forward) {
            $state = ($forward['enabled'] ?? true) ? 'enabled' : 'disabled';
            $proto = $forward['protocol'] ?? 'tcp';
            $port = $forward['external_port'] ?? '?';
            $ip = $forward['internal_ip'] ?? '?';
            $target = $forward['internal_port'] ?? $port;
            echo ConsoleStatus::text("  $state  $proto/$port -> $ip:$target") . "\n";
        }
        echo "Configured masquerade rules: " . count($masquerade) . "\n";
    } catch (RuntimeException $e) {
        showError($e->getMessage());
    }

    $nat = (new NftablesService())->getRulesetStatus()['nat'] ?? null;
    echo $nat === null ? "Live NAT rules unavailable\n"
        : "Live rules: {$nat['dnat']} DNAT, {$nat['masquerade']} masquerade, {$nat['snat']} SNAT\n";
    showInfo("Edit in WebAdmin at /nat, then apply and confirm if prompted.");
    waitForEnter();
}
