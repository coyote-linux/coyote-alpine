<?php

namespace Coyote\Tests\Integration;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigWriter;
use Coyote\System\ConfigLock;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\SubsystemManager;
use Coyote\WebAdmin\Service\ApplyService;
use Coyote\WebAdmin\Service\ConfigService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../rootfs/opt/coyote/webadmin/src/Service/ConfigService.php';
require_once __DIR__ . '/../../rootfs/opt/coyote/webadmin/src/Service/ApplyService.php';

/** Real transaction files, no privileged commands and no changes to the host network. */
class ApplyTransactionTest extends TestCase
{
    private ConfigService $config;
    private ApplyService $service;
    private array $live;
    private array $created = [];
    private bool $failApply = false;
    private bool $failRecovery = false;
    private bool $failWrite = false;
    private const DIRS = [COYOTE_CONFIG_PATH, COYOTE_RUNNING_CONFIG, COYOTE_WORKING_CONFIG];

    protected function setUp(): void
    {
        foreach (self::DIRS as $dir) {
            self::assertTrue(mkdir($dir, 0700));
            $this->created[] = $dir;
        }
        $executor = $this->createStub(PrivilegedExecutor::class);
        foreach (['mountConfigRw', 'mountConfigRo'] as $method) {
            $executor->method($method)->willReturn(['success' => true]);
        }
        $executor->method('writeSystemConfig')->willReturnCallback(function ($path) {
            $saved = !$this->failWrite && copy($path, COYOTE_CONFIG_PATH . '/system.json');
            return ['success' => $saved, 'output' => $saved ? '' : 'disk full'];
        });
        $this->config = new ConfigService($executor);
        $this->live = $this->config->getDefaults();
        $this->config->setRunning($this->live);
        (new ConfigWriter())->write(COYOTE_CONFIG_PATH . '/system.json', $this->live);
        $manager = $this->createStub(SubsystemManager::class);
        $manager->method('getChangedSubsystems')->willReturn(['network']);
        $manager->method('applyChanges')->willReturnCallback(function ($to, $from, $recovering = false) {
            self::assertTrue(ConfigLock::pending(), 'Journal must exist before mutation');
            $this->live = $to;
            if ($recovering && $this->failRecovery) {
                throw new \RuntimeException('recovery unavailable');
            }
            return ['success' => $recovering || !$this->failApply, 'requiresCountdown' => true, 'message' => 'fixture'];
        });
        $this->service = new ApplyService($this->config, $manager);
        touch(COYOTE_RUNNING_CONFIG . '/watchdog');
        $this->config->saveWorkingConfig($this->config->getRunningConfig()->set('system.hostname', 'candidate'));
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $dir) {
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    private function interrupt(array $changes): void
    {
        $file = ConfigLock::stateFile();
        (new ConfigWriter())->write($file, array_replace((new ConfigLoader())->load($file), $changes));
        $this->service->recover();
    }

    private function assertRestored(): void
    {
        self::assertFalse(ConfigLock::pending());
        self::assertSame('coyote', $this->live['system']['hostname']);
        self::assertSame($this->live, $this->config->savedConfig());
        self::assertSame($this->live, $this->config->getRunningConfig()->toArray());
    }

    public function testStaleConsoleEditorCannotOverwriteNewerConfiguration(): void
    {
        $this->config->discardWorkingConfig();
        $candidate = $this->config->getRunningConfig();
        $original = $candidate->toArray();
        $original['system']['hostname'] = 'outdated';
        $result = $this->service->apply($candidate->set('services.dns.enabled', true), $original);
        self::assertFalse($result['success']);
        self::assertStringContainsString('changed while editing', $result['message']);
        $this->assertRestored();
    }

    public function testAbsentWatchdogAndInvalidCandidatesDoNotMutate(): void
    {
        unlink(COYOTE_RUNNING_CONFIG . '/watchdog');
        self::assertFalse($this->service->apply()['success']);
        touch(COYOTE_RUNNING_CONFIG . '/watchdog');
        $this->config->saveWorkingConfig($this->config->getWorkingConfig()->set('system.hostname', 'bad host'));
        self::assertFalse($this->service->apply()['success']);
        $this->assertRestored();
    }

    public function testConfirmUsesExactCandidateAndBlocksOtherWriters(): void
    {
        $id = $this->service->apply()['transaction'];
        self::assertFalse($this->config->discardWorkingConfig());
        self::assertFalse($this->config->saveWorkingConfig($this->config->getRunningConfig()));
        self::assertFalse($this->config->saveUserCredentials([]));
        self::assertFalse($this->service->confirm('stale')['success']);
        self::assertFalse($this->service->cancel('stale')['success']);
        self::assertTrue($this->service->confirm($id)['success']);
        self::assertFalse(ApplyService::rolledBackOnTimeout($id));
        self::assertSame('candidate', $this->live['system']['hostname']);
        self::assertSame($this->live, $this->config->savedConfig());
        self::assertSame($this->live, $this->config->getRunningConfig()->toArray());
        self::assertFalse($this->config->hasUncommittedChanges());
        self::assertFalse($this->service->confirm($id)['success']);
    }

    public function testChangedDraftIsNeverPromoted(): void
    {
        $id = $this->service->apply()['transaction'];
        (new ConfigWriter())->write(COYOTE_WORKING_CONFIG . '/system.json', $this->config->getDefaults());
        self::assertFalse($this->service->confirm($id)['success']);
        $this->assertRestored();
    }

    public function testExpiryAndInterruptedConsoleApply(): void
    {
        $id = $this->service->apply()['transaction'];
        $this->interrupt(['deadline' => 0]);
        $this->assertRestored();
        self::assertTrue(ApplyService::rolledBackOnTimeout($id));
        self::assertFalse(ApplyService::rolledBackOnTimeout('different'));
        self::assertFalse($this->config->hasUncommittedChanges());
        $console = $this->config->getRunningConfig()->set('system.hostname', 'console');
        self::assertTrue($this->service->apply($console)['success']);
        $this->interrupt(['phase' => 'applying']);
        $this->assertRestored();
    }

    public function testTimeoutNoticeRequiresSuccessfulRecoveryAndMatchesOnlyThatTrial(): void
    {
        $id = $this->service->apply()['transaction'];
        $this->failRecovery = true;
        $this->interrupt(['deadline' => 0]);
        self::assertTrue($this->service->getStatus()['recovering']);
        self::assertFalse(ApplyService::rolledBackOnTimeout($id));

        $this->failRecovery = false;
        $this->interrupt(['retry_at' => 0]);
        $this->assertRestored();
        self::assertTrue(ApplyService::rolledBackOnTimeout($id));

        $this->config->saveWorkingConfig($this->config->getRunningConfig()->set('system.hostname', 'next'));
        $next = $this->service->apply()['transaction'];
        self::assertTrue($this->service->cancel($next)['success']);
        self::assertFalse(ApplyService::rolledBackOnTimeout($next));
    }

    public function testPartialFailureAndFailedRecoveryRetry(): void
    {
        $this->failApply = $this->failRecovery = true;
        self::assertFalse($this->service->apply()['success']);
        self::assertTrue($this->service->getStatus()['recovering']);
        $this->failRecovery = false;
        $this->interrupt(['retry_at' => 0]);
        $this->assertRestored();
        self::assertTrue($this->config->hasUncommittedChanges());
    }

    public function testInterruptionAfterDiskRenameKeepsTheCommittedCandidate(): void
    {
        $this->service->apply();
        (new ConfigWriter())->write(COYOTE_CONFIG_PATH . '/system.json', $this->live);
        $this->interrupt(['phase' => 'saving']);
        self::assertSame('candidate', $this->live['system']['hostname']);
        self::assertSame($this->live, $this->config->getRunningConfig()->toArray());
        self::assertFalse(ConfigLock::pending());
        self::assertFalse($this->config->hasUncommittedChanges());
    }

    public function testFailedSaveRevertsLiveAndRunning(): void
    {
        $this->failWrite = true;
        $id = $this->service->apply()['transaction'];
        self::assertFalse($this->service->confirm($id)['success']);
        $this->assertRestored();
    }
}
