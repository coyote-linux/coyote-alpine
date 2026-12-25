<?php

namespace Coyote\Certificate;

use Coyote\System\ConfigLock;
use RuntimeException;

/** Root side of the WebAdmin HTTP-01 workflow. No caller-supplied URLs, paths or client flags. */
final class AcmeService
{
    private const WORK = '/run/coyote-acme';
    private const STAGED = '/run/coyote-acme-staged';

    public static function validDomain(string $domain): bool
    {
        return strlen($domain) <= 253 && preg_match('/\.[a-z][a-z0-9-]*\z/', $domain)
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    private static function state(): ?array
    {
        $path = WebAdminCertificate::RENEWAL;
        if (!is_file($path)) {
            return null;
        }
        if (realpath($path) !== $path || fileowner($path) !== 0 || (fileperms($path) & 0077)) {
            throw new RuntimeException('Unsafe ACME settings');
        }
        $state = json_decode(file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        if (!self::validDomain($state['domain'] ?? '') || empty($state['fingerprint']) || empty($state['account'])) {
            throw new RuntimeException('Invalid ACME settings');
        }
        return $state;
    }

    private static function staged(): string
    {
        return is_file(self::STAGED) && filemtime(self::STAGED) > time() - 3600
            ? (string)file_get_contents(self::STAGED) : '';
    }

    public static function run(string $action, string $domain = ''): array
    {
        if (posix_geteuid() !== 0) {
            throw new RuntimeException('ACME requires the privileged helper');
        }
        if ($action === 'status') {
            return ['active' => self::state()['domain'] ?? '', 'staged' => self::staged()];
        }

        $lock = fopen('/run/coyote-acme.lock', 'ce');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another certificate request is in progress');
        }
        try {
            if (ConfigLock::pending()) {
                throw new RuntimeException('Finish the pending configuration trial first');
            }
            if ($action === 'disable') {
                ConfigLock::run(fn() => WebAdminCertificate::disableRenewal());
                return [];
            }
            $state = self::state();
            $current = WebAdminCertificate::servedCertificate();
            $before = $current ? openssl_x509_fingerprint($current, 'sha256') : null;
            if (!$before) {
                throw new RuntimeException('Cannot verify the current WebAdmin certificate');
            }
            if ($action === 'renew') {
                if (!$state || $state['fingerprint'] !== $before) {
                    throw new RuntimeException('WebAdmin certificate is no longer managed by ACME');
                }
                $info = openssl_x509_parse($current);
                $lifetime = $info['validTo_time_t'] - $info['validFrom_time_t'];
                if ($info['validTo_time_t'] - time() > min(30 * 86400, intdiv($lifetime, 3))) {
                    return [];
                }
                $domain = $state['domain'];
            } elseif ($action === 'issue') {
                if (self::staged() !== $domain) {
                    throw new RuntimeException('Complete a staging test for this hostname within the last hour');
                }
            } elseif ($action !== 'stage') {
                throw new RuntimeException('Invalid ACME action');
            }
            if (!self::validDomain($domain)) {
                throw new RuntimeException('Enter a fully qualified DNS name without wildcards');
            }

            $staging = $action === 'stage';
            if ($staging && is_file(self::STAGED) && !unlink(self::STAGED)) {
                throw new RuntimeException('Cannot clear the previous staging result');
            }
            $result = self::request($domain, $staging, $staging ? null : ($state['account'] ?? null));
            $pem = trim($result['chain']) . "\n" . trim($result['key']) . "\n";
            $fingerprint = WebAdminCertificate::validate($pem);
            $names = openssl_x509_parse($pem)['extensions']['subjectAltName'] ?? '';
            if (strtolower($names) !== "dns:$domain") {
                throw new RuntimeException('Certificate does not match the requested hostname');
            }
            if ($staging) {
                if (file_put_contents(self::STAGED, $domain, LOCK_EX) !== strlen($domain)) {
                    throw new RuntimeException('Cannot record staging result');
                }
                return [];
            }

            // Use the system trust store, independent of the issuing ACME endpoint.
            $chain = tmpfile();
            if (!$chain || fwrite($chain, $result['chain']) !== strlen($result['chain']) || !fflush($chain)
                || openssl_x509_checkpurpose($pem, X509_PURPOSE_SSL_SERVER, ['/etc/ssl/cert.pem'],
                    stream_get_meta_data($chain)['uri']) !== true) {
                throw new RuntimeException('The issued server certificate is not trusted');
            }
            $managed = ['domain' => $domain, 'fingerprint' => $fingerprint, 'account' => $result['account']];
            ConfigLock::run(function () use ($before, $pem, $managed, $state): void {
                $live = WebAdminCertificate::servedCertificate();
                if (ConfigLock::pending() || self::state() !== $state || !$live
                    || openssl_x509_fingerprint($live, 'sha256') !== $before) {
                    throw new RuntimeException('Configuration or WebAdmin certificate changed during issuance');
                }
                WebAdminCertificate::install($pem, $managed);
            });
            if ($action === 'issue' && !unlink(self::STAGED)) {
                throw new RuntimeException('Certificate installed but unable to clear the staging result');
            }
            return [];
        } finally {
            fclose($lock);
        }
    }

    private static function request(string $domain, bool $staging, ?string $account): array
    {
        // The dedicated client and static responder share only the token directory.
        // Leave the configuration volume read-only throughout the network exchange.
        $dir = self::WORK;
        $tokens = "$dir/http/.well-known/acme-challenge";
        $server = null;
        self::cleanup();
        try {
            foreach ([$dir, "$dir/http", "$dir/http/.well-known", $tokens] as $parent) {
                if (!mkdir($parent, 0755) || !chmod($parent, 0755)) {
                    throw new RuntimeException('Cannot create HTTP-01 working directories');
                }
            }
            if (!mkdir("$dir/client", 0700)
                || !chown($tokens, 'acme') || !chown("$dir/client", 'acme')) {
                throw new RuntimeException('Cannot create ACME working directories');
            }
            $read = ['file', '/dev/null', 'r'];
            $write = ['file', '/dev/null', 'w'];
            $server = proc_open(['/bin/timeout', '-s', 'KILL', '125', '/usr/sbin/lighttpd',
                '-D', '-f', '/etc/lighttpd/acme.conf'], [$read, $write, $write], $pipes);
            // Confirm this process survived bind, including the case where another
            // service already answers on port 80. Never stop the other service.
            usleep(200000);
            if (!$server || !proc_get_status($server)['running']) {
                throw new RuntimeException('Cannot start the HTTP-01 responder. Check TCP port 80 is free.');
            }
            $client = proc_open(['/bin/su', '-s', '/bin/sh', '-c', 'exec /opt/coyote/bin/acme-client', 'acme'],
                [['pipe', 'r'], ['pipe', 'w'], $write], $pipes);
            if (!$client) {
                throw new RuntimeException('Cannot start the ACME client');
            }
            $input = json_encode([$domain, $staging, $account], JSON_THROW_ON_ERROR);
            $written = fwrite($pipes[0], $input);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1], 1048576);
            fclose($pipes[1]);
            $code = proc_close($client);
            $result = json_decode($output, true);
            if ($code !== 0 || $written !== strlen($input) || empty($result['chain']) || empty($result['key'])
                || empty($result['account']) || !proc_get_status($server)['running']) {
                throw new RuntimeException('ACME request failed. Check DNS, system time, outbound HTTPS and inbound TCP 80.');
            }
            return $result;
        } finally {
            if (is_resource($server)) {
                proc_terminate($server, 9);
                proc_close($server);
            }
            self::cleanup();
        }
    }

    private static function cleanup(): void
    {
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open(['/bin/rm', '-rf', self::WORK], [['file', '/dev/null', 'r'], $null, $null], $pipes);
        if (!$process || proc_close($process) !== 0) {
            throw new RuntimeException('Cannot clear temporary ACME files');
        }
    }
}
