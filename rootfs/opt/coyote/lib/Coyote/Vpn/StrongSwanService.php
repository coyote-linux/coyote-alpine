<?php

namespace Coyote\Vpn;

use Coyote\System\PrivilegedExecutor;

/**
 * Service for managing StrongSwan IPSec VPN.
 *
 * Handles configuration generation, service management, and status monitoring
 * for StrongSwan-based VPN tunnels.
 */
class StrongSwanService
{
    /** @var SwanctlConfig Configuration generator */
    private SwanctlConfig $configGenerator;

    /**
     * Create a new StrongSwanService instance.
     */
    public function __construct()
    {
        $this->configGenerator = new SwanctlConfig();
    }

    /**
     * Reload StrongSwan configuration.
     *
     * @return bool True if successful
     */
    public function reload(): bool
    {
        return (new PrivilegedExecutor())->execute('swanctl', ['--load-all'])['success'];
    }

    /**
     * Start StrongSwan service.
     *
     * @return bool True if successful
     */
    public function start(): bool
    {
        return (new PrivilegedExecutor())->rcService('strongswan', 'start')['success'];
    }

    /**
     * Stop StrongSwan service.
     *
     * @return bool True if successful
     */
    public function stop(): bool
    {
        return (new PrivilegedExecutor())->rcService('strongswan', 'stop')['success'];
    }

    /**
     * Restart StrongSwan service.
     *
     * @return bool True if successful
     */
    public function restart(): bool
    {
        return (new PrivilegedExecutor())->rcService('strongswan', 'restart')['success'];
    }

    /**
     * Check if StrongSwan is running.
     *
     * @return bool True if running
     */
    public function isRunning(): bool
    {
        return (new PrivilegedExecutor())->execute('swanctl', ['--list-sas'])['success'];
    }

    /**
     * Get VPN connection status.
     *
     * @return array Connection status information
     */
    public function getStatus(): array
    {
        $result = (new PrivilegedExecutor())->execute('swanctl', ['--list-sas']);
        $output = $result['success'] && $result['output'] !== '' ? explode("\n", $result['output']) : [];

        return [
            'running' => $result['success'],
            'connections' => $this->parseSaOutput($output),
        ];
    }

    /**
     * Get status of a specific tunnel.
     *
     * @param string $name Tunnel name
     * @return array Tunnel status
     */
    public function getTunnelStatus(string $name): array
    {
        $result = (new PrivilegedExecutor())->execute('swanctl', ['--list-sas', '--ike', $name]);
        $output = $result['success'] && $result['output'] !== '' ? explode("\n", $result['output']) : [];

        if (empty($output)) {
            return [
                'state' => $result['success'] ? 'disconnected' : 'failed',
                'established' => false,
            ];
        }

        return $this->parseTunnelStatus($output, $name);
    }

    /**
     * Parse swanctl SA output.
     *
     * @param array $output Command output lines
     * @return array Parsed connections
     */
    private function parseSaOutput(array $output): array
    {
        $connections = [];
        $current = null;

        foreach ($output as $line) {
            if (preg_match('/^(\S+):\s+#\d+,\s+ESTABLISHED\b/', $line, $matches)) {
                if ($current !== null) {
                    $connections[] = $current;
                }
                $current = [
                    'name' => $matches[1],
                    'state' => 'established',
                    'established' => true,
                ];
            } elseif ($current !== null) {
                if (preg_match('/local\s+\'([^\']+)\'/', $line, $matches)) {
                    $current['local_id'] = $matches[1];
                }
                if (preg_match('/remote\s+\'([^\']+)\'/', $line, $matches)) {
                    $current['remote_id'] = $matches[1];
                }
                if (preg_match('/\bin\s+\S+.*?\b(\d+)\s+bytes\b/', $line, $matches)) {
                    $current['bytes_in'] = (int)$matches[1];
                }
                if (preg_match('/\bout\s+\S+.*?\b(\d+)\s+bytes\b/', $line, $matches)) {
                    $current['bytes_out'] = (int)$matches[1];
                }
            }
        }

        if ($current !== null) {
            $connections[] = $current;
        }

        return $connections;
    }

    /**
     * Parse tunnel status from output.
     *
     * @param array $output Command output
     * @param string $name Tunnel name
     * @return array Tunnel status
     */
    private function parseTunnelStatus(array $output, string $name): array
    {
        $status = [
            'state' => 'disconnected',
            'established' => false,
            'bytes_in' => 0,
            'bytes_out' => 0,
        ];

        foreach ($output as $line) {
            if (preg_match('/^' . preg_quote($name, '/') . ':\s+#\d+,\s+ESTABLISHED\b/', $line)) {
                $status['state'] = 'established';
                $status['established'] = true;
            }
            if (preg_match('/\bin\s+\S+.*?\b(\d+)\s+bytes\b/', $line, $matches)) {
                $status['bytes_in'] = (int)$matches[1];
            }
            if (preg_match('/\bout\s+\S+.*?\b(\d+)\s+bytes\b/', $line, $matches)) {
                $status['bytes_out'] = (int)$matches[1];
            }
        }

        return $status;
    }

    /**
     * Initiate a connection.
     *
     * @param string $name Connection name
     * @return bool True if successful
     */
    public function initiateConnection(string $name): bool
    {
        return (new PrivilegedExecutor())->execute('swanctl', ['--initiate', '--child', $name])['success'];
    }

    /**
     * Terminate a connection.
     *
     * @param string $name Connection name
     * @return bool True if successful
     */
    public function terminateConnection(string $name): bool
    {
        return (new PrivilegedExecutor())->execute('swanctl', ['--terminate', '--child', $name])['success'];
    }

    /**
     * List all configured connections.
     *
     * @return array Connection names
     */
    public function listConnections(): array
    {
        $result = (new PrivilegedExecutor())->execute('swanctl', ['--list-conns']);
        $output = $result['success'] && $result['output'] !== '' ? explode("\n", $result['output']) : [];
        return $output;
    }

    /**
     * Get the configuration generator.
     *
     * @return SwanctlConfig
     */
    public function getConfigGenerator(): SwanctlConfig
    {
        return $this->configGenerator;
    }
}
