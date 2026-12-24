<?php

namespace Coyote\System\Subsystem;

/**
 * NTP time synchronization subsystem.
 *
 * Handles:
 * - NTP server configuration
 * - busybox ntpd service management
 * - /etc/conf.d/ntpd configuration
 */
class NtpSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'ntp';
    }

    public function requiresCountdown(): bool
    {
        // Changing NTP servers cannot cause loss of remote access
        return false;
    }

    public function getConfigKeys(): array
    {
        return [
            'services.ntp',
            'system.timeserver',
        ];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return $this->valuesChanged($working, $running, $this->getConfigKeys());
    }

    public function apply(array $config): array
    {
        $priv = $this->getPrivilegedExecutor();
        $ntp = $config['services']['ntp'] ?? [];
        $status = $priv->rcService('ntpd', 'status');
        if (!in_array($status['code'], [0, 3, 32], true)) {
            return $this->failure('Cannot read NTP status', [$status['output']]);
        }
        if (!($ntp['enabled'] ?? true)) {
            if ($status['code'] !== 3 && !$priv->rcService('ntpd', 'stop')['success']) {
                return $this->failure('Failed to stop ntpd');
            }
            return $this->success('NTP service disabled');
        }

        $servers = $ntp['servers'] ?? [];
        if (!$servers) {
            $servers = [($config['system']['timeserver'] ?? '') ?: 'pool.ntp.org'];
        }
        $opts = '-N -p ' . implode(' -p ', $servers);
        $write = $priv->writeFile('/etc/conf.d/ntpd', "NTPD_OPTS=\"{$opts}\"\n");
        if (!$write['success']) {
            return $this->failure('Cannot write NTP configuration', [$write['output']]);
        }
        $action = $status['code'] === 3 ? 'start' : 'restart';
        $result = $priv->rcService('ntpd', $action);
        if (!$result['success'] || !$priv->rcService('ntpd', 'status')['success']) {
            return $this->failure("Failed to {$action} ntpd", [$result['output']]);
        }
        return $this->success('NTP servers configured');
    }
}
