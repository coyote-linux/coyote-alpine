<?php

namespace Coyote\WebAdmin\Service;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;
use Coyote\Config\RunningConfig;
use Coyote\System\ApplyPolicy;
use Coyote\System\ConfigLock;
use Coyote\System\Subsystem\SubsystemManager;
use Throwable;

/**
 * All writers share one lock. While locked, an interrupted apply leaves a
 * journal that the supervised watchdog can recover as soon as the lock drops.
 * The deadline uses monotonic time so NTP cannot extend the confirmation window.
 */
class ApplyService
{
    private const TIMEOUT = 60;
    private const LAST_TIMEOUT = '/last-apply-timeout.json';

    public function __construct(
        private ConfigService $config = new ConfigService(),
        private SubsystemManager $manager = new SubsystemManager(),
    ) {
    }

    private function journal(array $state): void
    {
        (new ConfigWriter())->write(ConfigLock::stateFile(), $state);
    }

    private function state(): ?array
    {
        return ConfigLock::pending() ? (new ConfigLoader())->load(ConfigLock::stateFile()) : null;
    }

    private function remaining(array $state): int
    {
        return max(0, (int)ceil(($state['deadline'] - hrtime(true)) / 1e9));
    }

    private function result(bool $success, string $message, ?array $pending = null): array
    {
        if (!$success) {
            syslog(LOG_ERR, 'Configuration: ' . $message);
        }
        return [
            'success' => $success, 'message' => $message,
            'timeout' => $pending ? $this->remaining($pending) : 0,
            'requiresCountdown' => $pending !== null,
            'transaction' => $pending['id'] ?? null,
        ];
    }

    /** Console callers supply their own draft and cannot silently replace a web draft. */
    public function apply(?RunningConfig $console = null, ?array $original = null): array
    {
        return ConfigLock::run(function () use ($console, $original) {
            if (ConfigLock::pending()) {
                return $this->result(false, 'Confirm or cancel the pending configuration first.');
            }
            if ($console && $this->config->hasUncommittedChanges()) {
                return $this->result(false, 'Apply or discard the WebAdmin draft before editing from the console.');
            }

            $previous = $this->config->getRunningConfig()->toArray();
            if ($original !== null && $previous !== $original) {
                return $this->result(false, 'Configuration changed while editing. Reload the settings and try again.');
            }
            $candidate = ($console ?? $this->config->getWorkingConfig())->toArray();
            $errors = (new ConfigValidator())->validate($candidate);
            if ($errors) {
                return $this->result(false, implode(', ', $errors));
            }
            try {
                ApplyPolicy::validateConfig($previous, $candidate, false);
                $this->manager->preflight($candidate, $previous);
            } catch (Throwable $error) {
                return $this->result(false, $error->getMessage());
            }
            if (!$this->manager->getChangedSubsystems($candidate, $previous)) {
                return $this->result(false, 'No applicable changes detected.');
            }
            $heartbeat = ConfigLock::runningDir() . '/watchdog';
            if (!is_file($heartbeat) || abs(time() - filemtime($heartbeat)) > 5) {
                return $this->result(false, 'Configuration recovery service unavailable. No changes applied.');
            }

            $state = [
                'id' => bin2hex(random_bytes(16)), 'phase' => 'applying',
                'previous' => $previous, 'candidate' => $candidate,
                'console' => $console !== null, 'deadline' => 0,
            ];
            // Store the exact pair before the first possible live side effect.
            $this->journal($state);
            try {
                $result = $this->manager->applyChanges($candidate, $previous);
                if (!$result['success']) {
                    return $this->failedApply($state, $result['message']);
                }
                if ($result['requiresCountdown']) {
                    $state['phase'] = 'pending';
                    $state['deadline'] = hrtime(true) + self::TIMEOUT * 1_000_000_000;
                    $this->journal($state);
                    return $this->result(true, $result['message'] . '. Confirm within 60 seconds.', $state);
                }
            } catch (Throwable $error) {
                return $this->failedApply($state, $error->getMessage());
            }
            // A post-rename cleanup failure must leave "saving" for recovery,
            // never roll back live state after the new disk file was committed.
            return $this->commit($state);
        });
    }

    public function confirm(string $id): array
    {
        return ConfigLock::run(function () use ($id) {
            $state = $this->state();
            if (!$state || $state['phase'] !== 'pending' || !hash_equals($state['id'], $id)) {
                return $this->result(false, 'This configuration is no longer awaiting confirmation.');
            }
            if (!$this->remaining($state)) {
                return $this->failedApply($state, 'Confirmation expired.', true);
            }
            if ((!$state['console'] && $this->config->getWorkingConfig()->toArray() !== $state['candidate'])
                || $this->config->getRunningConfig()->toArray() !== $state['previous']) {
                return $this->failedApply($state, 'Configuration changed during confirmation.');
            }
            return $this->commit($state);
        });
    }

