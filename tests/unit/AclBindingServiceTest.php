<?php
/**
 * Unit tests for ACL binding generation.
 */

namespace Coyote\Tests\Unit;

use Coyote\Firewall\AclBindingService;
use PHPUnit\Framework\TestCase;

class AclBindingServiceTest extends TestCase
{
    public function testMissingAppliedListWiresLegacyAclsIntoForwardPath(): void
    {
        $service = new AclBindingService();
        $service->loadConfig([
            'acls' => [
                [
                    'name' => 'internet-access',
                    'rules' => [
                        [
                            'action' => 'permit',
                            'protocol' => 'any',
                            'source' => '192.168.99.0/24',
                            'destination' => 'any',
                        ],
                    ],
                ],
            ],
        ]);

        $chains = $service->buildAclBindings();

        $this->assertContains('jump acl-internet-access', $chains['coyote-user-acls']);
        $this->assertContains('ip saddr 192.168.99.0/24 accept', $chains['acl-internet-access']);
    }

    public function testExplicitEmptyAppliedListLeavesAclsUnbound(): void
    {
        $service = new AclBindingService();
        $service->loadConfig([
            'acls' => [
                [
                    'name' => 'internet-access',
                    'rules' => [
                        [
                            'action' => 'permit',
                            'protocol' => 'any',
                            'source' => '192.168.99.0/24',
                            'destination' => 'any',
                        ],
                    ],
                ],
            ],
            'applied' => [],
        ]);

        $chains = $service->buildAclBindings();

        $this->assertSame([], $chains['coyote-user-acls']);
    }

    public function testExplicitAppliedListWiresInterfacePair(): void
    {
        $service = new AclBindingService();
        $service->loadConfig(
            [
                'acls' => [
                    [
                        'name' => 'internet-access',
                        'rules' => [
                            [
                                'action' => 'permit',
                                'protocol' => 'any',
                                'source' => '192.168.99.0/24',
                                'destination' => 'any',
                            ],
                        ],
                    ],
                ],
                'applied' => [
                    [
                        'acl' => 'internet-access',
                        'in_interface' => 'eth1',
                        'out_interface' => 'eth0',
                    ],
                ],
            ],
            [
                'interfaces' => [
                    ['name' => 'eth0', 'type' => 'dhcp'],
                    ['name' => 'eth1', 'type' => 'static'],
                ],
            ]
        );

        $chains = $service->buildAclBindings();

        $this->assertContains(
            'iifname "eth1" oifname "eth0" jump acl-internet-access',
            $chains['coyote-user-acls']
        );
    }
}
