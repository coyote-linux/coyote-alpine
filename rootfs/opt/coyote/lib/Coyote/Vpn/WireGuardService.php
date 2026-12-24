<?php

namespace Coyote\Vpn;

use Coyote\System\PrivilegedExecutor;

class WireGuardService
{
    public const CONFIG_DIR = '/run/coyote-vpn/wireguard';

    private string $wgBinary = '/usr/bin/wg';
    private string $ipBinary = '/sbin/ip';

    public function generateConfig(string $name, array $interface): string
    {
        VpnValidator::validate(['wireguard' => ['interfaces' => [$name => $interface]]]);
        $privateKey = $interface['private_key'] ?? '';

        $lines = [
            '[Interface]',
            'PrivateKey = ' . $privateKey,
            'Address = ' . trim((string)($interface['address'] ?? '')),
        ];

        $listenPort = (int)($interface['listen_port'] ?? 51820);
        if ($listenPort > 0) {
            $lines[] = 'ListenPort = ' . $listenPort;
        }

        // DNS is for exported clients. The router owns its resolver configuration.
        $mtu = (int)($interface['mtu'] ?? 0);
        if ($mtu > 0) {
            $lines[] = 'MTU = ' . $mtu;
        }

        $peers = is_array($interface['peers'] ?? null) ? $interface['peers'] : [];

        foreach ($peers as $peer) {
            if (!is_array($peer)) {
                continue;
            }

            $publicKey = trim((string)($peer['public_key'] ?? ''));
            if ($publicKey === '') {
                continue;
            }

            $lines[] = '';
            $lines[] = '[Peer]';
            $lines[] = 'PublicKey = ' . $publicKey;

            $allowedIps = trim((string)($peer['allowed_ips'] ?? ''));
            if ($allowedIps !== '') {
                $lines[] = 'AllowedIPs = ' . $allowedIps;
            }

            $endpoint = trim((string)($peer['endpoint'] ?? ''));
            if ($endpoint !== '') {
                $lines[] = 'Endpoint = ' . $endpoint;
            }

            $keepalive = (int)($peer['persistent_keepalive'] ?? 0);
            if ($keepalive > 0) {
                $lines[] = 'PersistentKeepalive = ' . $keepalive;
            }

            $presharedKey = trim((string)($peer['preshared_key'] ?? ''));
            if ($presharedKey !== '') {
                $lines[] = 'PresharedKey = ' . $presharedKey;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    public function generateKeyPair(): array
    {
        $privateKey = '';
        exec($this->wgBinary . ' genkey 2>&1', $output, $returnCode);

        if ($returnCode === 0 && !empty($output)) {
            $privateKey = trim((string)$output[0]);
        }

        if ($privateKey === '') {
            return [
                'private_key' => '',
                'public_key' => '',
            ];
        }

        return [
            'private_key' => $privateKey,
            'public_key' => $this->getPublicKey($privateKey),
        ];
    }

    public function generatePresharedKey(): string
    {
        exec($this->wgBinary . ' genpsk 2>&1', $output, $returnCode);

        if ($returnCode !== 0 || empty($output)) {
            return '';
        }

        return trim((string)$output[0]);
    }

    public function getPublicKey(string $privateKey): string
    {
        $privateKey = trim($privateKey);

        if ($privateKey === '') {
            return '';
        }

        // Do not expose private keys through a shell's process arguments.
        $process = proc_open([$this->wgBinary, 'pubkey'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return '';
        }
        $written = @fwrite($pipes[0], $privateKey);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0 && $written === strlen($privateKey) ? trim((string)$output) : '';
    }

    public function isInterfaceUp(string $name): bool
    {
        $process = proc_open([$this->ipBinary, 'link', 'show', 'dev', $name], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0 && preg_match('/<[^>]*\bUP\b[^>]*>/', (string)$output);
    }

    public function getStatus(string $name): array
    {
        $result = (new PrivilegedExecutor())->execute('wg-show', [$name]);
        if (!$result['success']) {
            return [
                'name' => $name,
                'up' => false,
                'interface' => ['name' => $name],
                'peers' => [],
            ];
        }

        $status = $this->parseWgShowOutput(explode("\n", $result['output']));
        $status['name'] = $name;
        $status['up'] = $this->isInterfaceUp($name);

        return $status;
    }

    public function getInterfaceStatus(array $configured = []): array
    {
        $names = array_fill_keys(array_keys($configured), true);

        $result = (new PrivilegedExecutor())->execute('wg-show', ['interfaces']);
        if ($result['success'] && $result['output'] !== '') {
            $joined = trim($result['output']);
            $runningInterfaces = preg_split('/\s+/', $joined);

            if (is_array($runningInterfaces)) {
                foreach ($runningInterfaces as $runningInterface) {
                    $runningInterface = trim($runningInterface);
                    if ($runningInterface !== '') {
                        $names[$runningInterface] = true;
                    }
                }
            }
        }

        $status = [];

        foreach (array_keys($names) as $name) {
            $status[$name] = $this->getStatus($name);
        }

        ksort($status);

        return $status;
    }

    public function getPeerStatus(string $interfaceName, string $publicKey): array
    {
        $status = $this->getStatus($interfaceName);
        $peers = is_array($status['peers'] ?? null) ? $status['peers'] : [];

        foreach ($peers as $key => $peerStatus) {
            if ($key === $publicKey || (string)($peerStatus['public_key'] ?? '') === $publicKey) {
                return $peerStatus;
            }
        }

        return [
            'public_key' => $publicKey,
            'latest_handshake' => 'never',
            'transfer' => '0 B received, 0 B sent',
        ];
    }

    private function parseWgShowOutput(array $lines): array
    {
        $status = [
            'interface' => [],
            'peers' => [],
        ];

        $currentPeer = '';

        foreach ($lines as $line) {
            $line = trim((string)$line);

            if ($line === '') {
                continue;
            }

            if (strpos($line, 'interface: ') === 0) {
                $status['interface']['name'] = trim(substr($line, 11));
                $currentPeer = '';
                continue;
            }

            if (strpos($line, 'peer: ') === 0) {
                $currentPeer = trim(substr($line, 6));
                $status['peers'][$currentPeer] = [
                    'public_key' => $currentPeer,
                    'latest_handshake' => 'never',
                    'transfer' => '0 B received, 0 B sent',
                ];
                continue;
            }

            if ($currentPeer === '') {
                if (strpos($line, 'public key: ') === 0) {
                    $status['interface']['public_key'] = trim(substr($line, 12));
                    continue;
                }

                if (strpos($line, 'listening port: ') === 0) {
                    $status['interface']['listening_port'] = (int)trim(substr($line, 16));
                    continue;
                }

                continue;
            }

            if (strpos($line, 'endpoint: ') === 0) {
                $status['peers'][$currentPeer]['endpoint'] = trim(substr($line, 10));
                continue;
            }

            if (strpos($line, 'allowed ips: ') === 0) {
                $status['peers'][$currentPeer]['allowed_ips'] = trim(substr($line, 13));
                continue;
            }

            if (strpos($line, 'latest handshake: ') === 0) {
                $status['peers'][$currentPeer]['latest_handshake'] = trim(substr($line, 18));
                continue;
            }

            if (strpos($line, 'transfer: ') === 0) {
                $status['peers'][$currentPeer]['transfer'] = trim(substr($line, 10));
                continue;
            }

            if (strpos($line, 'persistent keepalive: ') === 0) {
                $status['peers'][$currentPeer]['persistent_keepalive'] = trim(substr($line, 22));
            }
        }

        return $status;
    }
}
