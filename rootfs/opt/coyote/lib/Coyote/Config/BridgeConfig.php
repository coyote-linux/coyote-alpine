<?php

namespace Coyote\Config;

use InvalidArgumentException;

/** A bridge owns its ports. Only the bridge has an interface entry or addresses. */
final class BridgeConfig
{
    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\Abr[a-zA-Z0-9_-]{1,13}\z/', $name);
    }

    public static function validPort(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_-]{0,14}\z/', $name)
            && !in_array($name, ['lo', 'all', 'default'], true);
    }

    public static function bridges(array $interfaces): array
    {
        return array_column(array_filter($interfaces, static fn($i) => ($i['type'] ?? '') === 'bridge'), null, 'name');
    }

    public static function ports(array $bridges): array
    {
        $ports = [];
        foreach ($bridges as $name => $bridge) {
            foreach ($bridge['members'] as $member) {
                $ports[$member] = $name;
            }
        }
        return $ports;
    }

    /** Called after normal interface names, lists and CIDRs have been checked. */
    public static function validate(array $config): array
    {
        $network = $config['network'] ?? [];
        $interfaces = $network['interfaces'] ?? [];
        if (!empty($network['bridges'])) {
            return ['Define bridges in network.interfaces with an explicit members list.'];
        }
        $names = array_column($interfaces, null, 'name');
        foreach ($interfaces as $iface) {
            if (array_key_exists('bridge', $iface)
                || ($iface['type'] !== 'bridge' && array_key_exists('members', $iface))) {
                return ['Only a bridge interface can declare membership.'];
            }
        }
        $bridges = self::bridges($interfaces);
        if (!$bridges) {
            return [];
        }

        $ports = [];
        foreach ($bridges as $name => $bridge) {
            if (!self::validName($name)) {
                return ['Use br followed by 1–13 letters, digits, underscores or dashes for a bridge name.'];
            }
            if (!($bridge['enabled'] ?? true) || array_diff(array_keys($bridge),
                ['name', 'type', 'members', 'addresses', 'enabled', 'role', 'alias'])) {
                return ["Unsupported settings on {$name}. Use static addresses or leave the bridge unnumbered."];
            }
            foreach (['role', 'alias'] as $key) {
                if (array_key_exists($key, $bridge) && (!is_string($bridge[$key])
                    || !preg_match('/\A[a-zA-Z0-9_-]{1,63}\z/', $bridge[$key]))) {
                    return ["Invalid {$key} on bridge {$name}."];
                }
            }
            $members = $bridge['members'] ?? null;
            if (!$members || !is_array($members) || !array_is_list($members)) {
                return ["Select at least one Ethernet port for {$name}."];
            }
            foreach ($members as $member) {
                if (!self::validPort($member) || isset($names[$member]) || isset($ports[$member])) {
                    return ["Each port on {$name} must be unique, unconfigured and used by only one bridge."];
                }
                $ports[$member] = $name;
            }
        }

        $addresses = [];
        foreach ($interfaces as $iface) {
            $name = $iface['name'];
            if (!($iface['enabled'] ?? true) || !in_array($iface['type'], ['static', 'bridge'], true)) {
                continue;
            }
            $cidrs = $iface['addresses'] ?? [];
            if (!empty($iface['address'])) {
                $cidrs[] = $iface['address'];
            }
            foreach ($cidrs as $cidr) {
                $ip = inet_pton(explode('/', $cidr)[0]);
                if (isset($addresses[$ip]) && (isset($bridges[$name]) || isset($bridges[$addresses[$ip]]))) {
                    return ["Duplicate bridge IP address on {$name} and {$addresses[$ip]}."];
                }
                $addresses[$ip] = $name;
            }
        }
        $dhcp = $config['services']['dhcpd'] ?? [];
        $dns = $config['services']['dns'] ?? [];
        foreach ($bridges as $name => $bridge) {
            if (!empty($dhcp['enabled']) && ($dhcp['interface'] ?? null) === $name && !self::hasIpv4($bridge)) {
                return ["DHCP requires an IPv4 address on bridge {$name}."];
            }
            if (!empty($dns['enabled']) && in_array($name, (array)($dns['interfaces'] ?? []), true)
                && empty($bridge['addresses'])) {
                return ["DNS forwarding requires an address on bridge {$name}."];
            }
        }
        foreach ((array)($config['vpn']['wireguard']['interfaces'] ?? []) as $name => $unused) {
            if (isset($ports[$name]) || isset($bridges[$name])) {
                return ["WireGuard interface {$name} conflicts with a bridge or port."];
            }
        }
        return self::bindingErrors($config, $ports);
    }

    public static function hasIpv4(array $bridge): bool
    {
        foreach ($bridge['addresses'] ?? [] as $address) {
            if (!str_contains($address, ':')) {
                return true;
            }
        }
        return false;
    }

    /** Reject references to member ports and to bridges about to be removed. */
    public static function bindingErrors(array $config, array $unavailable): array
    {
        if (!$unavailable) {
            return [];
        }
        $errors = [];
        $bindings = [$config['network']['routes'] ?? [], $config['firewall'] ?? []];
        foreach ($config['services'] ?? [] as $service) {
            if (!empty($service['enabled'])) {
                $bindings[] = $service;
            }
        }
        foreach ((array)($config['network']['interface_groups'] ?? []) as $group) {
            $bindings[] = ['interfaces' => $group];
        }
        foreach ($bindings as $binding) {
            foreach ((array)($binding['interfaces'] ?? []) as $name) {
                if (is_string($name) && isset($unavailable[$name])) {
                    $errors[] = "Move the service or group binding off {$name} first.";
                }
            }
        }
        array_walk_recursive($bindings, static function ($value, $key) use ($unavailable, &$errors) {
            if (in_array($key, ['device', 'interface', 'in_interface', 'out_interface', 'external_interface',
                'source', 'destination'], true) && is_string($value) && isset($unavailable[$value])) {
                $errors[] = "Move the route, service or firewall binding off {$value} first.";
            }
        });
        return array_unique($errors);
    }

    /** Shared editor for WebAdmin and console. Preserve existing role and alias bindings. */
    public static function save(RunningConfig $config, string $name, array $members, string $addresses): void
    {
        $interfaces = $config->get('network.interfaces', []);
        $index = count($interfaces);
        foreach ($interfaces as $i => $iface) {
            if ($iface['name'] === $name) {
                if ($iface['type'] !== 'bridge') {
                    throw new InvalidArgumentException('This interface name is already configured.');
                }
                $index = $i;
                break;
            }
        }
        $interfaces[$index] = [
            'name' => $name, 'type' => 'bridge', 'members' => $members,
            'addresses' => preg_split('/[,\s]+/', $addresses, -1, PREG_SPLIT_NO_EMPTY),
        ] + ($interfaces[$index] ?? []);
        $candidate = $config->toArray();
        $candidate['network']['interfaces'] = $interfaces;
        $errors = (new ConfigValidator())->validateNetwork($candidate);
        if ($errors) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
        $config->set('network.interfaces', $interfaces);
    }
}
