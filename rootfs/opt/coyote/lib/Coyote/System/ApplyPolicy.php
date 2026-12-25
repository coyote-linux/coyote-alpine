<?php

namespace Coyote\System;

use Coyote\Config\ConfigValidator;
use Coyote\Config\RunningConfig;
use Coyote\Config\ServiceAccess;
use InvalidArgumentException;

/**
 * The privilege boundary. Accept only the operations emitted by Coyote.
 * Requests contain [operation, string arguments, optional file contents].
 */
final class ApplyPolicy
{
    public const MAX_REQUEST = 8 * 1024 * 1024;

    private const IFACE = '/\A[a-zA-Z0-9_][a-zA-Z0-9_.:-]{0,14}\z/';
    private const NAME = '/\A[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,63}\z/';
    private const HOST = '/\A[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\z/';
    private const SERVER = '/\A[a-zA-Z0-9:][a-zA-Z0-9.:-]{0,252}\z/';

    public static function decode(string $request): array
    {
        if (strlen($request) > self::MAX_REQUEST) {
            throw new InvalidArgumentException('Request too large');
        }
        $fields = json_decode($request, false, 4, JSON_THROW_ON_ERROR);
        if (!is_array($fields) || count($fields) !== 3 || !is_string($fields[0])
            || !is_array($fields[1]) || !is_string($fields[2])) {
            throw new InvalidArgumentException('Expected a single helper request');
        }

        [$operation, $args, $data] = $fields;
        foreach ($args as $arg) {
            if (!is_string($arg) || strlen($arg) > 255 || preg_match('/[\x00-\x1f\x7f]/', $arg)) {
                throw new InvalidArgumentException('Invalid command argument');
            }
        }

        $a = $args[0] ?? '';
        $b = $args[1] ?? '';
        $valid = match ($operation) {
            'write-file' => count($args) === 1 && self::validFile($a, $data),
            'write-system-config' => $args === ['config'] || $args === ['users'],
            'write-webadmin-pem' => !$args && self::validPem($data),
            'vpn-check', 'vpn-apply', 'haproxy-check', 'haproxy-apply' =>
                !$args && self::validSection($data),
            'nft-check', 'nft-load' => !$args && self::validRuleset($data),
            default => $data === '' && match ($operation) {
                'reboot', 'poweroff', 'mount-ro', 'mount-rw', 'init-cert-store',
                'init-firmware-staging', 'nft-flush', 'nft-json', 'nft-list' => !$args,
                'write-symlink' => count($args) === 2 && $a === '/etc/localtime'
                    && str_starts_with($b, '/usr/share/zoneinfo/') && self::validZone(substr($b, 20)),
                'webadmin-acme' => $args === ['status'] || $args === ['disable']
                    || (count($args) === 2 && in_array($a, ['stage', 'issue'], true)
                    && \Coyote\Certificate\AcmeService::validDomain($b)),
                'set-hostname' => count($args) === 1 && preg_match(self::HOST, $a),
                'modprobe' => $args === ['8021q'],
                'sysctl' => $args === ['-w', 'net.ipv4.ip_forward=1']
                    || $args === ['-w', 'net.ipv6.conf.all.forwarding=1'],
                'rc-service' => count($args) === 2 && self::validService($a, $b),
                'ip' => self::validIpCommand($args),
                'bridge' => BridgeLinks::validRequest($args),
                'dhcpcd' => self::validDhcpClient($args),
                'start-pppoe' => count($args) === 3 && preg_match(self::IFACE, $a)
                    && $b !== '' && $args[2] !== '',
                'stop-pppoe', 'qos-clear' => count($args) === 1 && preg_match(self::IFACE, $a),
                'qos-apply' => count($args) === 2 && preg_match(self::IFACE, $a)
                    && preg_match('/\A[1-9][0-9]{0,8}\z/', $b),
                'nft-set' => count($args) === 1 && preg_match(self::NAME, $a),
                'nft-add', 'nft-delete' => count($args) === 2 && preg_match(self::NAME, $a)
                    && self::address($b),
                'swanctl' => in_array($args, [['--load-all'], ['--list-sas'], ['--list-conns']], true)
                    || (count($args) === 3 && preg_match(self::NAME, $args[2])
                    && in_array([$a, $b], [['--list-sas', '--ike'], ['--initiate', '--child'], ['--terminate', '--child']], true)),
                'wg-show' => count($args) === 1 && preg_match(self::IFACE, $a) && $a !== 'all',
                default => false,
            },
        };
        if (!$valid) {
            throw new InvalidArgumentException('Operation or arguments not permitted');
        }
        return $fields;
    }

