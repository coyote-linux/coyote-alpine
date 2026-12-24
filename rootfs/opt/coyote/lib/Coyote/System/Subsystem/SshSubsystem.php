<?php

namespace Coyote\System\Subsystem;

/** Dropbear remains managed by OpenRC. Firewall ACLs decide who can connect. */
final class SshSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'ssh';
    }

    public function getConfigKeys(): array
    {
        return ['services.ssh.port'];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return ($working['services']['ssh']['port'] ?? 22) !== ($running['services']['ssh']['port'] ?? 22);
    }

    public function requiresCountdown(): bool
    {
        return true;
    }

    public function apply(array $config, bool $boot = false): array
    {
        $port = $config['services']['ssh']['port'] ?? 22;
        $priv = $this->getPrivilegedExecutor();
        $write = $priv->writeFile('/etc/conf.d/dropbear', "DROPBEAR_PORT={$port}\n");
        if (!$write['success']) {
            return $this->failure('Cannot configure SSH port', [$write['output']]);
        }
        // At boot the firewall and watchdog must be running before Dropbear starts.
        if (!$boot) {
            $restart = $priv->rcService('dropbear', 'restart');
            if (!$restart['success']) {
                return $this->failure('Cannot restart SSH', [$restart['output']]);
            }
        }
        return $this->success("SSH configured for TCP port {$port}");
    }
}
