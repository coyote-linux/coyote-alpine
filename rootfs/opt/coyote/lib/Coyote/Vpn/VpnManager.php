<?php

namespace Coyote\Vpn;

use Coyote\Config\ConfigManager;
use Coyote\System\Subsystem\VpnSubsystem;
use Coyote\Util\Logger;

/**
 * Central VPN management for Coyote Linux.
 *
 * Orchestrates IPSec VPN services using StrongSwan.
 */
class VpnManager
{
    /** @var StrongSwanService */
    private StrongSwanService $strongswan;

    /** @var Logger */
    private Logger $logger;

    private WireGuardService $wireguard;
    private OpenVpnService $openvpn;

    /** @var array Current VPN configuration */
    private array $config = [];

    /**
     * Create a new VpnManager instance.
     */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? (new ConfigManager())->loadRunning()?->get('vpn', []) ?? [];
        $this->strongswan = new StrongSwanService();
        $this->wireguard = new WireGuardService();
        $this->openvpn = new OpenVpnService();
        $this->logger = new Logger('coyote-vpn');
    }

    /**
     * Apply VPN configuration.
     *
     * @param array $config VPN configuration section
     * @return bool True if successful
     */
    public function applyConfig(array $config): bool
    {
        $result = (new VpnSubsystem())->apply(['vpn' => $config]);
        if ($result['success']) {
            $this->config = $config;
        }
        return $result['success'];
    }

    public function getStatus(): array
    {
        $ipsec = $this->strongswan->getStatus();
        $ipsec['enabled'] = $this->config['ipsec']['enabled'] ?? false;
        $ipsec['available'] = VpnActivation::available('ipsec');
        return [
            'ipsec' => $ipsec,
            'wireguard' => $this->getWireGuardStatus(),
            'openvpn' => $this->getOpenVpnStatus(),
            'tunnels' => $this->getTunnelStatus(),
        ];
    }

    private static function state(bool $enabled, bool $available, bool $running): string
    {
        if (!$available) {
            return 'unavailable';
        }
        return $running ? 'active' : ($enabled ? 'failed' : 'disabled');
    }

    public function getWireGuardStatus(): array
    {
        $wg = $this->config['wireguard'] ?? [];
        $interfaces = $wg['interfaces'] ?? [];
        $available = VpnActivation::available('wireguard');
        $statuses = $this->wireguard->getInterfaceStatus($interfaces);
        foreach ($statuses as $name => $status) {
            $enabled = isset($interfaces[$name]) && ($wg['enabled'] ?? false) && ($interfaces[$name]['enabled'] ?? true);
            $statuses[$name] += [
                'enabled' => $enabled, 'available' => $available,
                'state' => self::state($enabled, $available, $status['up']),
            ];
        }
        return $statuses;
    }

    public function getOpenVpnStatus(): array
    {
        $statuses = [];
        $openvpn = $this->config['openvpn'] ?? [];
        $available = VpnActivation::available('openvpn');
        foreach ($openvpn['instances'] ?? [] as $name => $item) {
            $enabled = ($openvpn['enabled'] ?? false) && ($item['enabled'] ?? true);
            $status = $this->openvpn->getStatus($name);
            $statuses[$name] = $status + [
                'enabled' => $enabled, 'available' => $available,
                'state' => self::state($enabled, $available, $status['running']),
            ];
        }
        return ['enabled' => $openvpn['enabled'] ?? false, 'instances' => $statuses];
    }

    public function getTunnelStatus(): array
    {
        $tunnels = [];
        $ipsec = $this->config['ipsec'] ?? [];
        $available = VpnActivation::available('ipsec');
        $loaded = implode("\n", $this->strongswan->listConnections());
        foreach ($ipsec['tunnels'] ?? [] as $name => $config) {
            $status = $this->strongswan->getTunnelStatus($name);
            $enabled = ($ipsec['enabled'] ?? false) && ($config['enabled'] ?? true);
            $state = self::state($enabled, $available, $status['established']);
            if ($state === 'failed' && ($config['start_action'] ?? 'trap') !== 'start'
                && preg_match('/^' . preg_quote($name, '/') . ':\s+IKE/m', $loaded)) {
                $state = 'idle';
            }
            $tunnels[$name] = [
                'name' => $name,
                'remote' => $config['remote_address'] ?? 'unknown',
                'enabled' => $enabled, 'available' => $available,
                'status' => $state, 'state' => $state,
                'connected' => $status['established'],
                'bytes_in' => $status['bytes_in'] ?? 0,
                'bytes_out' => $status['bytes_out'] ?? 0,
            ] + $status;
        }
        return $tunnels;
    }

    /**
     * Initiate a VPN tunnel connection.
     *
     * @param string $name Tunnel name
     * @return bool True if successful
     */
    public function connectTunnel(string $name): bool
    {
        $this->logger->info("Initiating VPN tunnel: {$name}");
        return $this->strongswan->initiateConnection($name);
    }

    /**
     * Terminate a VPN tunnel connection.
     *
     * @param string $name Tunnel name
     * @return bool True if successful
     */
    public function disconnectTunnel(string $name): bool
    {
        $this->logger->info("Terminating VPN tunnel: {$name}");
        return $this->strongswan->terminateConnection($name);
    }

    /**
     * Create a new IPSec tunnel configuration.
     *
     * @param string $name Tunnel name
     * @param array $config Tunnel configuration
     * @return IpsecTunnel Tunnel object
     */
    public function createTunnel(string $name, array $config): IpsecTunnel
    {
        return new IpsecTunnel($name, $config);
    }

    /**
     * Add a tunnel to the configuration.
     *
     * @param IpsecTunnel $tunnel Tunnel to add
     * @return bool True if successful
     */
    public function addTunnel(IpsecTunnel $tunnel): bool
    {
        if (!isset($this->config['ipsec'])) {
            $this->config['ipsec'] = ['enabled' => true, 'tunnels' => []];
        }

        $this->config['ipsec']['enabled'] = true;
        $this->config['ipsec']['tunnels'][$tunnel->getName()] = $tunnel->toArray();

        return $this->applyConfig($this->config);
    }

    /**
     * Remove a tunnel from the configuration.
     *
     * @param string $name Tunnel name
     * @return bool True if successful
     */
    public function removeTunnel(string $name): bool
    {
        unset($this->config['ipsec']['tunnels'][$name]);
        if (!$this->config['ipsec']['tunnels']) {
            $this->config['ipsec']['enabled'] = false;
        }

        return $this->applyConfig($this->config);
    }

    /**
     * Get the StrongSwan service instance.
     *
     * @return StrongSwanService
     */
    public function getStrongSwanService(): StrongSwanService
    {
        return $this->strongswan;
    }

    public function getWireGuardService(): WireGuardService
    {
        return $this->wireguard;
    }

    public function getOpenVpnService(): OpenVpnService
    {
        return $this->openvpn;
    }

    /**
     * Reload all VPN configurations.
     *
     * @return bool True if successful
     */
    public function reload(): bool
    {
        $this->logger->info('Reloading VPN configuration');
        return $this->strongswan->reload();
    }

    /**
     * Check if VPN service is running.
     *
     * @return bool True if running
     */
    public function isRunning(): bool
    {
        return $this->strongswan->isRunning();
    }
}