    // Each activation validates its own schema again before rendering any files.
    private static function validSection(string $data): bool
    {
        $value = json_decode($data, false, 64, JSON_THROW_ON_ERROR);
        return $value instanceof \stdClass || $value === [];
    }

    private static function validService(string $service, string $action): bool
    {
        $allowed = match ($service) {
            'lighttpd' => ['restart', 'reload'],
            'dropbear' => ['restart', 'status'],
            'dnsmasq' => ['start', 'stop', 'restart', 'status', 'checkconfig'],
            'haproxy' => ['start', 'stop', 'restart', 'reload'],
            'syslog', 'ntpd', 'crond', 'strongswan' => ['start', 'stop', 'restart', 'status'],
            default => str_starts_with($service, 'openvpn.') && preg_match(self::NAME, substr($service, 8))
                ? ['start', 'stop', 'restart', 'status'] : [],
        };
        return in_array($action, $allowed, true);
    }

    private static function address(string $value): bool
    {
        $parts = explode('/', $value, 2);
        return filter_var($parts[0], FILTER_VALIDATE_IP) !== false
            && (!isset($parts[1]) || (preg_match('/\A[0-9]{1,3}\z/', $parts[1])
            && (int)$parts[1] <= (str_contains($parts[0], ':') ? 128 : 32)));
    }

    private static function validIpCommand(array $args): bool
    {
        $prefix = array_slice($args, 0, 2);
        if ($prefix === ['addr', 'add']) {
            return count($args) === 5 && self::address($args[2])
                && $args[3] === 'dev' && preg_match(self::IFACE, $args[4]);
        }
        if ($prefix === ['addr', 'flush']) {
            return count($args) === 4 && $args[2] === 'dev' && preg_match(self::IFACE, $args[3]);
        }
        if ($prefix === ['link', 'set']) {
            if (!preg_match(self::IFACE, $args[2] ?? '')) {
                return false;
            }
            return (count($args) === 4 && in_array($args[3], ['up', 'down'], true))
                || (count($args) === 5 && match ($args[3]) {
                    'mtu' => preg_match('/\A[0-9]{2,5}\z/', $args[4]) && (int)$args[4] >= 68 && (int)$args[4] <= 65535,
                    'address' => preg_match('/\A(?:[0-9a-f]{2}:){5}[0-9a-f]{2}\z/i', $args[4]),
                    default => false,
                });
        }
        if ($prefix === ['link', 'del']) {
            return count($args) === 6 && $args[2] === 'dev'
                && preg_match(self::IFACE, $args[3])
                && preg_match('/\.[1-9][0-9]{0,3}\z/', $args[3])
                && array_slice($args, 4) === ['type', 'vlan'];
        }
        if ($prefix === ['link', 'add']) {
            return count($args) === 10 && $args[2] === 'link' && preg_match(self::IFACE, $args[3])
                && $args[4] === 'name' && preg_match(self::IFACE, $args[5])
                && $args[5] === $args[3] . '.' . $args[9]
                && array_slice($args, 6, 3) === ['type', 'vlan', 'id']
                && preg_match('/\A[1-9][0-9]{0,3}\z/', $args[9]) && (int)$args[9] <= 4094;
        }

        if (($args[0] ?? '') === '-6') {
            array_shift($args);
        }
        if ($args === ['route', 'del', 'default']) {
            return true;
        }
        if (($args[0] ?? '') !== 'route' || !in_array($args[1] ?? '', ['add', 'replace', 'del'], true)
            || (($args[2] ?? '') !== 'default' && ($args[1] === 'add' || !self::address($args[2] ?? '')))) {
            return false;
        }
        $i = 3;
        foreach (['via', 'dev', 'metric'] as $option) {
            if (($args[$i] ?? '') !== $option) {
                continue;
            }
            $value = $args[$i + 1] ?? '';
            $valid = match ($option) {
                'via' => filter_var($value, FILTER_VALIDATE_IP),
                'dev' => preg_match(self::IFACE, $value),
                'metric' => preg_match('/\A[1-9][0-9]{0,9}\z/', $value),
            };
            if (!$valid) {
                return false;
            }
            $i += 2;
        }
        return $i === count($args);
    }

