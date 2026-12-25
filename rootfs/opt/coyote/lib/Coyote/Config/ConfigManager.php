<?php

namespace Coyote\Config;

use Coyote\System\ApplyPolicy;
use Coyote\System\PrivilegedExecutor;

/**
 * Only load() explicitly replaces running state from disk. Inspection, backup
 * and restore preparation must leave all three configuration files untouched.
 */
class ConfigManager
{
    private ConfigLoader $loader;
    private ConfigWriter $writer;
    private ConfigValidator $validator;
    private ?RunningConfig $runningConfig = null;
    private string $persistentPath;
    private string $runningPath;

    public function __construct(
        ?string $persistentPath = null,
        ?string $runningPath = null,
        private ?PrivilegedExecutor $mounts = null
    ) {
        $this->persistentPath = $persistentPath ?? (defined('COYOTE_CONFIG_PATH') ? COYOTE_CONFIG_PATH : '/mnt/config');
        $this->runningPath = $runningPath ?? (defined('COYOTE_RUNNING_CONFIG') ? COYOTE_RUNNING_CONFIG : '/tmp/running-config');
        $this->loader = new ConfigLoader();
        $this->writer = new ConfigWriter();
        $this->validator = new ConfigValidator();
        // Alternate paths (e.g. an offline configuration directory) are not mount points.
        if ($this->persistentPath === '/mnt/config') {
            $this->mounts ??= new PrivilegedExecutor();
        }
    }

    public function load(): RunningConfig
    {
        $data = $this->hasPersistentConfig()
            ? $this->readPersistent()->toArray()
            : $this->getDefaults();

        $this->assertValid($data);
        $this->writer->write($this->runningPath . '/system.json', $data);
        return $this->runningConfig = new RunningConfig($data);
    }

    public function hasPersistentConfig(): bool
    {
        $file = $this->persistentPath . '/system.json';
        return file_exists($file) || is_link($file);
    }

    public function readPersistent(): RunningConfig
    {
        return new RunningConfig($this->loader->load($this->persistentPath . '/system.json'));
    }

    public function getRunningConfig(): ?RunningConfig
    {
        return $this->runningConfig;
    }

    public function loadRunning(): ?RunningConfig
    {
        $file = $this->runningPath . '/system.json';
        $this->runningConfig = null;
        if (file_exists($file)) {
            $this->runningConfig = new RunningConfig($this->loader->load($file));
        }
        return $this->runningConfig;
    }

    public function save(): bool
    {
        if ($this->validate()) {
            return false;
        }

        return $this->withWritableConfig(fn() => $this->writer->write(
            $this->persistentPath . '/system.json',
            $this->runningConfig->toArray()
        ));
    }

    public function saveRunning(): bool
    {
        return !$this->validate() && $this->writer->write(
            $this->runningPath . '/system.json',
            $this->runningConfig->toArray()
        );
    }

    public function validate(): array
    {
        if (!$this->runningConfig) {
            return ['Configuration not loaded'];
        }

        return $this->validator->validate($this->runningConfig->toArray());
    }

    private function assertValid(array $data): void
    {
        $errors = $this->validator->validate($data);
        if ($errors) {
            throw new \RuntimeException('Invalid configuration: ' . implode('; ', $errors));
        }
    }

    public function getDefaults(): array
    {
        return $this->loader->load(dirname(__DIR__, 3) . '/defaults/system.json');
    }

    private function withWritableConfig(callable $operation): mixed
    {
        if ($this->mounts && !$this->mounts->mountConfigRw()['success']) {
            throw new \RuntimeException('Cannot remount the configuration partition read-write');
        }
        try {
            return $operation();
        } finally {
            if ($this->mounts && !$this->mounts->mountConfigRo()['success']) {
                throw new \RuntimeException('Cannot restore read-only configuration mount. Check the partition immediately.');
            }
        }
    }

