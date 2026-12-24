#!/bin/sh
# Isolated Alpine HTTPS listener and real lighttpd/FastCGI. One UID is mapped,
# so user switching and the real config partition remount are outside this test.
set -eu
cd "$(dirname "$0")/.."
root=${ROOTFS_DIR:-"$PWD/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/sbin/lighttpd" ]; then
    echo 'SKIP certificate test requires bwrap and a built Alpine rootfs'
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$root/sbin" "$work/"
cp rootfs/etc/init.d/coyote-webadmin "$work/etc/init.d/"
sed '/^server\.username/d; /^server\.groupname/d' rootfs/etc/lighttpd/lighttpd.conf > "$work/etc/lighttpd/lighttpd.conf"
rm "$work/sbin/mount"
mv "$work/sbin/rc-service" "$work/sbin/rc-service-real"
sed -i 's/^lighttpd:x:[0-9]*:[0-9]*:/lighttpd:x:0:0:/' "$work/etc/passwd"
sed -i 's/^lighttpd:x:[0-9]*:/lighttpd:x:0:/' "$work/etc/group"
cp rootfs/etc/periodic/daily/coyote-acme-renew "$work/etc/periodic/daily/"
if grep -q '/certificates/acme' rootfs/opt/coyote/webadmin/src/App.php rootfs/opt/coyote/webadmin/templates/pages/certificates.php; then
    echo 'Unsupported ACME routes or links enabled' >&2
    exit 1
fi
cat > "$work/sbin/mount" <<'STUB'
#!/bin/sh
echo "$*" >> /tmp/mounts
if [ -f /tmp/mount-fail ]; then rm /tmp/mount-fail; exit 1; fi
if [ -f /tmp/ro-fail ] && [ "$2" = remount,ro,nodev,nosuid,noexec ]; then rm /tmp/ro-fail; exit 1; fi
STUB
cat > "$work/sbin/rc-service" <<'STUB'
#!/bin/sh
set -e
[ "$1" = coyote-webadmin ]
if [ "$2" = reload ]; then
    if [ -e /tmp/after-reload ]; then
        rm /tmp/after-reload
        /sbin/rc-service-real --nodeps "$@" >> /tmp/reload.log 2>&1
        exit 1
    fi
    if [ -e /tmp/fail ]; then rm /tmp/fail; exit 1; fi
    if [ -e /tmp/stale ]; then rm /tmp/stale; exit 0; fi
fi
exec /sbin/rc-service-real --nodeps "$@" >> /tmp/reload.log 2>&1
STUB
cat > "$work/uacme" <<'STUB'
#!/bin/sh
touch /tmp/acme-invoked
exit 1
STUB
chmod +x "$work/sbin/mount" "$work/sbin/rc-service" "$work/uacme"
mkdir "$work/public"
cat > "$work/public/replace.php" <<'PHP'
<?php
define('COYOTE_WEBADMIN_ROOT', '/opt/coyote/webadmin');
require '/opt/coyote/lib/autoload.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/BaseController.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/CertificateController.php';
class Fixture extends Coyote\WebAdmin\Controller\CertificateController {
    protected function redirect(string $url): void {}
    protected function flash(string $type, string $message): void { echo "$type $message"; }
    protected function render(string $template, array $data = []): void {
        extract($data);
        require COYOTE_WEBADMIN_ROOT . '/templates/' . $template . '.php';
    }
}
$fixture = new Fixture();
if (isset($_GET['index'])) {
    $fixture->index();
} elseif (isset($_GET['view'])) {
    $fixture->view(['id' => $_GET['view']]);
} else {
    $fixture->saveSslCertificate();
}
PHP
bwrap --cap-add CAP_NET_BIND_SERVICE --unshare-all --uid 0 --gid 0 --ro-bind "$root" / --dev /dev --proc /proc \
    --tmpfs /tmp --tmpfs /mnt/config --tmpfs /run --tmpfs /var --bind "$work/etc" /etc \
    --ro-bind "$work/sbin" /sbin --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --ro-bind "$work/uacme" /usr/bin/uacme --ro-bind "$work/public" /opt/coyote/webadmin/public \
    --setenv PATH /bin:/usr/bin:/sbin:/usr/sbin -- /bin/sh -eu <<'ALPINE'
