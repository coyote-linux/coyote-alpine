<?php

namespace Coyote\Config;

/**
 * Validates system configuration data.
 */
class ConfigValidator
{
    /**
     * Validate configuration data.
     *
     * @param array $config Configuration data to validate
     * @return array Array of error messages, empty if valid
     */
    public function validate(array $config): array
    {
        $errors = [];

        if (!is_array($config['system'] ?? null)) {
            return ['Missing or invalid system section'];
        }

        foreach (['network', 'services', 'firewall', 'vpn', 'loadbalancer'] as $section) {
            if (array_key_exists($section, $config)
                && (!is_array($config[$section]) || ($config[$section] && array_is_list($config[$section])))) {
                $errors[] = "Invalid {$section} section";
            }
        }

        if (array_key_exists('users', $config)) {
            if (!is_array($config['users']) || !array_is_list($config['users'])) {
                $errors[] = 'Invalid users list';
            } else {
                foreach ($config['users'] as $user) {
                    if (!is_array($user) || !is_string($user['username'] ?? null) || $user['username'] === ''
                        || !is_string($user['password_hash'] ?? null) || $user['password_hash'] === '') {
                        $errors[] = 'Invalid user entry';
                    }
                }
            }
        }

        if ($errors) {
            return $errors;
        }

        try {
            \Coyote\Vpn\VpnValidator::validate($config['vpn'] ?? []);
        } catch (\InvalidArgumentException $error) {
            $errors[] = $error->getMessage();
        }

        return array_merge(
            $errors,
            \Coyote\LoadBalancer\HaproxyConfig::validate($config['loadbalancer'] ?? []),
            $this->validateSystem($config['system']),
            $this->validateNetwork($config),
            $this->validateServices($config['services'] ?? []),
            $this->validateFirewall($config['firewall'] ?? [])
        );
    }

    private function validateSystem(array $system): array
    {
        $errors = [];

        if (!is_string($system['hostname'] ?? null)
            || !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D', $system['hostname'])) {
            $errors[] = 'Invalid or missing hostname';
        }

        foreach (['domain', 'timeserver'] as $key) {
            if (isset($system[$key]) && $system[$key] !== '' && !self::validServer($system[$key])) {
                $errors[] = "Invalid system {$key}";
            }
        }

        if (array_key_exists('timezone', $system)
            && !in_array($system['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            $errors[] = 'Invalid timezone';
        }

        if (array_key_exists('nameservers', $system) && !$this->validIpList($system['nameservers'])) {
            $errors[] = 'Invalid system nameservers';
        }

        if (array_key_exists('root_password_hash', $system) && $system['root_password_hash'] !== '') {
            if (!is_string($system['root_password_hash'])
                || !\Coyote\System\RootPasswordManager::isValidHash($system['root_password_hash'])) {
                $errors[] = 'Invalid root password hash';
            }
        }

        return $errors;
    }

    public static function validServer(mixed $server): bool
    {
        return is_string($server) && $server !== '' && (filter_var($server, FILTER_VALIDATE_IP)
            || filter_var($server, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME));
    }

    public static function validSyslog(mixed $settings): bool
    {
        if (!is_array($settings)) {
            return false;
        }
        $settings += ['remote_enabled' => false, 'remote_host' => '', 'remote_port' => 514, 'remote_protocol' => 'udp'];
        return is_bool($settings['remote_enabled']) && is_string($settings['remote_host'])
            && (!$settings['remote_enabled'] || self::validServer($settings['remote_host']))
            && is_int($settings['remote_port']) && $settings['remote_port'] >= 1 && $settings['remote_port'] <= 65535
            && in_array($settings['remote_protocol'], ['udp', 'tcp'], true);
    }

    private function validIpList(mixed $servers): bool
    {
        if (!is_array($servers) || !array_is_list($servers)) {
            return false;
        }
        foreach ($servers as $server) {
            if (!is_string($server) || !filter_var($server, FILTER_VALIDATE_IP)) {
                return false;
            }
        }
        return true;
    }

    public static function validCidr(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('~^([^/]+)/(0|[1-9][0-9]{0,2})$~D', $value, $matches)) {
            return false;
        }

        $limit = str_contains($matches[1], ':') ? 128 : 32;
        return filter_var($matches[1], FILTER_VALIDATE_IP) !== false && (int)$matches[2] <= $limit;
    }

    public static function validInterfaceName(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.:-]{0,14}$/D', $value) === 1;
    }

