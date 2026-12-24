<?php
/**
 * Unit tests for FirewallManager
 */

namespace Coyote\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Coyote\Firewall\FirewallManager;
use Coyote\Firewall\NftablesService;

class FirewallManagerTest extends TestCase
{
    public function testManagerInstantiation(): void
    {
        $manager = new FirewallManager();
        $this->assertInstanceOf(FirewallManager::class, $manager);
    }

    public function testGetNftablesService(): void
    {
        $manager = new FirewallManager();
        $nftables = $manager->getNftablesService();
        $this->assertInstanceOf(NftablesService::class, $nftables);
    }

    public function testIsEnabledDefaultsFalse(): void
    {
        $manager = new FirewallManager();
        $this->assertFalse($manager->isEnabled());
    }

    public function testCombinedPortForwardRendersSeparateNftRules(): void
    {
        $nat = (new FirewallManager())->getNatService();
        $nat->loadConfig(['port_forwards' => [[
            'protocol' => 'both', 'external_port' => 8080,
            'internal_ip' => '192.0.2.5', 'internal_port' => 80,
        ]]]);
        $dnat = $nat->getPortForwardRules();
        $filter = $nat->getForwardAclRules();
        $this->assertCount(2, $dnat);
        $this->assertCount(2, $filter);
        foreach (['tcp', 'udp'] as $i => $protocol) {
            $this->assertStringContainsString("{$protocol} dport 8080", $dnat[$i]);
            $this->assertStringContainsString("{$protocol} dport 80", $filter[$i]);
        }
    }
}
