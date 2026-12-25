<?php

namespace Coyote\System\Subsystem;

use Coyote\Config\BridgeConfig;
use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;
use Coyote\System\BridgeLinks;
use Coyote\System\ConfigLock;
use Coyote\System\PrivilegedExecutor;

/**
 * Network interface configuration subsystem.
 *
 * Handles:
 * - Interface IP addresses (static, multiple)
 * - DHCP client
 * - PPPoE client
 * - Interface state (up/down)
 * - MTU configuration
 * - MAC address override
 * - VLAN sub-interfaces and Ethernet bridges
 * - Static routes
 * - IP forwarding
 *
 * REQUIRES COUNTDOWN: Network changes can cause loss of remote access.
 */
class NetworkSubsystem extends AbstractSubsystem
{
    private const LINK_AND_ROUTE_KEYS = ['network.interfaces', 'network.routes'];

    public function getName(): string
    {
        return 'network';
    }

    public function requiresCountdown(): bool
    {
        // Network changes CAN cause loss of remote access
        return true;
    }

    public function getConfigKeys(): array
    {
        return [...self::LINK_AND_ROUTE_KEYS, 'system.nameservers', 'network.dns'];
    }

    public function hasChanges(array $working, array $running): bool
    {
        if ($this->valuesChanged($working, $running, self::LINK_AND_ROUTE_KEYS)) {
            return true;
        }
        // Only switching DNS ownership changes the client's startup flags.
        if ($this->hasStaticDns($working) !== $this->hasStaticDns($running)) {
            foreach ($working['network']['interfaces'] ?? [] as $interface) {
                if (($interface['enabled'] ?? true) && ($interface['type'] ?? '') === 'dhcp') {
                    return true;
                }
            }
        }
        return false;
    }

    /** Both route editors use the same address, gateway, device and metric semantics. */
    public static function parseRoute(string $destination, string $gateway, string $device, string $metric): array
    {
        if ($destination !== 'default' && !self::validCidr($destination)) {
            throw new \InvalidArgumentException('Enter default or an IPv4 or IPv6 destination in CIDR notation.');
        }
        if ($gateway === '' && $device === '') {
            throw new \InvalidArgumentException('Specify a gateway or a device for an on-link route.');
        }
        if ($gateway !== '' && !filter_var($gateway, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Enter a valid gateway IP address.');
        }
        $ipv6 = str_contains($destination === 'default' ? $gateway : $destination, ':');
        if ($gateway !== '' && $ipv6 !== str_contains($gateway, ':')) {
            throw new \InvalidArgumentException('Destination and gateway must use the same address family.');
        }
        if ($device !== '' && !preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9_.:-]{0,14}\z/', $device)) {
            throw new \InvalidArgumentException('Invalid route device.');
        }
        if ($metric !== '' && (!preg_match('/\A[0-9]{1,10}\z/', $metric) || (int)$metric > 4294967295)) {
            throw new \InvalidArgumentException('Metric must be a whole number from 0 to 4294967295.');
        }

        $route = ['destination' => $destination, 'family' => $ipv6 ? 'ipv6' : 'ipv4'];
        if ($gateway !== '') {
            $route['gateway'] = $gateway;
        }
        if ($device !== '') {
            $route['interface'] = $device;
        }
        if ($metric !== '') {
            $route['metric'] = (int)$metric;
        }
        return $route;
    }

    public static function validCidr(string $value): bool
    {
        return preg_match('~\A([^/]+)/(0|[1-9][0-9]{0,2})\z~', $value, $parts)
            && filter_var($parts[1], FILTER_VALIDATE_IP)
            && (int)$parts[2] <= (str_contains($parts[1], ':') ? 128 : 32);
    }

    private function linkExists(string $name): bool
    {
        // The helper may have created or removed the link since our last check.
        clearstatcache(true, "/sys/class/net/{$name}");
        return is_dir("/sys/class/net/{$name}");
    }

    public function preflight(array $config, array $previous = []): void
    {
        $validator = new ConfigValidator();
        foreach ([$config, $previous] as $snapshot) {
            $errors = $validator->validateNetwork($snapshot);
            if ($errors) {
                throw new \InvalidArgumentException(implode(' ', $errors));
            }
        }
        BridgeLinks::preflight($config, array_column($previous['network']['interfaces'] ?? [], null, 'name'),
            array_column($config['network']['interfaces'] ?? [], null, 'name'));
    }

