<?php
/**
 * Standalone CLI integration test. Uses real PHP sessions and all three
 * configuration copies in a private directory. No live helper or mounts.
 */
use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigWriter;
use Coyote\System\LocalCredentials;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\RootPasswordManager;
use Coyote\WebAdmin\Auth;
use Coyote\WebAdmin\Service\ConfigService;

require_once __DIR__ . '/../rootfs/opt/coyote/lib/autoload.php';
require_once __DIR__ . '/../rootfs/opt/coyote/webadmin/src/Auth.php';
require_once __DIR__ . '/../rootfs/opt/coyote/webadmin/src/Service/ConfigService.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$base = sys_get_temp_dir() . '/coyote-auth-' . bin2hex(random_bytes(8));
foreach ([$base, "$base/saved", "$base/running", "$base/working", "$base/sessions"] as $dir) {
    check(mkdir($dir, 0700), 'Cannot create temporary directory');
}
define('COYOTE_CONFIG_PATH', "$base/saved");
define('COYOTE_RUNNING_CONFIG', "$base/running");
define('COYOTE_WORKING_CONFIG', "$base/working");
define('COYOTE_DEV_BUILD', false);
define('COYOTE_AUTH_BYPASS', true); // Must be ignored by release builds.
session_save_path("$base/sessions");
ini_set('session.use_strict_mode', '1');
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$file = "$base/attempts.json";
$auth = new Auth(new ConfigManager(), $file);
$executor = new class extends PrivilegedExecutor {
    public bool $writable = true;
    public function mountConfigRw(): array { return ['success' => $this->writable]; }
    public function mountConfigRo(): array { return ['success' => true]; }
    public function writeSystemConfig(string $sourcePath, bool $credentialsOnly = false): array
    {
        check($credentialsOnly, 'Attempted to persist an entire candidate');
        return ['success' => copy($sourcePath, COYOTE_CONFIG_PATH . '/system.json')];
    }
};
$service = new ConfigService($executor);
$writer = new ConfigWriter();
$current = bin2hex(random_bytes(12));
$replacement = bin2hex(random_bytes(12));
$root = bin2hex(random_bytes(12));

try {
    check(!$auth->isBypassed() && !$auth->isAuthenticated(), 'Release bypass enabled');
    $saved = [
        'system' => ['hostname' => 'saved', 'root_password_hash' => RootPasswordManager::hashPassword($root)],
        'users' => LocalCredentials::withAdminPassword([], $current),
    ];
    $saved['users'][0]['label'] = 'operator';
    $saved['users'][] = ['username' => 'other', 'password_hash' => password_hash($root, PASSWORD_DEFAULT)];
    $writer->write("$base/saved/system.json", $saved);
    check(!$auth->login('admin', $current), 'Missing running file fell back to disk');
    check(!file_exists("$base/running/system.json"), 'Login created a running file');
    $service->setRunning(['system' => ['hostname' => 'empty'], 'users' => []]);
    check(!$auth->login('admin', LocalCredentials::LEGACY_PASSWORD), 'Empty-user fallback still active');
    $running = $saved;
    $running['system']['hostname'] = 'running';
    $service->setRunning($running);
    $draft = $running;
    $draft['system']['hostname'] = 'draft';
    $draft['users'] = LocalCredentials::withAdminPassword($running['users'], $replacement);
    $writer->write("$base/working/system.json", $draft);

    $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
    session_start();
    $originalId = session_id();
    check($auth->login('admin', $current) && session_id() !== $originalId, 'Login failed to rotate session ID');
    check(!$auth->needsPasswordChange(), 'Independent admin must not need forced rotation');
    $firstSessionId = session_id();
    session_write_close();
    session_id('');
    check($auth->login('admin', $current) && $auth->isAuthenticated(), 'Second login failed');
    check($service->getRunningConfig()->toArray() === $running, 'Authentication reloaded saved state');

    foreach ([['', $replacement], [$replacement, $current], [$current, $root]] as [$old, $new]) {
        try {
            $auth->changeAdminPassword($service, $old, $new);
            throw new RuntimeException('Accepted missing or draft credentials or reused root password');
        } catch (InvalidArgumentException $e) {
            check($service->savedConfig() === $saved, 'Rejected change persisted data');
        }
    }

    $_SERVER['REMOTE_ADDR'] = '192.0.2.3';
    $executor->writable = false;
    try {
        $auth->changeAdminPassword($service, $current, $replacement);
        throw new LogicException('Save failure ignored');
    } catch (RuntimeException $e) {
        check($auth->isAuthenticated(), 'Failed save logged user out');
        check($service->getRunningConfig()->toArray() === $running, 'Failed save replaced running credentials');
    }
    $executor->writable = true;
    $auth->changeAdminPassword($service, $current, $replacement);
    check(!$auth->isAuthenticated(), 'Changing session was not logged out');
    session_id($firstSessionId);
    session_start();
    check(!$auth->isAuthenticated(), 'Another session survived rotation');
    $hash = $service->savedConfig()['users'][0]['password_hash'];
    check(password_verify($replacement, $hash) && !password_verify($current, $hash), 'Wrong new hash');
    foreach (['saved' => $saved, 'running' => $running, 'working' => $draft] as $copy => $expected) {
        $expected['users'][0]['password_hash'] = $hash;
        $actual = json_decode(file_get_contents("$base/$copy/system.json"), true);
        check($actual === $expected, "Rotation changed unrelated $copy fields");
    }
    check(!$service->saveUserCredentials($saved['users'], $saved['users']), 'Stale update accepted');

    check(!$auth->login('admin', $current) && $auth->login('admin', $replacement), 'Rotated login failed');
    $_SESSION['coyote_last_activity'] -= 3601;
    check(!$auth->isAuthenticated(), 'Expired session accepted');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.4';
    $legacy = $running;
    $legacy['system']['root_password_hash'] = RootPasswordManager::hashPassword($current);
    $service->setRunning($legacy);
    check($auth->login('admin', $current) && $auth->needsPasswordChange(), 'Legacy password reuse undetected');
    $auth->logout();
    check(!$auth->isAuthenticated(), 'Logout left an active session');
    check($auth->login('other', $root), 'Existing user cannot log in');
    try {
        $auth->changeAdminPassword($service, $current, $replacement);
        throw new RuntimeException('Non-admin changed WebAdmin credentials');
    } catch (DomainException $e) {
        $auth->logout();
    }

    $_SERVER['REMOTE_ADDR'] = '192.0.2.5';
    for ($i = 0; $i < 5; $i++) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = "198.51.100.$i";
        check(!$auth->login("unknown$i", $current) && !$auth->getRetryAfter(), 'Unexpected throttle');
    }
    $auth = new Auth(new ConfigManager(), $file);
    check(!$auth->login('admin', $current) && $auth->getRetryAfter() > 0 && $auth->getRetryAfter() <= 60,
        'Source limit did not survive a new request');
    $state = json_decode(file_get_contents($file), true);
    $state['192.0.2.5']['until'] = 0;
    file_put_contents($file, json_encode($state));
    check($auth->login('admin', $current), 'Rate limit never expired');
    $auth->logout();
    for ($i = 0; $i < 260; $i++) {
        $_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex($i);
        $auth->login('unknown', $current);
    }
    check(count(json_decode(file_get_contents($file), true)) <= 256, 'Unbounded rate limit state');
    echo "PASS login, expiry, logout, password rotation, draft isolation, throttling and legacy access\n";
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    foreach (glob("$base/*") as $path) {
        if (is_dir($path)) {
            foreach (glob("$path/*") as $entry) {
                unlink($entry);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($base);
}
