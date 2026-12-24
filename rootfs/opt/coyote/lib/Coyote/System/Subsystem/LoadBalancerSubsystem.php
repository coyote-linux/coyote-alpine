<?php

namespace Coyote\System\Subsystem;

use RuntimeException;

final class LoadBalancerSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'loadbalancer';
    }

    public function getConfigKeys(): array
    {
        return ['loadbalancer'];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return $this->valuesChanged($working, $running, $this->getConfigKeys());
    }

    public function requiresCountdown(): bool
    {
        return false;
    }

    public function preflight(array $config): void
    {
        $this->submit('haproxy-check', $config);
    }

    public function apply(array $config): array
    {
        try {
            $this->submit('haproxy-apply', $config);
            return $this->success(($config['loadbalancer']['enabled'] ?? false) ? 'HAProxy active' : 'HAProxy disabled');
        } catch (\Throwable $e) {
            return $this->failure('HAProxy activation failed', [$e->getMessage()]);
        }
    }

    private function submit(string $operation, array $config): void
    {
        $section = array_key_exists('loadbalancer', $config) ? $config['loadbalancer'] : [];
        if (!is_array($section)) {
            throw new RuntimeException('Invalid load balancer configuration');
        }
        $result = $this->getPrivilegedExecutor()->execute($operation, [], json_encode($section, JSON_THROW_ON_ERROR));
        if (!$result['success']) {
            throw new RuntimeException($result['output'] ?: 'HAProxy operation failed');
        }
    }
}