    private function commit(array $state): array
    {
        $state['phase'] = 'saving';
        $this->journal($state);
        try {
            if (!$this->config->persist($state['candidate'])) {
                throw new \RuntimeException($this->config->getLastError());
            }
        } catch (Throwable $error) {
            // A failed read-only remount can follow a successful disk rename.
            if ($this->config->savedConfig() === $state['candidate']) {
                $this->finish($state, true);
                return $this->result(false, 'Configuration saved with a storage error. ' . $error->getMessage());
            }
            return $this->failedApply($state, $error->getMessage());
        }
        $this->finish($state, true);
        return $this->result(true, 'Configuration applied and saved.');
    }

    public function cancel(string $id): array
    {
        return ConfigLock::run(function () use ($id) {
            $state = $this->state();
            if (!$state || $state['phase'] !== 'pending' || !hash_equals($state['id'], $id)) {
                return $this->result(false, 'No matching configuration to cancel.');
            }
            return $this->restore($state, true);
        });
    }

    /** Called by the watchdog even when no user can reach the management UI. */
    public function recover(): void
    {
        ConfigLock::run(function () {
            $state = $this->state();
            if (!$state || ($state['phase'] === 'pending' && $this->remaining($state) > 0)) {
                return;
            }
            if ($state['phase'] === 'saving' && $this->config->savedConfig() === $state['candidate']) {
                $this->config->setRunning($state['candidate']);
                $this->finish($state, true);
                return;
            }
            if (($state['retry_at'] ?? 0) <= hrtime(true)) {
                if ($state['phase'] === 'pending') {
                    // Keep the cause if restoration fails and needs a retry.
                    $state['expired'] = true;
                }
                $result = $this->restore($state, $state['discard'] ?? true);
                if ($result['success'] && !empty($state['expired'])) {
                    // Publish only the ID, after the rollback has completed.
                    // A notification failure must never restart recovery.
                    try {
                        (new ConfigWriter())->write(ConfigLock::runningDir() . self::LAST_TIMEOUT, ['id' => $state['id']]);
                    } catch (Throwable $error) {
                        syslog(LOG_WARNING, 'Could not record configuration timeout: ' . $error->getMessage());
                    }
                }
            }
        });
    }

    public static function rolledBackOnTimeout(string $transaction): bool
    {
        $path = ConfigLock::runningDir() . self::LAST_TIMEOUT;
        if (!is_file($path)) {
            return false;
        }
        try {
            return ((new ConfigLoader())->load($path)['id'] ?? null) === $transaction;
        } catch (Throwable $error) {
            syslog(LOG_WARNING, 'Could not read configuration timeout: ' . $error->getMessage());
            return false;
        }
    }

    private function failedApply(array $state, string $reason, bool $discard = false): array
    {
        $rollback = $this->restore($state, $discard);
        return $this->result(false, $reason . ' ' . $rollback['message']);
    }

    private function restore(array $state, bool $discard): array
    {
        try {
            // Reconcile only the affected subsystems, including the one that
            // failed. An unrelated disabled service must not prevent recovery.
            $result = $this->manager->applyChanges($state['previous'], $state['candidate'], true);
            $this->config->setRunning($state['previous']);
            if (!$result['success']) {
                throw new \RuntimeException($result['message']);
            }
            $this->finish($state, $discard);
            return $this->result(true, 'Previous configuration restored.');
        } catch (Throwable $error) {
            $state['phase'] = 'recovery';
            $state['discard'] = $discard;
            $state['retry_at'] = hrtime(true) + 10_000_000_000;
            $this->journal($state);
            return $this->result(false, 'Rollback failed. Recovery will retry. ' . $error->getMessage());
        }
    }

    private function finish(array $state, bool $discard): void
    {
        if ($discard && !$state['console']) {
            $this->config->clearDraft($state['candidate']);
        }
        if (!unlink(ConfigLock::stateFile())) {
            throw new \RuntimeException('Could not clear configuration transaction');
        }
    }

    public function hasPendingApply(): bool
    {
        return ConfigLock::pending();
    }

    public function getStatus(): array
    {
        return ConfigLock::run(function () {
            $state = $this->state();
            $changes = $this->config->hasUncommittedChanges();
            return [
                'pending' => $state !== null,
                'recovering' => $state && $state['phase'] !== 'pending',
                'transaction' => $state['id'] ?? null,
                'remaining' => $state ? $this->remaining($state) : 0,
                'hasChanges' => $changes,
                'requiresCountdown' => $state || ($changes && $this->manager->requiresCountdown(
                    $this->config->getWorkingConfig()->toArray(), $this->config->getRunningConfig()->toArray()
                )),
            ];
        });
    }
}
