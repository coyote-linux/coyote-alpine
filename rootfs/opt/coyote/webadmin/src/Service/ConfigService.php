<?php

namespace Coyote\WebAdmin\Service;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigWriter;
use Coyote\Config\RunningConfig;
use Coyote\System\PrivilegedExecutor;

/**
 * Service for managing configuration in the web admin.
 *
 * Manages three configuration states:
 * - working-config: Uncommitted changes made in the web admin
 * - running-config: Configuration currently applied to the system
 * - persistent: Configuration saved to /mnt/config (survives reboot)
 *
 * Flow:
 * 1. User makes changes → written to working-config
 * 2. User applies changes → working-config applied to system, 60-second countdown starts
 * 3. User confirms → working-config copied to running-config, then saved to persistent
 * 4. Timeout without confirm → running-config reapplied (rollback)
 */
class ConfigService
{
    /** @var string Path to working configuration (uncommitted changes) */
    private const WORKING_CONFIG_DIR = '/tmp/working-config';

    /** @var string Path to running configuration (currently applied) */
    private const RUNNING_CONFIG_DIR = '/tmp/running-config';

    /** @var string Path to persistent configuration */
    private const PERSISTENT_CONFIG_DIR = '/mnt/config';

    /** @var string Config filename */
    private const CONFIG_FILE = 'system.json';

    /** @var ConfigLoader */
    private ConfigLoader $loader;

    /** @var ConfigWriter */
    private ConfigWriter $writer;

    /** @var PrivilegedExecutor */
    private PrivilegedExecutor $executor;

    /** @var string Last persistence or privileged operation error */
    private string $lastError = '';

    /**
     * Create a new ConfigService instance.
     */
    public function __construct()
    {
        $this->loader = new ConfigLoader();
        $this->writer = new ConfigWriter();
        $this->executor = new PrivilegedExecutor();
    }

    /**
     * Get the working configuration.
     *
     * Returns the working config if it exists, otherwise falls back to running config.
     *
     * @return RunningConfig
     */
    public function getWorkingConfig(): RunningConfig
    {
        $workingFile = self::WORKING_CONFIG_DIR . '/' . self::CONFIG_FILE;
        $runningFile = self::RUNNING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (file_exists($workingFile)) {
            return new RunningConfig($this->loader->load($workingFile));
        }

        if (file_exists($runningFile)) {
            return new RunningConfig($this->loader->load($runningFile));
        }

        // Fall back to persistent or defaults
        return $this->getRunningConfig();
    }

    /**
     * Get the running configuration (currently applied to system).
     *
     * @return RunningConfig
     */
    public function getRunningConfig(): RunningConfig
    {
        $runningFile = self::RUNNING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (file_exists($runningFile)) {
            return new RunningConfig($this->loader->load($runningFile));
        }

        // Fall back to persistent
        $persistentFile = self::PERSISTENT_CONFIG_DIR . '/' . self::CONFIG_FILE;
        if (file_exists($persistentFile)) {
            return new RunningConfig($this->loader->load($persistentFile));
        }

        // Return defaults
        return new RunningConfig($this->getDefaults());
    }

    /**
     * Save changes to the working configuration.
     *
     * This does NOT apply the changes to the system - use ApplyService for that.
     *
     * @param RunningConfig $config The configuration to save
     * @return bool True if saved successfully
     */
    public function saveWorkingConfig(RunningConfig $config): bool
    {
        $this->ensureDirectory(self::WORKING_CONFIG_DIR);
        return $this->writer->write(
            self::WORKING_CONFIG_DIR . '/' . self::CONFIG_FILE,
            $config->toArray()
        );
    }

    /**
     * Check if there are uncommitted changes in the working config.
     *
     * @return bool True if working config differs from running config
     */
    public function hasUncommittedChanges(): bool
    {
        $workingFile = self::WORKING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (!file_exists($workingFile)) {
            return false;
        }

        $runningFile = self::RUNNING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (!file_exists($runningFile)) {
            return true;
        }

        // Compare the two files
        $working = $this->loader->load($workingFile);
        $running = $this->loader->load($runningFile);

        return $working !== $running;
    }

