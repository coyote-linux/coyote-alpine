<?php

namespace Coyote\Vpn;

use InvalidArgumentException;

/** Shared by draft validation, restore and the root helper. Never accept daemon text. */
final class VpnValidator
{
    private const NAME = '/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/';
    private const ID = '/\Acert_[a-f0-9]{8}\z/';

    public static function validate(array $section): void
    {
        $collections = ['ipsec' => 'tunnels', 'wireguard' => 'interfaces', 'openvpn' => 'instances'];
        self::fields($section, array_keys($collections));
        foreach ($section as $type => $group) {
            $key = $collections[$type];
            self::fields($group, ['enabled', $key]);
            $items = $group[$key] ?? [];
            self::check(is_array($items) && count($items) <= 128, "Invalid VPN $key");
            foreach ($items as $name => $item) {
                self::check(is_string($name) && preg_match(self::NAME, $name) && is_array($item), "Invalid VPN $key entry");
                match ($type) {
                    'wireguard' => self::wireguard($name, $item),
                    'openvpn' => self::openvpn($name, $item),
                    'ipsec' => self::ipsec($item),
                };
            }
        }
    }

    private static function fields(mixed $item, array $allowed): void
    {
        self::check(is_array($item) && !array_diff(array_keys($item), $allowed), 'Unsupported VPN settings');
        foreach ($item as $key => $value) {
            self::check($value !== null && (!is_string($value) || !preg_match('/[\x00-\x1f\x7f]/', $value)), 'Invalid VPN field');
            if ($key === 'enabled' || $key === 'client_to_client') {
                self::check(is_bool($value), "Invalid VPN $key flag");
            }
        }
    }

