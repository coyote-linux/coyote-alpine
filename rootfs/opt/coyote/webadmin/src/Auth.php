<?php

namespace Coyote\WebAdmin;

use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigWriter;
use Coyote\Config\RunningConfig;
use Coyote\System\LocalCredentials;
use Coyote\System\RootPasswordManager;
use Coyote\WebAdmin\Service\ConfigService;

class Auth
{
    private const SESSION_KEY = 'coyote_user';
    private const ACTIVITY_KEY = 'coyote_last_activity';
    private const CREDENTIAL_KEY = 'coyote_credential';
    private const ROTATE_KEY = 'coyote_rotate_password';

    private const WINDOW = 60;
    private const MAX_ATTEMPTS = 5;
    private const MAX_SOURCES = 256;

    private int $timeout = 3600;
    private int $retryAfter = 0;

    public function __construct(
        private ConfigManager $configManager = new ConfigManager(),
        private string $attemptFile = '/run/coyote-auth/attempts.json'
    ) {
    }

    public function isBypassed(): bool
    {
        return defined('COYOTE_DEV_BUILD') && COYOTE_DEV_BUILD === true
            && defined('COYOTE_AUTH_BYPASS') && COYOTE_AUTH_BYPASS === true;
    }

    public function isAuthenticated(): bool
    {
        if ($this->isBypassed()) {
            return true;
        }

        if (session_status() !== PHP_SESSION_ACTIVE || !isset($_SESSION[self::SESSION_KEY])) {
            return false;
        }

        $username = $_SESSION[self::SESSION_KEY];
        $hash = is_string($username) ? $this->runningHash($this->loadRunning(), $username) : null;
        $credential = $_SESSION[self::CREDENTIAL_KEY] ?? null;
        $lastActivity = $_SESSION[self::ACTIVITY_KEY] ?? null;
        if ($hash === null || !is_string($credential) || !hash_equals($credential, hash('sha256', $hash))
            || !is_int($lastActivity) || time() - $lastActivity >= $this->timeout) {
            $this->logout();
            return false;
        }

        $_SESSION[self::ACTIVITY_KEY] = time();
        return true;
    }

    private function loadRunning(): ?RunningConfig
    {
        try {
            return $this->configManager->loadRunning();
        } catch (\RuntimeException | \TypeError $e) {
            error_log('WebAdmin cannot read the running authentication configuration');
            return null;
        }
    }

    private function runningHash(?RunningConfig $config, string $username): ?string
    {
        $users = $config?->get('users');
        if (!is_array($users)) {
            return null;
        }
        $admin = LocalCredentials::passwordHash($users, 'admin');
        if ($admin === null || $username === 'admin') {
            return $admin;
        }
        return LocalCredentials::passwordHash($users, $username);
    }

    public function login(string $username, string $password): bool
    {
        $config = $this->loadRunning();
        $hash = $this->runningHash($config, $username);
        if (!$this->verifyPassword($password, $hash)) {
            return false;
        }

        if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
            return false;
        }
        if (!session_regenerate_id(true)) {
            return false;
        }

        // Older releases set both accounts to the same secret. Require a
        // WebAdmin rotation on login without changing the local root account.
        $rootHash = $config->get(RootPasswordManager::CONFIG_PATH, '');
        $_SESSION = [
            self::SESSION_KEY => $username,
            self::ACTIVITY_KEY => time(),
            self::CREDENTIAL_KEY => hash('sha256', $hash),
            self::ROTATE_KEY => $username === 'admin' && is_string($rootHash)
                && $rootHash !== '' && password_verify($password, $rootHash),
        ];
        return true;
    }

    /**
     * Check the current secret against running state. The service rechecks the
     * users list under the configuration lock before committing the update.
     */
    public function changeAdminPassword(ConfigService $service, string $current, string $password): void
    {
        if ($this->getCurrentUser() !== 'admin') {
            throw new \DomainException('Administrator access required');
        }
        LocalCredentials::validateNewPassword($password);
        $running = $service->getRunningConfig();
        $users = $running->get('users', []);
        $hash = LocalCredentials::passwordHash($users, 'admin');
        if (!$this->verifyPassword($current, $hash)) {
            throw new \InvalidArgumentException($this->retryAfter > 0
                ? 'Too many attempts. Try again in a minute.'
                : 'Current password is incorrect');
        }

        $rootHash = $running->get(RootPasswordManager::CONFIG_PATH, '');
        if (password_verify($password, $hash) || ($rootHash !== '' && password_verify($password, $rootHash))) {
            throw new \InvalidArgumentException('Choose a new password distinct from both existing passwords.');
        }

        if (!$service->saveUserCredentials(LocalCredentials::withAdminPassword($users, $password), $users)) {
            throw new \RuntimeException($service->getLastError() ?: 'Failed to save password');
        }
        $this->logout();
    }

    /** Password changes and login share the same guessing limit. */
    private function verifyPassword(string $password, ?string $hash): bool
    {
        return $this->reserveAttempt() && $hash !== null && $password !== ''
            && $password !== LocalCredentials::LEGACY_PASSWORD && !str_contains($password, "\0")
            && password_verify($password, $hash);
    }

    /**
     * Reserve before verifying, so parallel requests and new sessions cannot
     * evade the limit. The source comes from lighttpd, never forwarded headers.
     * A separate lock protects atomic replacement of the bounded tmpfs file.
     */
    private function reserveAttempt(): bool
    {
        $this->retryAfter = self::WINDOW;
        $lock = fopen($this->attemptFile . '.lock', 'ce');
        if (!$lock) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return false;
            }
            $now = intdiv(hrtime(true), 1000000000);
            $source = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            clearstatcache(true, $this->attemptFile);
            $attempts = is_file($this->attemptFile)
                ? json_decode((string)file_get_contents($this->attemptFile), true)
                : [];
            if (!is_array($attempts)) {
                return false;
            }
            foreach ($attempts as $key => $entry) {
                if ($entry['until'] <= $now || $entry['until'] > $now + self::WINDOW) {
                    unset($attempts[$key]);
                }
            }

            if (!isset($attempts[$source]) && count($attempts) >= self::MAX_SOURCES) {
                return false;
            }
            $attempts[$source] ??= ['until' => $now + self::WINDOW, 'count' => 0];
            if ($attempts[$source]['count'] >= self::MAX_ATTEMPTS) {
                $this->retryAfter = $attempts[$source]['until'] - $now;
                return false;
            }
            $attempts[$source]['count']++;
            (new ConfigWriter())->write($this->attemptFile, $attempts);
            $this->retryAfter = 0;
            return true;
        } catch (\RuntimeException | \JsonException $e) {
            error_log('Cannot store WebAdmin login limits');
            return false;
        } finally {
            fclose($lock);
        }
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    public function logout(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 3600,
                    'path' => $params['path'] ?? '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool)($params['secure'] ?? true),
                    'httponly' => (bool)($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Strict',
                ]
            );
            session_unset();
            session_destroy();
        }
    }

    public function getCurrentUser(): ?string
    {
        if ($this->isBypassed()) {
            return 'admin';
        }
        return $this->isAuthenticated() ? $_SESSION[self::SESSION_KEY] : null;
    }

    public function setTimeout(int $seconds): void
    {
        $this->timeout = $seconds;
    }

    public function needsPasswordChange(): bool
    {
        return ($_SESSION[self::ROTATE_KEY] ?? false) === true;
    }
}
