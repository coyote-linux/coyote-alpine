<?php
/**
 * Services management menu.
 */

use Coyote\Config\ConfigManager;
use Coyote\System\Services;

/**
 * Core services that are always running and cannot be managed.
 * Access is controlled via firewall ACLs.
 */
const CORE_SERVICES = ['dropbear', 'lighttpd'];

/**
 * Display the services menu.
 */
function servicesMenu(): void
{
    $services = new Services();

    // Service name => display name mapping
    $relevantServices = [
        'dropbear' => 'SSH Server',
        'lighttpd' => 'Web Server',
        'dnsmasq' => 'DHCP Server',
        'ntpd' => 'NTP Client',
        'haproxy' => 'Load Balancer',
        'strongswan' => 'IPsec',
    ];

    while (true) {
        $items = [];
        foreach ($relevantServices as $name => $displayName) {
            if (!Services::includedInBuild($name) || ($name !== 'lighttpd' && !is_file('/etc/init.d/' . $name))) {
                continue;
            }
            $isCore = in_array($name, CORE_SERVICES);
            $running = $services->isRunning($name);
            $status = $running ? "\033[32mrunning\033[0m" : "\033[31mstopped\033[0m";
            $coreLabel = $isCore ? " [Core]" : "";
            $items[$name] = ['label' => "{$displayName}{$coreLabel} - {$status}"];
        }

        $choice = showMenu($items, 'Services Management');

        if ($choice === null) {
            return;
        }

        if (isset($items[$choice])) {
            manageService($choice, $services, $relevantServices[$choice] ?? $choice);
        }
    }
}

/**
 * Manage a single service.
 */
function manageService(string $name, Services $services, string $displayName = ''): void
{
    $isCore = in_array($name, CORE_SERVICES);
    $running = $services->isRunning($name);
    $manager = new ConfigManager();
    $candidate = $manager->loadRunning() ?? $manager->readPersistent();
    $key = Services::BOOT_SETTINGS[$name] ?? null;
    $enabled = $key && $manager->readPersistent()->get($key, $name === 'ntpd');

    if ($displayName === '') {
        $displayName = $name;
    }

    clearScreen();
    showHeader();
    echo "Service: {$displayName}\n\n";
    echo "Status: " . ($running ? 'Running' : 'Stopped') . "\n";
    if ($isCore) {
        echo "Type: Core Service (always enabled)\n";
        echo "\nCore services cannot be stopped or disabled.\n";
        echo "Use Firewall > Access Controls to manage access.\n\n";
    } else {
        if ($name === 'dnsmasq') {
            echo "This setting controls DHCP. DNS forwarding may keep dnsmasq running.\n";
        }
        echo "Enabled at boot: " . ($enabled ? 'Yes' : 'No') . "\n\n";
    }

    $items = [];

    if ($key) {
        if ($name !== 'strongswan' && ($running || $services->canStart($name))) {
            if ($running) {
                $items['stop'] = ['label' => 'Stop until reboot'];
            }
            if ($services->canStart($name)) {
                $items[$running ? 'restart' : 'start'] = ['label' => $running ? 'Restart' : 'Start'];
            }
        }
        $items[$enabled ? 'disable' : 'enable'] = [
            'label' => ($enabled ? 'Disable' : 'Enable') . ' now and at boot',
        ];
    }

    $items['logs'] = ['label' => 'View Logs'];

    $choice = showMenu($items, "Manage {$displayName}");

    if ($choice === null) {
        return;
    }

    switch ($choice) {
        case 'start':
            if ($services->start($name)) {
                showSuccess("Service {$displayName} started");
            } else {
                showError("Failed to start {$displayName}");
            }
            break;

        case 'stop':
            if ($services->stop($name)) {
                showSuccess("Service {$displayName} stopped");
            } else {
                showError("Failed to stop {$displayName}");
            }
            break;

        case 'restart':
            if ($services->restart($name)) {
                showSuccess("Service {$displayName} restarted");
            } else {
                showError("Failed to restart {$displayName}");
            }
            break;

        case 'enable':
        case 'disable':
            $candidate->set($key, $choice === 'enable');
            if ($choice === 'enable' && !Services::configured($name, $candidate)) {
                showError("Configure an enabled {$displayName} instance in WebAdmin first.");
                break;
            }
            applyConsoleConfig($candidate);
            break;

        case 'logs':
            clearScreen();
            showHeader();
            echo "Recent logs for {$displayName}:\n\n";
            passthru("tail -50 /var/log/messages 2>/dev/null | grep -i {$name} | tail -20");
            waitForEnter();
            return;
    }

    waitForEnter();
}
