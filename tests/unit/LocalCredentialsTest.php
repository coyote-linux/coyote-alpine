<?php

namespace Coyote\Tests\Unit;

use Coyote\Config\ConfigManager;
use Coyote\System\LocalCredentials;
use Coyote\System\RootPasswordManager;
use PHPUnit\Framework\TestCase;

final class LocalCredentialsTest extends TestCase
{
    public function testNewDeviceGetsIndependentCredentialsWithoutChangingSettings(): void
    {
        $original = ['system' => ['hostname' => 'edge'], 'network' => ['interfaces' => []]];
        $admin = bin2hex(random_bytes(12));
        $root = bin2hex(random_bytes(12));
        $enrolled = LocalCredentials::enroll($original, false, static fn(string $account) =>
            $account === 'WebAdmin admin' ? $admin : $root);
        $adminHash = LocalCredentials::passwordHash($enrolled['users'], 'admin');
        $rootHash = $enrolled['system']['root_password_hash'];

        self::assertTrue(password_verify($admin, $adminHash));
        self::assertTrue(password_verify($root, $rootHash));
        self::assertFalse(password_verify($root, $adminHash));
        self::assertFalse(password_verify($admin, $rootHash));
        unset($enrolled['users'], $enrolled['system']['root_password_hash']);
        self::assertSame($original, $enrolled);
    }

    public function testRejectsReusingTheSamePasswordAtEnrollment(): void
    {
        $secret = bin2hex(random_bytes(12));
        $this->expectException(\InvalidArgumentException::class);
        LocalCredentials::enroll([], false, static fn() => $secret);
    }

    public function testHeadlessUpgradesKeepExistingAccessAndDoNotPrompt(): void
    {
        $password = bin2hex(random_bytes(12));
        $admin = ['users' => LocalCredentials::withAdminPassword([], $password)];
        $root = ['system' => ['root_password_hash' => RootPasswordManager::hashPassword($password)]];
        $noPrompt = static fn() => self::fail('A provisioned appliance should boot unattended.');
        foreach ([$admin, $root, $admin + $root] as $config) {
            self::assertSame($config, LocalCredentials::enroll($config, false, $noPrompt));
        }

        $admin['users'][0]['password_hash'] = substr_replace($admin['users'][0]['password_hash'], '2b', 1, 2);
        self::assertSame($admin, LocalCredentials::enroll($admin, false, $noPrompt));
        self::assertSame([], LocalCredentials::enroll([], true, $noPrompt));
    }

    public function testFactoryResetCannotLeaveOnlyAnUnreachableSshKey(): void
    {
        $defaults = (new ConfigManager())->getDefaults();
        $reset = LocalCredentials::enroll($defaults, true, static fn() => bin2hex(random_bytes(16)));
        self::assertNotNull(LocalCredentials::passwordHash($reset['users'], 'admin'));
        self::assertNotEmpty($reset['system']['root_password_hash']);

        $provisioned = $defaults;
        $provisioned['network']['interfaces'][] = ['name' => 'eth0', 'type' => 'dhcp'];
        $provisioned['services']['ssh']['allowed_hosts'] = ['192.0.2.1'];
        self::assertSame($provisioned, LocalCredentials::enroll($provisioned, true,
            static fn() => self::fail('A configured key-only appliance must boot unattended')));
    }

    public function testLegacyDefaultsDoNotQualifyAsProvisionedAccounts(): void
    {
        $legacy = LocalCredentials::LEGACY_PASSWORD;
        $config = [
            'users' => [['username' => 'admin', 'password_hash' => password_hash($legacy, PASSWORD_DEFAULT)]],
            'system' => ['root_password_hash' => RootPasswordManager::hashPassword($legacy)],
        ];
        $updated = LocalCredentials::enroll($config, false, static fn() => bin2hex(random_bytes(12)));
        self::assertFalse(password_verify($legacy, LocalCredentials::passwordHash($updated['users'], 'admin')));
        self::assertFalse(password_verify($legacy, $updated['system']['root_password_hash']));
    }

    public function testPasswordBoundsAndDuplicateAccounts(): void
    {
        foreach (['', 'short', str_repeat(' ', 12), str_repeat('a', 73), "invalid\0secret"] as $invalid) {
            try {
                LocalCredentials::validateNewPassword($invalid);
                self::fail('Invalid password was accepted.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        $users = LocalCredentials::withAdminPassword([], str_repeat('a', 72));
        self::assertNull(LocalCredentials::passwordHash([$users[0], $users[0]], 'admin'));
    }
}
