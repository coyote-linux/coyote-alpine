<?php

namespace Coyote\System\Subsystem;

use RuntimeException;

class VpnSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'vpn';
    }

    public function requiresCountdown(): bool
    {
        return true;
    }

    public function getConfigKeys(): array
    {
        return ['vpn'];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return $this->valuesChanged($working, $running, $this->getConfigKeys());
    }

    public function preflight(array $config): void
    {
        $this->executeVpn('vpn-check', $config);
    }

    private function executeVpn(string $operation, array $config): void
    {
        $result = $this->getPrivilegedExecutor()->execute(
            $operation, [], json_encode($config['vpn'] ?? [], JSON_THROW_ON_ERROR)
        );
        if (!$result['success']) {
            throw new RuntimeException($result['output'] ?: 'VPN helper failed');
        }
    }

    public function apply(array $config): array
    {
        try {
            $this->executeVpn('vpn-apply', $config);
            return $this->success('VPN configuration applied');
        } catch (\Throwable $e) {
            return $this->failure('Failed to apply VPN configuration', [$e->getMessage()]);
        }
    }
}
