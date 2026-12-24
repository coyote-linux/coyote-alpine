<?php
/**
 * Firewall configuration menu.
 */

use Coyote\Firewall\NftablesService;
use Coyote\Config\ConfigManager;
use Coyote\Config\ServiceAccess;
use Coyote\System\ConsoleStatus;

/**
 * Display the firewall menu.
 */
function firewallMenu(): void
{
    $items = [
        'status' => ['label' => 'Firewall Status'],
        'webadmin' => ['label' => 'Web Admin Hosts'],
        'ssh' => ['label' => 'SSH Access Hosts'],
        'rules' => ['label' => 'View Rules'],
        'services' => ['label' => 'Router Service Access'],
    ];

    while (true) {
        $choice = showMenu($items, 'Firewall Settings');

        if ($choice === null) {
            return;
        }

        switch ($choice) {
            case 'status':
                showFirewallStatus();
                break;
            case 'webadmin':
                editWebAdminHosts();
                break;
            case 'ssh':
                editSshHosts();
                break;
            case 'services':
                routerServiceMenu();
                break;
            case 'rules':
                viewFirewallRules();
                break;
        }
    }
}

/**
 * Show firewall status.
 */
function showFirewallStatus(): void
{
    showConsoleStatus('fw-status');
}

/**
 * Edit web admin allowed hosts.
 */
function editWebAdminHosts(): void
{
    while (true) {
        clearScreen();
        showHeader();
        echo "Web Admin Hosts\n";
        echo "===============\n\n";

        $configManager = new ConfigManager();
        $config = $configManager->loadRunning() ?? $configManager->readPersistent();

        // Get current allowed hosts
        $allowedHosts = $config->get('services.webadmin.allowed_hosts', []);

        if (empty($allowedHosts)) {
            echo "Currently: \033[1;31mNo hosts allowed\033[0m (all access blocked)\n\n";
            echo "You must add at least one host/network to allow access\n";
            echo "to the web administration interface.\n\n";
        } else {
            echo "Allowed hosts:\n";
            foreach ($allowedHosts as $i => $host) {
                $num = $i + 1;
                echo "  {$num}. {$host}\n";
            }
            echo "\n";
        }

        $items = [
            'view' => ['label' => 'View Allowed Hosts'],
            'add' => ['label' => 'Add Host/Network'],
            'remove' => ['label' => 'Remove Host/Network'],
            'clear' => ['label' => 'Clear All (block all access)'],
        ];

        $choice = showMenu($items, 'Manage Web Admin Access');

        if ($choice === null) {
            return;
        }

        switch ($choice) {
            case 'view':
                viewAllowedHosts('Web Admin Allowed Hosts', $allowedHosts);
                break;
            case 'add':
                addWebAdminHost($config, $allowedHosts);
                break;
            case 'remove':
                removeWebAdminHost($config, $allowedHosts);
                break;
            case 'clear':
                clearWebAdminHosts($config);
                break;
        }
    }
}

/**
 * Add a web admin allowed host.
 */
function addWebAdminHost($config, array $currentHosts): void
{
    clearScreen();
    showHeader();
    echo "Add Web Admin Host\n";
    echo "==================\n\n";

    echo "Enter an IP address or network in CIDR notation.\n";
    echo "Examples:\n";
    echo "  192.168.1.100     - Single host\n";
    echo "  192.168.1.0/24    - Entire /24 network\n";
    echo "  10.0.0.0/8        - All 10.x.x.x addresses\n\n";

    $host = prompt("IP address or network");

    if (empty($host)) {
        return;
    }

    // Validate format
    if (!isValidCidr($host)) {
        showError("Invalid format. Use IP address or CIDR notation.");
        waitForEnter();
        return;
    }

    // Add /32 if no mask specified
    if (strpos($host, '/') === false) {
        $host = "{$host}/32";
    }

    // Check for duplicates
    if (in_array($host, $currentHosts)) {
        showError("This host is already in the list.");
        waitForEnter();
        return;
    }

    $currentHosts[] = $host;
    $config->set('services.webadmin.allowed_hosts', $currentHosts);
    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    } else {
        showInfo("Changes cancelled. Nothing was saved.");
    }

    waitForEnter();
}

