<?php

namespace Coyote\System;

use Coyote\Config\ConfigManager;
use Coyote\Config\RunningConfig;
use Coyote\LoadBalancer\HaproxyActivation;
use Coyote\Vpn\VpnActivation;

/**
 * System service management using OpenRC.
 */
class Services
{
    /** An installed init script alone does not enable an optional component. */
    public static function includedInBuild(string $service): bool
    {
        return match (true) {
            $service === 'haproxy' => HaproxyActivation::available(),
            $service === 'strongswan' => VpnActivation::available('ipsec'),
            str_starts_with($service, 'openvpn.') || $service === 'openvpn' => VpnActivation::available('openvpn'),
            default => true,
        };
    }

    /**
     * Start a service.
     *
     * @param string $service Service name
     * @return bool True if successful
     */
    public function start(string $service): bool
    {
        return $this->control($service, 'start');
    }

    /**
     * Stop a service.
     *
     * @param string $service Service name
     * @return bool True if successful
     */
    public function stop(string $service): bool
    {
        return $this->control($service, 'stop');
    }

    /**
     * Restart a service.
     *
     * @param string $service Service name
     * @return bool True if successful
     */
    public function restart(string $service): bool
    {
        return $this->control($service, 'restart');
    }

    /**
     * Reload a service configuration.
     *
     * @param string $service Service name
     * @return bool True if successful
     */
    public function reload(string $service): bool
    {
        return $this->control($service, 'reload');
    }

    /**
     * Get service status.
     *
     * @param string $service Service name
     * @return array Status information
     */
    public function status(string $service): array
    {
        exec("rc-service " . escapeshellarg($service) . " status 2>&1", $output, $returnCode);

        return [
            'service' => $service,
            'running' => $returnCode === 0,
            'output' => implode("\n", $output),
        ];
    }

    /**
     * Check if a service is running.
     *
     * @param string $service Service name
     * @return bool True if running
     */
    public function isRunning(string $service): bool
    {
        if ($service === 'dhcpcd') {
            return $this->isProcessRunning($service);
        }
        if ($service === 'lighttpd') {
            $service = 'coyote-webadmin';
        }

        exec("rc-service " . escapeshellarg($service) . " status 2>&1", $output, $returnCode);
        return $returnCode === 0;
    }

    /**
     * Check if a process is running by name.
     *
     * @param string $service Service name (maps to process name)
     * @return bool True if process is running
     */
    public function isProcessRunning(string $service): bool
    {
        // Map service names to process names
        $processMap = [
            'lighttpd' => 'lighttpd',
            'dropbear' => 'dropbear',
        ];

        $process = $processMap[$service] ?? $service;

        // Use pidof to check if process is running
        exec("pidof " . escapeshellarg($process) . " 2>/dev/null", $output, $returnCode);
        return $returnCode === 0;
    }

    /**
     * Check if a service is a core service.
     *
     * Core services are managed by Coyote's config system and cannot
     * be started/stopped via the web admin. Access is controlled via ACLs.
     *
     * @param string $service Service name
     * @return bool True if core service
     */
    public function isCoreService(string $service): bool
    {
        return in_array($service, ['lighttpd', 'dropbear']);
    }

    /** These settings are saved through the same confirmed Apply as WebAdmin. */
    public const BOOT_SETTINGS = [
        'dnsmasq' => 'services.dhcpd.enabled',
        'ntpd' => 'services.ntp.enabled',
        'haproxy' => 'loadbalancer.enabled',
        'strongswan' => 'vpn.ipsec.enabled',
    ];

    public static function configured(string $service, RunningConfig $config): bool
    {
        if ($service === 'dhcpcd') {
            foreach ($config->get('network.interfaces', []) as $interface) {
                if (($interface['type'] ?? '') === 'dhcp' && ($interface['enabled'] ?? true)) {
                    return true;
                }
            }
            return false;
        }
        if ($service === 'dnsmasq' && $config->get('services.dns.enabled', false)) {
            return true;
        }
        if ($service === 'strongswan') {
            $active = array_filter($config->get('vpn.ipsec.tunnels', []), static fn($t) => $t['enabled'] ?? true);
            return $active && $config->get('vpn.ipsec.enabled', false);
        }
        if (isset(self::BOOT_SETTINGS[$service])) {
            return (bool)$config->get(self::BOOT_SETTINGS[$service], $service === 'ntpd');
        }
        return in_array($service, ['dropbear', 'lighttpd'], true)
            || is_link('/etc/runlevels/boot/' . $service) || is_link('/etc/runlevels/default/' . $service);
    }

    /** Show the next boot's intent, even while a candidate awaits confirmation. */
    public function isEnabled(string $service): bool
    {
        try {
            return self::configured($service, (new ConfigManager())->readPersistent());
        } catch (\Throwable $error) {
            return false;
        }
    }

    /** Do not start stale generated files for a service disabled in the running config. */
    public function canStart(string $service): bool
    {
        if ($this->isCoreService($service) || $service === 'strongswan') {
            return false;
        }
        try {
            $running = (new ConfigManager())->loadRunning();
            return $running && self::configured($service, $running);
        } catch (\Throwable $error) {
            return false;
        }
    }

    /**
     * Get list of all services and their status.
     *
     * @return array List of services with status
     */
    public function listAll(): array
    {
        $services = [];

        // Get all init scripts
        $initDir = '/etc/init.d';
        if (is_dir($initDir)) {
            foreach (scandir($initDir) as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }

                $path = $initDir . '/' . $file;
                if (is_executable($path) && self::includedInBuild($file)) {
                    $services[$file] = [
                        'name' => $file,
                        'running' => $this->isRunning($file),
                        'enabled' => $this->isEnabled($file),
                    ];
                }
            }
        }

        return $services;
    }

    /**
     * Write a service configuration file.
     *
     * @param string $service Service name
     * @param string $content Configuration content
     * @param string $configDir Configuration directory path
     * @return bool True if successful
     */
    public function writeConfig(string $service, string $content, string $configDir = '/etc'): bool
    {
        $configPath = $configDir . '/' . $service . '.conf';
        return file_put_contents($configPath, $content) !== false;
    }

    private function control(string $service, string $action): bool
    {
        if (!self::includedInBuild($service)) {
            return false;
        }
        if (posix_geteuid() !== 0) {
            return (new PrivilegedExecutor())->rcService($service, $action)['success'];
        }
        // Root console also manages services outside the WebAdmin allowlist.
        exec('rc-service ' . escapeshellarg($service) . ' ' . escapeshellarg($action) . ' 2>&1', $output, $code);
        return $code === 0;
    }
}
