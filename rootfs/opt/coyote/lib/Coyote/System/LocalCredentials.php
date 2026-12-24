<?php

namespace Coyote\System;

use Coyote\Config\ConfigManager;

/**
 * Credential checks shared by first boot, the root console and WebAdmin.
 */
final class LocalCredentials
{
    // Reject credentials left by the old shared-password images, even if hashed.
    public const LEGACY_PASSWORD = 'coyote';

    public static function validateNewPassword(string $password): void
    {
        // PHP's bcrypt implementation only uses the first 72 bytes.
        if (strlen($password) < 12 || strlen($password) > 72 || trim($password) === ''
            || preg_match('/[\x00-\x1f\x7f]/', $password)) {
            throw new \InvalidArgumentException('Use 12–72 bytes without control characters.');
        }
    }

    public static function passwordHash(array $users, string $username): ?string
    {
        $hash = null;
        foreach ($users as $user) {
            if (($user['username'] ?? null) !== $username) {
                continue;
            }

            $value = $user['password_hash'] ?? null;
            // password_get_info() only identifies PHP's own bcrypt prefix.
            // Imported bcrypt hashes may use $2a$ or $2b$ instead.
            if ($hash !== null || !is_string($value)
                || (!password_get_info($value)['algo'] && !RootPasswordManager::isValidHash($value)
                    && !preg_match('~^\$2[ab]\$\d\d\$[A-Za-z0-9./]{53}$~D', $value))) {
                return null; // Duplicate or unusable credentials.
            }
            $hash = $value;
        }

        return $hash;
    }

    public static function withAdminPassword(array $users, string $password): array
    {
        self::validateNewPassword($password);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $found = false;
        foreach ($users as $index => $user) {
            if (($user['username'] ?? null) !== 'admin') {
                continue;
            }
            if ($found) {
                throw new \RuntimeException('Duplicate admin entries in configuration');
            }
            $users[$index]['password_hash'] = $hash;
            $found = true;
        }

        if (!$found) {
            $users[] = ['username' => 'admin', 'password_hash' => $hash];
        }
        return $users;
    }

    /**
     * Preserve provisioned machines, including headless systems with only one
     * login method. Never invent a password for an absent account.
     */
    public static function enroll(array $config, bool $hasSshKey, callable $prompt): array
    {
        $users = $config['users'] ?? [];
        $admin = self::passwordHash($users, 'admin');
        $root = $config['system']['root_password_hash'] ?? '';
        if ($root !== '' && (!is_string($root) || !RootPasswordManager::isValidHash($root))) {
            throw new \RuntimeException('Invalid saved root password hash. Check the local configuration.');
        }
        if ($root !== '' && password_verify(self::LEGACY_PASSWORD, $root)) {
            unset($config['system']['root_password_hash']);
            $root = '';
        }

        // Both reset paths restore the packaged defaults but retain SSH keys.
        // There are no configured interfaces or permitted SSH sources at that
        // point. Require local enrollment before the operator sets up access.
        if ($root !== '' || ($admin !== null && !password_verify(self::LEGACY_PASSWORD, $admin))
            || ($hasSshKey && $config !== (new ConfigManager())->getDefaults())) {
            return $config;
        }

        $password = $prompt('WebAdmin admin');
        $config['users'] = self::withAdminPassword($users, $password);
        $rootPassword = $prompt('local root', $password);
        self::validateNewPassword($rootPassword);
        if ($rootPassword === $password) {
            throw new \InvalidArgumentException('Choose a separate local root password.');
        }
        $config['system']['root_password_hash'] = RootPasswordManager::hashPassword($rootPassword);

        return $config;
    }
}