    public function apply(array $config, array $previous = []): array
    {
        // Boot and watchdog recovery also call this renderer directly.
        try {
            $this->preflight($config, $previous);
        } catch (\Throwable $error) {
            return $this->failure($error->getMessage(), [$error->getMessage()]);
        }

        $errors = [];
        $priv = $this->getPrivilegedExecutor();
        $interfaces = $this->getNestedValue($config, 'network.interfaces', []);
        $routes = $this->getNestedValue($config, 'network.routes', []);
        $hasStaticDns = $this->hasStaticDns($config);
        $dnsModeChanged = $hasStaticDns !== $this->hasStaticDns($previous);

        // A DNS ownership change alone only needs new dhcpcd flags. Do
        // not touch forwarding, re-render routes or flush management links.
        if ($dnsModeChanged && !$this->valuesChanged($config, $previous, self::LINK_AND_ROUTE_KEYS)) {
            foreach ($interfaces as $interface) {
                if (($interface['enabled'] ?? true) && $interface['type'] === 'dhcp') {
                    $this->restartDhcp($priv, $interface, $hasStaticDns, $errors);
                }
            }
            return $errors ? $this->failure('DHCP client reconfiguration failed', $errors)
                : $this->success('DHCP client DNS settings updated');
        }

        // Configure loopback first
        $this->configureLoopback($priv, $errors);

        // Remove precisely the old routes before changing any addresses.
        // The same operation runs with the two snapshots reversed on rollback.
        foreach ($previous['network']['routes'] ?? [] as $old) {
            if (!in_array($old, $routes, true)) {
                $this->configureRoute($priv, $old, $errors, true);
            }
        }

        $before = array_column($previous['network']['interfaces'] ?? [], null, 'name');
        $after = array_column($interfaces, null, 'name');
        $oldBridges = BridgeConfig::bridges($before);
        $newBridges = BridgeConfig::bridges($after);

        // Release old ports before assigning a new master or restoring a
        // standalone interface. Only touch memberships still present.
        $wanted = BridgeConfig::ports($newBridges);
        foreach ($oldBridges as $name => $bridge) {
            foreach ($bridge['members'] as $port) {
                if (($wanted[$port] ?? null) !== $name && is_dir("/sys/class/net/{$name}/brif/{$port}")) {
                    $this->bridgeOperation($priv, $errors, 'detach', $name, $port);
                }
            }
            if (!isset($newBridges[$name]) && $this->linkExists($name)) {
                $this->bridgeOperation($priv, $errors, 'delete', $name);
            }
        }
        if ($errors) {
            return $this->failure('Network cleanup failed', $errors);
        }

        foreach (array_diff_key($before, $oldBridges) as $name => $old) {
            $next = $after[$name] ?? ['name' => $name, 'type' => 'disabled'];
            $keep = ($next['enabled'] ?? true) && $next['type'] === 'static' ? ($next['vlans'] ?? []) : [];
            foreach (array_diff($old['vlans'] ?? [], $keep) as $id) {
                $vlan = "{$name}.{$id}";
                if ($this->linkExists($vlan)) {
                    $this->changeLink($priv, $errors, 'link', 'del', 'dev', $vlan, 'type', 'vlan');
                }
            }
            if (!isset($after[$name]) && $this->linkExists($name)) {
                $this->configureInterface($priv, $next, $hasStaticDns, $errors);
            }
        }
        foreach (array_diff_key($after, $newBridges) as $name => $ifaceConfig) {
            // Do not tear down the management interface for an unrelated edit.
            if (($before[$name] ?? null) !== $ifaceConfig) {
                $this->configureInterface($priv, $ifaceConfig, $hasStaticDns, $errors);
            } elseif ($dnsModeChanged && ($ifaceConfig['enabled'] ?? true) && $ifaceConfig['type'] === 'dhcp') {
                $this->restartDhcp($priv, $ifaceConfig, $hasStaticDns, $errors);
            }
        }

        foreach ($newBridges as $name => $bridge) {
            if ($errors) {
                break;
            }
            $created = !$this->linkExists($name);
            if ($created) {
                $this->bridgeOperation($priv, $errors, 'create', $name);
            }
            foreach ($bridge['members'] as $port) {
                if (!is_dir("/sys/class/net/{$name}/brif/{$port}")) {
                    $this->bridgeOperation($priv, $errors, 'attach', $name, $port);
                }
                // A previous attempt may have stopped between attach and up.
                if (!is_file("/sys/class/net/{$port}/flags")
                    || !(intval(file_get_contents("/sys/class/net/{$port}/flags"), 0) & 1)) {
                    $this->bridgeOperation($priv, $errors, 'enable', $name, $port);
                }
            }
            if (!$errors && ($created || !isset($oldBridges[$name])
                || ($bridge['addresses'] ?? []) !== ($oldBridges[$name]['addresses'] ?? []))) {
                // Keep unnumbered bridges off IPv6 even after carrier returns.
                $mode = empty($bridge['addresses']) ? 'unnumbered' : 'numbered';
                $this->bridgeOperation($priv, $errors, $mode, $name);
                if (!$errors) {
                    $this->configureStatic($priv, $name, $bridge, $errors);
                }
            }
        }

        if ($errors) {
            return $this->failure('Network link configuration failed', $errors);
        }

        // Configure additional routes
        foreach ($routes as $route) {
            $this->configureRoute($priv, $route, $errors);
        }

        // Enable IP forwarding
        foreach (['net.ipv4.ip_forward=1', 'net.ipv6.conf.all.forwarding=1'] as $setting) {
            $result = $priv->sysctl('-w', $setting);
            if (!$result['success']) {
                $errors[] = "Failed to set {$setting}: " . $result['output'];
            }
        }

        if (!empty($errors)) {
            return $this->failure('Network configuration had errors', $errors);
        }

        return $this->success('Network configuration applied');
    }

