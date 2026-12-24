<?php

namespace Coyote\System;

use Coyote\Config\ConfigManager;
use Coyote\Config\RunningConfig;

/** Read-only console status helpers. Never reload disk or print config dumps. */
final class ConsoleStatus
{
    public static function running(): RunningConfig
    {
        try {
            $running = (new ConfigManager())->loadRunning();
        } catch (\RuntimeException $e) {
            $running = null;
        }
        if (!$running) {
            fwrite(STDERR, "Running configuration unavailable\n");
            exit(1);
        }
        return $running;
    }

    public static function yesNo(?bool $value): string
    {
        return $value === null ? 'unavailable' : ($value ? 'yes' : 'no');
    }

    public static function text(string $value): string
    {
        return preg_replace('/[\x00-\x1f\x7f]/', '?', $value);
    }

    /** Print intent separately so a failed stop is distinguishable from a failed start. */
    public static function report(string $label, bool $configured, ?bool $active, string $detail = ''): bool
    {
        $state = match (true) {
            $active === null => 'unavailable',
            $configured !== $active => 'failed',
            $active => 'active',
            default => 'disabled',
        };
        echo self::text($label) . ": {$state} (configured: " . self::yesNo($configured)
            . ", active: " . self::yesNo($active) . ')'
            . ($detail !== '' ? ' ' . self::text($detail) : '') . "\n";
        return $configured === $active;
    }
}
