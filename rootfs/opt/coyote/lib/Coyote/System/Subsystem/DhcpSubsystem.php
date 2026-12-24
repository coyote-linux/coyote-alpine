<?php

namespace Coyote\System\Subsystem;

use Coyote\Config\DhcpValidator;

class DhcpSubsystem extends AbstractSubsystem
{
    public function getName(): string
    {
        return 'dhcp';
    }

    public function requiresCountdown(): bool
    {
        return false;
    }

    public function getConfigKeys(): array
    {
        return ['services.dhcpd', 'services.dns.enabled', 'services.dns.forwarders',
            'services.dns.interfaces', 'services.dns.allow_all'];
    }

    public function hasChanges(array $working, array $running): bool
    {
        return $this->valuesChanged($working, $running, $this->getConfigKeys());
    }

    /** Called at boot after coyote-config provides net, and by live apply and rollback. */
    public function apply(array $config): array
    {
        $dhcp = $this->getNestedValue($config, 'services.dhcpd', []);
        $errors = DhcpValidator::validate($dhcp);
        if ($errors) {
            return $this->failure('Invalid DHCP configuration', $errors);
        }
        $enabled = $dhcp['enabled'] ?? false;
        $dns = $this->getNestedValue($config, 'services.dns', []);
        $forwarding = $dns['enabled'] ?? false;
        $needed = $enabled || $forwarding;
        if ($enabled && !is_dir('/sys/class/net/' . $dhcp['interface'])) {
            return $this->failure('DHCP interface not found', ["Interface {$dhcp['interface']} does not exist"]);
        }

        $priv = $this->getPrivilegedExecutor();
        $status = $priv->rcService('dnsmasq', 'status');
        // OpenRC reports stopped as 3 and crashed as 32. Restart clears a crashed
        // service's stale started state. Never treat a failed probe as stopped.
        if (!in_array($status['code'], [0, 3, 32], true)) {
            return $this->failure('Cannot determine dnsmasq status: ' . $status['output']);
        }
        $stopped = $status['code'] === 3;

        // The helper syntax-checks the fragment before its atomic replacement.
        $interfaces = $dns['interfaces'] ?? [];
        $serveDhcpClients = $forwarding && (($dns['allow_all'] ?? false)
            || in_array($dhcp['interface'] ?? '', $interfaces, true));
        $fragment = $enabled ? $this->render($dhcp, $forwarding, $serveDhcpClients) : '';
        // dnsmasq shares its interface list between DNS and DHCP. Permit DNS
        // on the extra interfaces without extending the lease pool to them.
        if ($forwarding && !($dns['allow_all'] ?? false)) {
            foreach ($interfaces as $name) {
                if ($enabled && $name === $dhcp['interface']) {
                    continue;
                }
                $fragment .= "interface={$name}\n";
                if ($enabled) {
                    $fragment .= "no-dhcp-interface={$name}\n";
                }
            }
        }
        if ($forwarding && !empty($dns['forwarders'])) {
            $fragment .= "no-resolv\n";
            foreach ($dns['forwarders'] as $server) {
                $fragment .= "server={$server}\n";
            }
        }
        $result = $priv->writeFile('/etc/dnsmasq.d/dhcp.conf', $fragment);
        if (!$result['success']) {
            return $this->failure('Cannot install DHCP configuration: ' . $result['output']);
        }
        if ($needed) {
            // Test the complete Alpine configuration, including all other fragments,
            // before stopping a running daemon. SIGHUP does not reread DHCP ranges.
            $result = $priv->rcService('dnsmasq', 'checkconfig');
            if (!$result['success']) {
                return $this->failure('Invalid dnsmasq configuration: ' . $result['output']);
            }
            $action = $stopped ? 'start' : 'restart';
        } elseif (!$stopped) {
            $action = 'stop';
        } else {
            return $this->success('DHCP server disabled');
        }

        $result = $priv->rcService('dnsmasq', $action);
        if (!$result['success']) {
            return $this->failure("Failed to {$action} dnsmasq: " . $result['output']);
        }
        $status = $priv->rcService('dnsmasq', 'status');
        if ($status['code'] !== ($needed ? 0 : 3)) {
            return $this->failure("Unexpected dnsmasq status after {$action}: " . $status['output']);
        }
        return $this->success($enabled ? "DHCP server configured on {$dhcp['interface']}" : 'DHCP server disabled');
    }

    private function render(array $dhcp, bool $forwarding, bool $serveDhcpClients): string
    {
        $range = [$dhcp['range_start'], $dhcp['range_end']];
        if (($dhcp['subnet_mask'] ?? '') !== '') {
            $range[] = $dhcp['subnet_mask'];
        }
        $range[] = ($dhcp['lease_time'] ?? 86400) . 's';
        $lines = ['interface=' . $dhcp['interface'], 'dhcp-range=' . implode(',', $range)];
        if (!$forwarding) {
            // dnsmasq otherwise listens on port 53 even for DHCP-only service.
            $lines[] = 'port=0';
        }
        if (($dhcp['gateway'] ?? '') !== '') {
            $lines[] = 'dhcp-option=option:router,' . $dhcp['gateway'];
        }
        if ($dhcp['dns_servers'] ?? []) {
            $lines[] = 'dhcp-option=option:dns-server,' . implode(',', $dhcp['dns_servers']);
        } elseif (!$serveDhcpClients) {
            // Do not advertise the appliance as a resolver when it cannot answer.
            $lines[] = 'dhcp-option=option:dns-server';
        }
        if (($dhcp['domain'] ?? '') !== '') {
            $lines[] = 'domain=' . $dhcp['domain'];
        }
        foreach ($dhcp['reservations'] ?? [] as $row) {
            $host = [DhcpValidator::normalizeMac($row['mac']), $row['ip']];
            if (($row['hostname'] ?? '') !== '') {
                $host[] = $row['hostname'];
            }
            $lines[] = 'dhcp-host=' . implode(',', $host);
        }
        return implode("\n", $lines) . "\n";
    }
}