    private static function validDhcpClient(array $args): bool
    {
        if (!preg_match(self::IFACE, array_pop($args) ?? '')) {
            return false;
        }
        if ($args === ['-x'] || $args === ['-n']) {
            return true;
        }
        if (array_splice($args, 0, 3) !== ['-b', '-t', '0']) {
            return false;
        }
        if (($args[0] ?? '') === '-C' && array_splice($args, 0, 2)
            !== ['-C', 'resolv.conf']) {
            return false;
        }
        return !$args || (count($args) === 2 && $args[0] === '-h' && preg_match(self::SERVER, $args[1]));
    }

    private static function validZone(string $zone): bool
    {
        return preg_match('~\A[A-Za-z0-9_+-]+(?:/[A-Za-z0-9_+-]+)*\z~', $zone)
            && is_file('/usr/share/zoneinfo/' . $zone);
    }

    private static function validFile(string $path, string $data): bool
    {
        // conf.d is sourced by OpenRC. Match complete generated assignments,
        // never allow arbitrary shell fragments or additional daemon options.
        return match ($path) {
            '/etc/hostname' => str_ends_with($data, "\n") && preg_match(self::HOST, substr($data, 0, -1)),
            '/etc/timezone' => str_ends_with($data, "\n") && self::validZone(substr($data, 0, -1)),
            '/etc/hosts' => preg_match('/\A127\.0\.0\.1\tlocalhost\n127\.0\.1\.1\t[a-zA-Z0-9_.-]+ [a-zA-Z0-9-]+\n::1\t\tlocalhost ip6-localhost ip6-loopback\n\z/', $data),
            '/etc/resolv.conf' => preg_match('/\A(?:# Generated by resolvconf\n)?(?:search [a-zA-Z0-9_. -]+\n)?(?:nameserver [0-9a-fA-F.:]+\n)*\z/', $data),
            '/etc/conf.d/dropbear' => preg_match('/\ADROPBEAR_PORT=([1-9][0-9]{0,4})\n\z/', $data, $matches)
                && (int)$matches[1] <= 65535 && (int)$matches[1] !== 443,
            '/etc/conf.d/syslog' => self::validSyslogFile($data),
            '/etc/conf.d/ntpd' => preg_match('/\ANTPD_OPTS="-N(?: -p [a-zA-Z0-9:][a-zA-Z0-9.:-]{0,252})+"\n\z/', $data),
            '/etc/dnsmasq.d/dhcp.conf' => self::validDhcpFile($data),
            default => false,
        };
    }

    private static function validSyslogFile(string $data): bool
    {
        if ($data === "SYSLOGD_OPTS=\"-L\"\n") {
            return true;
        }
        if (preg_match('/\ASYSLOG_TCP_HOST="([a-zA-Z0-9.:-]+)"\nSYSLOG_TCP_PORT="([1-9][0-9]{0,4})"\n\z/', $data, $m)) {
            return ConfigValidator::validServer($m[1]) && (int)$m[2] <= 65535;
        }
        if (preg_match('/\ASYSLOGD_OPTS="-L -R (?:\[([a-fA-F0-9:.]+)\]|([a-zA-Z0-9.-]+)):([1-9][0-9]{0,4})"\n\z/', $data, $m)) {
            return (int)$m[3] <= 65535 && ($m[1] !== ''
                ? filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                : ConfigValidator::validServer($m[2]));
        }
        return false;
    }

    private static function validDhcpFile(string $data): bool
    {
        if ($data === '') {
            return true;
        }
        foreach (explode("\n", rtrim($data, "\n")) as $line) {
            if ($line === 'port=0' || $line === 'no-resolv'
                || (str_starts_with($line, 'no-dhcp-interface=')
                    && preg_match(self::IFACE, substr($line, strlen('no-dhcp-interface='))))
                || (str_starts_with($line, 'server=') && filter_var(substr($line, 7), FILTER_VALIDATE_IP))) {
                continue;
            }
            if (!preg_match('/\A(?:interface|dhcp-range|dhcp-option|domain|dhcp-host)=[a-zA-Z0-9_:.,-]+\z/', $line)) {
                return false;
            }
        }
        return true;
    }

    private static function validPem(string $pem): bool
    {
        // OpenSSL also accepts file:// URIs. Only parse inline PEM text.
        if (!str_starts_with($pem, '-----BEGIN ') || str_contains($pem, "\0")) {
            return false;
        }
        $certificate = @openssl_x509_read($pem);
        $key = @openssl_pkey_get_private($pem);
        return $certificate && $key && openssl_x509_check_private_key($certificate, $key);
    }

