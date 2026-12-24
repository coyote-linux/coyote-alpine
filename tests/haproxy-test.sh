#!/bin/sh
# Exercise real Alpine OpenRC, HAProxy and HTTP servers on private loopback only.
set -eu
cd "$(dirname "$0")/.."
root=${ROOTFS_DIR:-"$PWD/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$root/usr/sbin/haproxy" ] || [ ! -x "$root/usr/bin/php" ]; then
    echo 'SKIP HAProxy test requires bwrap and Alpine rootfs with HAProxy'
    exit 0
fi
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp -a "$root/etc" "$work/etc"
sed -i '/^haproxy:/d' "$work/etc/passwd" "$work/etc/group"
if unshare --map-auto --map-root-user -- true 2>/dev/null; then
    # Use separate HAProxy and lighttpd UIDs to exercise the real certificate reader.
    set -- unshare --map-auto --map-root-user -- bwrap --unshare-ipc --unshare-pid \
        --unshare-net --unshare-uts --unshare-cgroup-try --cap-add CAP_SETUID \
        --cap-add CAP_SETGID --cap-add CAP_CHOWN --cap-add CAP_KILL \
        --cap-add CAP_DAC_OVERRIDE --cap-add CAP_FOWNER
    account=103
else
    echo 'SKIP privilege drop and TLS checks without subordinate UID/GID mappings'
    set -- bwrap --unshare-all --uid 0 --gid 0
    sed -i 's/^lighttpd:x:[0-9]*:[0-9]*:/lighttpd:x:0:0:/' "$work/etc/passwd"
    sed -i 's/^lighttpd:x:[0-9]*:/lighttpd:x:0:/' "$work/etc/group"
    account=0
fi
echo "haproxy:x:$account:$account:HAProxy:/var/empty:/sbin/nologin" >> "$work/etc/passwd"
echo "haproxy:x:$account:" >> "$work/etc/group"
cp -a "$root/sbin" "$work/sbin"
rm "$work/sbin/mount"
printf '#!/bin/sh\nexit 0\n' > "$work/sbin/mount"
chmod +x "$work/sbin/mount"
timeout 60 "$@" --cap-add CAP_SYS_CHROOT --die-with-parent \
    --ro-bind "$root" / --dev /dev --proc /proc --tmpfs /tmp --tmpfs /run --tmpfs /var \
    --tmpfs /mnt/config --bind "$work/etc" /etc --ro-bind "$work/sbin" /sbin \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin -- /bin/sh -eu <<'ALPINE'