    private function bridgeOperation(PrivilegedExecutor $priv, array &$errors, string ...$args): void
    {
        if ($errors) {
            return;
        }
        $result = $priv->execute('bridge', $args);
        if (!$result['success']) {
            $errors[] = 'Failed to ' . implode(' ', $args) . ': ' . $result['output'];
        }
        clearstatcache(true);
    }

    /** Required link changes must fail Apply so that the watchdog can restore the old state. */
    private function changeLink(PrivilegedExecutor $priv, array &$errors, string ...$args): void
    {
        $result = $priv->ip(...$args);
        if (!$result['success']) {
            $errors[] = 'Failed to apply ip ' . implode(' ', $args) . ': ' . $result['output'];
        }
    }

    /**
     * Configure the loopback interface.
     */
    private function configureLoopback(PrivilegedExecutor $priv, array &$errors): void
    {
        // Check if loopback already has the address (read-only operation, no privilege needed)
        $result = $this->exec('ip addr show lo');
        if (strpos($result['output'], '127.0.0.1/8') !== false) {
            // Already configured
            return;
        }

        $result = $priv->ip('addr', 'add', '127.0.0.1/8', 'dev', 'lo');
        if (!$result['success'] && strpos($result['output'], 'RTNETLINK answers: File exists') === false) {
            $errors[] = 'Failed to configure loopback: ' . $result['output'];
        }

        $this->changeLink($priv, $errors, 'link', 'set', 'lo', 'up');
    }