    /**
     * Discard uncommitted changes in the working config.
     *
     * @return bool True if discarded successfully
     */
    public function discardWorkingConfig(): bool
    {
        $workingFile = self::WORKING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (file_exists($workingFile)) {
            return unlink($workingFile);
        }

        return true;
    }

    /**
     * Copy working config to running config.
     *
     * Called after configuration is successfully applied.
     *
     * @return bool True if copied successfully
     */
    public function promoteWorkingToRunning(): bool
    {
        $workingFile = self::WORKING_CONFIG_DIR . '/' . self::CONFIG_FILE;
        $runningFile = self::RUNNING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (!file_exists($workingFile)) {
            return false;
        }

        $this->ensureDirectory(self::RUNNING_CONFIG_DIR);
        return copy($workingFile, $runningFile);
    }

    /**
     * Save running config to persistent storage.
     *
     * Called after user confirms the applied configuration.
     *
     * @return bool True if saved successfully
     */
    public function saveRunningToPersistent(): bool
    {
        $this->lastError = '';
        $runningFile = self::RUNNING_CONFIG_DIR . '/' . self::CONFIG_FILE;

        if (!file_exists($runningFile)) {
            return $this->fail('Running configuration file does not exist');
        }

        try {
            $this->loader->load($runningFile);
        } catch (\Throwable $e) {
            return $this->fail('Running configuration is invalid: ' . $e->getMessage());
        }

        // Remount config partition read-write
        if (!$this->remountConfig(true)) {
            return false;
        }

        try {
            $writeResult = $this->executor->writeSystemConfig($runningFile);
            $result = $writeResult['success'];

            if (!$result) {
                $message = trim($writeResult['output']);
                $this->lastError = $message !== ''
                    ? $message
                    : 'Persistent configuration helper failed';
            }
        } finally {
            // Always remount read-only
            $this->remountConfig(false, false);
        }

        // Clear the working config after successful save
        if ($result) {
            $this->discardWorkingConfig();
        }

        return $result;
    }

    /**
     * Get the last save or privileged operation error.
     *
     * @return string Last error message, or an empty string if no error was recorded
     */
    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * Get default configuration values.
     *
     * @return array
     */
    public function getDefaults(): array
    {
        $defaultsFile = '/opt/coyote/defaults/system.json';

        if (file_exists($defaultsFile)) {
            return $this->loader->load($defaultsFile);
        }

        return [
            'system' => [
                'hostname' => 'coyote',
                'nameservers' => ['1.1.1.1'],
                'timezone' => 'UTC',
            ],
            'network' => [
                'interfaces' => [],
                'routes' => [],
            ],
            'services' => [],
            'addons' => [],
        ];
    }

    /**
     * Ensure a directory exists with proper permissions.
     *
     * @param string $dir Directory path
     * @return void
     */
    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
            // Set ownership for web server access
            @chown($dir, 'lighttpd');
            @chgrp($dir, 'lighttpd');
        }
    }

    /**
     * Remount the config partition.
     *
     * @param bool $writable True for read-write, false for read-only
     * @param bool $recordError True to store the helper error in lastError
     * @return bool True if successful
     */
    private function remountConfig(bool $writable, bool $recordError = true): bool
    {
        $result = $writable
            ? $this->executor->mountConfigRw()
            : $this->executor->mountConfigRo();

        if (!$result['success'] && $recordError) {
            $mode = $writable ? 'read-write' : 'read-only';
            $message = trim($result['output']);
            $this->lastError = $message !== ''
                ? "Failed to remount /mnt/config {$mode}: {$message}"
                : "Failed to remount /mnt/config {$mode}";
        }

        return $result['success'];
    }

    /**
     * Record an operation failure and return false.
     *
     * @param string $message Error message
     * @return bool Always false
     */
    private function fail(string $message): bool
    {
        $this->lastError = $message;
        return false;
    }
}
