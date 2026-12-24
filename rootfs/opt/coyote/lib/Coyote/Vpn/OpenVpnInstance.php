<?php

namespace Coyote\Vpn;

class OpenVpnInstance
{
    private string $name;
    private array $config = [];

    public function __construct(string $name, array $config = [])
    {
        $this->name = $name;
        $this->config = array_merge($this->getDefaults(), $config);
    }

    private function getDefaults(): array
    {
        return [
            'mode' => 'server',
            'enabled' => true,
            'protocol' => 'udp',
            'port' => 1194,
            'device' => 'tun',
            'network' => '10.8.0.0/24',
            'cipher' => 'AES-256-GCM',
            'auth' => 'SHA256',
            'push_routes' => [],
            'push_dns' => [],
            'client_to_client' => false,
            'keepalive_interval' => 10,
            'keepalive_timeout' => 120,
            'public_host' => '',
            'remote_host' => '',
            'remote_port' => 1194,
        ];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function mode(string $mode): static
    {
        $this->config['mode'] = $mode;
        return $this;
    }

    public function enabled(bool $enabled = true): static
    {
        $this->config['enabled'] = $enabled;
        return $this;
    }

    public function protocol(string $protocol): static
    {
        $this->config['protocol'] = $protocol;
        return $this;
    }

    public function port(int $port): static
    {
        $this->config['port'] = $port;
        return $this;
    }

    public function device(string $device): static
    {
        $this->config['device'] = $device;
        return $this;
    }

    public function network(string $network): static
    {
        $this->config['network'] = $network;
        return $this;
    }

    public function cipher(string $cipher): static
    {
        $this->config['cipher'] = $cipher;
        return $this;
    }

    public function auth(string $auth): static
    {
        $this->config['auth'] = $auth;
        return $this;
    }

    public function pushRoutes(array $routes): static
    {
        $this->config['push_routes'] = $routes;
        return $this;
    }

    public function pushDns(array $dns): static
    {
        $this->config['push_dns'] = $dns;
        return $this;
    }

    public function clientToClient(bool $enabled): static
    {
        $this->config['client_to_client'] = $enabled;
        return $this;
    }

    public function keepaliveInterval(int $seconds): static
    {
        $this->config['keepalive_interval'] = $seconds;
        return $this;
    }

    public function keepaliveTimeout(int $seconds): static
    {
        $this->config['keepalive_timeout'] = $seconds;
        return $this;
    }

    public function remoteHost(string $host): static
    {
        $this->config['remote_host'] = $host;
        return $this;
    }

    public function remotePort(int $port): static
    {
        $this->config['remote_port'] = $port;
        return $this;
    }

    public function toArray(): array
    {
        return $this->config;
    }

    public static function fromArray(string $name, array $config): static
    {
        return new static($name, $config);
    }

    public function validate(): array
    {
        try {
            VpnValidator::validate(['openvpn' => ['instances' => [$this->name => $this->config]]]);
            return [];
        } catch (\InvalidArgumentException $e) {
            return [$e->getMessage()];
        }
    }
}
