<?php
/**
 * Network configuration menu.
 */

use Coyote\System\Network;
use Coyote\System\Subsystem\NetworkSubsystem;
use Coyote\Config\ConfigManager;
use Coyote\Config\BridgeConfig;

/**
 * Display the network menu.
 */
function networkMenu(): void
{
    $items = [
        'interfaces' => ['label' => 'Configure Interfaces'],
        'routes' => ['label' => 'Static Routes'],
        'dns' => ['label' => 'DNS Settings'],
        'hostname' => ['label' => 'Hostname'],
        'bridges' => ['label' => 'Ethernet Bridges'],
    ];

    while (true) {
        $choice = showMenu($items, 'Network Configuration');

        if ($choice === null) {
            return;
        }

        switch ($choice) {
            case 'interfaces':
                configureInterfaces();
                break;
            case 'routes':
                configureRoutes();
                break;
            case 'dns':
                configureDns();
                break;
            case 'hostname':
                configureHostname();
                break;
            case 'bridges':
                configureBridges();
                break;
        }
    }
}

/**
 * Configure network interfaces.
 */
function configureInterfaces(): void
{
    $network = new Network();
    while (true) {
        $interfaces = $network->getInterfaces();
        unset($interfaces['lo']);
        $configured = getConfiguredInterfaceMap();
        $bridges = BridgeConfig::bridges($configured);
        $interfaces = array_diff_key($interfaces, $bridges, BridgeConfig::ports($bridges));
        $items = [];
        foreach ($interfaces as $name => $info) {
            $state = $info['state'] ?? 'unknown';
            $items[$name] = ['label' => buildInterfaceSummary($name, $info, $configured[$name] ?? null, $state)];
        }
        $choice = showMenu($items, 'Select Interface to Configure');

        if ($choice === null) {
            return;
        }

        if (isset($interfaces[$choice])) {
            configureInterface($choice, $interfaces[$choice], $configured[$choice] ?? null);
        }
    }
}

/**
 * Configure a single interface.
 */
function configureInterface(string $name, array $current, ?array $configured = null): void
{
    clearScreen();
    showHeader();
    echo "Configure Interface: {$name}\n\n";

    $currentType = $configured['type'] ?? (($configured['enabled'] ?? true) ? 'static' : 'disabled');
    $currentAddresses = [];
    if (isset($configured['addresses']) && is_array($configured['addresses'])) {
        $currentAddresses = $configured['addresses'];
    }

    $liveAddresses = [];
    if (!empty($current['ipv4'] ?? [])) {
        $liveAddresses = $current['ipv4'];
    } elseif (!empty($current['ipv6'] ?? [])) {
        $liveAddresses = $current['ipv6'];
    }

    $addressDisplay = !empty($currentAddresses)
        ? implode(', ', $currentAddresses)
        : (!empty($liveAddresses) ? implode(', ', $liveAddresses) : 'not configured');

    echo "Current configuration:\n";
    echo "  Type: " . strtoupper((string)$currentType) . "\n";
    echo "  State: " . ($current['state'] ?? 'unknown') . "\n";
    echo "  Address: {$addressDisplay}\n";
    echo "  MAC: " . ($current['mac'] ?? 'unknown') . "\n\n";

    $items = [
        'dhcp' => ['label' => 'Configure as DHCP'],
        'static' => ['label' => 'Configure Static IP'],
        'disable' => ['label' => 'Disable Interface'],
    ];

    if ($configured !== null) {
        $items['remove'] = ['label' => 'Remove Interface Configuration'];
    }
    $choice = showMenu($items, 'Configuration Type');

    if ($choice === null) {
        return;
    }

    $configManager = new ConfigManager();
    $config = $configManager->loadRunning() ?? $configManager->readPersistent();

    // Get existing interfaces array
    $interfaces = $config->get('network.interfaces', []);

    // Find existing config for this interface, or prepare to add new
    $ifIndex = null;
    foreach ($interfaces as $i => $iface) {
        if (($iface['name'] ?? '') === $name) {
            $ifIndex = $i;
            break;
        }
    }

    $ifConfig = null;

    switch ($choice) {
        case 'dhcp':
            $ifConfig = [
                'name' => $name,
                'type' => 'dhcp',
                'enabled' => true,
            ];
            break;

        case 'static':
            $address = prompt('Primary IP address (CIDR)', $currentAddresses[0] ?? '192.168.1.1/24');
            if (!NetworkSubsystem::validCidr($address)) {
                showError('Enter an IPv4 or IPv6 address with a valid prefix length.');
                waitForEnter();
                return;
            }
            $gateway = prompt('Default gateway (blank keeps routes unchanged)');

            $ifConfig = [
                'name' => $name,
                'type' => 'static',
                'enabled' => true,
                'addresses' => [$address, ...array_slice($currentAddresses, 1)],
                'vlans' => $configured['vlans'] ?? [],
            ];

            // An IPv6 gateway must never overwrite this interface's IPv4 default.
            if ($gateway !== '') {
                try {
                    $default = NetworkSubsystem::parseRoute('default', $gateway, $name, '');
                } catch (InvalidArgumentException $error) {
                    showError($error->getMessage());
                    waitForEnter();
                    return;
                }
                $routes = $config->get('network.routes', []);
                $index = count($routes);
                foreach ($routes as $i => $route) {
                    $destination = $route['destination'];
                    $ipv6 = str_contains($destination, ':') || str_contains($route['gateway'] ?? '', ':')
                        || ($destination === 'default' && empty($route['gateway']) && ($route['family'] ?? '') === 'ipv6');
                    if (in_array($destination, ['default', '0.0.0.0/0', '::/0'], true)
                        && ($route['interface'] ?? $route['device'] ?? '') === $name
                        && $ipv6 === ($default['family'] === 'ipv6')) {
                        $index = $i;
                        break;
                    }
                }
                $routes[$index] = $default + ($routes[$index] ?? []);
                $config->set('network.routes', $routes);
            }

            break;

        case 'remove':
            if ($ifIndex !== null) {
                array_splice($interfaces, $ifIndex, 1);
                $config->set('network.interfaces', $interfaces);
            }
            break;

        case 'disable':
            $ifConfig = [
                'name' => $name,
                'type' => 'disabled',
                'enabled' => false,
            ];
            break;
    }

    // Update or add interface config
    if ($ifConfig !== null) {
        if ($ifIndex !== null) {
            $interfaces[$ifIndex] = $ifConfig + array_intersect_key($interfaces[$ifIndex], [
                'role' => true, 'alias' => true, 'mtu' => true, 'mac_override' => true,
            ]);
        } else {
            $interfaces[] = $ifConfig;
        }
        $config->set('network.interfaces', $interfaces);
    }

    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    }

    waitForEnter();
}

