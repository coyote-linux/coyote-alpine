<?php

namespace Coyote\WebAdmin;

use Coyote\LoadBalancer\HaproxyActivation;
use Coyote\Vpn\VpnActivation;

/** Use the same build flags and required executables as the activation helpers. */
final class FeatureFlags
{
    private array $resolved;

    public function __construct()
    {
        $this->resolved = [
            'loadbalancer' => HaproxyActivation::available(),
            'vpn_ipsec' => VpnActivation::available('ipsec'),
            'vpn_openvpn' => VpnActivation::available('openvpn'),
            'vpn_wireguard' => VpnActivation::available('wireguard'),
        ];
    }

    public function isLoadBalancerAvailable(): bool
    {
        return $this->resolved['loadbalancer'];
    }

    public function isIpsecAvailable(): bool
    {
        return $this->resolved['vpn_ipsec'];
    }

    public function isOpenVpnAvailable(): bool
    {
        return $this->resolved['vpn_openvpn'];
    }

    public function isWireGuardAvailable(): bool
    {
        return $this->resolved['vpn_wireguard'];
    }

    public function isVpnAvailable(): bool
    {
        $resolved = $this->resolved;

        return $resolved['vpn_ipsec'] || $resolved['vpn_openvpn'] || $resolved['vpn_wireguard'];
    }

    public function toArray(): array
    {
        return ['vpn' => $this->isVpnAvailable()] + $this->resolved;
    }
}