    /**
     * Configure a network interface.
     */
    private function configureInterface(PrivilegedExecutor $priv, array $ifaceConfig, bool $hasStaticDns, array &$errors): void
    {
        $name = $ifaceConfig['name'] ?? null;
        $type = $ifaceConfig['type'] ?? 'disabled';
        $enabled = $ifaceConfig['enabled'] ?? true;
        $mtu = $ifaceConfig['mtu'] ?? 1500;
        $macOverride = $ifaceConfig['mac_override'] ?? null;

        if (!$name) {
            return;
        }

        // Check if interface exists
        if (!$this->linkExists($name)) {
            $errors[] = "Interface {$name} not found";
            return;
        }

        $this->stopDhcp($priv, $name);
        $this->stopPppoe($priv, $name);
        $this->changeLink($priv, $errors, 'link', 'set', $name, 'mtu', (string)$mtu);

        // Keep the factory address across overrides in this boot, including a
        // rollback performed by the watchdog under a different user.
        $file = ConfigLock::runningDir() . '/mac-' . $name . '.json';
        if ($macOverride || is_file($file)) {
            $current = trim((string)file_get_contents("/sys/class/net/{$name}/address"));
            if (!is_file($file)) {
                (new ConfigWriter())->write($file, ['original' => $current]);
            }
            $target = $macOverride ?: (new ConfigLoader())->load($file)['original'];
            if ($target !== $current) {
                $this->changeLink($priv, $errors, 'link', 'set', $name, 'down');
                $this->changeLink($priv, $errors, 'link', 'set', $name, 'address', $target);
            }
        }

        if ($type === 'disabled' || !$enabled) {
            $this->changeLink($priv, $errors, 'addr', 'flush', 'dev', $name);
            $this->changeLink($priv, $errors, 'link', 'set', $name, 'down');
            return;
        }

        // Handle by type
        switch ($type) {
            case 'static':
                $this->configureStatic($priv, $name, $ifaceConfig, $errors);
                break;

            case 'dhcp':
                $this->configureDhcp($priv, $name, $ifaceConfig, $hasStaticDns, $errors);
                break;

            case 'pppoe':
                $this->configurePppoe($priv, $name, $ifaceConfig, $errors);
                break;
        }

        // Configure VLANs (only for static interfaces)
        if ($type === 'static' && !empty($ifaceConfig['vlans'])) {
            $this->configureVlans($priv, $name, $ifaceConfig['vlans'], $errors);
        }
    }

    /**
     * Configure static IP addressing.
     */
    private function configureStatic(PrivilegedExecutor $priv, string $name, array $config, array &$errors): void
    {
        $addresses = $config['addresses'] ?? [];

        // Flush existing addresses
        $this->changeLink($priv, $errors, 'addr', 'flush', 'dev', $name);

        // Bring interface up
        $this->changeLink($priv, $errors, 'link', 'set', $name, 'up');

        // Add all addresses
        foreach ($addresses as $address) {
            if (empty($address)) continue;

            $result = $priv->ip('addr', 'add', $address, 'dev', $name);

            if (!$result['success'] && strpos($result['output'], 'RTNETLINK answers: File exists') === false) {
                $errors[] = "Failed to set address {$address} on {$name}: " . $result['output'];
            }
        }
    }

    /**
     * Configure DHCP client (using dhcpcd).
     */
    private function configureDhcp(PrivilegedExecutor $priv, string $name, array $config, bool $hasStaticDns, array &$errors): void
    {
        // Flush any existing addresses
        $this->changeLink($priv, $errors, 'addr', 'flush', 'dev', $name);

        // Bring interface up
        $this->changeLink($priv, $errors, 'link', 'set', $name, 'up');

        $this->startDhcp($priv, $name, $config, $hasStaticDns, $errors);
    }

    private function restartDhcp(PrivilegedExecutor $priv, array $config, bool $hasStaticDns, array &$errors): void
    {
        $name = $config['name'];
        $stopped = $priv->dhcpcd('-x', $name);
        if (!$stopped['success'] && !preg_match('/not running|no such process/i', $stopped['output'])) {
            $errors[] = "Failed to stop DHCP on {$name}: " . $stopped['output'];
            return;
        }
        $this->startDhcp($priv, $name, $config, $hasStaticDns, $errors);
    }

    private function startDhcp(PrivilegedExecutor $priv, string $name, array $config, bool $hasStaticDns, array &$errors): void
    {
        $hostname = $config['dhcp_hostname'] ?? '';

        // Build dhcpcd arguments
        // -b = background immediately
        // -t 0 = wait forever (no timeout)
        // -h = hostname to send
        $args = ['-b', '-t', '0'];

        if ($hasStaticDns) {
            // -C names the installed hook (20-resolv.conf), not lease options.
            $args[] = '-C';
            $args[] = 'resolv.conf';
        }

        if (!empty($hostname)) {
            $args[] = '-h';
            $args[] = $hostname;
        }

        $args[] = $name;

        $result = $priv->dhcpcd(...$args);

        if (!$result['success']) {
            $errors[] = "Failed to start DHCP on {$name}: " . $result['output'];
        }
    }