/** Use the same shared Apply transaction and countdown as interface changes. */
function configureBridges(): void
{
    $manager = new ConfigManager();
    while (true) {
        $config = $manager->loadRunning() ?? $manager->readPersistent();
        $original = $config->toArray();
        $interfaces = $config->get('network.interfaces', []);
        $bridges = BridgeConfig::bridges($interfaces);
        $items = ['add' => ['label' => 'Add a bridge']];
        foreach ($bridges as $name => $bridge) {
            $items[$name] = ['label' => $name . ' - ' . implode(', ', $bridge['members'])];
        }
        $choice = showMenu($items, 'Ethernet Bridges');
        if ($choice === null) {
            return;
        }
        $bridge = $bridges[$choice] ?? [];
        $action = $bridge ? showMenu([
            'edit' => ['label' => 'Edit ports and addresses'],
            'delete' => ['label' => 'Remove bridge and release ports'],
        ], $choice) : 'add';
        if ($action === null) {
            continue;
        }
        if ($action === 'delete') {
            $config->set('network.interfaces', array_values(array_filter($interfaces,
                static fn($iface) => $iface['name'] !== $choice)));
        } else {
            showInfo('Only join trusted ports. Traffic between ports can bypass routed firewall rules.');
            $name = $bridge['name'] ?? prompt('Bridge name (e.g. br0)');
            if (!$bridge && isset($bridges[$name])) {
                showError('Bridge already exists. Select it to edit.');
                waitForEnter();
                continue;
            }
            $ports = prompt('Unconfigured Ethernet ports, comma separated', implode(',', $bridge['members'] ?? []));
            $addresses = prompt('Static CIDRs, comma separated (- for Layer 2 only)', implode(',', $bridge['addresses'] ?? []));
            try {
                BridgeConfig::save($config, $name, preg_split('/[,\s]+/', $ports, -1, PREG_SPLIT_NO_EMPTY),
                    $addresses === '-' ? '' : $addresses);
            } catch (InvalidArgumentException $error) {
                showError($error->getMessage());
                waitForEnter();
                continue;
            }
        }
        if (confirm('Apply and save these bridge changes?')) {
            applyConsoleConfig($config, $original);
        }
        waitForEnter();
    }
}

/**
 * Configure static routes.
 */