/**
 * Remove a web admin allowed host.
 */
function removeWebAdminHost($config, array $currentHosts): void
{
    if (empty($currentHosts)) {
        clearScreen();
        showHeader();
        showInfo("No hosts configured to remove.");
        waitForEnter();
        return;
    }

    clearScreen();
    showHeader();
    echo "Remove Web Admin Host\n";
    echo "=====================\n\n";

    echo "Current hosts:\n";
    foreach ($currentHosts as $i => $host) {
        $num = $i + 1;
        echo "  {$num}. {$host}\n";
    }
    echo "\n";

    $input = prompt("Enter number to remove (or 0 to cancel)");
    $index = (int)$input - 1;

    if ($index < 0 || $index >= count($currentHosts)) {
        return;
    }

    $removed = $currentHosts[$index];
    array_splice($currentHosts, $index, 1);

    $config->set('services.webadmin.allowed_hosts', $currentHosts);
    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    } else {
        showInfo("Changes cancelled. Nothing was saved.");
    }

    waitForEnter();
}

/**
 * Clear all web admin host restrictions.
 */
function clearWebAdminHosts($config): void
{
    clearScreen();
    showHeader();
    echo "Clear Web Admin Restrictions\n";
    echo "============================\n\n";

    echo "\033[1;31mWARNING:\033[0m This will BLOCK all access to the web admin.\n";
    echo "You will need console access to restore web admin access.\n\n";

    if (confirm("Are you sure you want to block all web admin access?")) {
        $config->set('services.webadmin.allowed_hosts', []);
        if (confirm('Apply and save these changes?')) {
            applyConsoleConfig($config);
        } else {
            showInfo("Changes cancelled. Nothing was saved.");
        }
    }

    waitForEnter();
}

/**
 * Edit SSH allowed hosts.
 */
function editSshHosts(): void
{
    while (true) {
        clearScreen();
        showHeader();
        echo "SSH Access Hosts\n";
        echo "================\n\n";

        $configManager = new ConfigManager();
        $config = $configManager->loadRunning() ?? $configManager->readPersistent();

        // Get current allowed hosts
        $allowedHosts = $config->get('services.ssh.allowed_hosts', []);
        $sshEnabled = $config->get('services.ssh.enabled', true);
        $sshPort = $config->get('services.ssh.port', 22);

        echo "SSH Service: " . ($sshEnabled ? "\033[1;32mEnabled\033[0m" : "\033[1;31mDisabled\033[0m") . "\n";
        echo "SSH Port: {$sshPort}\n\n";

        if (empty($allowedHosts)) {
            echo "Currently: \033[1;31mNo hosts allowed\033[0m (all SSH access blocked)\n\n";
            echo "You must add at least one host/network to allow SSH access\n";
            echo "to this firewall.\n\n";
        } else {
            echo "Allowed hosts:\n";
            foreach ($allowedHosts as $i => $host) {
                $num = $i + 1;
                echo "  {$num}. {$host}\n";
            }
            echo "\n";
        }

        $items = [
            'view' => ['label' => 'View Allowed Hosts'],
            'add' => ['label' => 'Add Host/Network'],
            'remove' => ['label' => 'Remove Host/Network'],
            'clear' => ['label' => 'Clear All (block all access)'],
        ];

        $choice = showMenu($items, 'Manage SSH Access');

        if ($choice === null) {
            return;
        }

        switch ($choice) {
            case 'view':
                viewAllowedHosts('SSH Allowed Hosts', $allowedHosts);
                break;
            case 'add':
                addSshHost($config, $allowedHosts);
                break;
            case 'remove':
                removeSshHost($config, $allowedHosts);
                break;
            case 'clear':
                clearSshHosts($config);
                break;
        }
    }
}