    private static function check(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new InvalidArgumentException($message);
        }
    }

    private static function number(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    private static function items(mixed $value): array
    {
        self::check(is_array($value) && array_is_list($value) && count($value) <= 512, 'Invalid VPN list');
        return $value;
    }

    public static function host(mixed $host): bool
    {
        return is_string($host) && (filter_var($host, FILTER_VALIDATE_IP) !== false
            || (strlen($host) <= 253 && !preg_match('/\A[0-9.]+\z/', $host)
                && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false));
    }

    private static function cidr(mixed $value, bool $network = false): void
    {
        self::check(is_string($value) && preg_match('~\A([^/]+)/(0|[1-9][0-9]{0,2})\z~', $value, $m)
            && filter_var($m[1], FILTER_VALIDATE_IP, $network ? FILTER_FLAG_IPV4 : 0) !== false
            && (int)$m[2] <= (str_contains($m[1], ':') ? 128 : 32), 'Invalid VPN CIDR address');
        if ($network) {
            self::check((ip2long($m[1]) & (0xffffffff >> (int)$m[2])) === 0, 'OpenVPN network address contains host bits');
        }
    }

    private static function key(mixed $value): void
    {
        self::check(is_string($value) && strlen($value) === 44 && ($raw = base64_decode($value, true)) !== false
            && strlen($raw) === 32 && base64_encode($raw) === $value && $raw !== str_repeat("\0", 32), 'Invalid WireGuard key');
    }

    private static function wireguard(string $name, array $item): void
    {
        self::fields($item, ['enabled', 'address', 'listen_port', 'private_key', 'public_key', 'mtu', 'dns', 'peers']);
        self::check(strlen($name) <= 15 && !in_array($name, ['all', 'interfaces', 'default', 'lo'], true), 'Invalid WireGuard interface name');
        self::check(self::number($item['listen_port'] ?? 51820, 1, 65535), 'Invalid WireGuard listen port');
        $mtu = $item['mtu'] ?? 0;
        self::check($mtu === 0 || self::number($mtu, 68, 9000), 'Invalid WireGuard MTU');
        self::cidr($item['address'] ?? null);
        if (($item['enabled'] ?? true) || ($item['private_key'] ?? '') !== '') {
            self::key($item['private_key'] ?? null);
        }
        if (($item['public_key'] ?? '') !== '') {
            self::key($item['public_key']);
        }
        if (($item['dns'] ?? '') !== '') {
            self::check(is_string($item['dns']), 'Invalid WireGuard DNS');
            foreach (explode(', ', $item['dns']) as $ip) {
                self::check(filter_var(trim($ip), FILTER_VALIDATE_IP) !== false, 'Invalid WireGuard DNS');
            }
        }
        $seen = [];
        foreach (self::items($item['peers'] ?? []) as $peer) {
            self::peer($peer);
            $key = $peer['public_key'];
            self::check(!isset($seen[$key]) && $key !== ($item['public_key'] ?? null), 'Duplicate WireGuard peer or local key');
            $seen[$key] = true;
        }
    }

    public static function peer(mixed $peer): void
    {
        self::fields($peer, ['name', 'public_key', 'private_key', 'preshared_key', 'allowed_ips', 'persistent_keepalive', 'endpoint']);
        self::check(is_string($peer['name'] ?? '') && strlen($peer['name'] ?? '') <= 128, 'Invalid WireGuard peer name');
        self::key($peer['public_key'] ?? null);
        foreach (['private_key', 'preshared_key'] as $field) {
            if (($peer[$field] ?? '') !== '') {
                self::key($peer[$field]);
            }
        }
        self::check(self::number($peer['persistent_keepalive'] ?? 0, 0, 65535), 'Invalid WireGuard keepalive');
        self::check(is_string($peer['allowed_ips'] ?? null), 'Missing WireGuard allowed IPs');
        foreach (explode(', ', $peer['allowed_ips']) as $cidr) {
            self::cidr(trim($cidr));
        }
        $endpoint = $peer['endpoint'] ?? '';
        if ($endpoint !== '') {
            self::check(is_string($endpoint) && preg_match('/\A(?:\[([a-fA-F0-9:]+)\]|([^:]+)):([1-9][0-9]{0,4})\z/', $endpoint, $m)
                && ($m[1] !== '' ? filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) : self::host($m[2]))
                && (int)$m[3] <= 65535, 'Invalid WireGuard endpoint');
        }
    }

    private static function openvpn(string $name, array $item): void
    {
        $defaults = (new OpenVpnInstance($name))->toArray();
        self::fields($item, [...array_keys($defaults), 'certificate_name']);
        $item += $defaults;
        self::check(is_string($item['certificate_name'] ?? $name) && preg_match(self::NAME, $item['certificate_name'] ?? $name), 'Invalid OpenVPN certificate name');
        self::check(in_array($item['mode'], ['server', 'client'], true)
            && in_array($item['device'], ['tun', 'tap'], true)
            && in_array($item['protocol'], ['udp', 'tcp'], true), 'Invalid OpenVPN mode, device or protocol');
        self::check(in_array($item['cipher'], ['AES-256-GCM', 'AES-128-GCM', 'AES-256-CBC'], true)
            && in_array($item['auth'], ['SHA256', 'SHA384', 'SHA512'], true), 'Invalid OpenVPN cipher or authentication');
        foreach (['port', 'remote_port', 'keepalive_interval', 'keepalive_timeout'] as $key) {
            self::check(self::number($item[$key], 1, 65535), "Invalid OpenVPN $key");
        }
        self::check($item['keepalive_timeout'] >= 2 * $item['keepalive_interval'], 'OpenVPN timeout must be at least twice the interval');
        foreach (['remote_host', 'public_host'] as $key) {
            self::check($item[$key] === '' || self::host($item[$key]), "Invalid OpenVPN $key");
        }
        self::check(is_string($item['network']), 'Invalid OpenVPN network');
        if ($item['mode'] === 'client') {
            self::check($item['remote_host'] !== '', 'OpenVPN remote host required');
        } else {
            self::cidr($item['network'], true);
            $prefix = (int)explode('/', $item['network'])[1];
            self::check($prefix >= 16 && $prefix <= 29, 'OpenVPN server network must be /16 to /29');
        }
        foreach (self::items($item['push_routes']) as $route) {
            self::cidr($route, true);
        }
        foreach (self::items($item['push_dns']) as $dns) {
            self::check(is_string($dns) && filter_var($dns, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false, 'Invalid OpenVPN DNS');
        }
    }

    private static function ipsec(array $item): void
    {
        self::fields($item, ['enabled', 'version', 'local_address', 'remote_address', 'local_ts', 'remote_ts', 'local_id', 'remote_id',
            'auth_method', 'local_auth', 'remote_auth', 'psk', 'certificate_id', 'proposals', 'esp_proposals', 'start_action',
            'dpd_action', 'close_action', 'rekey_time', 'dpd_delay', 'life_time']);
        self::check(in_array($item['version'] ?? 2, [1, 2], true), 'Invalid IKE version');
        foreach (['local', 'remote'] as $side) {
            $address = $item[$side . '_address'] ?? ($side === 'local' ? '%any' : '');
            self::check($address === '%any' || self::host($address), "Invalid IPsec $side address");
            self::cidr($item[$side . '_ts'] ?? null);
            $id = $item[$side . '_id'] ?? null;
            self::check($id === null || (is_string($id) && preg_match('/\A[a-zA-Z0-9@][a-zA-Z0-9._:@-]{0,252}\z/', $id)), "Invalid IPsec $side ID");
        }
        foreach (['proposals', 'esp_proposals'] as $key) {
            foreach (self::items($item[$key] ?? []) as $proposal) {
                self::check(is_string($proposal) && preg_match('/\A[a-z0-9][a-z0-9_-]{0,126}\z/', $proposal), 'Invalid IPsec proposal');
            }
        }
        foreach (['rekey_time', 'dpd_delay', 'life_time'] as $field) {
            self::check(!isset($item[$field]) || self::number($item[$field], 0, 31536000), 'Invalid IPsec timer');
        }
        self::check(in_array($item['start_action'] ?? 'trap', ['none', 'trap', 'start'], true), 'Invalid IPsec start action');
        foreach (['dpd_action', 'close_action'] as $field) {
            self::check(in_array($item[$field] ?? 'clear', ['none', 'clear', 'trap', 'restart'], true), 'Invalid IPsec action');
        }
        $auth = $item['local_auth'] ?? 'psk';
        self::check(($item['remote_auth'] ?? 'psk') === $auth, 'Mismatched IPsec authentication');
        if ($auth === 'psk') {
            self::check(($item['auth_method'] ?? 'psk') === 'psk' && !isset($item['certificate_id'])
                && is_string($item['psk'] ?? null) && trim($item['psk']) !== '' && strlen($item['psk']) <= 512, 'Invalid IPsec PSK');
        } else {
            self::check($item['remote_address'] !== '%any' || isset($item['remote_id']), 'IPsec requires a remote certificate identity');
            self::check($auth === 'pubkey' && ($item['auth_method'] ?? 'cert') === 'cert' && !isset($item['psk'])
                && is_string($item['certificate_id'] ?? null) && preg_match(self::ID, $item['certificate_id']), 'Invalid IPsec certificate selection');
        }
    }
}