function configureRoutes(): void
{
    $manager = new ConfigManager();
    while (true) {
        // Re-read confirmed state after each apply, rejection or rollback.
        $config = $manager->loadRunning() ?? $manager->readPersistent();
        $routes = $config->get('network.routes', []);
        $items = ['add' => ['label' => 'Add a route']];
        foreach ($routes as $index => $route) {
            $items["route-{$index}"] = ['label' => routeSummary($route)];
        }
        $choice = showMenu($items, 'Static Routes');
        if ($choice === null) {
            return;
        }
        if (!isset($items[$choice])) {
            continue;
        }

        $index = $choice === 'add' ? count($routes) : (int)substr($choice, 6);
        $route = $routes[$index] ?? [];
        $action = $route ? showMenu([
            'edit' => ['label' => 'Edit route'],
            'delete' => ['label' => 'Delete route'],
        ], routeSummary($route)) : 'add';

        if ($action === 'delete') {
            $question = 'Delete ' . routeSummary($route) . '?';
            unset($routes[$index]);
        } elseif ($action === 'edit' || $action === 'add') {
            showInfo('Use default or a network with prefix length. Enter - to clear an optional field.');
            showInfo('For an on-link route enter a device and no gateway. Use ::/0 for an on-link IPv6 default.');
            $dest = $route['destination'] ?? '';
            if ($dest === 'default' && empty($route['gateway']) && ($route['family'] ?? '') === 'ipv6') {
                $dest = '::/0';
            }
            $destination = prompt('Destination (blank cancels a new route)', $dest);
            if ($destination === '') {
                continue;
            }
            $gateway = prompt('Gateway', $route['gateway'] ?? '');
            $device = prompt('Device', $route['interface'] ?? $route['device'] ?? '');
            $metric = prompt('Metric', (string)($route['metric'] ?? ''));
            try {
                $routes[$index] = NetworkSubsystem::parseRoute(
                    $destination,
                    $gateway === '-' ? '' : $gateway,
                    $device === '-' ? '' : $device,
                    $metric === '-' ? '' : $metric
                );
            } catch (InvalidArgumentException $error) {
                showError($error->getMessage());
                waitForEnter();
                continue;
            }
            $question = 'Apply ' . routeSummary($routes[$index]) . '?';
        } else {
            continue;
        }

        if (confirm($question)) {
            $config->set('network.routes', array_values($routes));
            applyConsoleConfig($config);
            waitForEnter();
        }
    }
}

function routeSummary(array $route): string
{
    $label = $route['destination'];
    $label .= isset($route['gateway']) ? ' via ' . $route['gateway'] : ' on-link';
    $device = $route['interface'] ?? $route['device'] ?? '';
    if ($device !== '') {
        $label .= ' dev ' . $device;
    }
    if (isset($route['metric'])) {
        $label .= ' metric ' . $route['metric'];
    }
    return $label;
}

/**
 * Configure DNS settings.
 */
function configureDns(): void
{
    clearScreen();
    showHeader();
    echo "DNS Settings\n\n";

    $configManager = new ConfigManager();
    $config = $configManager->loadRunning() ?? $configManager->readPersistent();

    $current = $config->get('system.nameservers', []);
    if (!is_array($current)) {
        $current = [];
    }

    echo "Current nameservers: " . (empty($current) ? 'none' : implode(', ', $current)) . "\n\n";

    showInfo('Enter - for the primary server to clear static DNS and use DHCP when available.');
    $ns1 = prompt('Primary DNS', $current[0] ?? '');
    $nameservers = [];
    if ($ns1 !== '' && $ns1 !== '-') {
        $nameservers[] = $ns1;
        $ns2 = prompt('Secondary DNS (optional, - to clear)', $current[1] ?? '');
        if ($ns2 !== '' && $ns2 !== '-') {
            $nameservers[] = $ns2;
        }
    }

    $config->set('system.nameservers', $nameservers);

    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    }

    waitForEnter();
}

/**
 * Configure hostname.
 */
function configureHostname(): void
{
    clearScreen();
    showHeader();
    echo "Hostname Configuration\n\n";

    $current = gethostname();
    echo "Current hostname: {$current}\n\n";

    $hostname = prompt('New hostname', $current);

    if ($hostname !== $current) {
        $configManager = new ConfigManager();
        $config = $configManager->loadRunning() ?? $configManager->readPersistent();
        $config->set('system.hostname', $hostname);


        if (confirm('Apply and save these changes?')) {
            applyConsoleConfig($config);
        }
    }

    waitForEnter();
}

function getConfiguredInterfaceMap(): array
{
    $configManager = new ConfigManager();
    $runningConfig = $configManager->loadRunning() ?? $configManager->readPersistent();

    if ($runningConfig === null) {
        return [];
    }

    $map = [];
    $interfaces = $runningConfig->get('network.interfaces', []);
    foreach ($interfaces as $iface) {
        $name = $iface['name'] ?? null;
        if (is_string($name) && $name !== '') {
            $map[$name] = $iface;
        }
    }

    return $map;
}

function buildInterfaceSummary(string $name, array $liveInfo, ?array $configured, string $state): string
{
    if ($configured !== null) {
        $type = strtolower((string)($configured['type'] ?? 'static'));
        $enabled = (bool)($configured['enabled'] ?? true);

        if (!$enabled || $type === 'disabled') {
            return "{$name} ({$state}) - disabled";
        }

        if ($type === 'dhcp') {
            return "{$name} ({$state}) - dhcp";
        }

        if ($type === 'pppoe') {
            return "{$name} ({$state}) - pppoe";
        }

        if ($type === 'static') {
            $addresses = $configured['addresses'] ?? [];
            if (is_array($addresses) && !empty($addresses)) {
                return "{$name} ({$state}) - " . implode(', ', $addresses);
            }
            return "{$name} ({$state}) - static (no address)";
        }
    }

    $liveAddresses = $liveInfo['ipv4'] ?? [];
    if (!is_array($liveAddresses) || empty($liveAddresses)) {
        $liveAddresses = $liveInfo['ipv6'] ?? [];
    }

    if (is_array($liveAddresses) && !empty($liveAddresses)) {
        return "{$name} ({$state}) - " . implode(', ', $liveAddresses);
    }

    return "{$name} ({$state}) - not configured";
}
