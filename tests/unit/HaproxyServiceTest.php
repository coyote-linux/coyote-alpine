<?php
/**
 * Unit tests for HaproxyService
 */

namespace Coyote\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Coyote\LoadBalancer\HaproxyService;
use Coyote\LoadBalancer\HaproxyConfig;

class HaproxyServiceTest extends TestCase
{
    private HaproxyService $service;

    protected function setUp(): void
    {
        $this->service = new HaproxyService();
    }

    public function testGenerateConfigWithMinimalSetup(): void
    {
        $config = [
            'frontends' => [],
            'backends' => [],
            'stats' => ['enabled' => false],
            'defaults' => [
                'mode' => 'http',
                'timeout_connect' => '5s',
                'timeout_client' => '50s',
                'timeout_server' => '50s',
            ],
        ];

        $output = $this->service->generateConfig($config);

        $this->assertStringContainsString('global', $output);
        $this->assertStringContainsString('defaults', $output);
    }

    public function testGenerateConfigWithFrontendAndBackend(): void
    {
        $config = [
            'frontends' => [
                'web' => [
                    'bind' => '*:80',
                    'mode' => 'http',
                    'backend' => 'webservers',
                ],
            ],
            'backends' => [
                'webservers' => [
                    'mode' => 'http',
                    'balance' => 'roundrobin',
                    'servers' => [
                        ['address' => '192.168.1.10', 'port' => 80, 'weight' => 1],
                    ],
                ],
            ],
            'stats' => ['enabled' => false],
            'defaults' => [
                'mode' => 'http',
                'timeout_connect' => '5s',
                'timeout_client' => '50s',
                'timeout_server' => '50s',
            ],
        ];

        $output = $this->service->generateConfig($config);

        $this->assertStringContainsString('frontend web', $output);
        $this->assertStringContainsString('backend webservers', $output);
        $this->assertStringContainsString('bind *:80', $output);
        $this->assertStringContainsString('balance roundrobin', $output);
    }

    public function testGenerateConfigWithStatsEnabled(): void
    {
        $config = [
            'frontends' => [],
            'backends' => [],
            'stats' => [
                'enabled' => true,
                'port' => 8404,
                'uri' => '/stats',
            ],
            'defaults' => [
                'mode' => 'http',
                'timeout_connect' => '5s',
                'timeout_client' => '50s',
                'timeout_server' => '50s',
            ],
        ];

        $output = $this->service->generateConfig($config);

        $this->assertStringContainsString('listen stats', $output);
        $this->assertStringContainsString('bind 127.0.0.1:8404', $output);
        $this->assertStringContainsString('stats uri /stats', $output);
    }

    public function testTcpDoesNotForceHttpOrUncheckedHealthChecks(): void
    {
        $output = $this->service->generateConfig([
            'defaults' => ['mode' => 'tcp'],
            'frontends' => ['db' => ['bind' => '[::1]:5432', 'backend' => 'nodes']],
            'backends' => ['nodes' => ['health_check' => false, 'servers' => [
                ['address' => '::1', 'port' => 5433],
                ['address' => '::1', 'port' => 5434, 'backup' => true],
            ]]],
        ]);
        self::assertStringContainsString('option tcplog', $output);
        self::assertStringNotContainsString('httpchk', $output);
        self::assertStringContainsString("server srv1 [::1]:5433 weight 1\n", $output);
        self::assertStringContainsString("server srv2 [::1]:5434 weight 1 backup\n", $output);
    }

    public function testRejectsMalformedStatementsAndInconsistentReferences(): void
    {
        $section = [
            'frontends' => ['web' => ['bind' => '*:80', 'backend' => 'nodes']],
            'backends' => ['nodes' => ['servers' => [['address' => '192.0.2.1']]]],
        ];
        self::assertSame([], HaproxyConfig::validate($section));
        foreach ([
            'enabled' => 'true',
            'stats.enabled' => 1,
            'stats.uri' => "/stats\noption httpchk",
            'stats.port' => 65536,
            'defaults.timeout_client' => '1000d',
            'raw' => 'listen bad',
            'frontends.web.bind' => '*:443 ssl crt /tmp/server.pem',
            'frontends.web.backend' => 'unknown',
            'frontends.web.mode' => 'tcp',
            'frontends.web.maxconn' => -1,
            'frontends.web.ssl_cert' => '/tmp/server.pem',
            'frontends.web.acls' => ['name' => 'path_beg / with extra words'],
            'frontends.web.use_backend' => [['backend' => 'nodes', 'condition' => 'unknown']],
            'frontends.duplicate' => ['bind' => '127.0.0.1:80', 'backend' => 'nodes'],
            'backends.nodes.balance' => 'uri other',
            'backends.nodes.cookie' => "ID\n",
            'backends.nodes.health_check_path' => 'GET / invalid',
            'backends.nodes.servers' => [],
            'backends.nodes.servers.0.address' => "foo\nbar",
            'backends.nodes.servers.0.name' => ['server'],
            'backends.nodes.servers.0.port' => '80',
            'backends.nodes.servers.0.weight' => 257,
            'backends.nodes.servers.0.backup' => '1',
            'backends.nodes.servers.1' => ['address' => '192.0.2.2', 'name' => 'srv1'],
        ] as $path => $invalid) {
            $candidate = new \Coyote\Config\RunningConfig($section);
            $candidate->set($path, $invalid);
            self::assertNotEmpty(HaproxyConfig::validate($candidate->toArray()), $path);
        }
    }
}
