#!/bin/sh
# Exercise the real WebAdmin dispatcher with all packages still installed.
set -eu
cd "$(dirname "$0")/.."
root=$(realpath "${ROOTFS_DIR:-output/rootfs}")
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/bin/php" ] || [ ! -x "$root/usr/bin/wg-quick" ]; then
    echo 'SKIP feature tests require bubblewrap and a full Alpine release image'
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$work/etc"
cp "$root/usr/bin/wg-quick" "$work/wg-quick"
cp "$root/usr/share/easy-rsa/easyrsa" "$work/easyrsa"
timeout 90 bwrap --unshare-all --uid 0 --gid 0 --die-with-parent \
    --ro-bind "$root" / --dev /dev --proc /proc --tmpfs /sys --tmpfs /var \
    --tmpfs /tmp --tmpfs /run --tmpfs /mnt/config --bind "$work/etc" /etc \
    --bind "$work/wg-quick" /usr/bin/wg-quick \
    --bind "$work/easyrsa" /usr/share/easy-rsa/easyrsa \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote -- /bin/sh -eu <<'ALPINE'
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
mkdir -p /tmp/running-config /tmp/working-config /run/coyote-auth
php <<'PHP'
<?php
use Coyote\Config\ConfigManager;
use Coyote\System\LocalCredentials;
use Coyote\System\PrivilegedExecutor;
use Coyote\WebAdmin\App;
use Coyote\WebAdmin\Auth;
use Coyote\WebAdmin\Csrf;
use Coyote\WebAdmin\FeatureFlags;

require '/opt/coyote/webadmin/src/bootstrap.php';
const FLAGS = '/etc/coyote/features.json';

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function request(string $path, int $expected, string $method = 'GET'): string {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $path;
    http_response_code(200);
    $app = new App();
    $app->registerRoutes();
    ob_start();
    $app->run();
    $html = ob_get_clean();
    session_write_close();
    check(http_response_code() === $expected, "$method $path returned " . http_response_code() . ", expected $expected");
    return $html;
}

function verifyPages(bool $lb, array $vpn): void {
    $any = in_array(true, $vpn, true);
    $dashboard = request('/dashboard', 200);
    check(str_contains($dashboard, '<h3>Load Balancer</h3>') === $lb, 'Wrong dashboard load balancer card');
    $services = request('/services', 200);
    check(str_contains($services, 'href="/vpn"') === $any, 'Wrong VPN menu');
    check(str_contains($services, 'href="/loadbalancer"') === $lb, 'Wrong load balancer menu');
    check(str_contains($services, '>haproxy<') === $lb, 'Wrong HAProxy service');
    check(str_contains($services, 'href="/vpn/ipsec"') === $vpn['ipsec'], 'Wrong IPsec service');
    request('/loadbalancer', $lb ? 200 : 404);
    if (!$lb) {
        request('/loadbalancer/frontend/new', 404, 'POST');
        request('/loadbalancer/stats', 404);
        foreach (['start', 'stop', 'restart'] as $action) {
            request('/services/haproxy/' . $action, 404, 'POST');
        }
    }
    $overview = request('/vpn', $any ? 200 : 404);
    foreach ($vpn as $type => $enabled) {
        check(str_contains($overview, 'href="/vpn/' . $type . '"') === $enabled, "Wrong $type card");
        request('/vpn/' . $type, $enabled ? 200 : 404);
        if (!$enabled) {
            request("/vpn/$type/new", 404, 'POST');
            request("/vpn/$type/example/delete", 404, 'POST');
        }
    }
    if (!$vpn['ipsec']) {
        request('/vpn/ipsec/example/connect', 404, 'POST');
        request('/services/strongswan/start', 404, 'POST');
    }
    if (!$vpn['openvpn']) {
        request('/vpn/openvpn/pki/init', 404, 'POST');
        request('/vpn/openvpn/client/server/client/download', 404);
    }
    if (!$vpn['wireguard']) {
        request('/vpn/wireguard/wg0/peer/key/config', 404);
    }
}

$password = bin2hex(random_bytes(16));
$config = (new ConfigManager())->getDefaults();
$config['users'] = LocalCredentials::withAdminPassword([], $password);
foreach ([COYOTE_CONFIG_PATH, COYOTE_RUNNING_CONFIG] as $dir) {
    file_put_contents("$dir/system.json", json_encode($config, JSON_THROW_ON_ERROR));
}
check((new Auth())->login('admin', $password), 'Could not start test session');
$_SERVER['HTTP_X_CSRF_TOKEN'] = Csrf::getToken();
session_write_close();

$full = file_get_contents(FLAGS);
check(!in_array(false, (new FeatureFlags())->toArray(), true), 'Missing full release features or dependencies');
for ($mask = 0; $mask < 16; $mask++) {
    $flags = ['load_balancer' => (bool)($mask & 1), 'vpn' => [
        'ipsec' => (bool)($mask & 2), 'openvpn' => (bool)($mask & 4), 'wireguard' => (bool)($mask & 8),
    ]];
    file_put_contents(FLAGS, json_encode(['features' => $flags]));
    verifyPages($flags['load_balancer'], $flags['vpn']);
}
$none = ['ipsec' => false, 'openvpn' => false, 'wireguard' => false];
foreach (['{', '{}', '{"features":{"load_balancer":"yes","vpn":{"ipsec":1}}}'] as $invalid) {
    file_put_contents(FLAGS, $invalid);
    verifyPages(false, $none);
}
unlink(FLAGS);
verifyPages(false, $none);
$helper = new PrivilegedExecutor();
foreach (['strongswan', 'haproxy', 'openvpn.example'] as $service) {
    $result = $helper->rcService($service, 'start');
    check(!$result['success'] && str_contains($result['output'], 'unavailable'), "Allowed disabled service $service");
}
foreach (['swanctl' => ['--list-sas'], 'wg-show' => ['wg0']] as $operation => $args) {
    $result = $helper->execute($operation, $args);
    check(!$result['success'] && str_contains($result['output'], 'unavailable'), "Allowed disabled operation $operation");
}
file_put_contents(FLAGS, $full);
check(chmod('/usr/share/easy-rsa/easyrsa', 0644), 'Could not disable Easy-RSA');
clearstatcache();
verifyPages(true, ['ipsec' => true, 'openvpn' => false, 'wireguard' => true]);
check(chmod('/usr/share/easy-rsa/easyrsa', 0755), 'Could not restore Easy-RSA');
foreach (['/etc/init.d/haproxy', '/etc/init.d/strongswan', '/etc/init.d/openvpn', '/usr/bin/wg-quick'] as $file) {
    check(chmod($file, 0644), "Could not disable $file");
}
clearstatcache();
verifyPages(false, $none);
request('/debug/phpinfo', 404);
request('/certificates/acme', 404);
request('/certificates/acme/register', 404, 'POST');
check(!file_exists('/tmp/working-config/system.json'), 'Disabled request left a draft');
touch('/tmp/finished');
PHP
# Redirects exit PHP with status zero. Require completion of every assertion.
test -e /tmp/finished
printf '5\n0\n0\ny\n' | timeout 5 php /opt/coyote/tui/menu.php > /tmp/menu
grep -q 'Services Management' /tmp/menu
if grep -Eq 'VPN Status|Load Balancer|IPsec' /tmp/menu; then exit 1; fi
echo 'PASS all 16 optional feature combinations, missing flags, incomplete packages and direct requests'
ALPINE
