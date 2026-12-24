<?php

namespace Coyote\LoadBalancer;

use InvalidArgumentException;

/** The same structured input is checked for drafts, persisted config and root operations. */
final class HaproxyConfig
{
    public static function validate(array $section): array
    {
        try {
            self::check($section);
            return [];
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
    }

    public static function check(array $section): void
    {
        self::fields($section, ['enabled', 'defaults', 'stats', 'frontends', 'backends'], 'settings');
        self::boolean($section, 'enabled');
        $defaults = $section['defaults'] ?? [];
        self::fields($defaults, ['mode', 'timeout_connect', 'timeout_client', 'timeout_server'], 'defaults');
        $mode = self::mode($defaults, 'http');
        self::timeouts($defaults);

        $stats = $section['stats'] ?? [];
        self::fields($stats, ['enabled', 'port', 'uri'], 'statistics');
        self::boolean($stats, 'enabled');
        self::integer($stats['port'] ?? 8404, 1, 65535, 'statistics port');
        self::pattern($stats['uri'] ?? '/stats', '#\A/[a-zA-Z0-9._~/-]{0,255}\z#', 'statistics URI');

        $backends = $section['backends'] ?? [];
        $frontends = $section['frontends'] ?? [];
        if (!is_array($backends) || !is_array($frontends)) {
            throw new InvalidArgumentException('Invalid HAProxy frontend or backend collection');
        }
        if (($section['enabled'] ?? false) && !$frontends && empty($stats['enabled'])) {
            throw new InvalidArgumentException('Enable a frontend or local statistics before starting HAProxy');
        }
        foreach ($backends as $name => $backend) {
            self::name($name);
            self::fields($backend, ['mode', 'balance', 'servers', 'health_check', 'health_check_path',
                'cookie', 'timeout_connect', 'timeout_server', 'check_interval', 'retries'], "backend $name");
            self::backend($backend, self::mode($backend, $mode));
        }

        $listeners = [];
        if ($stats['enabled'] ?? false) {
            self::listener('127.0.0.1:' . ($stats['port'] ?? 8404), $listeners);
        }
        foreach ($frontends as $name => $frontend) {
            self::name($name);
            self::fields($frontend, ['bind', 'mode', 'backend', 'maxconn', 'ssl_cert', 'timeout_client',
                'http_request_add_header', 'acls', 'use_backend'], "frontend $name");
            self::listener($frontend['bind'] ?? '', $listeners);
            self::boolean($frontend, 'http_request_add_header');
            self::timeouts($frontend);
            if (isset($frontend['maxconn'])) {
                self::integer($frontend['maxconn'], 1, 1000000, 'maximum connections');
            }
            if (isset($frontend['ssl_cert'])) {
                self::pattern($frontend['ssl_cert'], '/\Acert_[a-f0-9]{8}\z/', 'server certificate ID');
            }
            $frontendMode = self::mode($frontend, $mode);
            $targets = [$frontend['backend'] ?? null];
            $acls = $frontend['acls'] ?? [];
            $rules = $frontend['use_backend'] ?? [];
            if (!is_array($acls) || !is_array($rules) || !array_is_list($rules)
                || ($frontendMode !== 'http' && $acls)) {
                throw new InvalidArgumentException('Invalid HAProxy routing rules');
            }
            // Only named HTTP path or host matches. Never accept arbitrary HAProxy expressions.
            foreach ($acls as $acl => $match) {
                self::name($acl);
                self::pattern($match, '#\A(?:path_beg /[a-zA-Z0-9._~/-]{0,255}|hdr\(host\) -i [a-zA-Z0-9][a-zA-Z0-9.-]{0,252})\z#', 'HTTP match');
            }
            foreach ($rules as $rule) {
                self::fields($rule, ['backend', 'condition'], 'routing rule');
                if (!is_string($rule['condition'] ?? null) || !isset($acls[$rule['condition']])) {
                    throw new InvalidArgumentException('Unknown HAProxy route condition');
                }
                $targets[] = $rule['backend'] ?? null;
            }
            foreach ($targets as $target) {
                if (!is_string($target) || !isset($backends[$target])
                    || self::mode($backends[$target], $mode) !== $frontendMode) {
                    throw new InvalidArgumentException("Frontend $name requires an existing backend with matching mode");
                }
            }
        }
    }

    private static function backend(array $backend, string $mode): void
    {
        self::boolean($backend, 'health_check');
        self::timeouts($backend);
        if (isset($backend['retries'])) {
            self::integer($backend['retries'], 1, 100, 'retries');
        }
        $balance = $backend['balance'] ?? 'roundrobin';
        if (!in_array($balance, ['roundrobin', 'leastconn', 'source', 'first', 'uri', 'random'], true)
            || ($mode === 'tcp' && ($balance === 'uri' || isset($backend['cookie'])))) {
            throw new InvalidArgumentException('Invalid HAProxy balancing or cookie settings for this mode');
        }
        if (isset($backend['cookie'])) {
            self::pattern($backend['cookie'], '/\A[a-zA-Z0-9_-]{1,64}\z/', 'cookie name');
        }
        if (isset($backend['health_check_path'])) {
            self::pattern($backend['health_check_path'],
                '#\A(?:GET|HEAD|OPTIONS) /[a-zA-Z0-9._~/?=&-]{0,255}(?: HTTP/1\.[01])?\z#', 'HTTP health check');
        }
        $servers = $backend['servers'] ?? [];
        if (!is_array($servers) || !array_is_list($servers) || !$servers) {
            throw new InvalidArgumentException('Each HAProxy backend requires at least one server');
        }
        $seen = [];
        foreach ($servers as $index => $server) {
            self::fields($server, ['name', 'address', 'port', 'weight', 'backup'], 'server');
            $address = $server['address'] ?? '';
            if (!is_string($address) || (!filter_var($address, FILTER_VALIDATE_IP)
                && !(preg_match('/[a-zA-Z]/', $address) && filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))) {
                throw new InvalidArgumentException('Expected an IP address or hostname for each HAProxy server');
            }
            self::pattern($server['name'] ?? 'srv', '/\A[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,63}\z/', 'server name');
            $name = self::serverName($server, $index);
            if (isset($seen[$name])) {
                throw new InvalidArgumentException('Duplicate HAProxy server name');
            }
            $seen[$name] = true;
            self::boolean($server, 'backup');
            self::integer($server['port'] ?? 80, 1, 65535, 'server port');
            self::integer($server['weight'] ?? 1, 0, 256, 'server weight');
        }
    }

    public static function serverName(array $server, int $index): string
    {
        return $server['name'] ?? 'srv' . ($index + 1);
    }

    private static function listener(mixed $bind, array &$listeners): void
    {
        if (!is_string($bind) || !preg_match('/\A(\*|[0-9.]+|\[[0-9a-fA-F:.]+\]):([1-9][0-9]{0,4})\z/', $bind, $parts)
            || (int)$parts[2] > 65535) {
            throw new InvalidArgumentException('Expected a bind address and port like *:80 or [::1]:8080');
        }
        $host = $parts[1] === '*' ? '0.0.0.0' : trim($parts[1], '[]');
        $v6 = str_starts_with($parts[1], '[');
        if (!filter_var($host, FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)) {
            throw new InvalidArgumentException('Invalid HAProxy bind address');
        }
        $key = ($v6 ? 'v6:' : 'v4:') . $parts[2];
        $host = inet_ntop(inet_pton($host));
        $any = $v6 ? '::' : '0.0.0.0';
        if (isset($listeners[$key][$host]) || isset($listeners[$key][$any]) || ($host === $any && isset($listeners[$key]))) {
            throw new InvalidArgumentException('Overlapping HAProxy listeners');
        }
        $listeners[$key][$host] = true;
    }

    private static function fields(mixed $value, array $allowed, string $label): void
    {
        if (!is_array($value) || array_diff(array_keys($value), $allowed) || in_array(null, $value, true)) {
            throw new InvalidArgumentException("Invalid or unsupported HAProxy fields in $label");
        }
    }

    private static function name(mixed $value): void
    {
        self::pattern($value, '/\A[a-zA-Z][a-zA-Z0-9_-]{0,31}\z/', 'name');
        if (in_array($value, ['new', 'stats', 'GLOBAL'], true)) {
            throw new InvalidArgumentException('Reserved HAProxy name');
        }
    }

    private static function pattern(mixed $value, string $regex, string $label): void
    {
        if (!is_string($value) || !preg_match($regex, $value)) {
            throw new InvalidArgumentException("Invalid HAProxy $label");
        }
    }

    private static function integer(mixed $value, int $min, int $max, string $label): void
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("HAProxy $label must be between $min and $max");
        }
    }

    private static function boolean(array $values, string $key): void
    {
        if (isset($values[$key]) && !is_bool($values[$key])) {
            throw new InvalidArgumentException("Invalid HAProxy $key flag");
        }
    }

    private static function mode(array $section, string $default): string
    {
        $mode = $section['mode'] ?? $default;
        if (!in_array($mode, ['http', 'tcp'], true)) {
            throw new InvalidArgumentException('HAProxy mode must be http or tcp');
        }
        return $mode;
    }

    private static function timeouts(array $values): void
    {
        foreach (['timeout_server', 'timeout_connect', 'timeout_client', 'check_interval'] as $key) {
            if (!isset($values[$key])) {
                continue;
            }
            $time = $values[$key];
            if (!is_string($time) || !preg_match('/\A([1-9][0-9]{0,9})(ms|s|m|h|d)?\z/', $time, $parts)
                || $parts[1] * (['ms' => 1, 's' => 1000, 'm' => 60000, 'h' => 3600000, 'd' => 86400000][$parts[2] ?? 'ms']) > 2147483647) {
                throw new InvalidArgumentException("Invalid HAProxy $key duration");
            }
        }
    }
}
