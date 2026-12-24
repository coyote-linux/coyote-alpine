<?php

namespace Coyote\LoadBalancer;

use RuntimeException;

/** Root helper entry point. Only a validated loadbalancer section crosses the boundary. */
final class HaproxyActivation
{
    private const DIR = '/etc/haproxy';
    private const CONFIG = self::DIR . '/haproxy.cfg';
    private const BINARY = '/usr/sbin/haproxy';

    public static function available(): bool
    {
        $flags = json_decode((string)@file_get_contents('/etc/coyote/features.json'), true);
        return ($flags['features']['load_balancer'] ?? false) === true
            && is_executable(self::BINARY) && is_executable('/sbin/rc-service')
            && is_executable('/etc/init.d/haproxy');
    }

    public static function run(array $section, bool $checkOnly): void
    {
        HaproxyConfig::check($section);
        $enabled = $section['enabled'] ?? false;
        if (!$enabled && ($checkOnly || !self::available())) {
            return;
        }
        // Restores and boot can reach this path independently of WebAdmin.
        if ($enabled && !self::available()) {
            throw new RuntimeException('HAProxy is unavailable in this firmware');
        }
        if (realpath(self::DIR) !== self::DIR || fileowner(self::DIR) !== 0
            || (fileperms(self::DIR) & 0022) || is_link(self::CONFIG)) {
            throw new RuntimeException('Unsafe HAProxy configuration directory');
        }

        // The web configuration lock does not serialize direct helper invocations.
        $lock = fopen('/run/coyote-haproxy.lock', 'ce');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock HAProxy configuration');
        }
        try {
            if (!$enabled) {
                if (self::running()) {
                    self::control('stop');
                }
                // A later manual service start must not reactivate obsolete listeners.
                if (is_file(self::CONFIG) && !unlink(self::CONFIG)) {
                    throw new RuntimeException('Cannot retire disabled HAProxy configuration');
                }
                self::retireCertificates([]);
                return;
            }
            self::activate($section, $checkOnly);
        } finally {
            fclose($lock);
        }
    }

    private static function activate(array $section, bool $checkOnly): void
    {
        $generation = bin2hex(random_bytes(12));
        $content = (new HaproxyService())->generateConfig($section, $generation);
        $staged = self::DIR . "/.candidate-$generation";
        $previous = self::DIR . "/.previous-$generation";
        $certs = [];
        $installed = false;
        $preservePrevious = false;
        try {
            foreach ($section['frontends'] ?? [] as $frontend) {
                $id = $frontend['ssl_cert'] ?? null;
                if ($id !== null && !isset($certs[$id])) {
                    $certs[$id] = self::DIR . "/coyote-$generation-$id.pem";
                    self::write($certs[$id], self::certificate($id));
                }
            }
            self::write($staged, $content);
            if (self::command([self::BINARY, '-c', '-f', $staged]) !== 0) {
                throw new RuntimeException('HAProxy rejected the generated configuration');
            }
            if ($checkOnly) {
                return;
            }
            // /var is a new tmpfs at every boot.
            $jail = '/var/lib/haproxy';
            if ((!is_dir($jail) && !mkdir($jail, 0755, true)) || realpath($jail) !== $jail
                || fileowner($jail) !== 0 || (fileperms($jail) & 0022)) {
                throw new RuntimeException('Cannot prepare HAProxy chroot');
            }

            $running = self::running();
            $hadConfig = is_file(self::CONFIG);
            $oldContent = $hadConfig ? file_get_contents(self::CONFIG) : null;
            if (($running && !$hadConfig) || $oldContent === false) {
                throw new RuntimeException('Cannot preserve previous HAProxy configuration');
            }
            if ($hadConfig) {
                self::write($previous, $oldContent);
            }
            if (!rename($staged, self::CONFIG)) {
                throw new RuntimeException('Cannot install HAProxy configuration');
            }
            try {
                self::control($running ? 'reload' : 'start');
                $installed = true;
            } catch (\Throwable $failure) {
                if (!($hadConfig ? rename($previous, self::CONFIG) : unlink(self::CONFIG))) {
                    $preservePrevious = true;
                    throw new RuntimeException('HAProxy failed and its previous configuration could not be restored', 0, $failure);
                }
                try {
                    if ($running) {
                        self::control(self::running() ? 'reload' : 'start');
                    } elseif (self::running()) {
                        self::control('stop');
                    }
                } catch (\Throwable $recovery) {
                    throw new RuntimeException('HAProxy failed and its previous service state could not be restored', 0, $recovery);
                }
                throw $failure;
            }
            self::retireCertificates($certs);
        } finally {
            $cleanup = [$staged];
            if (!$preservePrevious) {
                $cleanup[] = $previous;
            }
            if (!$installed) {
                array_push($cleanup, ...array_values($certs));
            }
            foreach ($cleanup as $file) {
                if (is_file($file) && !unlink($file)) {
                    throw new RuntimeException('Cannot clean up staged HAProxy files');
                }
            }
        }
    }

    /** Retire only our own bundles and only after the replacement or stop succeeded. */
    private static function retireCertificates(array $current): void
    {
        foreach (glob(self::DIR . '/coyote-*-cert_*.pem') ?: [] as $path) {
            if (!in_array($path, $current, true)
                && preg_match('/\Acoyote-[a-f0-9]{24}-cert_[a-f0-9]{8}\.pem\z/', basename($path))
                && !unlink($path)) {
                throw new RuntimeException('Cannot retire previous HAProxy certificate');
            }
        }
    }

    private static function write(string $path, string $content): void
    {
        $mask = umask(0077);
        try {
            $file = fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) {
            throw new RuntimeException('Cannot create private HAProxy file');
        }
        try {
            if (fwrite($file, $content) !== strlen($content) || !fflush($file)) {
                throw new RuntimeException('Cannot stage HAProxy configuration');
            }
        } finally {
            fclose($file);
        }
    }

    private static function certificate(string $id): string
    {
        // Never open the web-owned certificate tree as root, even after a realpath check.
        $child = proc_open(['/usr/bin/php', __DIR__ . '/read-server-pem.php', $id],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        if (!$child) {
            throw new RuntimeException('Cannot read HAProxy certificate');
        }
        $pem = stream_get_contents($pipes[1], 1048577);
        fclose($pipes[1]);
        if (proc_close($child) !== 0 || !$pem || strlen($pem) > 1048576) {
            throw new RuntimeException('HAProxy requires a server certificate and matching private key');
        }
        return $pem;
    }

    private static function running(): bool
    {
        return match (self::service('status')) {
            0 => true,
            3 => false,
            default => throw new RuntimeException('Cannot determine HAProxy service state'),
        };
    }

    private static function control(string $action): void
    {
        if (self::service($action) !== 0 || self::running() !== ($action !== 'stop')) {
            throw new RuntimeException("HAProxy $action failed");
        }
    }

    private static function service(string $action): int
    {
        // Coyote already controls the network and firewall startup sequence.
        return self::command(['/sbin/rc-service', '--nodeps', 'haproxy', $action]);
    }

    private static function command(array $argv): int
    {
        $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        if (!$process) {
            throw new RuntimeException('Cannot execute HAProxy utility');
        }
        return proc_close($process);
    }
}
