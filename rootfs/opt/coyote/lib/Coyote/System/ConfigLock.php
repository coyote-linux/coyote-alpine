<?php

namespace Coyote\System;

/** Serializes the web worker, console, persistence tools and recovery process. */
final class ConfigLock
{
    private static bool $held = false;

    public static function runningDir(): string
    {
        return defined('COYOTE_RUNNING_CONFIG') ? COYOTE_RUNNING_CONFIG : '/tmp/running-config';
    }

    public static function stateFile(): string
    {
        return self::runningDir() . '/apply-state.json';
    }

    public static function pending(): bool
    {
        clearstatcache(true, self::stateFile());
        return is_file(self::stateFile());
    }

    public static function run(callable $operation): mixed
    {
        if (self::$held) {
            return $operation();
        }

        // The lock must survive atomic replacements of the state and config files.
        $path = self::runningDir() . '/config.lock';
        $lock = fopen($path, 'ce');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot acquire the configuration lock');
        }
        self::$held = true;
        try {
            clearstatcache();
            return $operation();
        } finally {
            self::$held = false;
            fclose($lock);
        }
    }
}
