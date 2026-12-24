<?php

namespace Coyote\LoadBalancer;

use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\LoadBalancerSubsystem;

class HaproxyService
{
    private string $socketPath = '/var/run/haproxy.sock';

    public function applyConfig(array $config): bool
    {
        return (new LoadBalancerSubsystem())->apply(['loadbalancer' => $config])['success'];
    }

    public function generateConfig(array $config, string $generation = 'current'): string
    {
        HaproxyConfig::check($config);
        if (!preg_match('/\A(?:current|[a-f0-9]{24})\z/', $generation)) {
            throw new \InvalidArgumentException('Invalid HAProxy certificate generation');
        }

        $template = file_get_contents(dirname(__DIR__, 3) . '/templates/haproxy.cfg.tpl');
        if (!$template) {
            throw new \RuntimeException('Missing HAProxy template');
        }
        $defaults = $config['defaults'] ?? [];
        $mode = $defaults['mode'] ?? 'http';
        $conf = strtr($template, [
            '{{defaults.mode}}' => $mode,
            '{{defaults.timeout_connect}}' => $defaults['timeout_connect'] ?? '5s',
            '{{defaults.timeout_client}}' => $defaults['timeout_client'] ?? '50s',
            '{{defaults.timeout_server}}' => $defaults['timeout_server'] ?? '50s',
        ]);

        if ($config['stats']['enabled'] ?? false) {
            $port = $config['stats']['port'] ?? 8404;
            $uri = $config['stats']['uri'] ?? '/stats';
            // This page has no authentication. Never expose it on WAN or LAN.
            $conf .= "\nlisten stats\n    bind 127.0.0.1:$port\n    mode http\n";
            $conf .= "    stats enable\n    stats uri $uri\n    stats refresh 10s\n";
        }
        foreach ($config['frontends'] ?? [] as $name => $frontend) {
            $conf .= $this->frontend($name, $frontend, $frontend['mode'] ?? $mode, $generation);
        }
        foreach ($config['backends'] ?? [] as $name => $backend) {
            $conf .= $this->backend($name, $backend, $backend['mode'] ?? $mode);
        }
        return $conf;
    }

    private function frontend(string $name, array $frontend, string $mode, string $generation): string
    {
        $conf = "\nfrontend $name\n    mode $mode\n    bind {$frontend['bind']}";
        if (isset($frontend['ssl_cert'])) {
            $conf .= " ssl crt /etc/haproxy/coyote-$generation-{$frontend['ssl_cert']}.pem";
        }
        $conf .= "\n";
        if (isset($frontend['maxconn'])) {
            $conf .= "    maxconn {$frontend['maxconn']}\n";
        }
        if (isset($frontend['timeout_client'])) {
            $conf .= "    timeout client {$frontend['timeout_client']}\n";
        }
        if ($mode === 'http') {
            $conf .= "    option httplog\n    option forwardfor\n";
            if ($frontend['http_request_add_header'] ?? false) {
                $proto = isset($frontend['ssl_cert']) ? 'https' : 'http';
                $conf .= "    http-request set-header X-Forwarded-Proto $proto\n";
            }
        } else {
            $conf .= "    option tcplog\n";
        }
        foreach ($frontend['acls'] ?? [] as $acl => $match) {
            $conf .= "    acl $acl $match\n";
        }
        foreach ($frontend['use_backend'] ?? [] as $rule) {
            $conf .= "    use_backend {$rule['backend']} if {$rule['condition']}\n";
        }
        return $conf . "    default_backend {$frontend['backend']}\n";
    }

    private function backend(string $name, array $backend, string $mode): string
    {
        $balance = $backend['balance'] ?? 'roundrobin';
        $conf = "\nbackend $name\n    mode $mode\n    balance $balance\n";
        foreach (['connect', 'server'] as $type) {
            if (isset($backend['timeout_' . $type])) {
                $conf .= "    timeout $type " . $backend['timeout_' . $type] . "\n";
            }
        }
        if (isset($backend['retries'])) {
            $conf .= "    retries {$backend['retries']}\n";
        }
        $check = $backend['health_check'] ?? true;
        if ($check && $mode === 'http') {
            $conf .= '    option httpchk ' . ($backend['health_check_path'] ?? 'GET /') . "\n";
        }
        if (isset($backend['cookie'])) {
            $conf .= "    cookie {$backend['cookie']} insert indirect nocache\n";
        }
        foreach ($backend['servers'] as $index => $server) {
            $serverName = HaproxyConfig::serverName($server, $index);
            $addr = $server['address'];
            if (str_contains($addr, ':')) {
                $addr = "[$addr]";
            }
            $port = $server['port'] ?? 80;
            $weight = $server['weight'] ?? 1;
            $conf .= "    server $serverName $addr:$port weight $weight";
            if ($check) {
                $conf .= ' check';
                if (isset($backend['check_interval'])) {
                    $conf .= " inter {$backend['check_interval']}";
                }
            }
            if (isset($backend['cookie'])) {
                $conf .= " cookie $serverName";
            }
            if ($server['backup'] ?? false) {
                $conf .= ' backup';
            }
            $conf .= "\n";
        }
        return $conf;
    }

    /**
     * Start HAProxy service.
     *
     * @return bool True if successful
     */
    public function start(): bool
    {
        return (new PrivilegedExecutor())->rcService('haproxy', 'start')['success'];
    }

    /**
     * Stop HAProxy service.
     *
     * @return bool True if successful
     */
    public function stop(): bool
    {
        return (new PrivilegedExecutor())->rcService('haproxy', 'stop')['success'];
    }

    /**
     * Reload HAProxy configuration (graceful).
     *
     * @return bool True if successful
     */
    public function reload(): bool
    {
        return (new PrivilegedExecutor())->rcService('haproxy', 'reload')['success'];
    }

    /**
     * Check if HAProxy is running.
     *
     * @return bool True if running
     */
    public function isRunning(): bool
    {
        exec('rc-service haproxy status 2>&1', $output, $returnCode);
        return $returnCode === 0;
    }

    /**
     * Send a command to HAProxy runtime API via socket.
     *
     * @param string $command Command to send
     * @return string|null Response or null on failure
     */
    public function sendCommand(string $command): ?string
    {
        if (!file_exists($this->socketPath)) {
            return null;
        }

        $socket = @fsockopen("unix://{$this->socketPath}", 0, $errno, $errstr, 5);
        if (!$socket) {
            return null;
        }

        fwrite($socket, $command . "\n");

        $response = '';
        while (!feof($socket)) {
            $response .= fgets($socket, 1024);
        }

        fclose($socket);

        return $response;
    }

    /**
     * Enable a server in a backend.
     *
     * @param string $backend Backend name
     * @param string $server Server name
     * @return bool True if successful
     */
    public function enableServer(string $backend, string $server): bool
    {
        $response = $this->sendCommand("enable server {$backend}/{$server}");
        return $response !== null;
    }

    /**
     * Disable a server in a backend.
     *
     * @param string $backend Backend name
     * @param string $server Server name
     * @return bool True if successful
     */
    public function disableServer(string $backend, string $server): bool
    {
        $response = $this->sendCommand("disable server {$backend}/{$server}");
        return $response !== null;
    }

    /**
     * Set server weight.
     *
     * @param string $backend Backend name
     * @param string $server Server name
     * @param int $weight New weight
     * @return bool True if successful
     */
    public function setServerWeight(string $backend, string $server, int $weight): bool
    {
        $response = $this->sendCommand("set server {$backend}/{$server} weight {$weight}");
        return $response !== null;
    }
}