mkdir -p /var/tmp /var/log /var/www/mrtg /run/lighttpd /tmp/running-config /run/openrc
touch /run/openrc/softlevel
ln -s /run /var/run
mkdir -m 700 /mnt/config/ssl
touch /tmp/reload.log
trap 'cat /tmp/reload.log /var/log/lighttpd/error.log 2>/dev/null || :' EXIT
mkdir -p /mnt/config/acme/private /mnt/config/acme/certs/fixture.invalid
touch /mnt/config/acme/private/key.pem
/bin/sh /etc/periodic/daily/coyote-acme-renew
if /bin/sh /opt/coyote/bin/acme-challenge-hook begin http-01 fixture.invalid token auth; then exit 1; fi
[ ! -e /tmp/mounts ] && [ ! -e /tmp/acme-challenge ] || exit 1
rc-service coyote-webadmin start
php <<'PHP'
<?php
use Coyote\Certificate\WebAdminCertificate;
require '/opt/coyote/lib/autoload.php';
function check(bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
function requestReplacement(string $id, string $query = ''): string {
    $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        'http' => ['timeout' => 10, 'method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded',
                   'content' => http_build_query(['ssl_cert_id' => $id]) ]]);
    return file_get_contents('https://127.0.0.1/replace.php' . $query, false, $context);
}
$path = '/mnt/config/ssl/server.pem';
$initial = file_get_contents($path);
check(openssl_x509_fingerprint($initial, 'sha256') === openssl_x509_fingerprint(WebAdminCertificate::servedCertificate(), 'sha256'), 'boot TLS mismatch');
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$csr = openssl_csr_new(['commonName' => 'fixture.invalid'], $key);
$cert = openssl_csr_sign($csr, null, $key, 1);
openssl_x509_export($cert, $public);
openssl_pkey_export($key, $private);
$store = new Coyote\Certificate\CertificateStore();
$acme = new Coyote\Certificate\AcmeService($store);
check(!$acme->register('test@fixture.invalid') && !$acme->requestCertificate('fixture.invalid')['success']
    && !$acme->renewCertificate('fixture.invalid')['success'] && $acme->renewAll()['failed']
    && !$acme->revokeCertificate('fixture.invalid'), 'ACME operation enabled');
