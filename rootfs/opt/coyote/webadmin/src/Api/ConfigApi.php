<?php

namespace Coyote\WebAdmin\Api;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\System\ConfigLock;
use Coyote\WebAdmin\Service\ApplyService;
use Coyote\WebAdmin\Service\ConfigService;

/** The API edits only these fields in the shared WebAdmin draft. */
class ConfigApi extends BaseApi
{
    private const TRANSACTION_ID = '/\A[a-f0-9]{32}\z/';
    private const SETTINGS = ['hostname', 'domain', 'timezone', 'nameservers'];

    public function __construct(private ConfigService $configService = new ConfigService())
    {
    }

    /** Keep reads, scope checks and the corresponding service operation atomic. */
    private function locked(callable $operation): void
    {
        try {
            ConfigLock::run($operation);
        } catch (\Throwable $error) {
            error_log('API configuration operation failed: ' . $error->getMessage());
            $this->error('Configuration operation failed', 500);
        }
    }

    private function settings(array $config): array
    {
        return array_intersect_key($config['system'], array_flip(self::SETTINGS));
    }

    private function validSettings(array $settings): bool
    {
        // ConfigValidator checks hostnames, timezones and lists of IP addresses.
        if ((new ConfigValidator())->validate(['system' => $settings])) {
            return false;
        }
        if (!array_key_exists('domain', $settings)) {
            return true;
        }
        $domain = $settings['domain'];
        return is_string($domain) && ($domain === '' || (!str_ends_with($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false));
    }

    private function safeStatus(): array
    {
        $status = (new ApplyService($this->configService))->getStatus();
        if ($status['pending'] && !$this->supportedTransaction()) {
            $status['transaction'] = null;
        }
        return array_intersect_key($status, array_flip([
            'pending', 'recovering', 'transaction', 'remaining', 'hasChanges', 'requiresCountdown',
        ]));
    }

    public function get(array $params = []): void
    {
        $this->locked(function () {
            $settings = $this->settings($this->configService->getWorkingConfig()->toArray());
            if (!$this->validSettings($settings)) {
                $this->error('Invalid system settings', 409);
                return;
            }
            $this->json(['config' => ['system' => $settings], 'status' => $this->safeStatus()]);
        });
    }

    public function status(array $params = []): void
    {
        $this->locked(fn() => $this->json($this->safeStatus()));
    }

    public function update(array $params = []): void
    {
        $data = $this->getJsonBody();
        if ($data === null) {
            return;
        }
        if (array_keys($data) !== ['system'] || !$data['system'] instanceof \stdClass) {
            $this->error('Expected only a system object');
            return;
        }
        $settings = (array)$data['system'];
        if (!$settings || array_diff(array_keys($settings), self::SETTINGS)) {
            $this->error('Invalid or unsupported system settings');
            return;
        }

        $this->locked(function () use ($settings) {
            if (ConfigLock::pending()) {
                $this->error('An apply is in progress', 409);
                return;
            }
            $config = $this->configService->getWorkingConfig();
            if (!$this->validSettings($settings + $this->settings($config->toArray()))) {
                $this->error('Invalid system settings');
                return;
            }
            foreach ($settings as $key => $value) {
                $config->set('system.' . $key, $value);
            }
            if ((new ConfigValidator())->validate($config->toArray())) {
                $this->error('Invalid configuration draft', 409);
                return;
            }
            if (!$this->configService->saveWorkingConfig($config)) {
                $this->error('Cannot update this draft', 409);
                return;
            }
            $this->success('Draft updated. Call /api/config/apply to apply changes.');
        });
    }

    /** Never activate unrelated edits made through WebAdmin or the console. */
    private function supportedChange(array $previous, array $candidate): bool
    {
        $settings = $this->settings($candidate);
        if (!$this->validSettings($settings)) {
            return false;
        }
        foreach (self::SETTINGS as $key) {
            unset($previous['system'][$key], $candidate['system'][$key]);
        }
        return $previous === $candidate;
    }

    public function apply(array $params = []): void
    {
        $data = $this->getJsonBody(true);
        if ($data === null) {
            return;
        }
        if ($data) {
            $this->error('Apply does not accept settings');
            return;
        }
        $this->locked(function () {
            if (ConfigLock::pending() || !$this->supportedChange(
                $this->configService->getRunningConfig()->toArray(),
                $this->configService->getWorkingConfig()->toArray()
            )) {
                $this->error('Review the pending configuration in WebAdmin', 409);
                return;
            }
            $this->sendResult((new ApplyService($this->configService))->apply());
        });
    }

    public function confirm(array $params = []): void
    {
        $this->finishTransaction(true);
    }

    public function rollback(array $params = []): void
    {
        $this->finishTransaction(false);
    }

    /** Only expose or act on a trial within the API's editing scope. */
    private function supportedTransaction(): bool
    {
        $state = (new ConfigLoader())->load(ConfigLock::stateFile());
        return ($state['console'] ?? null) === false && ($state['phase'] ?? null) === 'pending'
            && is_string($state['id'] ?? null) && preg_match(self::TRANSACTION_ID, $state['id'])
            && $this->supportedChange($state['previous'], $state['candidate']);
    }

    private function finishTransaction(bool $confirm): void
    {
        $data = $this->getJsonBody();
        if ($data === null) {
            return;
        }
        $id = $data['transaction'] ?? null;
        if (count($data) !== 1 || !is_string($id) || !preg_match(self::TRANSACTION_ID, $id)) {
            $this->error('A transaction ID is required');
            return;
        }
        $this->locked(function () use ($confirm, $id) {
            if (!ConfigLock::pending()) {
                $this->error('No pending transaction', 409);
                return;
            }
            if (!$this->supportedTransaction()) {
                $this->error('Handle this transaction in WebAdmin or the console', 409);
                return;
            }
            $service = new ApplyService($this->configService);
            $this->sendResult($confirm ? $service->confirm($id) : $service->cancel($id));
        });
    }

    private function sendResult(array $result): void
    {
        if (!$result['success']) {
            // Service diagnostics may include configuration values or helper output.
            $this->error('Configuration operation failed. Check WebAdmin for details.', 409);
            return;
        }
        $this->json(array_intersect_key($result, array_flip([
            'success', 'timeout', 'requiresCountdown', 'transaction',
        ])));
    }
}
