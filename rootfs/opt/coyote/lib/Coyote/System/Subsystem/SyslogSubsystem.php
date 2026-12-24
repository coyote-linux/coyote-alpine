<?php

namespace Coyote\System\Subsystem;

class SyslogSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'syslog';
    }

    public function requiresCountdown(): bool
    {
        return false;
    }

    public function getConfigKeys(): array
    {
        return [
            'services.syslog',
        ];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return $this->valuesChanged($working, $running, $this->getConfigKeys());
    }

    public function apply(array $config): array
    {
        $priv = $this->getPrivilegedExecutor();
        $syslog = $config['services']['syslog'] ?? [];
        $opts = '-L';
        if ($syslog['remote_enabled'] ?? false) {
            $host = $syslog['remote_host'] ?? '';
            $port = $syslog['remote_port'] ?? 514;
            if (($syslog['remote_protocol'] ?? 'udp') !== 'udp'
                || !\Coyote\Config\ConfigValidator::validServer($host)
                || !is_int($port) || $port < 1 || $port > 65535) {
                return $this->failure('Remote syslog requires a valid host and UDP port');
            }
            if (str_contains($host, ':')) {
                $host = "[{$host}]";
            }
            $opts .= " -R {$host}:{$port}";
        }
        $write = $priv->writeFile('/etc/conf.d/syslog', "SYSLOGD_OPTS=\"{$opts}\"\n");
        if (!$write['success']) {
            return $this->failure('Failed to write syslog configuration', [$write['output']]);
        }
        $restart = $priv->rcService('syslog', 'restart');
        if (!$restart['success'] || !$priv->rcService('syslog', 'status')['success']) {
            return $this->failure('Failed to restart syslog', [$restart['output']]);
        }
        return $this->success('System logging configured');
    }
}
