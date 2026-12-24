<?php

namespace Coyote\System;

/**
 * Submit one operation to the root-owned helper. No arguments, credentials or
 * caller-controlled paths are passed to doas. The helper enforces the policy.
 */
class PrivilegedExecutor
{
    private const HELPER = '/opt/coyote/bin/coyote-apply-helper';

    /** @return array{success: bool, output: string, code: int} */
    public function execute(string $command, array $args = [], string $content = ''): array
    {
        $request = json_encode([$command, $args, $content], JSON_UNESCAPED_SLASHES);
        if ($request === false || strlen($request) > ApplyPolicy::MAX_REQUEST) {
            return self::failure('Invalid or oversized privileged request');
        }

        $argv = posix_geteuid() === 0 ? [self::HELPER] : ['/usr/bin/doas', '-n', self::HELPER];
        $process = proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return self::failure('Cannot start privileged helper');
        }

        $written = @fwrite($pipes[0], $request);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($written !== strlen($request) && $code === 0) {
            return self::failure('Incomplete privileged request');
        }
        return ['success' => $code === 0, 'output' => rtrim((string)$output), 'code' => $code];
    }

    private static function failure(string $message): array
    {
        return ['success' => false, 'output' => $message, 'code' => 1];
    }

    public function writeFile(string $destination, string $content): array
    {
        return $this->execute('write-file', [$destination], $content);
    }

    public function writeSystemConfig(string $sourcePath, bool $credentialsOnly = false): array
    {
        // Read as the caller. The helper never opens a path in a web-writable directory.
        $allowed = $sourcePath === '/tmp/running-config/system.json'
            || ($credentialsOnly && $sourcePath === '/tmp/running-config/credentials.json');
        if (!$allowed || is_link($sourcePath) || !is_file($sourcePath)) {
            return self::failure('Invalid running configuration path');
        }
        $content = file_get_contents($sourcePath);
        if ($content === false) {
            return self::failure('Cannot read running configuration');
        }
        return $this->execute('write-system-config', [$credentialsOnly ? 'users' : 'config'], $content);
    }

    public function writeWebAdminSslPem(string $pemContent): array
    {
        return $this->execute('write-webadmin-pem', [], $pemContent);
    }

    public function writeSymlink(string $destination, string $target): array
    {
        return $this->execute('write-symlink', [$destination, $target]);
    }

    public function setHostname(string $hostname): array
    {
        return $this->execute('set-hostname', [$hostname]);
    }

    public function ip(string ...$args): array
    {
        return $this->execute('ip', $args);
    }

    public function sysctl(string ...$args): array
    {
        return $this->execute('sysctl', $args);
    }

    public function modprobe(string $module): array
    {
        return $this->execute('modprobe', [$module]);
    }

    public function rcService(string $service, string $action): array
    {
        return $this->execute('rc-service', [$service, $action]);
    }

    public function dhcpcd(string ...$args): array
    {
        return $this->execute('dhcpcd', $args);
    }

    public function startPppoe(string $interface, string $username, string $password): array
    {
        return $this->execute('start-pppoe', [$interface, $username, $password]);
    }

    public function stopPppoe(string $interface): array
    {
        return $this->execute('stop-pppoe', [$interface]);
    }

    public function reboot(): array
    {
        return $this->execute('reboot');
    }

    public function poweroff(): array
    {
        return $this->execute('poweroff');
    }

    public function initCertStore(): array
    {
        return $this->execute('init-cert-store');
    }

    public function initFirmwareStaging(): array
    {
        return $this->execute('init-firmware-staging');
    }

    public function mountConfigRw(): array
    {
        return $this->execute('mount-rw');
    }

    public function mountConfigRo(): array
    {
        return $this->execute('mount-ro');
    }
}
