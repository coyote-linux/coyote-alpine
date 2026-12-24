<?php

namespace Coyote\WebAdmin\Service;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;
use Coyote\Config\RunningConfig;
use Coyote\System\ConfigLock;
use Coyote\System\PrivilegedExecutor;

/** Working drafts, running state and persistent configuration are distinct. */
class ConfigService
{
    private ConfigLoader $loader;
    private ConfigWriter $writer;
    private string $running;
    private string $working;
    private string $persistent;
    private string $lastError = '';

    public function __construct(private PrivilegedExecutor $executor = new PrivilegedExecutor())
    {
        $this->loader = new ConfigLoader();
        $this->writer = new ConfigWriter();
        $this->running = ConfigLock::runningDir() . '/system.json';
        $this->working = (defined('COYOTE_WORKING_CONFIG') ? COYOTE_WORKING_CONFIG : '/tmp/working-config') . '/system.json';
        $this->persistent = (defined('COYOTE_CONFIG_PATH') ? COYOTE_CONFIG_PATH : '/mnt/config') . '/system.json';
    }

    public function getWorkingConfig(): RunningConfig
    {
        return is_file($this->working)
            ? new RunningConfig($this->loader->load($this->working))
            : $this->getRunningConfig();
    }

    public function getRunningConfig(): RunningConfig
    {
        $file = is_file($this->running) ? $this->running : $this->persistent;
        return new RunningConfig(is_file($file) ? $this->loader->load($file) : $this->getDefaults());
    }

    public function getDefaults(): array
    {
        return $this->loader->load(dirname(__DIR__, 3) . '/defaults/system.json');
    }

    public function savedConfig(): array
    {
        return $this->loader->load($this->persistent);
    }

    public function saveWorkingConfig(RunningConfig $config): bool
    {
        return ConfigLock::run(function () use ($config) {
            if (ConfigLock::pending()) {
                return $this->fail('Confirm or cancel the pending configuration before editing.');
            }
            $running = $this->getRunningConfig();
            foreach (['users', 'system.root_password_hash'] as $key) {
                if ($config->get($key) !== $running->get($key)) {
                    return $this->fail('Account changes require the password controls.');
                }
            }
            return $this->writer->write($this->working, $config->toArray());
        });
    }

    public function hasUncommittedChanges(): bool
    {
        return is_file($this->working)
            && $this->getWorkingConfig()->toArray() !== $this->getRunningConfig()->toArray();
    }

    public function discardWorkingConfig(): bool
    {
        return ConfigLock::run(fn() => !ConfigLock::pending()
            && (!is_file($this->working) || unlink($this->working)));
    }

    /** Only remove the exact draft used by a completed transaction. */
    public function clearDraft(array $candidate): void
    {
        if (is_file($this->working) && $this->loader->load($this->working) === $candidate
            && !unlink($this->working)) {
            throw new \RuntimeException('Cannot clear applied draft');
        }
    }

    public function setRunning(array $config): void
    {
        $this->writer->write($this->running, $config);
    }

    /** Called under ConfigLock by ApplyService, after the candidate was applied. */
    public function persist(array $candidate): bool
    {
        $this->setRunning($candidate);
        return $this->persistFile($this->running, false);
    }

    /**
     * Update the accounts in each copy independently. Never promote a network
     * draft or a runtime-only change as a side effect of a password change.
     */
    public function saveUserCredentials(array $users, ?array $expectedUsers = null): bool
    {
        return ConfigLock::run(function () use ($users, $expectedUsers) {
            if (ConfigLock::pending()) {
                return $this->fail('Confirm or cancel the pending configuration first.');
            }
            $saved = $this->savedConfig();
            $running = $this->getRunningConfig()->toArray();
            if (($saved['users'] ?? []) !== ($running['users'] ?? [])
                || ($expectedUsers !== null && ($running['users'] ?? []) !== $expectedUsers)) {
                return $this->fail('The account changed. Sign in again.');
            }
            $saved['users'] = $users;
            $path = ConfigLock::runningDir() . '/credentials.json';
            try {
                $this->writer->write($path, $saved);
                if (!$this->persistFile($path, true) && $this->savedConfig() !== $saved) {
                    return false;
                }
                $running['users'] = $users;
                $this->setRunning($running);
                if (is_file($this->working)) {
                    $draft = $this->loader->load($this->working);
                    $draft['users'] = $users;
                    $this->writer->write($this->working, $draft);
                }
                return $this->lastError === '';
            } finally {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        });
    }

    private function persistFile(string $file, bool $credentialsOnly): bool
    {
        $this->lastError = '';
        $errors = (new ConfigValidator())->validate($this->loader->load($file));
        if ($errors) {
            return $this->fail(implode(', ', $errors));
        }
        if (!$this->executor->mountConfigRw()['success']) {
            return $this->fail('Cannot remount configuration storage read-write');
        }
        try {
            $result = $this->executor->writeSystemConfig($file, $credentialsOnly);
            if (!$result['success']) {
                $this->fail($result['output'] ?: 'Persistent configuration write failed');
            }
        } finally {
            if (!$this->executor->mountConfigRo()['success']) {
                $this->fail('Cannot return configuration storage to read-only mode');
            }
        }
        return $this->lastError === '';
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    private function fail(string $message): bool
    {
        $this->lastError = $message;
        return false;
    }
}