    private static function validRuleset(string $data): bool
    {
        // Only complete Coyote table declarations, never CLI commands, file
        // includes or line continuations. nft handles the actual rule syntax.
        if ($data === '' || str_contains($data, '\\') || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $data)
            || preg_match('/\b(?:include|import|export|monitor)\b/i', $data)) {
            return false;
        }
        $depth = 0;
        $seenTable = false;
        $flush = false;
        foreach (explode("\n", $data) as $line) {
            $line = trim(preg_replace('/"[^"]*"|#.*/', '', $line));
            if ($line === '') {
                continue;
            }
            if (str_contains($line, '"')) {
                return false;
            }
            if ($depth === 0) {
                if ($line === 'flush ruleset' && !$seenTable) {
                    $flush = true;
                    continue;
                }
                if (!preg_match('/\Atable inet (?:filter|nat|mangle) \{\z/', $line)) {
                    return false;
                }
                $seenTable = true;
            }
            $length = strlen($line);
            for ($i = 0; $i < $length; ++$i) {
                $char = $line[$i];
                if ($char === '{') {
                    ++$depth;
                } elseif ($char === '}' && (--$depth < 0 || ($depth === 0 && $line !== '}'))) {
                    return false;
                }
            }
        }
        // A snapshot of a disabled firewall contains only the flush.
        return $depth === 0 && ($seenTable || $flush);
    }

    public static function validateConfig(array $current, array $candidate, bool $credentialsOnly): void
    {
        if (($candidate['system']['root_password_hash'] ?? null) !== ($current['system']['root_password_hash'] ?? null)) {
            throw new InvalidArgumentException('Root credentials cannot be changed from WebAdmin');
        }
        if ($credentialsOnly) {
            $users = $candidate['users'] ?? [];
            $hash = is_array($users) ? LocalCredentials::passwordHash($users, 'admin') : null;
            if (!$hash) {
                throw new InvalidArgumentException('Missing WebAdmin credentials');
            }
            // Rotation can only update the admin hash, never add another
            // identity, grant a role, or import settings from a pending draft.
            $current['users'] ??= [];
            $found = false;
            foreach ($current['users'] as $index => $user) {
                if (($user['username'] ?? '') === 'admin') {
                    $current['users'][$index]['password_hash'] = $hash;
                    $found = true;
                }
            }
            if (!$found) {
                throw new InvalidArgumentException('Only the local console can create an administrator');
            }
            if ($candidate !== $current) {
                throw new InvalidArgumentException('Password update changed other settings');
            }
            return;
        }
        if (($candidate['users'] ?? []) !== ($current['users'] ?? [])) {
            throw new InvalidArgumentException('Configuration changes cannot replace credentials');
        }
        if ((new ConfigValidator())->validate($candidate)) {
            throw new InvalidArgumentException('Invalid system configuration');
        }

        // Moving SSH onto a granted service port would bypass its host list.
        $sshPort = $candidate['services']['ssh']['port'] ?? 22;
        if ($sshPort === 53 && ($candidate['services']['dns']['enabled'] ?? false)) {
            throw new InvalidArgumentException('Choose a different SSH port before enabling DNS forwarding on port 53.');
        }
        if ($sshPort !== ($current['services']['ssh']['port'] ?? 22)) {
            foreach (ServiceAccess::grants(new RunningConfig($candidate)) as $grant) {
                if ($grant['protocol'] === 'tcp' && (int)$grant['destination_port'] === $sshPort) {
                    throw new InvalidArgumentException('Remove the router service permission on the new SSH port first.');
                }
            }
        }

        // These values are also used by the boot-time generator, outside the helper.
        foreach ($candidate['network']['interfaces'] ?? [] as $iface) {
            if (!preg_match(self::IFACE, $iface['name'] ?? '')) {
                throw new InvalidArgumentException('Invalid network interface name');
            }
        }
        $servers = (array)($candidate['services']['ntp']['servers'] ?? []);
        $servers[] = $candidate['system']['timeserver'] ?? '';
        foreach ($servers as $server) {
            if ($server !== '' && !preg_match(self::SERVER, $server)) {
                throw new InvalidArgumentException('Invalid NTP server');
            }
        }
        $dhcp = $candidate['services']['dhcpd'] ?? [];
        array_walk_recursive($dhcp, static function ($value): void {
            if (is_string($value) && preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Invalid DHCP server value');
            }
        });
    }
}
