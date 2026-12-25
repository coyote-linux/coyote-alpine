<?php

namespace Coyote\Tests\Unit;

use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigValidator;
use Coyote\Config\RunningConfig;
use Coyote\Firewall\ServiceAclService;
use Coyote\System\Services;
use Coyote\System\Subsystem\SubsystemManager;
use PHPUnit\Framework\TestCase;

final class ServiceConfigurationTest extends TestCase
{
    public function testBootIntentUsesConfigurationAndSharedDnsmasq(): void
    {
        $config = new RunningConfig((new ConfigManager())->getDefaults());
        self::assertTrue(Services::configured('ntpd', $config));
        $config->set('services.ntp.enabled', false);
        self::assertFalse(Services::configured('ntpd', $config));
        self::assertFalse(Services::configured('dnsmasq', $config));
        $config->set('services.dhcpd.enabled', true);
        self::assertTrue(Services::configured('dnsmasq', $config));
        $config->set('services.dhcpd.enabled', false)->set('services.dns.enabled', true);
        self::assertTrue(Services::configured('dnsmasq', $config));
        $config->set('vpn.ipsec.enabled', true);
        self::assertFalse(Services::configured('strongswan', $config));
        $config->set('vpn.ipsec.tunnels.branch.enabled', true);
        self::assertTrue(Services::configured('strongswan', $config));
        $config->set('loadbalancer.enabled', true);
        self::assertTrue(Services::configured('haproxy', $config));
    }

    public function testHttpsManagementDoesNotGrantAccessToHttpListeners(): void
    {
        $acl = new ServiceAclService();
        $default = $acl->buildServiceAcls(['webadmin' => ['allowed_hosts' => ['192.0.2.2/32']]]);
        self::assertContains('tcp dport { 443 } jump webadmin-hosts', $default['coyote-local-acls']);
        $legacy = $acl->buildServiceAcls(['webadmin' => ['http_port' => 8080]]);
        self::assertContains('tcp dport { 443, 8080 } jump webadmin-hosts', $legacy['coyote-local-acls']);
    }

    public function testSshPortChangesMoveFirewallAndListenerInOneTrial(): void
    {
        $manager = new SubsystemManager();
        $saved = (new ConfigManager())->getDefaults();
        $candidate = $saved;
        $candidate['services']['ssh']['port'] = 2200;
        self::assertSame(['firewall', 'ssh'], array_keys($manager->getChangedSubsystems($candidate, $saved)));
        self::assertTrue($manager->requiresCountdown($candidate, $saved));
        self::assertTrue($manager->requiresCountdown($saved, $candidate));
        self::assertSame([], (new ConfigValidator())->validate($candidate));
        foreach ([0, -1, 65536, 443, "22\n", '2200'] as $value) {
            $candidate['services']['ssh']['port'] = $value;
            self::assertNotEmpty((new ConfigValidator())->validate($candidate));
        }
    }

    public function testValidateDaemonSettingsBeforeApplyingAnyServices(): void
    {
        $validator = new ConfigValidator();
        $candidate = (new ConfigManager())->getDefaults();
        self::assertFalse($candidate['services']['syslog']['remote_enabled']);
        self::assertSame('udp', $candidate['services']['syslog']['remote_protocol']);
        self::assertSame(514, $candidate['services']['syslog']['remote_port']);
        $candidate['services']['syslog'] = ['remote_enabled' => true, 'remote_host' => '2001:db8::1'];
        self::assertSame([], $validator->validate($candidate));
        $tcp = $candidate;
        $tcp['services']['syslog']['remote_protocol'] = 'tcp';
        self::assertSame([], $validator->validate($tcp));
        $manager = new SubsystemManager();
        self::assertSame(['syslog'], array_keys($manager->getChangedSubsystems($tcp, $candidate)));
        self::assertFalse($manager->requiresCountdown($tcp, $candidate));
        foreach (['remote_port' => 65536, 'remote_host' => 'bad host', 'remote_protocol' => 'tls'] as $key => $value) {
            $copy = $tcp;
            $copy['services']['syslog'][$key] = $value;
            self::assertNotEmpty($validator->validate($copy));
        }
        $candidate['services']['ntp']['servers'] = ['time.example', ['bad']];
        self::assertNotEmpty($validator->validate($candidate));
    }

    public function testResolverTransitionOrderAndFirewallRefresh(): void
    {
        $manager = new SubsystemManager();
        $static = (new ConfigManager())->getDefaults();
        $static['network']['interfaces'][] = ['name' => 'eth0', 'type' => 'dhcp'];
        $auto = $static;
        $auto['system']['nameservers'] = [];
        self::assertSame(['dns', 'network'], array_keys($manager->getChangedSubsystems($auto, $static)));
        self::assertSame(['network', 'dns'], array_keys($manager->getChangedSubsystems($static, $auto)));
        $changed = $static;
        $changed['network']['interfaces'][0]['role'] = 'wan';
        self::assertArrayHasKey('firewall', $manager->getChangedSubsystems($changed, $static));
    }
}