/**
 * Add an SSH allowed host.
 */
function addSshHost($config, array $currentHosts): void
{
    clearScreen();
    showHeader();
    echo "Add SSH Access Host\n";
    echo "===================\n\n";

    echo "Enter an IP address or network in CIDR notation.\n";
    echo "Examples:\n";
    echo "  192.168.1.100     - Single host\n";
    echo "  192.168.1.0/24    - Entire /24 network\n";
    echo "  10.0.0.0/8        - All 10.x.x.x addresses\n\n";

    $host = prompt("IP address or network");

    if (empty($host)) {
        return;
    }

    // Validate format
    if (!isValidCidr($host)) {
        showError("Invalid format. Use IP address or CIDR notation.");
        waitForEnter();
        return;
    }

    // Add /32 if no mask specified
    if (strpos($host, '/') === false) {
        $host = "{$host}/32";
    }

    // Check for duplicates
    if (in_array($host, $currentHosts)) {
        showError("This host is already in the list.");
        waitForEnter();
        return;
    }

    $currentHosts[] = $host;
    $config->set('services.ssh.allowed_hosts', $currentHosts);
    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    } else {
        showInfo("Changes cancelled. Nothing was saved.");
    }

    waitForEnter();
}

/**
 * Remove an SSH allowed host.
 */
function removeSshHost($config, array $currentHosts): void
{
    if (empty($currentHosts)) {
        clearScreen();
        showHeader();
        showInfo("No hosts configured to remove.");
        waitForEnter();
        return;
    }

    clearScreen();
    showHeader();
    echo "Remove SSH Access Host\n";
    echo "======================\n\n";

    echo "Current hosts:\n";
    foreach ($currentHosts as $i => $host) {
        $num = $i + 1;
        echo "  {$num}. {$host}\n";
    }
    echo "\n";

    $input = prompt("Enter number to remove (or 0 to cancel)");
    $index = (int)$input - 1;

    if ($index < 0 || $index >= count($currentHosts)) {
        return;
    }

    $removed = $currentHosts[$index];
    array_splice($currentHosts, $index, 1);

    $config->set('services.ssh.allowed_hosts', $currentHosts);
    if (confirm('Apply and save these changes?')) {
        applyConsoleConfig($config);
    } else {
        showInfo("Changes cancelled. Nothing was saved.");
    }

    waitForEnter();
}

/**
 * Clear all SSH host restrictions.
 */
function clearSshHosts($config): void
{
    clearScreen();
    showHeader();
    echo "Clear SSH Restrictions\n";
    echo "======================\n\n";

    echo "\033[1;31mWARNING:\033[0m This will BLOCK all SSH access to the firewall.\n";
    echo "You will need console access to restore SSH access.\n\n";

    if (confirm("Are you sure you want to block all SSH access?")) {
        $config->set('services.ssh.allowed_hosts', []);
        if (confirm('Apply and save these changes?')) {
            applyConsoleConfig($config);
        } else {
            showInfo("Changes cancelled. Nothing was saved.");
        }
    }

    waitForEnter();
}

function viewAllowedHosts(string $title, array $allowedHosts): void
{
    clearScreen();
    showHeader();
    echo $title . "\n";
    echo str_repeat('=', strlen($title)) . "\n\n";

    if (empty($allowedHosts)) {
        echo "No addresses are currently allowed.\n";
    } else {
        foreach ($allowedHosts as $i => $host) {
            $num = $i + 1;
            echo "  {$num}. {$host}\n";
        }
    }

    waitForEnter();
}

/**
 * View current firewall rules.
 */
