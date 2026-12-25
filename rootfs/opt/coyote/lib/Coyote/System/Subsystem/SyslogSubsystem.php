<?php

namespace Coyote\System\Subsystem;

use Coyote\Config\ConfigValidator;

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
        $syslog = $config['services']['syslog'] ?? [];
        if (!ConfigValidator::validSyslog($syslog)) {
            return $this->failure('Invalid remote syslog settings');
        }

        $settings = "SYSLOGD_OPTS=\"-L\"\n";
        if ($syslog['remote_enabled'] ?? false) {
            $host = $syslog['remote_host'];
            $port = $syslog['remote_port'] ?? 514;
            if (($syslog['remote_protocol'] ?? 'udp') === 'tcp') {
                $settings = "SYSLOG_TCP_HOST=\"{$host}\"\nSYSLOG_TCP_PORT=\"{$port}\"\n";
            } else {
                $target = str_contains($host, ':') ? "[{$host}]" : $host;
                $settings = "SYSLOGD_OPTS=\"-L -R {$target}:{$port}\"\n";
            }
        }
        $priv = $this->getPrivilegedExecutor();
        $write = $priv->writeFile('/etc/conf.d/syslog', $settings);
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
