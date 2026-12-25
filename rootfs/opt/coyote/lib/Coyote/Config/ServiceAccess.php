<?php

namespace Coyote\Config;

use InvalidArgumentException;

/** Shared by the WebAdmin draft and the local console. */
final class ServiceAccess
{
    public static function interfaces(RunningConfig $config): array
    {
        $names = [];
        foreach ($config->get('network.interfaces', []) as $iface) {
            $name = $iface['name'] ?? null;
            if (!ConfigValidator::validInterfaceName($name) || !($iface['enabled'] ?? true)
                || !empty($iface['bridge']) || ($iface['type'] ?? '') === 'disabled'
                || (($iface['type'] ?? '') === 'bridge' && empty($iface['addresses']))) {
                continue;
            }
            $names[] = $name;
            foreach ($iface['vlans'] ?? [] as $id) {
                if (is_int($id) && $id >= 1 && $id <= 4094 && strlen("$name.$id") <= 15) {
                    $names[] = "$name.$id";
                }
            }
        }
        return array_values(array_unique($names));
    }

    /** The packaged lighttpd is HTTPS-only. Honor explicitly configured legacy HTTP listeners. */
    public static function webAdminPorts(array $web): array
    {
        $ports = [(int)($web['https_port'] ?? 443)];
        $httpsOnly = $web['https_only'] ?? !isset($web['http_port']);
        if (!$httpsOnly) {
            $ports[] = (int)($web['http_port'] ?? 80);
        }
        return $ports;
    }

    public static function setDns(RunningConfig $config, bool $enabled, array $interfaces, string $upstream): void
    {
        if ($enabled && !$config->get('firewall.enabled', true)) {
            throw new InvalidArgumentException('Enable the firewall before granting DNS access.');
        }
        if (!array_is_list($interfaces) || ($enabled && !$interfaces)) {
            throw new InvalidArgumentException('Select at least one trusted interface for DNS forwarding.');
        }
        $available = self::interfaces($config);
        foreach ($interfaces as $name) {
            if (!in_array($name, $available, true)) {
                throw new InvalidArgumentException('Choose enabled network interfaces for DNS forwarding.');
            }
        }
        $servers = preg_split('/[,\s]+/', $upstream, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($servers as $server) {
            if (!filter_var($server, FILTER_VALIDATE_IP)) {
                throw new InvalidArgumentException('Each upstream DNS server must be an IPv4 or IPv6 address.');
            }
        }

        // Never carry an unrestricted legacy grant into an interface-scoped edit.
        $config->set('services.dns.enabled', $enabled);
        $config->set('services.dns.interfaces', array_values(array_unique($interfaces)));
        $config->set('services.dns.allow_all', false);
        $config->set('services.dns.forwarders', array_values(array_unique($servers)));
    }

    /** Preserve indices and leave advanced direct rules and other chains untouched. */
    public static function grants(RunningConfig $config): array
    {
        $rules = $config->get('firewall.rules', []);
        if (!array_is_list($rules)) {
            return [];
        }
        return array_filter($rules, static function ($rule) {
            return is_array($rule) && count($rule) === 7
                && ($rule['chain'] ?? null) === 'input' && ($rule['action'] ?? null) === 'accept'
                && ConfigValidator::validInterfaceName($rule['interface'] ?? null)
                && self::validEndpoint($rule);
        });
    }

    private static function validEndpoint(array $rule): bool
    {
        $source = $rule['source'] ?? null;
        $destination = $rule['destination'] ?? null;
        $port = $rule['destination_port'] ?? null;
        return is_string($source) && (filter_var($source, FILTER_VALIDATE_IP) || ConfigValidator::validCidr($source))
            && is_string($destination) && filter_var($destination, FILTER_VALIDATE_IP)
            && str_contains($source, ':') === str_contains($destination, ':')
            && in_array($rule['protocol'] ?? null, ['tcp', 'udp'], true)
            && (is_string($port) || is_int($port)) && preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$port)
            && (int)$port <= 65535;
    }

    public static function saveGrant(RunningConfig $config, ?int $index, array $fields): void
    {
        $rules = $config->get('firewall.rules', []);
        if (!array_is_list($rules) || ($index !== null && !isset(self::grants($config)[$index]))) {
            throw new InvalidArgumentException('Cannot edit this rule. Reload the service access list.');
        }
        if (!$config->get('firewall.enabled', true)) {
            throw new InvalidArgumentException('Enable the firewall before granting router service access.');
        }
        if (!in_array($fields['interface'] ?? null, self::interfaces($config), true)) {
            throw new InvalidArgumentException('Select an enabled incoming interface.');
        }
        if (!self::validEndpoint($fields)) {
            throw new InvalidArgumentException('Enter a source IP or CIDR, a router IP of the same family and one TCP or UDP port (1–65535).');
        }
        $port = (int)$fields['destination_port'];
        $tcp = [443, (int)$config->get('services.ssh.port', 22),
            ...self::webAdminPorts($config->get('services.webadmin', []))];
        if ($port === 53 || in_array($port, $fields['protocol'] === 'tcp' ? $tcp : [67, 68], true)) {
            throw new InvalidArgumentException('Use the dedicated access controls for WebAdmin, SSH, DNS and DHCP.');
        }

        // Only construct complete, scoped INPUT permits. Never copy arbitrary rule keys from a form.
        $grant = [
            'chain' => 'input', 'action' => 'accept', 'interface' => $fields['interface'],
            'source' => $fields['source'], 'destination' => $fields['destination'],
            'protocol' => $fields['protocol'], 'destination_port' => $port,
        ];
        foreach (self::grants($config) as $i => $existing) {
            if ($i !== $index && $existing == $grant) {
                throw new InvalidArgumentException('This service permission already exists.');
            }
        }
        $rules[$index ?? count($rules)] = $grant;
        $config->set('firewall.rules', $rules);
    }

    public static function removeGrant(RunningConfig $config, int $index): void
    {
        if (!isset(self::grants($config)[$index])) {
            throw new InvalidArgumentException('Cannot remove this rule. Reload the service access list.');
        }
        $rules = $config->get('firewall.rules', []);
        array_splice($rules, $index, 1);
        $config->set('firewall.rules', $rules);
    }
}