mkdir -p /var/log /var/run /run/openrc /tmp/running-config /tmp/working-config
touch /run/openrc/softlevel
cp /opt/coyote/defaults/system.json /mnt/config/system.json
/usr/bin/php <<'PHP'
<?php
use Coyote\WebAdmin\Controller\LoadBalancerController;
use Coyote\WebAdmin\Service\ApplyService;
use Coyote\WebAdmin\Service\ConfigService;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\LoadBalancerSubsystem;
require '/opt/coyote/webadmin/src/bootstrap.php';
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function request(int $port, string $path = '/'): string {
    $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.3);
    if (!$socket) {
        return '';
    }
    stream_set_timeout($socket, 1);
    fwrite($socket, "GET $path HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n");
    $response = stream_get_contents($socket);
    fclose($socket);
    return $response;
}
function expectResponse(int $port, string $body, string $path = '/'): void {
    for ($i = 0; $i < 80; $i++) {
        if (str_contains(request($port, $path), $body)) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException("No $body response from $port");
}
function server(int $port, string $name) {
    file_put_contents("/tmp/$name.php", "<?php echo '$name';");
    $null = ['file', '/dev/null', 'w'];
    $process = proc_open(['/usr/bin/php', '-S', "127.0.0.1:$port", "/tmp/$name.php"],
        [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes);
    expectResponse($port, $name);
    return $process;
}
function commitDraft(): void {
    touch('/tmp/running-config/watchdog');
    clearstatcache();
    $result = (new ApplyService())->apply();
    check($result['success'] && !$result['requiresCountdown'], $result['message']);
    check(!(new ConfigService())->hasUncommittedChanges(), 'Draft left pending');
}
$web = new class extends LoadBalancerController {
    public string $result = '';
    protected function redirect(string $url): void {}
    protected function flash(string $type, string $message): void { $this->result = $type; }
};
$config = new ConfigService();
$subsystem = new LoadBalancerSubsystem();
$exec = new PrivilegedExecutor();
$cfg = '/etc/haproxy/haproxy.cfg';
$_POST = ['enabled' => '1', 'stats_enabled' => '1', 'stats_port' => '19104', 'stats_uri' => '/local'];
$web->saveSettings();
check($web->result === 'success', 'Failed to save settings');
$before = file_get_contents($cfg);
$subsystem->preflight($config->getWorkingConfig()->toArray());
check(file_get_contents($cfg) === $before && !is_file('/var/run/haproxy.pid'), 'Preflight changed service');
commitDraft();
expectResponse(19104, 'HAProxy', '/local');
$primary = server(19101, 'primary-response');
$backup = server(19102, 'backup-response');
$_POST = [
    'name' => 'webpool', 'health_check' => '1', 'health_check_path' => 'GET /health',
    'server_name' => [0 => 'first', 3 => 'spare'],
    'server_address' => [0 => '127.0.0.1', 3 => '127.0.0.1'],
    'server_port' => [0 => '19101', 3 => '19102'],
    'server_weight' => [0 => '1', 3 => '1'], 'server_backup' => [3 => '1'],
];
$web->saveBackend();
check($web->result === 'success', 'Server form failed');
$rows = $config->getWorkingConfig()->get('loadbalancer.backends.webpool.servers');
check(array_column($rows, 'backup') === [false, true], 'Wrong server marked backup');
$_POST['server_port'][0] = '80x';
$web->saveBackend(['name' => 'webpool']);
check($web->result === 'error' && $rows === $config->getWorkingConfig()->get('loadbalancer.backends.webpool.servers'), 'Malformed port changed draft');
$_POST = ['name' => 'web', 'bind' => '127.0.0.1:19100', 'default_backend' => 'webpool', 'maxconn' => '128'];
$web->saveFrontend();
check($web->result === 'success', 'Frontend form failed');
$draft = $config->getWorkingConfig();
$draft->set('loadbalancer.backends.webpool.check_interval', '200ms');
$draft->set('loadbalancer.backends.other', ['servers' => [['address' => '127.0.0.1', 'port' => 19102]]]);
$draft->set('loadbalancer.frontends.web.acls', ['alternate' => 'path_beg /alternate']);
$draft->set('loadbalancer.frontends.web.use_backend', [['backend' => 'other', 'condition' => 'alternate']]);
check($config->saveWorkingConfig($draft), 'Additional backend failed');
commitDraft();
expectResponse(19100, 'primary-response');
expectResponse(19100, 'backup-response', '/alternate');
check($config->savedConfig() === $draft->toArray(), 'Running draft was not persisted');
$before = file_get_contents($cfg);
check(str_contains($before, 'maxconn 128') && (fileperms($cfg) & 0777) === 0600, 'Wrong rendered config or permissions');
if (posix_getpwnam('haproxy')['uid'] !== 0) {
    $pid = (int)file_get_contents('/var/run/haproxy.pid');
    check(preg_match('/^Uid:\s+103\s+103\s/m', file_get_contents("/proc/$pid/status")) === 1, 'HAProxy failed to drop privileges');
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
    $cert = openssl_csr_sign($csr, null, $key, 1);
    openssl_x509_export($cert, $publicPem);
    openssl_pkey_export($key, $keyPem);
    $dir = '/mnt/config/certificates';
    mkdir("$dir/server", 0755, true);
    mkdir("$dir/private", 0755);
    file_put_contents("$dir/index.json", json_encode([
        'cert_aabbccdd' => ['type' => 'server', 'id' => 'cert_aabbccdd'],
        'cert_ddccbbaa' => ['type' => 'private', 'id' => 'cert_ddccbbaa'],
    ]));
    file_put_contents("$dir/server/cert_aabbccdd.pem", $publicPem);
    $tls = $draft->toArray();
    $tls['loadbalancer']['frontends']['web']['ssl_cert'] = 'cert_aabbccdd';
    check(!$subsystem->apply($tls)['success'] && file_get_contents($cfg) === $before, 'Activated TLS without a key');
    file_put_contents("$dir/private/cert_ddccbbaa.pem", $keyPem);
    chmod("$dir/private/cert_ddccbbaa.pem", 0600);
    chown("$dir/private/cert_ddccbbaa.pem", 'lighttpd');
    $subsystem->preflight($tls);
    check(!glob('/etc/haproxy/coyote-*.pem'), 'Preflight left a private key');
    $result = $subsystem->apply($tls);
    check($result['success'], 'TLS apply ' . json_encode($result));
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $client = stream_socket_client('tls://127.0.0.1:19100', $errno, $error, 2, STREAM_CLIENT_CONNECT, $ctx);
    check((bool)$client, 'TLS handshake failed');
    fwrite($client, "GET / HTTP/1.0\r\nHost: localhost\r\n\r\n");
    check(str_contains(stream_get_contents($client), 'primary-response'), 'TLS forwarding failed');
    fclose($client);
    check($subsystem->apply($draft->toArray())['success'] && !glob('/etc/haproxy/coyote-*.pem'), 'Old TLS key retained');
    echo "PASS HAProxy UID drop, missing key rejection, separate private key, TLS handshake and key retirement\n";
}
$bad = $draft->get('loadbalancer');
$bad['frontends']['web']['bind'] = "127.0.0.1:19100\nunsafe";
check(!$exec->execute('haproxy-apply', [], json_encode($bad))['success'], 'Helper accepted unsafe directive');
check(file_get_contents($cfg) === $before, 'Bad input modified running service');
// The port is occupied by our backup HTTP server. HAProxy -c succeeds but the live reload must fail.
$draft->set('loadbalancer.frontends.web.bind', '127.0.0.1:19102');
$subsystem->preflight($draft->toArray());
$result = $subsystem->apply($draft->toArray());
clearstatcache();
check(!$result['success'] && file_get_contents($cfg) === $before && (fileperms($cfg) & 0777) === 0600, 'Failed reload did not restore config');
expectResponse(19100, 'primary-response');
proc_terminate($primary);
proc_close($primary);
expectResponse(19100, 'backup-response');
check($subsystem->apply(['loadbalancer' => ['enabled' => false]])['success'], 'Failed to stop');
check(request(19100) === '', 'Listener remained after disable');
check(!is_file($cfg), 'Disabled configuration still present');
check(!$subsystem->apply($draft->toArray())['success'] && !is_file($cfg), 'Failed start left a bad configuration');
// Recreate runtime files from persisted data as on boot.
$result = $subsystem->apply($config->savedConfig());
check($result['success'], json_encode($result));
expectResponse(19100, 'backup-response');
check($subsystem->apply([])['success'] && $subsystem->apply([])['success'], 'Stop is not idempotent');
proc_terminate($backup);
proc_close($backup);
echo "PASS HAProxy settings-only Apply, sparse rows, OpenRC start/reload, routing, rollback, failover, disable and boot rendering\n";
PHP
ALPINE