$helper = new Coyote\System\PrivilegedExecutor();
openssl_pkey_export(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']), $wrong);
$mounts = file_get_contents('/tmp/mounts');
openssl_x509_export(openssl_csr_sign($csr, null, $key, 0), $expired);
foreach ([$public, $public . $wrong, $public . $private . $wrong, $public . $private . 'junk',
          $public . $initial, $expired . $private] as $bad) {
    check(!$helper->writeWebAdminSslPem($bad)['success'], 'malformed or mismatched PEM accepted');
}
$lock = fopen(dirname($path), 're');
check($lock && flock($lock, LOCK_EX), 'fixture lock failed');
check(!$helper->writeWebAdminSslPem($public . $private)['success'], 'concurrent installation accepted');
fclose($lock);
rename($path, $path . '.saved');
symlink($path . '.saved', $path);
check(!$helper->writeWebAdminSslPem($public . $private)['success'] && is_link($path), 'symlink destination accepted');
unlink($path);
file_put_contents($path, $public . $private);
chmod($path, 0600);
check(!$helper->writeWebAdminSslPem($public . $private)['success'], 'unverified prior certificate accepted');
rename($path . '.saved', $path);
check(file_get_contents('/tmp/mounts') === $mounts && file_get_contents($path) === $initial, 'invalid operation changed storage');
$id = $store->store('server', 'New server', $public);
check($id && str_starts_with(requestReplacement($id), 'error '), 'missing key accepted');
check($store->store('private', 'New key', $private) !== false, 'store uploads');
touch('/tmp/mount-fail');
check(str_starts_with(requestReplacement($id), 'error ') && file_get_contents($path) === $initial, 'ignored remount failure');
foreach (['ro-fail', 'fail', 'stale', 'after-reload'] as $scenario) {
    touch('/tmp/' . $scenario);
    $result = requestReplacement($id);
    check(str_contains($result, 'restored and verified'), "rollback {$scenario} failed: {$result}");
    check(file_get_contents($path) === $initial, "rollback {$scenario} failed on disk");
    check(openssl_x509_fingerprint(WebAdminCertificate::servedCertificate(), 'sha256') === openssl_x509_fingerprint($initial, 'sha256'), "rollback {$scenario} failed on HTTPS");
    check(glob('/mnt/config/ssl/.install-*') === [], 'temporary key retained');
    check(str_contains(trim(array_slice(file('/tmp/mounts'), -1)[0]), 'remount,ro,'), 'storage left writable');
}
$result = requestReplacement($id);
check(str_starts_with($result, 'success '), "replacement failed: {$result}");
check(file_get_contents($path) === $public . $private, 'wrong PEM installed');
clearstatcache();
check((fileperms($path) & 0777) === 0600 && fileowner($path) === 0, 'active key permissions');
check(openssl_x509_fingerprint(WebAdminCertificate::servedCertificate(), 'sha256') === openssl_x509_fingerprint($public, 'sha256'), 'wrong served fingerprint');
check(glob('/mnt/config/ssl/.install-*') === [], 'staging file left after success');
check(!file_exists('/tmp/working-config/system.json'), 'certificate install edited the draft');
check(str_contains(trim(array_slice(file('/tmp/mounts'), -1)[0]), 'remount,ro,'), 'storage left writable');
// Renew the same subject and key with a new leaf and a signing certificate.
$issuerKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$issuerRequest = openssl_csr_new(['commonName' => 'Test issuer'], $issuerKey);
$issuer = openssl_csr_sign($issuerRequest, null, $issuerKey, 2);
openssl_x509_export($issuer, $chain);
openssl_x509_export(openssl_csr_sign($csr, $issuer, $issuerKey, 2, null, 2), $renewed);
$renewedId = $store->store('server', 'Renewed server', $renewed . $chain . $private);
$result = requestReplacement($renewedId);
check(str_starts_with($result, 'success '), "combined renewal failed: {$result}");
$expected = openssl_x509_fingerprint($renewed, 'sha256');
check(openssl_x509_fingerprint(WebAdminCertificate::servedCertificate(), 'sha256') === $expected, 'renewal not served');
$index = requestReplacement('', '?index');
check(str_contains($index, $expected) && str_contains($index, 'value="' . $renewedId . '" selected'), 'live certificate missing from UI');
$view = requestReplacement('', '?view=' . $renewedId);
check(str_contains($view, 'BEGIN CERTIFICATE') && !str_contains($view, 'PRIVATE KEY'), 'combined PEM key displayed');
file_put_contents('/tmp/expected', $expected);
PHP
[ ! -e /tmp/acme-invoked ] || exit 1
rc-service coyote-webadmin restart
# lighttpd -tt exits successfully even when mod_openssl reports an obsolete
# library. Check both OpenRC's configuration tests and the daemon's own log.
cat /tmp/reload.log /var/log/lighttpd/error.log > /tmp/https-startup.log
if grep -qi 'openssl library version is outdated' /tmp/https-startup.log; then
    lighttpd -v >&2
    openssl version >&2
    echo 'WebAdmin reported an end-of-life OpenSSL library' >&2
    exit 1
fi
php <<'PHP'
<?php
require '/opt/coyote/lib/autoload.php';
$served = Coyote\Certificate\WebAdminCertificate::servedCertificate();
if (!$served || openssl_x509_fingerprint($served, 'sha256') !== file_get_contents('/tmp/expected')) {
    throw new RuntimeException('renewed certificate did not survive the service restart');
}
echo "PASS WebAdmin TLS replacement, rollback, manual renewal, restart, private key handling and disabled ACME\n";
PHP
trap - EXIT
ALPINE
