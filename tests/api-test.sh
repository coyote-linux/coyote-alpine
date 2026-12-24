#!/usr/bin/env bash
# Run the actual API entry point through CGI with private sessions and configuration.
set -euo pipefail
umask 077
root=$(cd "$(dirname "$0")"/.. && pwd)
export APP_ROOT="$root/rootfs/opt/coyote"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{public,src,running,working,saved,sessions}
cp "$APP_ROOT"/webadmin/public/{api,index}.php "$tmp/public/"
cat > "$tmp/src/bootstrap.php" <<'PHP'
<?php
define('COYOTE_WEBADMIN_ROOT', getenv('APP_ROOT') . '/webadmin');
define('COYOTE_VERSION', 'fixture');
define('COYOTE_CONFIG_PATH', dirname(__DIR__) . '/saved');
define('COYOTE_RUNNING_CONFIG', dirname(__DIR__) . '/running');
define('COYOTE_WORKING_CONFIG', dirname(__DIR__) . '/working');
define('COYOTE_DEV_BUILD', getenv('TEST_BYPASS') === '1');
define('COYOTE_AUTH_BYPASS', true);
require getenv('APP_ROOT') . '/lib/autoload.php';
spl_autoload_register(static function ($class) {
    $prefix = 'Coyote\\WebAdmin\\';
    if (str_starts_with($class, $prefix)) {
        require COYOTE_WEBADMIN_ROOT . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
session_save_path(dirname(__DIR__) . '/sessions');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');

if (PHP_SAPI === 'cli') {
    $password = bin2hex(random_bytes(12));
    $config = (new Coyote\Config\ConfigManager())->getDefaults();
    foreach (['admin', 'other'] as $user) {
        $config['users'][] = ['username' => $user, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];
    }
    $config['system']['root_password_hash'] = Coyote\System\RootPasswordManager::hashPassword('local fixture');
    $config['system']['domain'] = 'initial.example';
    $config['system']['private_setting'] = 'secret fixture';
    $config['services']['snmp']['community'] = 'secret fixture';
    $config['vpn']['ipsec']['tunnels']['office'] = [
        'remote_address' => '192.0.2.1', 'local_ts' => '10.0.1.0/24',
        'remote_ts' => '10.0.2.0/24', 'psk' => 'secret fixture',
    ];
    $errors = (new Coyote\Config\ConfigValidator())->validate($config);
    if ($errors) {
        throw new RuntimeException(implode(', ', $errors));
    }
    foreach ([COYOTE_CONFIG_PATH, COYOTE_RUNNING_CONFIG] as $dir) {
        file_put_contents("$dir/system.json", json_encode($config));
    }
    $config['system']['hostname'] = 'draft';
    $config['services']['ssh']['port'] = 2222;
    file_put_contents(COYOTE_WORKING_CONFIG . '/system.json', json_encode($config));
    $auth = new Coyote\WebAdmin\Auth(attemptFile: __DIR__ . '/attempts');
    foreach (['admin', 'other', 'expired', 'rotate'] as $kind) {
        session_id('');
        if (!$auth->login($kind === 'other' ? 'other' : 'admin', $password)) {
            throw new RuntimeException('Login failed');
        }
        if ($kind === 'expired') {
            $_SESSION['coyote_last_activity'] -= 3601;
        }
        if ($kind === 'rotate') {
            $_SESSION['coyote_rotate_password'] = true;
        }
        file_put_contents(__DIR__ . "/$kind", session_id() . ' ' . Coyote\WebAdmin\Csrf::getToken() . "\n");
        session_write_close();
    }
    exit;
}

// Use real locking, journal, validation, apply, confirm and cancel paths. Force
// a trial for testing, while replacing every privileged or live operation.
class TestSubsystems {
    public function preflight(): void {}
    public function getChangedSubsystems(): array { return ['fixture']; }
    public function requiresCountdown(): bool { return true; }
    public function applyChanges(): array {
        return ['success' => true, 'requiresCountdown' => true, 'message' => 'secret fixture'];
    }
}
class TestExecutor {
    public function mountConfigRw(): array { return ['success' => true]; }
    public function mountConfigRo(): array { return ['success' => true]; }
    public function writeSystemConfig(string $source, bool $credentialsOnly): array {
        return ['success' => !$credentialsOnly && copy($source, COYOTE_CONFIG_PATH . '/system.json')];
    }
}
class_alias(TestSubsystems::class, Coyote\System\Subsystem\SubsystemManager::class);
class_alias(TestExecutor::class, Coyote\System\PrivilegedExecutor::class);
PHP
php "$tmp/src/bootstrap.php"
read -r session csrf < "$tmp/src/admin"
saved="$tmp/saved/system.json"
running="$tmp/running/system.json"
draft="$tmp/working/system.json"
journal="$tmp/running/apply-state.json"
sha256sum "$saved" "$running" "$draft" > "$tmp/before"
response="$tmp/response"
json="$tmp/body"
request() {
    local expected=$1 method=$2 path=$3 body=${4-} cookie=${5-$session} token=${6-$csrf}
    local type=${7-application/json} script=api status
    if [[ $path == /logout ]]; then script=index; fi
    printf '%s' "$body" | REDIRECT_STATUS=1 REQUEST_METHOD="$method" REQUEST_URI="$path" \
        SCRIPT_FILENAME="$tmp/public/$script.php" CONTENT_TYPE="$type" CONTENT_LENGTH="${#body}" \
        HTTP_COOKIE="PHPSESSID=$cookie" HTTP_X_CSRF_TOKEN="$token" \
        php-cgi -d display_errors=0 -d log_errors=1 > "$response"
    status=$(awk '/^Status:/ { print $2; exit }' "$response")
    if [[ ${status:-200} != "$expected" ]]; then
        echo "Expected $expected for $method $path, got ${status:-200}" >&2
        sed '1,/^\r$/d' "$response" | jq -r '.error' >&2
        exit 1
    fi
    if [[ $script == api ]]; then
        grep -qi '^Content-Type: application/json' "$response"
        grep -qi '^Cache-Control: .*no-store' "$response"
        sed '1,/^\r$/d' "$response" > "$json"
        jq -e 'type == "object"' "$json" >/dev/null
        if grep -Eq 'secret fixture|password_hash|private_setting|community|psk' "$json"; then
            echo "Sensitive data in $path" >&2
            exit 1
        fi
    fi
}

request 200 GET /api/status '' '' ''
jq -e '. == {"status":"ok"}' "$json" >/dev/null
if grep -qi '^Set-Cookie:' "$response"; then exit 1; fi
request 401 POST /api/status '' '' ''
for path in /api/config /api/config/status /api/status/system; do
    request 401 GET "$path" '' '' ''
done
TEST_BYPASS=1 request 401 GET /api/config '' '' ''
for kind in expired other rotate; do
    read -r cookie token < "$tmp/src/$kind"
    expected=403
    if [[ $kind == expired ]]; then expected=401; fi
    request "$expected" GET /api/config '' "$cookie" "$token"
    request "$expected" POST /api/config '{"system":{"hostname":"bad"}}' "$cookie" "$token"
done
request 200 GET /api/status/system
jq -e 'keys == ["hostname","uptime","version"]' "$json" >/dev/null
request 200 GET /api/config/status
jq -e '.hasChanges and (.pending == false)' "$json" >/dev/null
request 200 GET /api/config '' "$session" ''
jq -e 'keys == ["config","status"] and (.config | keys) == ["system"]
    and (.config.system | keys) == ["domain","hostname","nameservers","timezone"]
    and .config.system.hostname == "draft"' "$json" >/dev/null
for path in /api/status/network /api/firewall/{status,rules} /api/loadbalancer/{status,stats}; do
    request 410 GET "$path"
done
for path in /api/config /api/config/{apply,confirm,rollback} /api/firewall/rules; do
    request 401 POST "$path" '{}' '' ''
    request 403 POST "$path" '{}' "$session" ''
    request 403 POST "$path" '{}' "$session" wrong
done
request 410 POST /api/firewall/rules '{"rules":[]}'
request 403 PATCH /api/config '{}' "$session" ''
for bad in 'null' '[]' '{' '{}' '{"system":{}}' '{"system":null}' '{"system.hostname":"other"}' \
    '{"users":[]}' '{"system":{"hostname":"other"},"firewall":{}}' '{"system":{"root_password_hash":"x"}}' \
    '{"system":{"hostname":"other","unknown":1}}' '{"system":{"hostname":"bad host"}}' \
    '{"system":{"domain":"a..b"}}' '{"system":{"domain":null}}' '{"system":{"timezone":"bad"}}' \
    '{"system":{"nameservers":{"0":"192.0.2.1"}}}' '{"system":{"nameservers":["bad"]}}' \
    '{"system":{"nameservers":[["192.0.2.1"]]}}'; do
    request 400 POST /api/config "$bad"
done
request 413 POST /api/config "$(printf '%4097s' '')"
request 415 POST /api/config '{"system":{"hostname":"new"}}' "$session" "$csrf" text/plain
request 400 POST /api/config/apply '{"force":true}'
sha256sum --check --status "$tmp/before"
echo 'PASS: session, role, rotation, CSRF, health, redaction, disabled routes and schema'

settings='{"system":{"hostname":"new","domain":"lan.example","timezone":"UTC","nameservers":["192.0.2.1","2001:db8::1"]}}'
cp "$draft" "$tmp/initial"
# An invalid draft or a mismatch in account data must not be overwritten.
for invalid in '.network.interfaces = [false]' '.users = []'; do
    jq "$invalid" "$tmp/initial" > "$draft"
    sha256sum "$draft" > "$tmp/invalid"
    request 409 POST /api/config "$settings"
    sha256sum --check --status "$tmp/invalid"
done
cp "$tmp/initial" "$draft"
request 200 POST /api/config '{"system":{"nameservers":[]}}'
jq -e --slurpfile initial "$tmp/initial" '. == ($initial[0] | .system.nameservers = [])' "$draft" >/dev/null
request 200 POST /api/config "$settings"
jq -e --slurpfile initial "$tmp/initial" --argjson patch "$settings" '. == ($initial[0] * $patch)' "$draft" >/dev/null
request 200 GET /api/config '' "$session" ''
jq -e --argjson patch "$settings" '.config == $patch' "$json" >/dev/null
sha256sum "$draft" > "$tmp/changed"
touch "$tmp/running/watchdog"
request 409 POST /api/config/apply
sha256sum --check --status "$tmp/changed"
head -2 "$tmp/before" | sha256sum --check --status
test ! -e "$journal"
# Isolate the allowed changes for the trial and test exact transaction matching.
jq --argjson patch "$settings" '. * $patch' "$running" > "$draft"
request 200 POST /api/config/apply
transaction=$(jq -er '.transaction' "$json")
request 200 GET /api/config/status
jq -e --arg id "$transaction" '.pending and .transaction == $id' "$json" >/dev/null
sha256sum "$draft" "$journal" > "$tmp/pending"
request 409 POST /api/config '{"system":{"hostname":"blocked"}}'
request 409 POST /api/config/apply
for path in /api/config/{confirm,rollback}; do
    request 400 POST "$path" '{}'
    request 400 POST "$path" '{"transaction":[]}'
    request 409 POST "$path" '{"transaction":"00000000000000000000000000000000"}'
    request 403 POST "$path" "{\"transaction\":\"$transaction\"}" "$session" ''
done
sha256sum --check --status "$tmp/pending"
# The correct ID alone cannot authorize a console or wider WebAdmin change.
cp "$journal" "$tmp/trial"
for foreign in '.console = true' '.candidate.services.ssh.port = 2222'; do
    jq "$foreign" "$tmp/trial" > "$journal"
    sha256sum "$draft" "$journal" > "$tmp/foreign"
    request 200 GET /api/config/status
    jq -e '.pending and .transaction == null' "$json" >/dev/null
    request 409 POST /api/config/confirm "{\"transaction\":\"$transaction\"}"
    request 409 POST /api/config/rollback "{\"transaction\":\"$transaction\"}"
    sha256sum --check --status "$tmp/foreign"
done
cp "$tmp/trial" "$journal"
request 200 POST /api/config/rollback "{\"transaction\":\"$transaction\"}"
test ! -e "$journal"
test ! -e "$draft"
jq -e '.system.hostname == "coyote"' "$running" >/dev/null
request 200 POST /api/config "$settings"
touch "$tmp/running/watchdog"
request 200 POST /api/config/apply '{}'
next=$(jq -er '.transaction' "$json")
request 409 POST /api/config/confirm "{\"transaction\":\"$transaction\"}"
request 200 POST /api/config/confirm "{\"transaction\":\"$next\"}"
test ! -e "$journal"
test ! -e "$draft"
cmp "$saved" "$running"
jq -e '.system.hostname == "new" and .services.ssh.port == 22' "$saved" >/dev/null
request 302 POST /logout '' "$session" '' application/x-www-form-urlencoded
grep -q 'Location: /dashboard' "$response"
request 302 POST /logout '' "$session" "$csrf" application/x-www-form-urlencoded
grep -q 'Location: /login' "$response"
request 401 GET /api/config
request 401 POST /api/config "$settings"
test ! -e "$draft"
echo 'PASS: draft isolation, guarded apply, transaction ID, rollback, confirmation and logout'