    public function validateNetwork(array $config): array
    {
        $network = $config['network'] ?? [];
        if (!is_array($network)) {
            return ['Invalid network section'];
        }
        $errors = [];
        foreach (['interfaces', 'routes'] as $field) {
            if (array_key_exists($field, $network)
                && (!is_array($network[$field]) || !array_is_list($network[$field]))) {
                return ["Invalid network.{$field} list"];
            }
        }

        $seen = [];
        foreach ($network['interfaces'] ?? [] as $i => $iface) {
            if (!is_array($iface) || !self::validInterfaceName($iface['name'] ?? null)) {
                $errors[] = "Invalid interface at index {$i}";
                continue;
            }
            $name = $iface['name'];
            if (isset($seen[$name])) {
                $errors[] = "Duplicate network interface {$name}";
            }
            $seen[$name] = true;

            if (!in_array($iface['type'] ?? null, ['static', 'disabled', 'dhcp', 'pppoe', 'bridge'], true)) {
                $errors[] = "Invalid type for interface {$name}";
            }
            if (array_key_exists('enabled', $iface) && !is_bool($iface['enabled'])) {
                $errors[] = "Invalid enabled flag for interface {$name}";
            }

            if (isset($iface['mtu']) && (!is_int($iface['mtu']) || $iface['mtu'] < 576 || $iface['mtu'] > 9000)) {
                $errors[] = "Invalid MTU for interface {$name}";
            }
            if (!empty($iface['mac_override']) && (!is_string($iface['mac_override'])
                || !preg_match('/\A(?:[0-9a-f]{2}:){5}[0-9a-f]{2}\z/i', $iface['mac_override']))) {
                $errors[] = "Invalid MAC address for interface {$name}";
            }
            $vlans = $iface['vlans'] ?? [];
            if (!is_array($vlans) || !array_is_list($vlans)) {
                $errors[] = "Invalid VLAN list for interface {$name}";
            } else {
                foreach ($vlans as $id) {
                    if (!is_int($id) || $id < 1 || $id > 4094 || strlen("{$name}.{$id}") > 15) {
                        $errors[] = "Invalid VLAN for interface {$name}";
                    }
                }
            }
            $addresses = array_key_exists('addresses', $iface) ? $iface['addresses'] : [];
            if (!is_array($addresses) || !array_is_list($addresses)) {
                $errors[] = "Invalid addresses list for interface {$name}";
                continue;
            }
            if (array_key_exists('address', $iface) && $iface['address'] !== '') {
                $addresses[] = $iface['address'];
            }
            if (($iface['type'] ?? '') === 'static' && ($iface['enabled'] ?? true) && !$addresses) {
                $errors[] = "Missing static address for interface {$name}";
            }
            foreach ($addresses as $index => $address) {
                if (!self::validCidr($address)) {
                    $errors[] = "Invalid CIDR address for interface {$name} at index {$index}";
                }
            }

            foreach (['ipv4' => FILTER_FLAG_IPV4, 'ipv6' => FILTER_FLAG_IPV6] as $key => $flag) {
                if (array_key_exists($key, $iface) && (!is_array($iface[$key])
                    || (isset($iface[$key]['address']) && !filter_var($iface[$key]['address'], FILTER_VALIDATE_IP, $flag)))) {
                    $errors[] = "Invalid {$key} address for interface {$name}";
                }
            }
        }

        foreach ($network['routes'] ?? [] as $i => $route) {
            if (!is_array($route) || (($route['destination'] ?? null) !== 'default'
                && !self::validCidr($route['destination'] ?? null))) {
                $errors[] = "Invalid destination in route {$i}";
                continue;
            }
            $device = $route['interface'] ?? $route['device'] ?? '';
            if ($device !== '' && !self::validInterfaceName($device)) {
                $errors[] = "Invalid interface in route {$i}";
            }
            if (isset($route['metric']) && (!is_int($route['metric']) || $route['metric'] < 0 || $route['metric'] > 4294967295)) {
                $errors[] = "Invalid metric in route {$i}";
            }
            $gateway = $route['gateway'] ?? '';
            if ($gateway === '' && $device === '') {
                $errors[] = "Missing gateway or device in route {$i}";
            } elseif ($gateway !== '' && (!is_string($gateway) || !filter_var($gateway, FILTER_VALIDATE_IP)
                || ($route['destination'] !== 'default' && str_contains($gateway, ':') !== str_contains($route['destination'], ':')))) {
                $errors[] = "Invalid gateway IP in route {$i}";
            }
        }

        return $errors ?: BridgeConfig::validate($config);
    }

    private function validateServices(array $services): array
    {
        $errors = [];
        foreach ($services as $name => $service) {
            if (!is_array($service)) {
                return ["Invalid configuration for service {$name}"];
            }
            if (array_key_exists('enabled', $service) && !is_bool($service['enabled'])) {
                $errors[] = "Invalid enabled flag for service {$name}";
            }
        }

        array_push($errors, ...DhcpValidator::validate($services['dhcpd'] ?? []));

        $port = $services['ssh']['port'] ?? 22;
        if (!is_int($port) || $port < 1 || $port > 65535 || $port === 443) {
            $errors[] = 'Choose an SSH port from 1 to 65535 other than the HTTPS port (443)';
        }
        if (!self::validSyslog($services['syslog'] ?? [])) {
            $errors[] = 'Remote syslog requires a valid host, a port from 1 to 65535 and UDP or TCP';
        }
        $servers = $services['ntp']['servers'] ?? [];
        if (!is_array($servers) || !array_is_list($servers) || count($servers) > 32
            || count(array_filter($servers, [self::class, 'validServer'])) !== count($servers)) {
            $errors[] = 'Invalid NTP server list';
        }

        $dns = $services['dns'] ?? [];
        if (array_key_exists('forwarders', $dns) && !$this->validIpList($dns['forwarders'])) {
            $errors[] = 'Invalid DNS forwarders';
        }
        if (array_key_exists('allow_all', $dns) && !is_bool($dns['allow_all'])) {
            $errors[] = 'Invalid DNS access flag';
        }
        if (array_key_exists('interfaces', $dns)) {
            $interfaces = $dns['interfaces'];
            if (!is_array($interfaces) || !array_is_list($interfaces)
                || array_filter($interfaces, fn($name) => !self::validInterfaceName($name))) {
                $errors[] = 'Invalid DNS interface list';
            }
        }

        return $errors;
    }

