<?php

namespace Coyote\System;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigValidator;
use Coyote\Config\ConfigWriter;

/** Root-only paths for first boot and recovery from the console menu. */
final class ConsoleCredentials
{
    private const PERSISTENT = '/mnt/config/system.json';
    private const RUNNING = '/tmp/running-config/system.json';

    private static function requireStorage(): void
    {
        if (posix_geteuid() !== 0 || !str_contains((string)file_get_contents('/proc/mounts'), ' /mnt/config ')) {
            throw new \RuntimeException('Credential setup requires root and a mounted configuration partition.');
        }
    }

    public static function firstBoot(): void
    {
        self::requireStorage();
        $loader = new ConfigLoader();
        $current = $loader->load(is_file(self::PERSISTENT) ? self::PERSISTENT : '/opt/coyote/defaults/system.json');
        $updated = LocalCredentials::enroll($current, self::hasAuthorizedKey(), static function (
            string $account,
            ?string $otherPassword = null
        ): string {
            return self::prompt($account, true, $otherPassword);
        });

        if ($updated !== $current || !is_file(self::PERSISTENT)) {
            self::persist($updated);
        }
        // Also restore local recovery access if a later boot service fails.
        $rootHash = $updated['system']['root_password_hash'] ?? '';
        $ready = $rootHash === ''
            ? RootPasswordManager::lockPassword()
            : RootPasswordManager::applyHashToShadow($rootHash);
        if (!$ready) {
            throw new \RuntimeException('Failed to configure the local root account.');
        }
    }

    private static function hasAuthorizedKey(): bool
    {
        foreach (['/mnt/config/root/.ssh/authorized_keys', '/mnt/config/dropbear/authorized_keys'] as $path) {
            if (!is_file($path)) {
                continue;
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $line = trim($line);
                if (!str_starts_with($line, '#')
                    && preg_match('~(?:^|\s)(?:ssh-(?:rsa|ed25519)|ecdsa-sha2-nistp\d+) [A-Za-z0-9+/]{32,}~', $line)) {
                    return true;
                }
            }
        }
        return false;
    }

    public static function prompt(string $account, bool $firstBoot = false, ?string $otherPassword = null): string
    {
        // OpenRC's standard input may be /dev/null. Never read a first-boot
        // password from a caller-provided pipe or command line.
        foreach ($firstBoot ? ['/dev/console', '/dev/tty1'] : ['/dev/tty'] as $device) {
            $tty = @fopen($device, 'r+');
            if (!$tty || !stream_isatty($tty) || !self::setEcho($tty, false)) {
                continue;
            }
            try {
                fwrite($tty, "\nChoose a separate $account password (12–72 bytes).\n");
                while (true) {
                    fwrite($tty, "New $account password: ");
                    $password = fgets($tty);
                    if ($password === false) {
                        break;
                    }
                    $password = rtrim($password, "\r\n");
                    fwrite($tty, "\nConfirm $account password: ");
                    $confirm = fgets($tty);
                    if ($confirm === false) {
                        break;
                    }
                    fwrite($tty, "\n");

                    if ($password !== rtrim($confirm, "\r\n")) {
                        fwrite($tty, "Passwords do not match.\n");
                        continue;
                    }
                    if ($password === $otherPassword) {
                        fwrite($tty, "Use different passwords for WebAdmin and root.\n");
                        continue;
                    }
                    try {
                        LocalCredentials::validateNewPassword($password);
                        return $password;
                    } catch (\InvalidArgumentException $e) {
                        fwrite($tty, $e->getMessage() . "\n");
                    }
                }
            } finally {
                self::setEcho($tty, true);
                fclose($tty);
            }
        }
        throw new \RuntimeException('Cannot read a password from the local terminal.');
    }

    private static function setEcho($tty, bool $enabled): bool
    {
        $process = proc_open(['/bin/stty', $enabled ? 'echo' : '-echo'], [$tty, $tty, $tty], $pipes);
        return $process && proc_close($process) === 0;
    }

    /** An authenticated root operator can reset either account independently. */
    public static function resetPassword(string $account, string $password): void
    {
        self::requireStorage();
        LocalCredentials::validateNewPassword($password);
        ConfigLock::run(static function () use ($account, $password): void {
            if (ConfigLock::pending() || file_exists('/tmp/working-config/system.json')) {
                throw new \RuntimeException('Resolve pending configuration changes before resetting a password.');
            }

            $loader = new ConfigLoader();
            $persistent = $loader->load(self::PERSISTENT);
            $running = $loader->load(self::RUNNING);
            $users = $persistent['users'] ?? [];
            $root = $persistent['system']['root_password_hash'] ?? '';
            if ($users !== ($running['users'] ?? []) || $root !== ($running['system']['root_password_hash'] ?? '')) {
                throw new \RuntimeException('Running and saved credentials differ. Resolve this before resetting a password.');
            }

            $updated = $persistent;
            $active = $running;
            if ($account === 'admin') {
                if ($root !== '' && password_verify($password, $root)) {
                    throw new \InvalidArgumentException('Choose a password different from local root.');
                }
                $active['users'] = $updated['users'] = LocalCredentials::withAdminPassword($users, $password);
            } elseif ($account === 'root') {
                $admin = LocalCredentials::passwordHash($users, 'admin');
                if ($admin !== null && password_verify($password, $admin)) {
                    throw new \InvalidArgumentException('Choose a password different from WebAdmin.');
                }
                $rootHash = RootPasswordManager::hashPassword($password);
                $active['system']['root_password_hash'] = $updated['system']['root_password_hash'] = $rootHash;
            } else {
                throw new \InvalidArgumentException('Unknown account.');
            }

            $writer = new ConfigWriter();
            self::persist($updated);
            try {
                $writer->write(self::RUNNING, $active);
                if ($account === 'root' && !RootPasswordManager::applyHashToShadow($rootHash)) {
                    throw new \RuntimeException('Failed to activate the local root password.');
                }
            } catch (\Throwable $e) {
                self::persist($persistent);
                $writer->write(self::RUNNING, $running);
                throw $e;
            }
        });
    }

    private static function persist(array $config): void
    {
        $errors = (new ConfigValidator())->validate($config);
        if ($errors) {
            throw new \RuntimeException('Cannot save credentials. ' . implode('. ', $errors));
        }

        exec('/sbin/mount -o remount,rw,nodev,nosuid,noexec none /mnt/config', $output, $status);
        if ($status !== 0) {
            throw new \RuntimeException('Cannot make the configuration partition writable.');
        }
        try {
            (new ConfigWriter())->write(self::PERSISTENT, $config);
        } finally {
            exec('/sbin/mount -o remount,ro,nodev,nosuid,noexec none /mnt/config', $output, $status);
            if ($status !== 0) {
                throw new \RuntimeException('Check the saved credentials. Could not restore the read-only configuration mount.');
            }
        }
    }
}