function viewFirewallRules(): void
{
    clearScreen();
    showHeader();
    echo "Current Firewall Rules (nftables)\n";
    echo "=================================\n\n";

    $rules = (new NftablesService())->getRulesetText();
    if ($rules === null || $rules === '') {
        showInfo($rules === null ? "Ruleset unavailable." : "No nftables rules loaded.");
        waitForEnter();
    } else {
        $lines = explode("\n", $rules);
        $perPage = 20;
        $total = count($lines);
        $page = 0;

        while (true) {
            clearScreen();
            showHeader();
            echo "Firewall Rules (page " . ($page + 1) . "/" . ceil($total / $perPage) . ")\n";
            echo str_repeat("=", 50) . "\n\n";

            $start = $page * $perPage;
            $chunk = array_slice($lines, $start, $perPage);

            foreach ($chunk as $line) {
                echo "{$line}\n";
            }

            echo "\n";

            if ($total > $perPage) {
                echo "[N]ext  [P]rev  [Q]uit: ";
                $input = strtolower(trim(fgets(STDIN)));

                if ($input === 'n' && ($page + 1) * $perPage < $total) {
                    $page++;
                } elseif ($input === 'p' && $page > 0) {
                    $page--;
                } elseif ($input === 'q' || $input === '') {
                    break;
                }
            } else {
                waitForEnter();
                break;
            }
        }
    }
}

/**
 * Validate IP address or CIDR notation.
 */
function isValidCidr(string $input): bool
{
    // Check for CIDR notation
    if (strpos($input, '/') !== false) {
        list($ip, $mask) = explode('/', $input, 2);
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        return preg_match('/\A[0-9]{1,2}\z/', $mask) && (int)$mask <= 32;
    }

    // Plain IP address
    return filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
}

/** Edit only scoped INPUT grants. Forwarding ACLs have a separate workflow. */
function routerServiceMenu(): void
{
    while (true) {
        $config = ConsoleStatus::running();
        $original = $config->toArray();
        $grants = ServiceAccess::grants($config);
        $items = ['add' => ['label' => 'Add permission']];
        foreach ($grants as $index => $grant) {
            $items["grant-$index"] = ['label' => sprintf('%s  %s -> %s  %s/%d',
                $grant['interface'], $grant['source'], $grant['destination'], $grant['protocol'], $grant['destination_port'])];
        }
        $title = 'Router Service Access (INPUT)';
        if (count($grants) < count($config->get('firewall.rules', []))) {
            $title .= "\nOther direct rules are not shown.";
        }
        $choice = showMenu($items, $title);
        if ($choice === null) {
            return;
        }
        if (!isset($items[$choice])) {
            continue;
        }
        $index = null;
        $action = 'add';
        if ($choice !== 'add') {
            $index = (int)substr($choice, 6);
            $action = showMenu(['edit' => ['label' => 'Edit'], 'delete' => ['label' => 'Delete']], $items[$choice]['label']);
            if (!$action) {
                continue;
            }
        }
        try {
            if ($action === 'delete') {
                ServiceAccess::removeGrant($config, $index);
            } else {
                $grant = $grants[$index] ?? [];
                echo "Available interfaces: " . implode(', ', ServiceAccess::interfaces($config)) . "\n";
                echo "A /0 source allows every address in that family. Use the smallest trusted network.\n";
                ServiceAccess::saveGrant($config, $index, [
                    'interface' => prompt('Incoming interface', $grant['interface'] ?? ''),
                    'source' => prompt('Client IP or CIDR', $grant['source'] ?? ''),
                    'destination' => prompt('Router IP', $grant['destination'] ?? ''),
                    'protocol' => strtolower(prompt('Protocol (tcp/udp)', $grant['protocol'] ?? 'tcp')),
                    'destination_port' => prompt('Listener port', (string)($grant['destination_port'] ?? '')),
                ]);
            }
            if (confirm('Apply and save these changes?')) {
                applyConsoleConfig($config, $original);
            }
        } catch (InvalidArgumentException $e) {
            showError($e->getMessage());
        }
        waitForEnter();
    }
}