    private function validateFirewall(array $firewall): array
    {
        $errors = [];

        if (isset($firewall['default_policy']) && $firewall['default_policy'] !== 'drop') {
            $errors[] = 'Firewall default policy must be drop';
        }

        foreach (['acls', 'applied', 'sets', 'nat', 'rules', 'port_forwards'] as $field) {
            if (array_key_exists($field, $firewall) && !is_array($firewall[$field])) {
                $errors[] = "Invalid firewall.{$field} section";
            }
        }
        if ($errors) {
            return $errors;
        }

        if (!empty($firewall['port_forwards'])) {
            $nat = new \Coyote\Firewall\NftNatService();
            foreach ($firewall['port_forwards'] as $index => $forward) {
                if (!is_array($forward)) {
                    $errors[] = "Invalid port forward {$index}";
                    continue;
                }
                foreach ($nat->validatePortForward($forward) as $error) {
                    $errors[] = "Port forward {$index}: {$error}";
                }
            }
        }

        foreach ($firewall['acls'] ?? [] as $aclIndex => $acl) {
            if (!is_array($acl) || (isset($acl['name']) && !is_string($acl['name']))) {
                $errors[] = "Invalid firewall ACL at {$aclIndex}";
                continue;
            }
            $aclName = $acl['name'] ?? (string)$aclIndex;
            $rules = array_key_exists('rules', $acl) ? $acl['rules'] : (is_string($aclIndex) ? $acl : []);

            if (!is_array($rules)) {
                $errors[] = "Firewall ACL '{$aclName}' has invalid rules format";
                continue;
            }

            foreach ($rules as $ruleIndex => $rule) {
                if (!is_array($rule)) {
                    $errors[] = "Firewall ACL '{$aclName}' rule {$ruleIndex} is invalid";
                    continue;
                }

                $action = is_string($rule['action'] ?? 'accept') ? strtolower($rule['action'] ?? 'accept') : '';
                if (!in_array($action, ['permit', 'deny', 'accept', 'allow', 'drop', 'reject'], true)) {
                    $errors[] = "Firewall ACL '{$aclName}' rule {$ruleIndex} has invalid action";
                }

                $protocol = is_string($rule['protocol'] ?? 'any') ? strtolower($rule['protocol'] ?? 'any') : '';
                if (!in_array($protocol, ['any', 'all', 'tcp', 'udp', 'icmp', 'icmpv6', 'gre', 'esp', 'ah', 'sctp'], true)) {
                    $errors[] = "Firewall ACL '{$aclName}' rule {$ruleIndex} has invalid protocol";
                }

                $ports = $rule['ports'] ?? ($rule['destination_port'] ?? ($rule['port'] ?? ($rule['dport'] ?? null)));
                if ($ports !== null && $ports !== '') {
                    if (!in_array($protocol, ['tcp', 'udp'], true)) {
                        $errors[] = "Firewall ACL '{$aclName}' rule {$ruleIndex} uses ports with non-TCP/UDP protocol";
                    } elseif (!is_scalar($ports) || !$this->isValidPortSpec((string)$ports)) {
                        $errors[] = "Firewall ACL '{$aclName}' rule {$ruleIndex} has invalid port specification";
                    }
                }
            }
        }

        return $errors;
    }

    private function isValidPortSpec(string $ports): bool
    {
        $ports = preg_replace('/\s+/', '', trim($ports));
        if ($ports === '') {
            return false;
        }

        foreach (explode(',', $ports) as $part) {
            if ($part === '') {
                return false;
            }

            if (strpos($part, '-') !== false) {
                [$start, $end] = explode('-', $part, 2);
                if (!$this->isValidPort($start) || !$this->isValidPort($end) || (int)$start >= (int)$end) {
                    return false;
                }
                continue;
            }

            if (!$this->isValidPort($part)) {
                return false;
            }
        }

        return true;
    }

    private function isValidPort(string $port): bool
    {
        if (!preg_match('/^[0-9]+$/', $port)) {
            return false;
        }

        $portInt = (int)$port;
        return $portInt >= 1 && $portInt <= 65535;
    }
}
