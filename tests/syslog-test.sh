#!/bin/sh
# Real OpenRC, privileged helper and collectors in a private network namespace.
set -eu
cd "$(dirname "$0")/.."
image=${ROOTFS_DIR:-output/rootfs}
if ! command -v bwrap >/dev/null || [ ! -x "$image/usr/sbin/rsyslogd" ]; then
    echo 'SKIP syslog delivery requires bwrap and a built Alpine rootfs with rsyslog'
    exit 0
fi
image=$(realpath "$image")
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cmp rootfs/etc/init.d/syslog "$image/etc/init.d/syslog"
cmp rootfs/etc/rsyslog.conf "$image/etc/rsyslog.conf"
[ ! -e "$image/etc/init.d/rsyslog" ] && [ ! -e "$image/etc/logrotate.d/rsyslog" ] || exit 1
cp -a "$image/etc" "$work/etc"
# Bubblewrap maps a single user/group. Give the fixture's service accounts that ID.
sed -i 's/^lighttpd:x:[0-9]*:[0-9]*:/lighttpd:x:0:0:/' "$work/etc/passwd"
sed -i -e 's/^lighttpd:x:[0-9]*:/lighttpd:x:0:/' -e 's/^wheel:x:[0-9]*:/wheel:x:0:/' "$work/etc/group"

bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$image" / --dev /dev --proc /proc \
    --tmpfs /tmp --tmpfs /run --tmpfs /var --tmpfs /mnt/config --bind "$work/etc" /etc \
    --ro-bind "$PWD/rootfs/opt/coyote" /opt/coyote \
    --setenv PATH /usr/sbin:/usr/bin:/sbin:/bin /bin/sh -eu <<'ALPINE'
mkdir -p /var/log /run/openrc /tmp/running-config
touch /run/openrc/softlevel
cd /opt/coyote
cp defaults/system.json /mnt/config/system.json
SYSLOG_TCP_HOST=::1 SYSLOG_TCP_PORT=5514 rsyslogd -N1
rc-service --nodeps syslog start
timeout 35 php <<'PHP'
<?php
use Coyote\System\PrivilegedExecutor;
use Coyote\WebAdmin\Controller\SystemController;
use Coyote\WebAdmin\Service\ApplyService;
use Coyote\WebAdmin\Service\ConfigService;

define('COYOTE_WEBADMIN_ROOT', '/opt/coyote/webadmin');
require 'lib/autoload.php';
require 'webadmin/src/Auth.php';
require 'webadmin/src/Service/ConfigService.php';
require 'webadmin/src/Service/ApplyService.php';
require 'webadmin/src/Controller/BaseController.php';
require 'webadmin/src/Controller/SystemController.php';

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function marker(string $token, $collector = null): void {
    exec('logger -t syslog-test ' . escapeshellarg($token), $output, $code);
    check($code === 0, 'logger failed');
    if ($collector) {
        stream_set_timeout($collector, 3);
        while (($line = fgets($collector)) !== false && !str_contains($line, $token)) {
            // Skip startup and audit messages.
        }
        check($line !== false && str_ends_with($line, "\n"), "Missing remote record for $token");
    }
    for ($n = 0; $n < 100; ++$n) {
        if (str_contains((string)@file_get_contents('/var/log/messages'), $token)) {
            return;
        }
        usleep(10000);
    }
    throw new RuntimeException("Missing local record for $token");
}

// Only remounts are simulated. A failed save must revert both the daemon and destination.
$mounts = new class extends PrivilegedExecutor {
    public bool $writable = true;
    public function mountConfigRw(): array { return ['success' => $this->writable]; }
    public function mountConfigRo(): array { return ['success' => true]; }
};
$config = new ConfigService($mounts);
$apply = new ApplyService($config);
$form = new class extends SystemController {
    public string $result = '';
    protected function flash(string $type, string $message): void { $this->result = $type; }
    protected function redirect(string $url): void { check($url === '/system', 'Unexpected redirect'); }
    protected function render(string $template, array $data = []): void {
        extract($data);
        require COYOTE_WEBADMIN_ROOT . "/templates/$template.php";
    }
};
function activate(ApplyService $apply, bool $success = true): void {
    touch('/tmp/running-config/watchdog');
    $result = $apply->apply();
    check($result['success'] === $success && !$result['requiresCountdown'], $result['message']);
    if (!$success) {
        check(str_contains($result['message'], 'Previous configuration restored'), $result['message']);
    }
}

marker('local-before');
$tcp = stream_socket_server('tcp://[::1]:5514');
$udp = stream_socket_server('udp://127.0.0.1:5515', $errno, $error, STREAM_SERVER_BIND);
check($tcp && $udp, 'Cannot bind loopback collectors');
$post = ['syslog_remote_enabled' => '1', 'syslog_remote_protocol' => 'tcp',
    'syslog_remote_host' => '::1', 'syslog_remote_port' => '5514'];
foreach (['protocol' => 'tls', 'port' => '65536', 'host' => 'bad host', 'enabled' => []] as $field => $bad) {
    $_POST = ["syslog_remote_$field" => $bad] + $post;
    $form->saveSyslog();
    check($form->result === 'error' && !$config->hasUncommittedChanges(), "Accepted invalid $field");
}
$_POST = $post;
$form->saveSyslog();
check($form->result === 'success' && !$config->savedConfig()['services']['syslog']['remote_enabled'], 'Draft leaked');
ob_start();
$form->index();
check(str_contains(ob_get_clean(), 'value="tcp" selected'), 'Missing TCP selection');
activate($apply);
$client = stream_socket_accept($tcp, 3);
check((bool)$client, 'No IPv6 TCP connection');
marker('tcp-delivery', $client);

// Older forms lacking a protocol field must still select UDP.
$_POST = ['syslog_remote_enabled' => '1', 'syslog_remote_host' => '127.0.0.1', 'syslog_remote_port' => '5515'];
$form->saveSyslog();
$mounts->writable = false;
activate($apply, false);
fclose($client);
$client = stream_socket_accept($tcp, 3);
check((bool)$client, 'TCP forwarding did not restart after rollback');
marker('tcp-after-rollback', $client);
$mounts->writable = true;
activate($apply);
check(!file_exists('/run/rsyslogd.pid'), 'Stale TCP logger');
marker('udp-delivery', $udp);
fclose($client);
fclose($tcp);

$_POST = [];
$form->saveSyslog();
activate($apply);
check(file_get_contents('/etc/conf.d/syslog') === "SYSLOGD_OPTS=\"-L\"\n", 'Forwarding still configured');
marker('disabled-local');

// A disconnected collector and full forwarding queue must not stall or fill local storage.
$_POST = $post;
$form->saveSyslog();
activate($apply);
for ($i = 0; $i < 2000; ++$i) {
    syslog(LOG_INFO, 'rotation-test ' . str_repeat('x', 160));
}
marker('local-after-rotation');
check(is_file('/var/log/messages.0'), 'Missing rotated local log');
echo "PASS syslog WebAdmin, TCP/IPv6, rollback, UDP/IPv4, disabling and offline rotation\n";
PHP
rc-service --nodeps syslog stop
ALPINE