    private function backupPath(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name) || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Invalid backup name');
        }

        $dir = $this->persistentPath . '/backups';
        $file = $dir . '/' . $name . '.json';
        if (is_link($dir) || is_link($file)) {
            throw new \RuntimeException('Invalid backup path');
        }
        return $file;
    }

    public function listBackups(): array
    {
        $backups = [];
        $dir = $this->persistentPath . '/backups';
        if (is_link($dir) || !is_dir($dir)) {
            return [];
        }
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            if (is_link($file) || !is_file($file)) {
                continue;
            }
            try {
                $this->backupPath($name);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $backups[] = [
                'name' => $name,
                'date' => date('Y-m-d H:i:s', filemtime($file)),
                'size' => filesize($file),
            ];
        }
        usort($backups, static fn($a, $b) => strcmp($b['date'], $a['date']));
        return $backups;
    }

    public function backup(string $backupName): bool
    {
        $path = $this->backupPath($backupName);
        if (file_exists($path) || !is_file($this->persistentPath . '/system.json')) {
            return false;
        }
        $data = $this->readPersistent()->toArray();
        return $this->withWritableConfig(fn() => $this->writer->write($path, $data));
    }

    public function deleteBackup(string $backupName): bool
    {
        $path = $this->backupPath($backupName);
        return is_file($path) && $this->withWritableConfig(fn() => unlink($path));
    }

    /** Prepare a candidate only. WebAdmin and the console own Apply/Confirm. */
    public function loadBackup(string $backupName): RunningConfig
    {
        return $this->loadRestoreFile($this->backupPath($backupName));
    }

    public function loadRestoreFile(string $path): RunningConfig
    {
        $current = $this->loadRunning();
        if (!$current) {
            throw new \RuntimeException('Running configuration unavailable');
        }
        return $this->restoreCandidate($path, $current);
    }

    private function restoreCandidate(string $path, RunningConfig $current): RunningConfig
    {
        if (is_file($path) && filesize($path) > ApplyPolicy::MAX_REQUEST) {
            throw new \RuntimeException('Backup exceeds the configuration helper size limit');
        }
        $data = $this->loader->load($path);
        $this->assertValid($data);
        if (!isset($data['network']['interfaces'])) {
            throw new \RuntimeException('Backup is missing network interfaces');
        }

        // Restores cannot roll back a password rotation or import another
        // device's accounts. Credentials change only through enrollment/rotation.
        $candidate = new RunningConfig($data);
        foreach (['users', 'system.root_password_hash'] as $key) {
            if ($current->has($key)) {
                $candidate->set($key, $current->get($key));
            } else {
                $candidate->remove($key);
            }
        }
        ApplyPolicy::validateConfig($current->toArray(), $candidate->toArray(), false);
        return $candidate;
    }

    /** Consume an offline edit once, before enrollment or any network services. */
    public function recover(): bool
    {
        $pending = $this->persistentPath . '/.recovery-candidate.json';
        if (!file_exists($pending) && !is_link($pending)) {
            return false;
        }

        return $this->withWritableConfig(function () use ($pending) {
            // A failed validation, write or interrupted boot must never retry this edit.
            $rejected = $this->persistentPath . '/.recovery-rejected.json';
            if (!rename($pending, $rejected)) {
                throw new \RuntimeException('Cannot quarantine recovery configuration');
            }
            $current = $this->readPersistent();
            $candidate = $this->restoreCandidate($rejected, $current);
            $backup = $this->backupPath('pre-recovery-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3)));
            $this->writer->write($backup, $current->toArray());
            $this->writer->write($this->persistentPath . '/system.json', $candidate->toArray());
            if (!unlink($rejected)) {
                throw new \RuntimeException('Recovery installed, but cleanup failed');
            }
            return true;
        });
    }

    /** Keep system.json present so the configuration partition remains discoverable. */
    public function factoryReset(): bool
    {
        $defaults = $this->getDefaults();
        $this->assertValid($defaults);
        return $this->withWritableConfig(function () use ($defaults) {
            $pending = $this->persistentPath . '/.recovery-candidate.json';
            if ((file_exists($pending) || is_link($pending)) && !unlink($pending)) {
                throw new \RuntimeException('Cannot cancel pending recovery edit');
            }
            // Reset stops unattended CA requests. Keep the existing HTTPS identity.
            $ssl = $this->persistentPath . '/ssl';
            if (is_link($ssl) || (is_file("$ssl/acme.json") && !unlink("$ssl/acme.json"))) {
                throw new \RuntimeException('Cannot disable automatic certificate renewal');
            }
            $this->writer->write($this->persistentPath . '/system.json', $defaults);
            return $this->readPersistent()->toArray() === $defaults;
        });
    }
}
