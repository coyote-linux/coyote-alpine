<?php
/**
 * Integration tests for configuration apply process
 */

namespace Coyote\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigWriter;
use Coyote\System\PrivilegedExecutor;

class ConfigApplyTest extends TestCase
{
    private string $testConfigDir;
    private string $testRunningDir;

    protected function setUp(): void
    {
        $this->testConfigDir = sys_get_temp_dir() . '/coyote-config-test-' . getmypid();
        $this->testRunningDir = sys_get_temp_dir() . '/coyote-running-test-' . getmypid();

        mkdir($this->testConfigDir, 0755, true);
        mkdir($this->testRunningDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->testConfigDir);
        $this->removeDirectory($this->testRunningDir);
    }

    public function testConfigManagerCanLoadDefaults(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);

        $config = $manager->load();

        $this->assertNotNull($config);
        $this->assertEquals('coyote', $config->get('system.hostname'));
    }

    public function testConfigManagerCanSaveAndLoad(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);

        $config = $manager->load();
        $config->set('system.hostname', 'test-host');

        $this->assertTrue($manager->save());

        // Create new manager to load fresh
        $manager2 = new ConfigManager($this->testConfigDir, $this->testRunningDir);
        $config2 = $manager2->load();

        $this->assertEquals('test-host', $config2->get('system.hostname'));
    }

    public function testConfigBackupAndRestore(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);

        // Create initial config
        $config = $manager->load();
        $config->set('system.hostname', 'original');
        $this->assertTrue($manager->save());

        // Backup
        $this->assertTrue($manager->backup('test-backup'));

        // Modify
        $config->set('system.hostname', 'modified');
        $this->assertTrue($manager->save());

        // Restore preparation must never overwrite RAM or disk ahead of confirmation.
        $config->set('system.hostname', 'running');
        $this->assertTrue($manager->saveRunning());
        $candidate = $manager->loadBackup('test-backup');
        $this->assertSame('original', $candidate->get('system.hostname'));
        $this->assertSame('modified', $manager->readPersistent()->get('system.hostname'));
        $this->assertSame('running', $manager->loadRunning()->get('system.hostname'));
        $this->assertSame(0600, fileperms($this->testConfigDir . '/backups/test-backup.json') & 0777);
        $this->assertSame(0600, fileperms($this->testRunningDir . '/system.json') & 0777);
    }

    public function testCliUsesRunningStateAndRefusesUnconfirmedChanges(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);
        $config = $manager->load();
        $config->set('system.hostname', 'saved')->set('vpn.ipsec.tunnels', ['office' => [
            'remote_address' => '192.0.2.1', 'local_ts' => '10.0.1.0/24',
            'remote_ts' => '10.0.2.0/24', 'psk' => 'never-print-me',
        ]]);
        $this->assertTrue($manager->save());
        $config->set('system.hostname', 'active');
        $this->assertTrue($manager->saveRunning());
        $draft = $this->testRunningDir . '/working/system.json';
        (new ConfigWriter())->write($draft, ['system' => ['hostname' => 'draft']]);

        $saved = $this->testConfigDir . '/system.json';
        $running = $this->testRunningDir . '/system.json';
        $read = fn() => array_map('file_get_contents', [$saved, $running, $draft]);
        $before = $read();
        $shown = json_decode($this->cli('coyote-cli', ['config', 'show']), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('active', $shown['system']['hostname']);
        $this->assertSame('[REDACTED]', $shown['vpn']['ipsec']['tunnels']['office']['psk']);
        $this->cli('coyote-cli', ['config', 'validate']);
        $this->assertSame($before, $read());

        $pending = $this->testRunningDir . '/apply-state.json';
        file_put_contents($pending, '{}');
        $this->cli('coyote-cli', ['config', 'save'], 1);
        $this->cli('coyote-cli', ['config', 'load'], 1);
        $this->cli('save-config', [], 1);
        $this->assertSame($before, $read());
        unlink($pending);

        $this->cli('coyote-cli', ['config', 'save']);
        $this->assertSame('active', $manager->readPersistent()->get('system.hostname'));
        $this->assertSame($before[1], file_get_contents($running));
        $this->assertSame($before[2], file_get_contents($draft));
        $backups = $manager->listBackups();
        $this->assertCount(1, $backups);
        $this->assertSame('saved', $manager->loadBackup($backups[0]['name'])->get('system.hostname'));

        $manager->getRunningConfig()->set('system.hostname', 'updated');
        $this->assertTrue($manager->saveRunning());
        $this->cli('save-config', []);
        $this->assertSame('updated', $manager->readPersistent()->get('system.hostname'));
        $this->assertSame($before[2], file_get_contents($draft));

        file_put_contents($running, '{"system":{"hostname":"bad name"}}');
        $invalid = $read();
        $this->cli('coyote-cli', ['config', 'validate'], 1);
        $this->cli('save-config', [], 1);
        $this->assertSame($invalid, $read());
        unlink($running);
        $this->cli('coyote-cli', ['config', 'show'], 1);
        $this->cli('coyote-cli', ['config', 'save'], 1);
        $this->assertFileDoesNotExist($running);

        $this->cli('coyote-cli', ['config', 'load']);
        $this->assertSame('updated', $manager->loadRunning()->get('system.hostname'));
        $this->assertSame($before[2], file_get_contents($draft));
    }

    public function testFirstSaveAndInvalidReloadDoNotClobberRunningConfiguration(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);
        $manager->load();
        $this->cli('save-config', []);
        $this->assertSame($manager->getDefaults(), $manager->readPersistent()->toArray());

        $saved = $this->testConfigDir . '/system.json';
        $running = $this->testRunningDir . '/system.json';
        $before = file_get_contents($running);
        file_put_contents($saved, '{"system":{"hostname":"bad name"}}');
        $this->cli('coyote-cli', ['config', 'load'], 1);
        $this->assertSame($before, file_get_contents($running));

        $changed = $manager->getDefaults();
        $changed['users'] = [['username' => 'admin', 'password_hash' => 'rotated']];
        (new ConfigWriter())->write($saved, $changed);
        $this->cli('coyote-cli', ['config', 'save'], 1);
        $this->assertSame($changed, $manager->readPersistent()->toArray());
        $this->assertSame([], $manager->listBackups());
    }

    private function cli(string $name, array $args, int $expected = 0): string
    {
        $path = __DIR__ . '/../../rootfs/opt/coyote/bin/' . $name;
        $script = 'define("COYOTE_CONFIG_PATH", array_shift($argv));'
            . 'define("COYOTE_RUNNING_CONFIG", array_shift($argv)); require $argv[0];';
        $command = [PHP_BINARY, '-r', 'array_shift($argv);' . $script, '--',
            $this->testConfigDir, $this->testRunningDir, $path, ...$args];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->assertSame($expected, proc_close($process), $output);
        return $output;
    }

    public function testRestoreAndRecoveryKeepCredentialsAndRejectMalformedBackups(): void
    {
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir);
        $config = $manager->load();
        $config->set('system.hostname', 'old')->set('users', [['username' => 'admin', 'password_hash' => 'old']]);
        $this->assertTrue($manager->save());
        $this->assertTrue($manager->backup('pre-save-2026-01-01-160100'));
        $rootHash = '$6$salt$' . str_repeat('A', 86);
        $config->set('system.hostname', 'new')->set('users.0.password_hash', 'current')->set('system.root_password_hash', $rootHash);
        $this->assertTrue($manager->saveRunning());
        $this->assertTrue($manager->save());

        $candidate = $manager->loadBackup('pre-save-2026-01-01-160100');
        $this->assertSame('current', $candidate->get('users.0.password_hash'));
        $this->assertSame($rootHash, $candidate->get('system.root_password_hash'));
        $this->assertSame('old', $candidate->get('system.hostname'));
        $this->assertSame('new', $manager->readPersistent()->get('system.hostname'));

        $backup = $this->testConfigDir . '/backups/malformed.json';
        file_put_contents($backup, '{"system":{"hostname":"valid"},"network":{"interfaces":false}}');
        symlink($this->testConfigDir . '/system.json', $this->testConfigDir . '/backups/link.json');
        foreach (['malformed', 'link', '../system', '..', 'bad/name', "line\nbreak"] as $name) {
            try {
                $manager->loadBackup($name);
                $this->fail('Invalid restore accepted');
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->assertNotContains('link', array_column($manager->listBackups(), 'name'));
        $pending = $this->testConfigDir . '/.recovery-candidate.json';
        copy($backup, $pending);
        $this->cli('coyote-cli', ['config', 'recover'], 1);
        $this->assertFileDoesNotExist($pending);
        $this->assertFileExists($this->testConfigDir . '/.recovery-rejected.json');
        $this->assertSame('new', $manager->readPersistent()->get('system.hostname'));

        copy($this->testConfigDir . '/backups/pre-save-2026-01-01-160100.json', $pending);
        $this->cli('coyote-cli', ['config', 'recover']);
        $this->assertFileDoesNotExist($pending);
        $this->assertSame('old', $manager->readPersistent()->get('system.hostname'));
        $this->assertSame('current', $manager->readPersistent()->get('users.0.password_hash'));
        $this->assertSame($rootHash, $manager->readPersistent()->get('system.root_password_hash'));
        $this->assertSame('new', $manager->loadRunning()->get('system.hostname'));
        $this->assertFalse($manager->recover());

        copy($backup, $pending);
        mkdir($this->testConfigDir . '/ssl', 0700);
        touch($this->testConfigDir . '/ssl/acme.json');
        touch($this->testConfigDir . '/ssl/server.pem');
        $this->assertTrue($manager->factoryReset());
        $this->assertFileDoesNotExist($this->testConfigDir . '/ssl/acme.json');
        $this->assertFileExists($this->testConfigDir . '/ssl/server.pem');
        $this->assertFileDoesNotExist($pending);
        $this->assertSame($manager->getDefaults(), $manager->readPersistent()->toArray());
    }

    public function testRemountFailuresCannotProduceFalseSuccess(): void
    {
        $mounts = new class extends PrivilegedExecutor {
            public bool $writable = false;
            public bool $readOnly = true;
            public int $restorations = 0;
            public function mountConfigRw(): array { return ['success' => $this->writable]; }
            public function mountConfigRo(): array { $this->restorations++; return ['success' => $this->readOnly]; }
        };
        $manager = new ConfigManager($this->testConfigDir, $this->testRunningDir, $mounts);
        $config = $manager->load();
        $path = $this->testConfigDir . '/system.json';
        file_put_contents($path, '{"system":{"hostname":"preserved"}}');
        foreach (['save', 'factoryReset'] as $operation) {
            try {
                $manager->$operation();
                $this->fail('Read-only mount accepted a write');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('read-write', $e->getMessage());
                $this->assertSame('preserved', $manager->readPersistent()->get('system.hostname'));
            }
        }
        $mounts->writable = true;
        $config->set('system.invalid', "\xFF");
        try {
            $manager->save();
            $this->fail('Encoding failure ignored');
        } catch (\JsonException $e) {
            $this->assertSame(1, $mounts->restorations);
            $this->assertSame('preserved', $manager->readPersistent()->get('system.hostname'));
        }

        $mounts->readOnly = false;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('read-only');
        $manager->factoryReset();
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = scandir($dir);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
