#!/bin/sh
# Isolated real HTTP-01 and WebAdmin TLS listeners. Set PEBBLE to a local
# static Pebble binary to also test the packaged uacme against an ACME CA.
set -eu
cd "$(dirname "$0")/.."
root=$(realpath "${ROOTFS_DIR:-output/rootfs}")
if ! command -v bwrap >/dev/null || ! unshare --map-auto --map-root-user -- true 2>/dev/null ||
    [ ! -x "$root/usr/bin/uacme" ]; then
    echo 'SKIP ACME needs Alpine rootfs, bubblewrap and subordinate UID/GID mappings'
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$root/sbin" "$work/"
cmp rootfs/etc/lighttpd/acme.conf "$work/etc/lighttpd/acme.conf"
cmp rootfs/etc/periodic/daily/coyote-acme-renew "$work/etc/periodic/daily/coyote-acme-renew"
[ -x "$work/etc/periodic/daily/coyote-acme-renew" ]
[ "$(readlink "$work/etc/runlevels/default/crond")" = /etc/init.d/crond ]
grep -q 'run-parts /etc/periodic/daily' "$work/etc/crontabs/root"
rm "$work/sbin/mount"
mv "$work/sbin/rc-service" "$work/sbin/rc-service-real"
printf '#!/bin/sh\necho "$*" >> /tmp/mounts\n' > "$work/sbin/mount"
cat > "$work/sbin/rc-service" <<'SH'
#!/bin/sh
if [ -f /tmp/fail ] && [ "$2" = reload ]; then rm /tmp/fail; exit 1; fi
exec /sbin/rc-service-real --nodeps "$@" >> /tmp/web.log 2>&1
SH
chmod +x "$work/sbin/mount" "$work/sbin/rc-service"
if [ -n "${PEBBLE:-}" ]; then
    sed -E 's,https://acme(-staging)?-v02.api.letsencrypt.org/directory,https://127.0.0.1:14000/dir,g' \
        rootfs/opt/coyote/bin/acme-client > "$work/client"
    chmod +x "$work/client"
    set -- --ro-bind "$(realpath "$PEBBLE")" /tmp/pebble --ro-bind "$work/client" /opt/coyote/bin/acme-client
else
    cat > "$work/uacme" <<'SH'
#!/bin/sh
set -eu
[ "$(id -un)" = acme ]
[ "$1" = -a ] && [ "$3" = -c ] && [ "$7" = -h ] && [ "$9" = -y ]
dir=$4
hook=$8
shift 9
if [ "$1" = new ]; then
    mkdir "$dir/private"
    exec openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$dir/private/key.pem"
fi
[ "$1" = issue ] && [ -s "$dir/private/key.pem" ]
name=$2
token=0123456789abcdefghijklmnopqrstuvwxyzABCDEFG
auth="$token.$token"
"$hook" begin http-01 "$name" "$token" "$auth"
url=http://127.0.0.1/.well-known/acme-challenge
[ "$(wget -qO- "$url/$token")" = "$auth" ]
if wget -qO- http://127.0.0.1/login || wget -qO- "$url/wrong"; then exit 1; fi
"$hook" done http-01 "$name" "$token" "$auth"
if wget -qO- "$url/$token"; then exit 1; fi
mkdir "$dir/$name" "$dir/private/$name"
openssl req -new -nodes -newkey ec -pkeyopt ec_paramgen_curve:P-256 -keyout "$dir/private/$name/key.pem" \
    -subj "/CN=$name" -out "$dir/request"
[ ! -e /tmp/wrong-host ] || name=wrong.invalid
echo "subjectAltName=DNS:$name" > "$dir/extensions"
start=$(php -r 'echo gmdate("YmdHis", time() - 86400 * 6) . "Z";')
openssl x509 -req -in "$dir/request" -extfile "$dir/extensions" -CA /tmp/ca -CAkey /tmp/private \
    -set_serial "0x$(openssl rand -hex 10)" -not_before "$start" -days 1 -out "$dir/$2/cert.pem"
SH
    chmod +x "$work/uacme"
    set -- --ro-bind "$work/uacme" /usr/bin/uacme
fi
timeout 100 unshare --map-auto --map-root-user -- bwrap --unshare-ipc --unshare-pid --unshare-net \
    --unshare-uts --die-with-parent --cap-add CAP_SETUID --cap-add CAP_SETGID --cap-add CAP_CHOWN \
    --cap-add CAP_KILL --cap-add CAP_DAC_OVERRIDE --cap-add CAP_FOWNER --cap-add CAP_NET_BIND_SERVICE \
    --ro-bind "$root" / --dev /dev --proc /proc --tmpfs /tmp --tmpfs /run --tmpfs /var \
    --tmpfs /mnt/config --bind "$work/etc" /etc --ro-bind "$work/sbin" /sbin \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote "$@" \
    --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin -- /bin/sh -eu <<'ALPINE'
mkdir -p /var/log /var/tmp /var/www/mrtg /run/openrc /tmp/running-config
chmod 1777 /tmp
touch /run/openrc/softlevel
ln -s /run /var/run
mkdir -m 700 /mnt/config/ssl
trap 'cat /tmp/web.log /tmp/pebble.log /var/log/lighttpd/error.log 2>/dev/null || :' EXIT
rc-service coyote-webadmin start
openssl req -new -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 3 -subj /CN=localhost \
    -addext 'subjectAltName=DNS:localhost,IP:127.0.0.1' -keyout /tmp/private -out /tmp/ca
