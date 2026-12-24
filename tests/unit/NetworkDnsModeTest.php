<?php

namespace Coyote\Tests\Unit;

use Coyote\System\ApplyPolicy;
use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\NetworkSubsystem;
use PHPUnit\Framework\TestCase;

class NetworkDnsModeTest extends TestCase
{
    public function testOnlyActiveDhcpClientsChangeHooksWhenDnsOwnershipChanges(): void
    {
        $executor = new class extends PrivilegedExecutor {
            public array $calls = [];
            public function execute(string $command, array $args = [], string $content = ''): array
            {
                ApplyPolicy::decode(json_encode([$command, $args, $content]));
                $this->calls[] = [$command, ...$args];
                return ['success' => true, 'output' => '', 'code' => 0];
            }
        };
        $network = new class($executor) extends NetworkSubsystem {
            public function __construct(private PrivilegedExecutor $executor) {}
            protected function getPrivilegedExecutor(): PrivilegedExecutor { return $this->executor; }
            protected function exec(string $command): array { throw new \LogicException('Unexpected command'); }
        };
        $automatic = ['system' => ['nameservers' => []], 'network' => ['interfaces' => [
            ['name' => 'eth0', 'type' => 'dhcp', 'dhcp_hostname' => 'router'],
            ['name' => 'eth1', 'type' => 'dhcp', 'enabled' => false],
            ['name' => 'eth2', 'type' => 'static', 'addresses' => ['192.0.2.1/24']],
        ]]];
        $static = $automatic;
        $static['system']['nameservers'] = ['192.0.2.53'];
        self::assertTrue($network->hasChanges($static, $automatic));
        self::assertTrue($network->apply($static, $automatic)['success']);
        self::assertSame([
            ['dhcpcd', '-x', 'eth0'],
            ['dhcpcd', '-b', '-t', '0', '-C', 'resolv.conf', '-h', 'router', 'eth0'],
        ], $executor->calls);

        $executor->calls = [];
        self::assertTrue($network->hasChanges($automatic, $static));
        self::assertTrue($network->apply($automatic, $static)['success']);
        self::assertSame([
            ['dhcpcd', '-x', 'eth0'],
            ['dhcpcd', '-b', '-t', '0', '-h', 'router', 'eth0'],
        ], $executor->calls);

        $otherStatic = $static;
        $otherStatic['system']['nameservers'] = ['192.0.2.54'];
        self::assertFalse($network->hasChanges($otherStatic, $static));
        $legacy = $automatic;
        unset($legacy['system']);
        $legacy['network']['dns'] = ['nameservers' => ['192.0.2.53']];
        self::assertTrue($network->hasChanges($legacy, $automatic));
        $legacy['system']['nameservers'] = [];
        self::assertFalse($network->hasChanges($legacy, $automatic));
        array_shift($static['network']['interfaces']);
        array_shift($automatic['network']['interfaces']);
        self::assertFalse($network->hasChanges($static, $automatic));
    }
}
