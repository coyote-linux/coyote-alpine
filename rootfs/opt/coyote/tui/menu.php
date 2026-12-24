#!/usr/bin/env php
<?php
/**
 * Coyote Linux Console TUI - Main Entry Point
 *
 * Text-based user interface for system configuration.
 */

use Coyote\Config\RunningConfig;
use Coyote\WebAdmin\Service\ApplyService;

require_once '/opt/coyote/lib/autoload.php';
require_once dirname(__DIR__) . '/webadmin/src/Service/ConfigService.php';
require_once dirname(__DIR__) . '/webadmin/src/Service/ApplyService.php';

// Define TUI root path
define('TUI_ROOT', __DIR__);

// Include menu definitions
require_once TUI_ROOT . '/menus/main.php';

/**
 * Clear the screen.
 */
function clearScreen(): void
{
    echo "\033[2J\033[H";
}

/**
 * Get version from /etc/os-release.
 */
function getVersion(): string
{
    $osRelease = @parse_ini_file('/etc/os-release');
    if ($osRelease && isset($osRelease['VERSION'])) {
        return $osRelease['VERSION'];
    }
    // Fallback to /etc/coyote/version
    $versionFile = '/etc/coyote/version';
    if (file_exists($versionFile)) {
        return trim(file_get_contents($versionFile));
    }
    return '4.0.0';
}

/**
 * Display a header.
 */
function showHeader(): void
{
    $version = getVersion();
    $title = "Coyote Linux {$version}";
    $subtitle = "Console Configuration";
    $width = 60;
    $titlePad = (int)(($width - strlen($title)) / 2);
    $subtitlePad = (int)(($width - strlen($subtitle)) / 2);

    echo "\033[1;36m";
    echo "╔" . str_repeat("═", $width) . "╗\n";
    echo "║" . str_repeat(" ", $titlePad) . $title . str_repeat(" ", $width - $titlePad - strlen($title)) . "║\n";
    echo "║" . str_repeat(" ", $subtitlePad) . $subtitle . str_repeat(" ", $width - $subtitlePad - strlen($subtitle)) . "║\n";
    echo "╚" . str_repeat("═", $width) . "╝\n";
    echo "\033[0m\n";
}

/**
 * Display a menu and get user selection.
 *
 * @param array $items Menu items
 * @param string $title Menu title
 * @return string|null Selected key or null to go back
 */
function showMenu(array $items, string $title = ''): ?string
{
    clearScreen();
    showHeader();

    if ($title) {
        echo "\033[1;33m{$title}\033[0m\n\n";
    }

    $keys = array_keys($items);
    foreach ($keys as $i => $key) {
        $item = $items[$key];
        $num = $i + 1;
        echo "  \033[1;32m{$num}.\033[0m {$item['label']}\n";
    }

    echo "\n  \033[1;32m0.\033[0m Back/Exit\n";
    echo "\n\033[1mSelect option:\033[0m ";

    $line = fgets(STDIN);
    if ($line === false) {
        // A disconnected console must not loop through the exit confirmation.
        exit(0);
    }
    $input = trim($line);

    if ($input === '0' || $input === '') {
        return null;
    }

    $index = (int)$input - 1;
    if ($index >= 0 && $index < count($keys)) {
        return $keys[$index];
    }

    return '';
}

/**
 * Wait for user to press Enter.
 */
function waitForEnter(): void
{
    echo "\n\033[2mPress Enter to continue...\033[0m";
    fgets(STDIN);
}

/**
 * Display an info message.
 */
function showInfo(string $message): void
{
    echo "\033[1;34m[INFO]\033[0m {$message}\n";
}

/**
 * Display a success message.
 */
function showSuccess(string $message): void
{
    echo "\033[1;32m[OK]\033[0m {$message}\n";
}

/**
 * Display an error message.
 */
function showError(string $message): void
{
    echo "\033[1;31m[ERROR]\033[0m {$message}\n";
}

/**
 * Prompt for user input.
 */
function prompt(string $label, string $default = ''): string
{
    $defaultText = $default ? " [{$default}]" : '';
    echo "{$label}{$defaultText}: ";
    $input = trim(fgets(STDIN));
    return $input !== '' ? $input : $default;
}

/**
 * Confirm an action.
 */
function confirm(string $message): bool
{
    echo "{$message} (y/N): ";
    $input = strtolower(trim(fgets(STDIN)));
    return $input === 'y' || $input === 'yes';
}

/** The local watchdog owns expiry even if this terminal disconnects. */
function applyConsoleConfig(RunningConfig $candidate, ?array $original = null): bool
{
    try {
        $service = new ApplyService();
        $result = $service->apply($candidate, $original);
        if ($result['success'] && $result['requiresCountdown']) {
            showInfo($result['message']);
            echo "Keep these settings? (y/N): ";
            $input = [STDIN];
            $write = $except = null;
            $ready = stream_select($input, $write, $except, $result['timeout']);
            $answer = $ready === 1 ? strtolower(trim((string)fgets(STDIN))) : '';
            $keep = in_array($answer, ['y', 'yes'], true);
            $result = $keep ? $service->confirm($result['transaction']) : $service->cancel($result['transaction']);
            if (!$keep && $result['success']) {
                showInfo($result['message']);
                return false;
            }
        }
        if (!$result['success']) {
            showError($result['message']);
            return false;
        }
        showSuccess($result['message']);
        return true;
    } catch (Throwable $error) {
        showError($error->getMessage());
        return false;
    }
}

// The CLI shortcuts use the same interactive confirmation and rollback path.
match (array_slice($argv, 1)) {
    ['firewall', 'services'] => routerServiceMenu(),
    ['dns'] => dnsForwardingMenu(),
    default => mainMenu(),
};