if [ -x /tmp/pebble ]; then
    cat /tmp/ca >> /etc/ssl/certs/ca-certificates.crt
    echo '127.0.0.1 router.test' >> /etc/hosts
    cat > /tmp/pebble.json <<'JSON'
{"pebble":{"listenAddress":"127.0.0.1:14000","managementListenAddress":"127.0.0.1:15000",
"certificate":"/tmp/ca","privateKey":"/tmp/private","httpPort":80,"tlsPort":5001,
"retryAfter":{"authz":1,"order":1},"profiles":{"default":{"description":"test","validityPeriod":21}}}}
JSON
    PEBBLE_VA_NOSLEEP=1 PEBBLE_WFE_NONCEREJECT=0 PEBBLE_AUTHZREUSE=0 \
        /tmp/pebble -config /tmp/pebble.json >/tmp/pebble.log 2>&1 &
    sleep 1
    php -r 'echo file_get_contents("https://127.0.0.1:15000/roots/0");' >> /tmp/root.crt
    cat /tmp/root.crt >> /etc/ssl/certs/ca-certificates.crt
else
    chown acme /tmp/private
fi
php <<'PHP'
<?php
use Coyote\Certificate\WebAdminCertificate;
use Coyote\System\PrivilegedExecutor;
require '/opt/coyote/lib/autoload.php';
function check(bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}
function acme(array $args, bool $expected = true): array {
    $result = (new PrivilegedExecutor())->execute('webadmin-acme', $args);
    check($result['success'] === $expected, $args[0] . ' unexpected result ' . $result['output']);
    check(!str_contains($result['output'], 'PRIVATE KEY'), 'ACME key in response');
    return $expected ? json_decode($result['output'], true, 4, JSON_THROW_ON_ERROR) : [];
}
function fingerprint(): string {
    return openssl_x509_fingerprint(WebAdminCertificate::servedCertificate(), 'sha256');
}
function cron(bool $expected): void {
    exec('/etc/periodic/daily/coyote-acme-renew', $out, $code);
    check(($code === 0) === $expected, 'unexpected renewal status');
}
$stage = ['stage', 'router.test'];
$issue = ['issue', 'router.test'];
$file = '/mnt/config/ssl/acme.json';
$first = fingerprint();
$original = file_get_contents('/mnt/config/ssl/server.pem');
cron(true);
umask(0077);
acme($issue, false);
touch('/tmp/running-config/apply-state.json');
acme($stage, false);
unlink('/tmp/running-config/apply-state.json');
$null = ['file', '/dev/null', 'w'];
$listener = proc_open(['/usr/bin/php', '-S', '127.0.0.1:80', '-t', '/var/www'],
    [['file', '/dev/null', 'r'], $null, $null], $pipes);
usleep(200000);
check(proc_get_status($listener)['running'], 'cannot simulate an occupied port');
acme($stage, false);
check(proc_get_status($listener)['running'], 'replaced existing HTTP listener');
proc_terminate($listener);
proc_close($listener);
check(!is_dir('/run/coyote-acme'), 'leftover client secrets');
acme($stage);
check(fingerprint() === $first && !is_file($file), 'staging replaced an identity');
check(acme(['status']) === ['active' => '', 'staged' => 'router.test'], 'staging status');
acme(['issue', 'other.test'], false);
touch('/run/coyote-acme-staged', time() - 3601);
acme($issue, false);
touch('/run/coyote-acme-staged');
if (!is_file('/tmp/pebble')) {
    // Staging can use a private test CA. Installation requires a trusted chain.
    acme($issue, false);
    check(fingerprint() === $first && !is_file($file), 'untrusted issuer changed the served certificate');
    file_put_contents('/etc/ssl/certs/ca-certificates.crt', file_get_contents('/tmp/ca'), FILE_APPEND);
    touch('/tmp/wrong-host');
    acme($issue, false);
    unlink('/tmp/wrong-host');
}
acme($issue);
$second = fingerprint();
check($second !== $first && acme(['status']) === ['active' => 'router.test', 'staged' => ''], 'activation');
check((fileperms($file) & 0777) === 0600 && fileowner($file) === 0, 'unsafe account storage');
$state = file_get_contents($file);
if (is_file('/tmp/pebble')) {
    cron(true);
    check(fingerprint() === $second, 'renewed too soon');
    sleep(15);
}
touch('/tmp/fail');
cron(false);
check(!is_file('/tmp/fail') && fingerprint() === $second && file_get_contents($file) === $state, 'renewal rollback failed');
cron(true);
$third = fingerprint();
check($third !== $second && json_decode(file_get_contents($file), true)['fingerprint'] === $third, 'renewal not served');
check(json_decode(file_get_contents($file), true)['account'] === json_decode($state, true)['account'], 'account changed');
check(!@stream_socket_client('tcp://127.0.0.1:80') && !is_dir('/run/coyote-acme'), 'responder or credentials left behind');
check(!glob('/mnt/config/ssl/.install-*'), 'leftover TLS or account details');
acme(['disable']);
cron(true);
check(fingerprint() === $third && !is_file($file), 'disabling renewal changed certificate');
if (!is_file('/tmp/pebble')) {
    acme($stage);
    acme($issue);
    WebAdminCertificate::install($original);
    cron(true);
    check(fingerprint() === $first && !is_file($file), 'manual replacement left automatic renewal enabled');
}
check(str_contains(trim(array_slice(file('/tmp/mounts'), -1)[0]), 'remount,ro,'), 'configuration left writable');
PHP
if [ -x /tmp/pebble ]; then
    grep -q 'Attempting to validate w/ HTTP:' /tmp/pebble.log
    echo 'PASS packaged uacme with Pebble'
fi
trap - EXIT
echo 'PASS isolated HTTP-01 staging, issue, automatic renewal, rollback and opt-out'
ALPINE
