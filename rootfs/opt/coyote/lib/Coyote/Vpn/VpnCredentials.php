<?php

namespace Coyote\Vpn;

use Coyote\Certificate\CertificateStore;
use RuntimeException;

/** Convert web-managed material to canonical PEM before it reaches a root daemon. */
final class VpnCredentials
{
    private static function read(string $path): string
    {
        clearstatcache(true, $path);
        if (realpath($path) !== $path || !is_file($path)
            || ($data = @file_get_contents($path, false, null, 0, 1048577)) === false || strlen($data) > 1048576) {
            throw new RuntimeException('Missing or invalid VPN credential');
        }
        return $data;
    }

    private static function certificate(string $data): string
    {
        // Easy-RSA includes descriptive text before the PEM. Never let OpenSSL
        // interpret the contents of a web-owned file as another file URL.
        $start = strpos($data, '-----BEGIN CERTIFICATE-----');
        if ($start === false || !@openssl_x509_export(substr($data, $start), $pem)) {
            throw new RuntimeException('Invalid VPN certificate');
        }
        $info = openssl_x509_parse($pem);
        if (($info['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($info['validTo_time_t'] ?? 0) <= time()) {
            throw new RuntimeException('VPN certificate outside validity period');
        }
        return trim($pem);
    }

    private static function matchingKey(string $certificate, string $data): ?string
    {
        if (!preg_match('/-----BEGIN (?:RSA |EC )?PRIVATE KEY-----/', $data, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $key = @openssl_pkey_get_private(substr($data, $match[0][1]));
        if (!$key || !openssl_x509_check_private_key($certificate, $key) || !openssl_pkey_export($key, $pem)) {
            return null;
        }
        return trim($pem);
    }

    private static function issuedBy(string $certificate, string $ca): bool
    {
        $info = openssl_x509_parse($ca);
        return str_contains($info['extensions']['basicConstraints'] ?? '', 'CA:TRUE')
            && openssl_x509_verify($certificate, $ca) === 1;
    }

    /** Resolve by ID and type only. Never use a path or filename from the certificate index. */
    public static function ipsec(string $id): array
    {
        $store = new CertificateStore();
        if (!preg_match('/\Acert_[a-f0-9]{8}\z/', $id) || ($store->get($id)['type'] ?? '') !== CertificateStore::DIR_SERVER) {
            throw new RuntimeException('Invalid IPsec server certificate');
        }
        $base = CertificateStore::STORE_PATH;
        $bundle = self::read("$base/server/$id.pem");
        $cert = self::certificate($bundle);
        $key = self::matchingKey($cert, $bundle);
        $ca = null;
        foreach (['private', 'ca'] as $type) {
            foreach ($store->listByType($type) as $entry) {
                $other = $entry['id'] ?? null;
                if (!is_string($other) || !preg_match('/\Acert_[a-f0-9]{8}\z/', $other)) {
                    continue;
                }
                if ($type === 'private') {
                    $key ??= self::matchingKey($cert, self::read("$base/private/$other.pem"));
                    if ($key !== null) {
                        break;
                    }
                } else {
                    try {
                        $issuer = self::certificate(self::read("$base/ca/$other.pem"));
                    } catch (RuntimeException) {
                        continue;
                    }
                    if (self::issuedBy($cert, $issuer)) {
                        $ca = $issuer;
                        break;
                    }
                }
            }
        }
        if (!$key || !$ca) {
            throw new RuntimeException('IPsec needs a matching private key and the issuing CA in the certificate store');
        }
        return ['x509' => $cert, 'private' => $key, 'x509ca' => $ca];
    }

    public static function openvpn(string $name, bool $server): string
    {
        if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $name)) {
            throw new RuntimeException('Invalid OpenVPN certificate name');
        }
        $dir = EasyRsaService::PKI_DIR;
        $pem = self::inline(
            self::read("$dir/ca.crt"), self::read("$dir/issued/$name.crt"), self::read("$dir/private/$name.key"), $server
        );
        if ($server && is_file("$dir/crl.pem")) {
            $crl = trim(self::read("$dir/crl.pem"));
            if (!preg_match('~\A-----BEGIN X509 CRL-----[\r\nA-Za-z0-9+/=]+-----END X509 CRL-----\z~', $crl)) {
                throw new RuntimeException('Invalid OpenVPN CRL');
            }
            $pem .= "\n<crl-verify>\n$crl\n</crl-verify>";
        }
        return $pem;
    }

    public static function inline(string $ca, string $cert, string $key, bool $server): string
    {
        $ca = self::certificate($ca);
        $cert = self::certificate($cert);
        $key = self::matchingKey($cert, $key);
        $usage = openssl_x509_parse($cert)['extensions']['extendedKeyUsage'] ?? '';
        if (!$key || !self::issuedBy($cert, $ca) || !str_contains($usage, $server ? 'TLS Web Server Authentication' : 'TLS Web Client Authentication')) {
            throw new RuntimeException('OpenVPN certificate, purpose, issuer or private key mismatch');
        }
        return "<ca>\n$ca\n</ca>\n<cert>\n$cert\n</cert>\n<key>\n$key\n</key>";
    }
}
