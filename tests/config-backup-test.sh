#!/usr/bin/env bash
# Exercise the real WebAdmin router and PHP upload handling without a listener.
set -euo pipefail
umask 077
root=$(cd "$(dirname "$0")"/.. && pwd)
export APP_ROOT="$root/rootfs/opt/coyote"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{running,working,saved,sessions}
cat > "$tmp/index.php" <<'PHP'
<?php
define('COYOTE_WEBADMIN_ROOT', getenv('APP_ROOT') . '/webadmin');
define('COYOTE_CONFIG_PATH', __DIR__ . '/saved');
define('COYOTE_RUNNING_CONFIG', __DIR__ . '/running');
define('COYOTE_WORKING_CONFIG', __DIR__ . '/working');
require getenv('APP_ROOT') . '/lib/autoload.php';
spl_autoload_register(static function ($class) {
    $prefix = 'Coyote\\WebAdmin\\';
    if (str_starts_with($class, $prefix)) {
        require COYOTE_WEBADMIN_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
session_save_path(__DIR__ . '/sessions');
if (PHP_SAPI === 'cli') {
    $config = (new Coyote\Config\ConfigManager())->getDefaults();
    $config['users'] = [['username' => 'admin', 'password_hash' => password_hash('test login fixture', PASSWORD_DEFAULT)]];
    $config['vpn']['ipsec']['tunnels'] = ['office' => [
        'remote_address' => '192.0.2.1', 'local_ts' => '10.0.1.0/24',
        'remote_ts' => '10.0.2.0/24', 'psk' => 'test export fixture',
    ]];
    foreach (['saved', 'running', 'working'] as $state) {
        $config['system']['hostname'] = $state;
        file_put_contents(__DIR__ . "/$state/system.json", json_encode($config));
    }
    $auth = new Coyote\WebAdmin\Auth(attemptFile: __DIR__ . '/attempts');
    if (!$auth->login('admin', 'test login fixture')) {
        throw new RuntimeException('Fixture login failed');
    }
    echo session_id() . ' ' . Coyote\WebAdmin\Csrf::getToken() . "\n";
    exit;
}
// Backup actions must never instantiate real network and firewall components
// in a test host. Any attempt to apply the candidate will fail the test.
class NoLiveSubsystems {}
class_alias(NoLiveSubsystems::class, Coyote\System\Subsystem\SubsystemManager::class);
$app = new Coyote\WebAdmin\App();
$app->registerRoutes();
$app->run();
PHP
read -r session csrf < <(php "$tmp/index.php")
saved="$tmp/saved/system.json"
running="$tmp/running/system.json"
working="$tmp/working/system.json"
sha256sum "$saved" "$running" "$working" > "$tmp/before"
request() {
    local path="$1" body="$2" cookie="$3" token="$4"
    local content_type="$5" method="$6"
    printf '%s' "$body" | REDIRECT_STATUS=1 REQUEST_METHOD="$method" REQUEST_URI="$path" \
        SCRIPT_FILENAME="$tmp/index.php" CONTENT_TYPE="$content_type" CONTENT_LENGTH="${#body}" \
        HTTP_COOKIE="PHPSESSID=$cookie" HTTP_X_CSRF_TOKEN="$token" \
        php-cgi -d display_errors=0 -d log_errors=1 > "$tmp/response"
}
post() {
    request "$1" "$2" "$session" "$csrf" application/x-www-form-urlencoded POST
}
upload() {
    local body
    printf -v body -- '--test-boundary\r\nContent-Disposition: form-data; name="config_file"; filename="test.json"\r\nContent-Type: application/json\r\n\r\n%s\r\n--test-boundary--\r\n' "$1"
    request /system/restore/upload "$body" "$session" "$csrf" 'multipart/form-data; boundary=test-boundary' POST
    grep -q 'Location: /system' "$tmp/response"
}

download=/system/backup/download
request "$download" '' invalid "$csrf" application/x-www-form-urlencoded POST
grep -q 'Location: /login' "$tmp/response"
request "$download" '' "$session" invalid application/x-www-form-urlencoded POST
grep -q 'Location: /dashboard' "$tmp/response"
request "$download" '' "$session" "$csrf" application/x-www-form-urlencoded GET
if grep -q 'test export fixture' "$tmp/response"; then exit 1; fi
post "$download" ''
grep -qi 'Cache-Control: .*no-store' "$tmp/response"
grep -qi 'Content-Disposition: attachment' "$tmp/response"
sed '1,/^\r$/d' "$tmp/response" > "$tmp/export"
jq -e --slurpfile saved "$saved" '. == $saved[0]' "$tmp/export" >/dev/null
sha256sum --check --status "$tmp/before"

post /system/backup ''
grep -q 'Location: /system' "$tmp/response"
test "$(stat -c %a "$tmp"/saved/backups/backup-*.json)" = 600
name=pre-save-2026-01-01-010101
cp "$saved" "$tmp/saved/backups/$name.json"
bad='{"system":{"hostname":"bad"},"network":{"interfaces":[{"name":"eth0","type":"static","addresses":["192.0.2.1/33"]}]}}'
printf '%s' "$bad" > "$tmp/saved/backups/bad.json"
post /system/restore 'backup_name=bad'
sha256sum --check --status "$tmp/before"
upload "$bad"
sha256sum --check --status "$tmp/before"
upload 'null'
sha256sum --check --status "$tmp/before"
upload "$(jq -c '.services.ntp.servers = ["bad server"]' "$tmp/export")"
sha256sum --check --status "$tmp/before"
touch "$tmp/running/apply-state.json"
post /system/restore "backup_name=$name"
sha256sum --check --status "$tmp/before"
rm "$tmp/running/apply-state.json"
post /system/restore "backup_name=$name"
jq -e '.system.hostname == "saved"' "$working" >/dev/null
upload "$(jq -c '.system.hostname = "uploaded" | .users = []' "$tmp/export")"
jq -e --slurpfile running "$running" '.system.hostname == "uploaded" and .users == $running[0].users' "$working" >/dev/null
head -2 "$tmp/before" | sha256sum --check --status
echo 'PASS: WebAdmin export protections, named and uploaded restores, unchanged saved/running state'

# Exercise the console through the real Apply path without changing the host.
# The isolated user namespace maps one UID, so this checks modes, not identity.
image=${ROOTFS_DIR:-"$root/output/rootfs"}
if ! command -v bwrap >/dev/null || [ ! -x "$image/usr/bin/php" ]; then
    echo 'SKIP: packaged console restore requires bwrap and a built rootfs'
    exit 0
fi
cp -a "$image/etc" "$tmp/etc"
sed -i 's/^lighttpd:x:[0-9]*:[0-9]*:/lighttpd:x:0:0:/' "$tmp/etc/passwd"
sed -i 's/^lighttpd:x:[0-9]*:/lighttpd:x:0:/' "$tmp/etc/group"
mkdir "$tmp/sbin"
printf '#!/bin/sh\necho "$*" >> /tmp/mount.log\n' > "$tmp/sbin/mount"
chmod 700 "$tmp/sbin/mount"
timeout 20s bwrap --unshare-all --uid 0 --gid 0 --ro-bind "$image" / --dev /dev --proc /proc \
    --tmpfs /tmp --tmpfs /mnt/config --tmpfs /var --bind "$tmp/etc" /etc \
    --ro-bind "$tmp/sbin" /sbin --ro-bind "$APP_ROOT" /opt/coyote -- /bin/sh -eu <<'ALPINE'
PATH=/usr/bin:/bin:/sbin:/usr/sbin
cd /opt/coyote
/bin/busybox mkdir -p /tmp/running-config /tmp/working-config /mnt/config/backups /var/log
/bin/busybox cp defaults/system.json /mnt/config/system.json
php bin/coyote-cli config load
/bin/busybox sed 's|America/New_York|UTC|' defaults/system.json > /mnt/config/backups/tui-restore.json
# Optional components change menu numbering. The fixture also hides the real
# service tools, so use the entry actually offered in this image.
php tui/menu.php </dev/null > /tmp/menu
system_option=$(/bin/busybox sed -n 's/.*m\([0-9][0-9]*\)\..* System Settings$/\1/p' /tmp/menu)
[ -n "$system_option" ]
restore_timezone() {
    printf '%s\n5\n1\ny\n\n0\n0\ny\n' "$system_option" | php tui/menu.php > /tmp/console
}
restore_timezone
/bin/busybox grep -q 'recovery service unavailable' /tmp/console
/bin/busybox grep -q 'America/New_York' /mnt/config/system.json
/bin/busybox touch /tmp/running-config/watchdog
restore_timezone
/bin/busybox grep -q 'Restored and confirmed' /tmp/console
/bin/busybox grep -q 'UTC' /mnt/config/system.json
/bin/busybox grep -q 'UTC' /tmp/running-config/system.json
/bin/busybox grep -q '^UTC$' /etc/timezone
[ ! -e /tmp/running-config/apply-state.json ]
[ "$(/bin/busybox stat -c %a /mnt/config/system.json)" = 640 ]
[ "$(/bin/busybox stat -c %a /tmp/running-config/system.json)" = 600 ]
/bin/busybox grep -q 'remount,ro' /tmp/mount.log
echo 'PASS: Alpine console restore refuses missing watchdog and applies a valid backup'
ALPINE
