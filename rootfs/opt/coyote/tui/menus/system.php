<?php
/**
 * System settings menu.
 */

use Coyote\Config\ConfigManager;
use Coyote\System\ConsoleCredentials;

/**
 * Display the system menu.
 */
function systemMenu(): void
{
    $items = [
        'time' => ['label' => 'Time & Timezone'],
        'firmware' => ['label' => 'Firmware Updates'],
        'password' => ['label' => 'Reset a Password'],
        'backup' => ['label' => 'Backup Configuration'],
        'restore' => ['label' => 'Restore Configuration'],
        'factory' => ['label' => 'Factory Reset'],
    ];

    while (true) {
        $choice = showMenu($items, 'System Settings');

        if ($choice === null) {
            return;
        }

        switch ($choice) {
            case 'time':
                configureTime();
                break;
            case 'firmware':
                firmwareMenu();
                break;
            case 'password':
                changePassword();
                break;
            case 'backup':
                backupConfig();
                break;
            case 'restore':
                restoreConfig();
                break;
            case 'factory':
                factoryReset();
                break;
        }
    }
}

/**
 * Configure time and timezone.
 */
function configureTime(): void
{
    clearScreen();
    showHeader();
    echo "Time & Timezone Configuration\n\n";

    $configManager = new ConfigManager();
    $config = $configManager->loadRunning() ?? $configManager->readPersistent();

    $currentTz = $config->get('system.timezone', 'UTC');
    $currentTime = date('Y-m-d H:i:s');

    echo "Current time: {$currentTime}\n";
    echo "Current timezone: {$currentTz}\n\n";

    $tz = prompt('Timezone', $currentTz);

    if ($tz !== $currentTz) {
        // Validate timezone
        if (!in_array($tz, timezone_identifiers_list())) {
            showError("Invalid timezone: {$tz}");
            waitForEnter();
            return;
        }

        $config->set('system.timezone', $tz);

        if (confirm('Apply and save these changes?')) {
            applyConsoleConfig($config);
        }
    }

    waitForEnter();
}

/**
 * The authenticated Linux root operator can recover either account.
 */
function changePassword(): void
{
    $accounts = [
        'admin' => ['label' => 'WebAdmin admin'],
        'root' => ['label' => 'Local root'],
    ];
    $account = showMenu($accounts, 'Reset a Password');
    if (!isset($accounts[$account])) {
        return;
    }

    try {
        $label = $accounts[$account]['label'];
        $password = ConsoleCredentials::prompt($label);
        ConsoleCredentials::resetPassword($account, $password);
        showSuccess("Changed the $label password.");
    } catch (\Throwable $e) {
        showError($e->getMessage());
    }
    waitForEnter();
}

/**
 * Backup configuration.
 */
function backupConfig(): void
{
    clearScreen();
    showHeader();
    echo "Backup Configuration\n\n";

    $name = prompt('Backup name', date('Y-m-d-His'));

    try {
        if (!\Coyote\System\ConfigLock::run(fn() => (new ConfigManager())->backup($name))) {
            throw new \RuntimeException('No saved configuration or backup already exists');
        }
        showSuccess("Saved configuration backed up as: {$name}");
    } catch (\Throwable $e) {
        showError('Cannot create backup: ' . $e->getMessage());
    }

    waitForEnter();
}

function restoreConfig(): void
{
    clearScreen();
    showHeader();
    echo "Restore Configuration\n\n";

    $manager = new ConfigManager();
    $backups = $manager->listBackups();
    if (!$backups) {
        showInfo('No backups found');
        waitForEnter();
        return;
    }

    echo "Available backups:\n";
    foreach ($backups as $i => $backup) {
        echo '  ' . ($i + 1) . ". {$backup['name']} ({$backup['date']})\n";
    }

    echo "\nSelect backup number (0 to cancel): ";
    $input = trim((string)fgets(STDIN));
    if ($input === '0' || $input === '') {
        return;
    }

    $index = (int)$input - 1;
    if (!preg_match('/^[0-9]+$/D', $input) || !isset($backups[$index])) {
        showError('Invalid selection');
        waitForEnter();
        return;
    }

    $name = $backups[$index]['name'];
    if (confirm("Restore '{$name}' and keep current login credentials?")) {
        try {
            $candidate = $manager->loadBackup($name);
            if (applyConsoleConfig($candidate)) {
                showSuccess("Restored and confirmed configuration from {$name}");
            }
        } catch (\Throwable $e) {
            showError('Cannot restore backup: ' . $e->getMessage());
        }
    }

    waitForEnter();
}

function factoryReset(): void
{
    clearScreen();
    showHeader();
    echo "Factory Reset\n\n";

    showError('WARNING: This resets system settings and login credentials. Backups and stored keys remain.');
    if (!confirm('Reset to factory defaults?') || !confirm('This will reboot the appliance. Continue?')) {
        return;
    }

    try {
        \Coyote\System\ConfigLock::run(function () {
            if (\Coyote\System\ConfigLock::pending()) {
                throw new \RuntimeException('Confirm or cancel the pending configuration first');
            }
            if (!(new ConfigManager())->factoryReset()) {
                throw new \RuntimeException('Cannot verify the factory configuration');
            }
            showSuccess('Factory configuration verified. Rebooting...');
            exec('reboot', $output, $status);
            if ($status !== 0) {
                throw new \RuntimeException('Configuration reset, but reboot failed. Reboot manually.');
            }
        });
    } catch (\Throwable $e) {
        showError($e->getMessage());
        waitForEnter();
    }
}
