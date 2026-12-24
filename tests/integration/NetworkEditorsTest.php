<?php

namespace Coyote\Tests\Integration;

use Coyote\Firewall\NftNatService;
use Coyote\System\Subsystem\NetworkSubsystem;
use Coyote\WebAdmin\Controller\NatController;
use Coyote\WebAdmin\Controller\NetworkController;
use Coyote\WebAdmin\Controller\ServiceAccessController;
use Coyote\WebAdmin\Service\ConfigService;
use PHPUnit\Framework\TestCase;

if (!defined('COYOTE_WEBADMIN_ROOT')) {
    define('COYOTE_WEBADMIN_ROOT', __DIR__ . '/../../rootfs/opt/coyote/webadmin');
}
foreach (['Service/ConfigService', 'Service/ApplyService', 'Controller/BaseController',
    'Controller/NetworkController', 'Controller/NatController', 'Controller/ServiceAccessController'] as $source) {
    require_once COYOTE_WEBADMIN_ROOT . "/src/{$source}.php";
}

/** Exercise the actual form handlers against private running and draft files. */
class NetworkEditorsTest extends TestCase
{
    private ConfigService $service;
    private array $dirs = [];

    protected function setUp(): void
    {
        foreach ([COYOTE_RUNNING_CONFIG, COYOTE_WORKING_CONFIG] as $dir) {
            self::assertTrue(mkdir($dir, 0700));
            $this->dirs[] = $dir;
        }
        $this->service = new ConfigService();
        $this->service->setRunning(['system' => ['hostname' => 'test'], 'network' => [
            'interfaces' => [['name' => 'eth0', 'type' => 'static', 'address' => '192.0.2.1/24']],
            'routes' => [['destination' => 'default', 'gateway' => '192.0.2.254', 'interface' => 'eth0']],
        ]]);
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testResaveInstallerGatewayAndDeleteLastOfEachFamily(): void
    {
        $editor = new class extends NetworkController {
            public array $form = [];
            public string $html = '';
            public string $status = '';
            protected function getPostData(): array { return $this->form; }
            protected function redirect(string $url): void {}
            protected function flash(string $type, string $message): void { $this->status = $type; }
            protected function render(string $template, array $data = []): void {
                extract($data);
                ob_start();
                include COYOTE_WEBADMIN_ROOT . "/templates/{$template}.php";
                $this->html = ob_get_clean();
            }
        };
        $editor->routes();
        self::assertStringContainsString('value="default"', $editor->html);
        self::assertStringContainsString('name="delete[0]"', $editor->html);
        self::assertStringNotContainsString(' required', $editor->html);
        $editor->form = [
            'destination' => ['default', '', '', ''], 'gateway' => ['192.0.2.254', '', '', ''],
            'device' => ['eth0', '', '', ''], 'metric' => ['', '', '', ''], 'row_count' => '4',
        ];
        $editor->saveRoutes();
        self::assertSame('success', $editor->status);
        $routes = fn() => $this->service->getWorkingConfig()->get('network.routes');
        self::assertSame('192.0.2.254', $routes()[0]['gateway']);
        self::assertFalse($this->service->hasUncommittedChanges());
        $editor->form['destination'][1] = 'default';
        $editor->form['gateway'][1] = '2001:db8::1';
        $editor->form['metric'][1] = '300';
        $editor->saveRoutes();
        self::assertSame('ipv6', $routes()[1]['family']);
        self::assertSame(300, $routes()[1]['metric']);
        $editor->form['destination'][1] = '2001:db8:2::/64';
        $editor->form['metric'][1] = '90';
        $editor->form['delete'][0] = '1';
        $editor->saveRoutes();
        self::assertCount(1, $routes());
        self::assertSame(90, $routes()[0]['metric']);
        self::assertSame('2001:db8:2::/64', $routes()[0]['destination']);
        $editor->form = [
            'destination' => ['2001:db8:2::/64', '', '', ''], 'gateway' => ['2001:db8::1', '', '', ''],
            'device' => ['', '', '', ''], 'metric' => ['90', '', '', ''], 'row_count' => '4',
            'delete' => ['1'],
        ];
        array_pop($editor->form['device']);
        $editor->saveRoutes();
        self::assertSame('error', $editor->status);
        self::assertCount(1, $routes());
        $editor->form['device'][] = '';
        $editor->saveRoutes();
        self::assertSame([], $routes());
        self::assertCount(1, $this->service->getRunningConfig()->get('network.routes'));
    }

    public function testRouteValidation(): void
    {
        self::assertSame('ipv6', NetworkSubsystem::parseRoute('::/0', '', 'eth0', '0')['family']);
        foreach ([
            ['default', '', '', ''], ['::/0', '192.0.2.1', '', ''], ['0.0.0.0/0', '::1', '', ''],
            ['default', '192.0.2.1', 'bad name', ''], ['default', '::1', '', '1e3'],
            ['192.0.2.1/33', '', 'eth0', ''], ['::/129', '', 'eth0', ''],
        ] as $fields) {
            try {
                NetworkSubsystem::parseRoute(...$fields);
                self::fail('Invalid route accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testForwardFormAndRulesPreserveRestrictionsForBothProtocols(): void
    {
        $editor = new class extends NatController {
            public array $form = [];
            public string $status = '';
            protected function getPostData(): array { return $this->form; }
            protected function redirect(string $url): void {}
            protected function flash(string $type, string $message): void { $this->status = $type; }
        };
        $editor->form = [
            'enabled' => '1', 'protocol' => 'both', 'interface' => '@wan',
            'external_port' => '8022', 'internal_port' => '22', 'internal_ip' => '192.0.2.2',
            'source' => '198.51.100.1, 203.0.113.0/24',
        ];
        $editor->saveForward();
        self::assertSame('success', $editor->status);
        $firewall = $this->service->getWorkingConfig()->get('firewall');
        $nat = (new NftNatService())->loadConfig($firewall, ['interfaces' => [
            ['name' => 'eth0', 'role' => 'wan'], ['name' => 'eth1', 'role' => 'wan'],
        ]]);
        foreach (['tcp', 'udp'] as $idx => $protocol) {
            $dnat = $nat->getPortForwardRules()[$idx];
            $filter = $nat->getForwardAclRules()[$idx];
            foreach ([$dnat, $filter] as $rule) {
                self::assertStringContainsString('iifname { "eth0", "eth1" }', $rule);
                self::assertStringContainsString('ip saddr { 198.51.100.1, 203.0.113.0/24 }', $rule);
            }
            self::assertStringContainsString("{$protocol} dport 8022 dnat ip to 192.0.2.2:22", $dnat);
            self::assertStringContainsString("ct status dnat {$protocol} dport 22 ct original proto-dst 8022", $filter);
        }
        foreach (['internal_ip' => '::1', 'source' => '::1/64', 'external_port' => '80.2',
            'comment' => 'bad"comment', 'interface' => 'bad name'] as $key => $value) {
            self::assertNotEmpty($nat->validatePortForward([$key => $value] + $firewall['port_forwards'][0]));
        }
        $editor->deleteForward(['id' => '0']);
        $nat->loadConfig($this->service->getWorkingConfig()->get('firewall'));
        self::assertSame([], $nat->getForwardAclRules());
        self::assertSame([], $nat->getPortForwardRules());
    }

    public function testDnsTrustAndResolversAreExplicitDraftSettings(): void
    {
        $base = $this->service->getRunningConfig();
        $base->set('network.interfaces.0.vlans', [20]);
        $base->set('network.interfaces.1', ['name' => 'eth1', 'type' => 'disabled']);
        $base->set('services.dns', ['enabled' => true, 'allow_all' => true, 'forwarders' => []]);
        $this->service->setRunning($base->toArray());
        $editor = new ServiceEditor();
        $editor->dns();
        self::assertStringContainsString('value="eth0.20"', $editor->html);
        self::assertStringNotContainsString('value="eth1"', $editor->html);
        self::assertStringContainsString('allows all interfaces', $editor->html);
        $valid = ['enabled' => '1', 'interfaces' => ['eth0', 'eth0.20'],
            'forwarders' => "192.0.2.2, 2001:db8::2\r\n192.0.2.2", 'revision' => $editor->revision];
        foreach ([['enabled' => 'yes'], ['interfaces' => []], ['interfaces' => 'eth0'], ['interfaces' => [['eth0']]],
            ['interfaces' => ['eth1']], ['interfaces' => ['eth0.42']], ['forwarders' => []],
            ['forwarders' => "192.0.2.2\nport=53"], ['revision' => null]] as $invalid) {
            $editor->form = $invalid + $valid;
            $editor->saveDns();
            self::assertSame('error', $editor->status);
            self::assertFalse($this->service->hasUncommittedChanges());
        }
        $editor->form = $valid;
        $editor->saveDns();
        self::assertSame('success', $editor->status);
        $draft = $this->service->getWorkingConfig();
        self::assertSame(['192.0.2.2', '2001:db8::2'], $draft->get('services.dns.forwarders'));
        self::assertSame(['eth0', 'eth0.20'], $draft->get('services.dns.interfaces'));
        self::assertFalse($draft->get('services.dns.allow_all'));
        $editor->dns();
        $editor->form = ['enabled' => '0', 'forwarders' => '', 'revision' => $editor->revision];
        $editor->saveDns();
        self::assertSame('success', $editor->status);
        $draft = $this->service->getWorkingConfig();
        self::assertSame([], $draft->get('services.dns.forwarders'));
        self::assertFalse($draft->get('services.dns.enabled'));
        self::assertSame($base->toArray(), $this->service->getRunningConfig()->toArray());
    }

    public function testRouterGrantsPreserveOtherRulesAndRejectStaleUpdates(): void
    {
        $other = [['chain' => 'forward', 'action' => 'drop'], ['chain' => 'input', 'action' => 'drop']];
        $base = $this->service->getRunningConfig()->set('firewall.rules', $other)->set('services.ssh.port', 2222);
        $this->service->setRunning($base->toArray());
        $editor = new ServiceEditor();
        $editor->grants();
        $valid = ['operation' => 'add', 'interface' => 'eth0', 'source' => '198.51.100.0/24',
            'destination' => '192.0.2.1', 'protocol' => 'tcp', 'destination_port' => '8888', 'revision' => $editor->revision];
        foreach ([['source' => 'any'], ['source' => '::1'], ['source' => '192.0.2.0/33'], ['source' => []],
            ['destination' => 'any'], ['interface' => 'eth2'], ['protocol' => 'all'], ['destination_port' => 0],
            ['destination_port' => '22-80'], ['destination_port' => '65536'], ['destination_port' => 2222],
            ['destination_port' => '443'], ['destination_port' => 53], ['protocol' => 'udp', 'destination_port' => 67],
            ['operation' => 'delete', 'index' => '1'], ['operation' => 'edit', 'index' => '0']] as $invalid) {
            $editor->form = $invalid + $valid;
            $editor->saveGrant();
            self::assertSame('error', $editor->status);
            self::assertFalse($this->service->hasUncommittedChanges());
        }
        $editor->form = ['chain' => 'forward', 'action' => 'drop', 'source_list' => 'extra'] + $valid;
        $editor->saveGrant();
        self::assertSame('success', $editor->status);
        $draft = $this->service->getWorkingConfig();
        $rule = $draft->get('firewall.rules.2');
        self::assertSame('input', $rule['chain']);
        self::assertSame('accept', $rule['action']);
        self::assertArrayNotHasKey('source_list', $rule);
        self::assertSame(8888, $rule['destination_port']);
        $editor->grants(['index' => '2']);
        self::assertStringContainsString('value="198.51.100.0/24"', $editor->html);
        $delete = ['operation' => 'delete', 'index' => '2', 'revision' => $editor->revision];
        $editor->form = ['revision' => $editor->revision] + $valid;
        $editor->saveGrant();
        self::assertSame('error', $editor->status, 'Duplicate grant');
        $editor->form = ['operation' => 'edit', 'source' => '2001:db8::/64', 'destination' => '2001:db8::1',
            'protocol' => 'udp'] + $delete + $valid;
        $editor->saveGrant();
        self::assertSame('success', $editor->status);
        $editor->form = $delete;
        $editor->saveGrant();
        self::assertSame('error', $editor->status, 'Stale deletion');
        self::assertSame('udp', $this->service->getWorkingConfig()->get('firewall.rules.2.protocol'));
        $editor->grants();
        $editor->form['revision'] = $editor->revision;
        $editor->saveGrant();
        self::assertSame('success', $editor->status);
        self::assertSame($other, $this->service->getWorkingConfig()->get('firewall.rules'));
        self::assertSame($base->toArray(), $this->service->getRunningConfig()->toArray());
    }
}

class ServiceEditor extends ServiceAccessController
{
    public array $form = [];
    public string $status = '';
    public string $html = '';
    public string $revision = '';
    protected function getPostData(): array { return $this->form; }
    protected function redirect(string $url): void {}
    protected function flash(string $type, string $message): void { $this->status = $type; }
    protected function render(string $template, array $data = []): void
    {
        extract($data);
        ob_start();
        include COYOTE_WEBADMIN_ROOT . "/templates/{$template}.php";
        $this->html = ob_get_clean();
        $this->revision = $data['revision'];
    }
}
