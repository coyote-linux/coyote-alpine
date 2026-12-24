<?php

namespace Coyote\Config;

/** Validate the same DHCPv4 fields in drafts, imported configurations and at activation. */
final class DhcpValidator
{
    public static function validate(mixed $dhcp): array
    {
        if (!is_array($dhcp) || ($dhcp && array_is_list($dhcp))) {
            return ['Invalid DHCP server configuration'];
        }
        $dhcp += [
            'enabled' => false, 'interface' => '', 'range_start' => '', 'range_end' => '',
            'subnet_mask' => '', 'gateway' => '', 'domain' => '', 'dns_servers' => [],
            'lease_time' => 86400, 'reservations' => [],
        ];
        $errors = [];
        $enabled = $dhcp['enabled'];
        if (!is_bool($enabled)) {
            return ['Invalid DHCP enabled flag'];
        }
        $interface = $dhcp['interface'];
        if (($enabled || $interface !== '') && (!is_string($interface)
            || !preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9_.:-]{0,14}\z/', $interface))) {
            $errors[] = 'Missing or invalid DHCP interface';
        }
        $start = $dhcp['range_start'];
        $end = $dhcp['range_end'];
        $validStart = self::ipv4($start);
        $validEnd = self::ipv4($end);
        if (($enabled || $start !== '') && !$validStart) {
            $errors[] = 'Missing or invalid DHCP range start address';
        }
        if (($enabled || $end !== '') && !$validEnd) {
            $errors[] = 'Missing or invalid DHCP range end address';
        }
        if ($validStart && $validEnd && ip2long($start) > ip2long($end)) {
            $errors[] = 'DHCP range start must not exceed range end';
        }

        $network = $mask = null;
        if ($dhcp['subnet_mask'] !== '') {
            $mask = self::ipv4($dhcp['subnet_mask']) ? ip2long($dhcp['subnet_mask']) : null;
            if ($mask === null || !preg_match('/^1+0*$/', sprintf('%032b', $mask))) {
                $errors[] = 'Invalid DHCP subnet mask';
            } elseif ($enabled && $validStart && $validEnd) {
                $network = ip2long($start) & $mask;
                if ((ip2long($end) & $mask) !== $network) {
                    $errors[] = 'DHCP range must be in one subnet';
                }
            }
        }
        $gateway = $dhcp['gateway'];
        if ($gateway !== '' && !self::ipv4($gateway)) {
            $errors[] = 'Invalid DHCP gateway IPv4 address';
        } elseif ($gateway !== '' && $network !== null && (ip2long($gateway) & $mask) !== $network) {
            $errors[] = 'DHCP gateway must be in the DHCP subnet';
        }
        if ($dhcp['domain'] !== '' && !self::domain($dhcp['domain'])) {
            $errors[] = 'Invalid DHCP domain name';
        }
        if (!is_int($dhcp['lease_time']) || $dhcp['lease_time'] < 120 || $dhcp['lease_time'] > 2147483647) {
            $errors[] = 'DHCP lease time must be a whole number from 120 to 2147483647 seconds';
        }
        $servers = $dhcp['dns_servers'];
        if (!is_array($servers) || !array_is_list($servers)) {
            $errors[] = 'Invalid DHCP DNS server list';
        } else {
            foreach ($servers as $server) {
                if (!self::ipv4($server)) {
                    $errors[] = 'DHCP DNS servers must be IPv4 addresses';
                    break;
                }
            }
        }

        return array_merge($errors, self::validateReservations($dhcp['reservations'], $network, $mask));
    }

    private static function validateReservations(mixed $rows, ?int $network, ?int $mask): array
    {
        if (!is_array($rows) || !array_is_list($rows)) {
            return ['Invalid DHCP reservations list'];
        }
        $errors = $macs = $ips = $names = [];
        foreach ($rows as $index => $row) {
            $label = 'DHCP reservation ' . ($index + 1);
            if (!is_array($row)) {
                $errors[] = "$label is invalid";
                continue;
            }
            $mac = $row['mac'] ?? '';
            $ip = $row['ip'] ?? '';
            $hostname = array_key_exists('hostname', $row) ? $row['hostname'] : '';
            if (!is_string($mac) || !preg_match('/\A[0-9a-f]{2}([:-])[0-9a-f]{2}(?:\1[0-9a-f]{2}){4}\z/i', $mac)) {
                $errors[] = "$label requires a valid MAC address";
            } elseif (isset($macs[self::normalizeMac($mac)])) {
                $errors[] = "$label has a duplicate MAC address";
            } else {
                $macs[self::normalizeMac($mac)] = true;
            }
            if (!self::ipv4($ip)) {
                $errors[] = "$label requires a valid IPv4 address";
            } elseif (isset($ips[$ip])) {
                $errors[] = "$label has a duplicate IPv4 address";
            } elseif ($network !== null && (ip2long($ip) & $mask) !== $network) {
                $errors[] = "$label must be in the DHCP subnet";
            } else {
                $ips[$ip] = true;
            }
            if ($hostname === '') {
                continue;
            }
            // dnsmasq treats some otherwise valid names as flags, addresses or lease times.
            if (!self::domain($hostname) || self::ipv4($hostname)
                || preg_match('/\A(?:ignore|infinite|[0-9]+[smhdw]?)\z/i', $hostname)) {
                $errors[] = "$label has an invalid hostname";
                continue;
            }
            $name = strtolower(rtrim($hostname, '.'));
            if (isset($names[$name])) {
                $errors[] = "$label has a duplicate hostname";
            }
            $names[$name] = true;
        }
        return $errors;
    }

    public static function normalizeMac(string $mac): string
    {
        return strtolower(str_replace('-', ':', $mac));
    }

    private static function ipv4(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private static function domain(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