    /**
     * Configure PPPoE client.
     */
    private function configurePppoe(PrivilegedExecutor $priv, string $name, array $config, array &$errors): void
    {
        $username = $config['pppoe_username'] ?? '';
        $password = $config['pppoe_password'] ?? '';

        if (empty($username) || empty($password)) {
            $errors[] = "PPPoE username and password required for {$name}";
            return;
        }

        // Bring interface up (PPPoE needs raw access)
        $this->changeLink($priv, $errors, 'addr', 'flush', 'dev', $name);
        $this->changeLink($priv, $errors, 'link', 'set', $name, 'up');

        // Only the helper constructs the private peer file and starts pppd.
        $result = $priv->startPppoe($name, $username, $password);
        if (!$result['success']) {
            $errors[] = "Failed to start PPPoE on {$name}: " . $result['output'];
        }
    }

    /**
     * Configure VLAN sub-interfaces.
     */
    private function configureVlans(PrivilegedExecutor $priv, string $parentName, array $vlanIds, array &$errors): void
    {
        // Load 8021q module if not loaded
        $priv->modprobe('8021q');

        foreach ($vlanIds as $vlanId) {
            $vlanName = "{$parentName}.{$vlanId}";

            // Check if VLAN interface already exists
            if (!$this->linkExists($vlanName)) {
                // Create VLAN interface
                $result = $priv->ip(
                    'link', 'add', 'link', $parentName,
                    'name', $vlanName,
                    'type', 'vlan', 'id', (string)$vlanId
                );

                if (!$result['success']) {
                    $errors[] = "Failed to create VLAN {$vlanId} on {$parentName}: " . $result['output'];
                    continue;
                }
            }

            // Bring VLAN interface up
            $this->changeLink($priv, $errors, 'link', 'set', $vlanName, 'up');
        }
    }

    /**
     * Configure a static route.
     */
    private function configureRoute(PrivilegedExecutor $priv, array $route, array &$errors, bool $delete = false): void
    {
        $dest = $route['destination'] ?? null;
        $gateway = $route['gateway'] ?? null;
        $dev = $route['interface'] ?? $route['device'] ?? null;
        $metric = $route['metric'] ?? null;

        if (!$dest) {
            return;
        }

        // A device-only default has neither a prefix nor a gateway to inspect.
        $isIpv6 = str_contains($dest, ':') || str_contains($gateway ?? '', ':')
            || ($dest === 'default' && !$gateway && ($route['family'] ?? '') === 'ipv6');

        // Build ip command arguments
        $ipArgs = [];

        // Add -6 flag for IPv6
        if ($isIpv6) {
            $ipArgs[] = '-6';
        }

        $ipArgs[] = 'route';
        $ipArgs[] = $delete ? 'del' : 'replace';
        $ipArgs[] = $dest;

        if ($gateway) {
            $ipArgs[] = 'via';
            $ipArgs[] = $gateway;
        }

        if ($dev) {
            $ipArgs[] = 'dev';
            $ipArgs[] = $dev;
        }

        if ($metric !== null && $metric > 0) {
            $ipArgs[] = 'metric';
            $ipArgs[] = (string)$metric;
        }

        $result = $priv->ip(...$ipArgs);

        // An interrupted apply may not have installed the candidate route.
        if (!$result['success'] && !($delete && preg_match('/No such process|Cannot find device|No such device/', $result['output']))) {
            $action = $delete ? 'remove' : 'apply';
            $errors[] = "Failed to {$action} route to {$dest}: " . $result['output'];
        }
    }

    /**
     * Stop DHCP client on an interface.
     */
    private function stopDhcp(PrivilegedExecutor $priv, string $iface): void
    {
        // Use dhcpcd -x to properly release lease and stop
        $priv->dhcpcd('-x', $iface);
    }

    /**
     * Stop PPPoE client on an interface.
     */
    private function stopPppoe(PrivilegedExecutor $priv, string $iface): void
    {
        $priv->stopPppoe($iface);
    }

    private function hasStaticDns(array $config): bool
    {
        return (new DnsSubsystem())->resolveNameservers($config) !== [];
    }
}
