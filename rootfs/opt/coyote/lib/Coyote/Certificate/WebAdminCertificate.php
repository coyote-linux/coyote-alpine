<?php

namespace Coyote\Certificate;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Root-only replacement of the persistent WebAdmin identity. */
final class WebAdminCertificate
{
    private const DIRECTORY = '/mnt/config/ssl';
    private const PEM = self::DIRECTORY . '/server.pem';

    public const RENEWAL = self::DIRECTORY . '/acme.json';

    public static function disableRenewal(): void
    {
        if (!is_file(self::RENEWAL)) {
            return;
        }
        self::remount('rw');
        try {
            if (!unlink(self::RENEWAL)) {
                throw new RuntimeException('Cannot disable automatic renewal');
            }
        } finally {
            self::remount('ro');
        }
    }

    public static function install(string $pem, ?array $renewal = null): void
    {
        if (posix_geteuid() !== 0) {
            throw new RuntimeException('Certificate installation requires the privileged helper');
        }

        $expected = self::validate($pem);
        if (realpath(self::DIRECTORY) !== self::DIRECTORY || fileowner(self::DIRECTORY) !== 0
            || (fileperms(self::DIRECTORY) & 0077)) {
            throw new RuntimeException('Unsafe WebAdmin certificate directory');
        }

        // The directory remains stable across atomic replacements of server.pem.
        $lock = fopen(self::DIRECTORY, 're');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('WebAdmin certificate installation already in progress');
        }
        try {
            clearstatcache();
            if (!is_file(self::PEM) || is_link(self::PEM) || fileowner(self::PEM) !== 0
                || (fileperms(self::PEM) & 0077)) {
                throw new RuntimeException('Missing or unsafe current WebAdmin certificate');
            }

            $current = file_get_contents(self::PEM);
            if (!$current || !str_starts_with(ltrim($current), '-----BEGIN ')
                || !CertificateInfo::certMatchesKey($current, $current)) {
                throw new RuntimeException('Current WebAdmin PEM cannot be used for recovery');
            }
            // An expired leaf must still be replaceable.
            $previous = openssl_x509_fingerprint($current, 'sha256');
            if (!$previous || self::servedFingerprint() !== $previous) {
                throw new RuntimeException('Cannot confirm the current WebAdmin certificate on HTTPS');
            }
            self::replace($pem, $expected, $previous, $renewal);
        } finally {
            fclose($lock);
        }
    }

    /** Require an inline PEM chain and exactly one unencrypted, matching key. */
    public static function validate(string $pem): string
    {
        if (strlen($pem) > CertificateValidator::MAX_UPLOAD_SIZE || str_contains($pem, "\0")) {
            throw new InvalidArgumentException('Invalid or oversized WebAdmin PEM');
        }
        $certificates = [];
        $key = null;
        $remaining = trim($pem);
        $pattern = '~\A-----BEGIN (CERTIFICATE|(?:RSA |EC )?PRIVATE KEY)-----\s+[a-zA-Z0-9+/=\r\n]++-----END \1-----~';
        while ($remaining !== '') {
            if (!preg_match($pattern, $remaining, $block)) {
                throw new InvalidArgumentException('Invalid WebAdmin PEM block');
            }
            $remaining = ltrim(substr($remaining, strlen($block[0])));
            if ($block[1] === 'CERTIFICATE') {
                $cert = @openssl_x509_read($block[0]);
                $info = $cert ? openssl_x509_parse($cert) : false;
                if (!$info || $info['validFrom_time_t'] > time() || $info['validTo_time_t'] <= time()) {
                    throw new InvalidArgumentException('Invalid, expired or not yet valid WebAdmin certificate');
                }
                $certificates[] = $cert;
            } elseif ($key !== null || !($key = @openssl_pkey_get_private($block[0]))) {
                throw new InvalidArgumentException('Provide one unencrypted WebAdmin private key');
            }
        }

        if (!$certificates || !$key || !openssl_x509_check_private_key($certificates[0], $key)) {
            throw new InvalidArgumentException('WebAdmin certificate and private key do not match');
        }
        foreach ($certificates as $i => $certificate) {
            if ($i && openssl_x509_verify($certificates[$i - 1], $certificate) !== 1) {
                throw new InvalidArgumentException('Invalid WebAdmin certificate chain. Put the server certificate first.');
            }
        }
        return openssl_x509_fingerprint($certificates[0], 'sha256');
    }

    private static function stage(string $path, string $data): void
    {
        $file = fopen($path, 'xb');
        if (!$file) {
            throw new RuntimeException('Cannot stage WebAdmin certificate files');
        }
        try {
            if (!chmod($path, 0600) || fwrite($file, $data) !== strlen($data) || !fsync($file)) {
                throw new RuntimeException('Cannot write WebAdmin certificate files');
            }
        } finally {
            fclose($file);
        }
    }

    private static function replace(string $pem, string $expected, string $previous, ?array $renewal): void
    {
        $temp = self::DIRECTORY . '/.install-' . bin2hex(random_bytes(16));
        $backup = $temp . '.previous';
        $keepBackup = false;
        self::remount('rw');
        try {
            self::stage($temp, $pem);
            if ($renewal !== null) {
                self::stage($temp . '.renewal', json_encode($renewal, JSON_THROW_ON_ERROR));
            }
            // Preserve the original inode so rollback needs no new file space.
            if (!link(self::PEM, $backup) || !rename($temp, self::PEM)) {
                throw new RuntimeException('Cannot replace the WebAdmin certificate');
            }
            try {
                // Commit the file to a read-only volume before handing off the listener.
                // Reopen only to remove the temporary link or restore the original.
                self::remount('ro');
                try {
                    self::reloadAndVerify($expected);
                } finally {
                    self::remount('rw');
                }
                // Change renewal ownership only after the served PEM is verified.
                // A manual replacement opts out. Failure restores the old identity.
                if ($renewal !== null ? !rename($temp . '.renewal', self::RENEWAL)
                    : (is_file(self::RENEWAL) && !unlink(self::RENEWAL))) {
                    throw new RuntimeException('Cannot update automatic renewal settings');
                }
            } catch (Throwable $e) {
                if (!rename($backup, self::PEM)) {
                    $keepBackup = true;
                    throw new RuntimeException("Certificate rollback failed. Previous PEM retained at {$backup}", 0, $e);
                }
                try {
                    self::reloadAndVerify($previous);
                } catch (Throwable $rollback) {
                    throw new RuntimeException('Previous PEM restored on disk, but WebAdmin recovery failed verification', 0, $rollback);
                }
                $cause = $e instanceof RuntimeException ? $e->getMessage() : 'Certificate activation failed';
                throw new RuntimeException($cause . '. Previous certificate restored and verified', 0, $e);
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
            if (is_file($temp . '.renewal')) {
                unlink($temp . '.renewal');
            }
            $clean = $keepBackup || !is_file($backup) || unlink($backup);
            self::remount('ro');
            if (!$clean) {
                throw new RuntimeException('Cannot remove the previous WebAdmin PEM');
            }
        }
    }

    private static function remount(string $mode): void
    {
        if (!self::run(['/sbin/mount', '-o', "remount,{$mode},nodev,nosuid,noexec", 'none', '/mnt/config'])) {
            throw new RuntimeException("Cannot remount configuration volume {$mode}");
        }
    }

    private static function run(array $command): bool
    {
        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);
        return is_resource($process) && proc_close($process) === 0;
    }

    private static function reloadAndVerify(string $fingerprint): void
    {
        if (!self::run(['/sbin/rc-service', 'coyote-webadmin', 'reload'])) {
            throw new RuntimeException('WebAdmin failed to reload');
        }

        $deadline = hrtime(true) + 2_000_000_000;
        do {
            if (self::servedFingerprint() === $fingerprint) {
                return;
            }
            usleep(100000);
        } while (hrtime(true) < $deadline);
        throw new RuntimeException('WebAdmin did not serve the expected certificate');
    }

    private static function servedFingerprint(): ?string
    {
        $certificate = self::servedCertificate();
        return $certificate ? openssl_x509_fingerprint($certificate, 'sha256') : null;
    }

    /** The web worker can inspect the public leaf without reading the root-owned PEM. */
    public static function servedCertificate(): ?string
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            // The local peer is authenticated by its expected SHA-256 fingerprint.
            'verify_peer' => false,
            'verify_peer_name' => false,
        ]]);
        $socket = @stream_socket_client('tcp://127.0.0.1:443', $errno, $error, 1, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            return null;
        }
        try {
            stream_set_timeout($socket, 1);
            if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                return null;
            }
            $peer = stream_context_get_options($socket)['ssl']['peer_certificate'] ?? null;
            return $peer && openssl_x509_export($peer, $pem) ? $pem : null;
        } finally {
            fclose($socket);
        }
    }
}
