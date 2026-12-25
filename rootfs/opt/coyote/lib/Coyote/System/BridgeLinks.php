<?php

namespace Coyote\System;

use Coyote\Config\BridgeConfig;
use RuntimeException;

/** Read-only topology checks shared by Apply and the privileged helper. */
final class BridgeLinks
{
    // Set atomically at creation, including if the watchdog interrupts Apply.
    private const GROUP = '4255';

    public static function validRequest(array $args): bool
    {
        if (!BridgeConfig::validName($args[1] ?? null)) {
            return false;
        }
        return match ($args[0]) {
            'create', 'delete', 'numbered', 'unnumbered' => count($args) === 2,
            'attach', 'enable', 'detach' => count($args) === 3 && $args[1] !== $args[2]
                && BridgeConfig::validPort($args[2]),
            default => false,
        };
    }

    private static function members(string $name): array
    {
        $path = "/sys/class/net/{$name}";
        if (!is_dir("{$path}/bridge") || trim((string)file_get_contents("{$path}/netdev_group")) !== self::GROUP
            || glob("{$path}/upper_*") !== [] || ($entries = scandir("{$path}/brif")) === false) {
            throw new RuntimeException("Interface {$name} is not a standalone Coyote bridge.");
        }
        return array_diff($entries, ['.', '..']);
    }

    /** Never take a port from a foreign master, VLAN trunk or running service. */
    private static function inspect(string $port, bool $configured): ?string
    {
        $path = "/sys/class/net/{$port}";
        $process = proc_open(['/sbin/ip', '-j', '-d', 'addr', 'show', 'dev', $port],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!$process) {
            throw new RuntimeException("Could not inspect bridge member {$port}.");
        }
        $link = json_decode(stream_get_contents($pipes[1]), true)[0] ?? null;
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || ($link['ifname'] ?? '') !== $port || ($link['link_type'] ?? '') !== 'ether'
            || !in_array($link['linkinfo']['info_kind'] ?? null, [null, 'veth', 'dummy'], true)
            || is_dir("{$path}/wireless")) {
            throw new RuntimeException("Bridge member {$port} must be an existing Ethernet port.");
        }
        $master = $link['master'] ?? null;
        $upper = glob("{$path}/upper_*");
        if ($upper !== ($master ? ["{$path}/upper_{$master}"] : [])) {
            throw new RuntimeException("Bridge member {$port} has additional links.");
        }
        if (!$master && ((!$configured && ($link['addr_info'] || in_array('UP', $link['flags'], true)))
            || trim((string)file_get_contents("/proc/sys/net/ipv6/conf/{$port}/addr_gen_mode")) !== '0')) {
            throw new RuntimeException("Bridge member {$port} must be down and unconfigured.");
        }
        return $master;
    }

    /** Compute only fixed iproute2 operations. Recheck ownership inside the helper. */
    public static function command(array $args): array
    {
        if (!self::validRequest($args)) {
            throw new RuntimeException('Invalid bridge operation.');
        }
        [$action, $name] = $args;
        if ($action === 'create') {
            // Kernel STP, with two four-second stages before forwarding.
            return ['link', 'add', 'name', $name, 'group', self::GROUP, 'type', 'bridge',
                'stp_state', '1', 'forward_delay', '400', 'max_age', '600'];
        }
        $members = self::members($name);
        if ($action === 'delete') {
            if ($members) {
                throw new RuntimeException("Bridge {$name} is not empty.");
            }
            return ['link', 'del', 'dev', $name, 'type', 'bridge'];
        }
        if ($action === 'numbered' || $action === 'unnumbered') {
            return ['link', 'set', 'dev', $name, 'addrgenmode', $action === 'numbered' ? 'eui64' : 'none'];
        }
        $port = $args[2];
        if (self::inspect($port, false) !== ($action === 'attach' ? null : $name)) {
            throw new RuntimeException("Unexpected master on {$port}.");
        }
        return match ($action) {
            // Set addrgenmode before link-up to avoid a link-local IP on the port.
            'attach' => ['link', 'set', 'dev', $port, 'master', $name, 'addrgenmode', 'none'],
            'enable' => ['link', 'set', 'dev', $port, 'up'],
            'detach' => ['link', 'set', 'dev', $port, 'down', 'nomaster', 'addrgenmode', 'eui64'],
        };
    }

    /** Check both snapshots and the live topology before the first mutation.
     * Partial transitions can have a mix of old, new and detached ports.
     */
    public static function preflight(array $config, array $before, array $after): void
    {
        clearstatcache(true);
        $old = BridgeConfig::bridges($before);
        $new = BridgeConfig::bridges($after);
        // Never change global filtering during Apply, especially if another
        // service has created its own bridges since boot.
        if ($new) {
            foreach (['iptables', 'ip6tables'] as $family) {
                $path = "/proc/sys/net/bridge/bridge-nf-call-{$family}";
                if (is_file($path) && trim((string)file_get_contents($path)) !== '0') {
                    throw new RuntimeException('Legacy bridge filtering is active. Check the boot configuration.');
                }
            }
        }
        $oldPorts = BridgeConfig::ports($old);
        $newPorts = BridgeConfig::ports($new);
        $errors = BridgeConfig::bindingErrors($config, array_diff_key($old, $new));
        if ($errors) {
            throw new RuntimeException(implode(' ', $errors));
        }
        foreach ($old + $new as $name => $bridge) {
            if ((isset($before[$name]) && !isset($old[$name])) || (isset($after[$name]) && !isset($new[$name]))) {
                throw new RuntimeException("Bridge {$name} conflicts with an existing interface.");
            }
            if (is_dir("/sys/class/net/{$name}")) {
                $expected = array_merge($old[$name]['members'] ?? [], $new[$name]['members'] ?? []);
                if (array_diff(self::members($name), $expected)) {
                    throw new RuntimeException("Bridge {$name} has unmanaged ports.");
                }
            }
        }
        foreach ($newPorts + $oldPorts as $port => $name) {
            if (!isset($newPorts[$port]) && !is_dir("/sys/class/net/{$port}")) {
                continue; // It is safe to remove a bridge after a NIC was unplugged.
            }
            $standalone = $before[$port] ?? $after[$port] ?? null;
            if ($standalone && (!in_array($standalone['type'], ['static', 'disabled'], true)
                || !empty($standalone['vlans']))) {
                throw new RuntimeException("Remove DHCP, PPPoE or VLAN configuration on {$port} in a separate Apply.");
            }
            $master = self::inspect($port, $standalone !== null);
            if ($master !== null && !in_array($master, [$oldPorts[$port] ?? null, $newPorts[$port] ?? null], true)) {
                throw new RuntimeException("Bridge member {$port} already belongs to {$master}.");
            }
        }
    }
}
