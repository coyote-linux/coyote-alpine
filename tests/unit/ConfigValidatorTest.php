<?php

namespace Coyote\Tests\Unit;

use Coyote\Config\ConfigLoader;
use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigValidator;
use Coyote\Config\RunningConfig;
use PHPUnit\Framework\TestCase;

class ConfigValidatorTest extends TestCase
{
    public function testDnsForwardingAndAccessHaveIndependentSettings(): void
    {
        $validator = new ConfigValidator();
        $config = (new ConfigManager())->getDefaults();
        $dns = &$config['services']['dns'];
        $dns = ['enabled' => true, 'forwarders' => ['192.0.2.53', '2001:db8::53'], 'interfaces' => ['eth1.20']];
        self::assertSame([], $validator->validate($config));
        foreach (['allow_all' => 'false', 'interfaces' => [''], 'forwarders' => ['example.org']] as $key => $bad) {
            $valid = $dns;
            $dns[$key] = $bad;
            self::assertNotEmpty($validator->validate($config));
            $dns = $valid;
        }
    }

    public function testDhcpRequiresValidOrderedIpv4RangeOnlyWhenEnabled(): void
    {
        $validator = new ConfigValidator();
        $config = (new ConfigManager())->getDefaults();
        $this->assertSame([], $validator->validate($config));
        $dhcp = &$config['services']['dhcpd'];
        $dhcp['enabled'] = true;
        $dhcp['interface'] = 'eth1';
        foreach ([['', ''], ['192.0.2.1', ''], ['bad', '192.0.2.2'], ['::1', '::2'], ['192.0.2.2', '192.0.2.1']] as [$start, $end]) {
            $dhcp['range_start'] = $start;
            $dhcp['range_end'] = $end;
            $this->assertNotEmpty($validator->validate($config));
        }
        $dhcp['range_start'] = '192.0.2.1';
        $dhcp['range_end'] = '192.0.2.2';
        $this->assertSame([], $validator->validate($config));
        unset($dhcp['range_end']);
        $this->assertNotEmpty($validator->validate($config));
        $dhcp['enabled'] = false;
        $this->assertSame([], $validator->validate($config));
    }

    public function testInstallerAndLegacyAddressesAreValidatedBeforeApply(): void
    {
        $validator = new ConfigValidator();
        $config = ['system' => ['hostname' => 'firewall'], 'network' => [
            'dns' => ['nameservers' => ['192.0.2.10']],
            'interfaces' => [['name' => 'eth0', 'type' => 'static', 'address' => '192.0.2.1/24']],
            'routes' => [['destination' => 'default', 'gateway' => '192.0.2.254', 'interface' => 'eth0']],
        ]];
        $this->assertSame([], $validator->validate($config));
        $config = (new ConfigLoader())->loadFromString(json_encode($config));
        $this->assertSame(['192.0.2.10'], $config['system']['nameservers']);
        $iface = &$config['network']['interfaces'][0];
        $this->assertSame(['192.0.2.1/24'], $iface['addresses']);
        $this->assertArrayNotHasKey('address', $iface);
        $iface['addresses'] = ['0.0.0.0/0', '192.0.2.1/32', '2001:db8::1/128', '::/0'];
        $this->assertSame([], $validator->validate($config));
        foreach (['192.0.2.1/33', '192.0.2.1', '::1/129', '::1/-1', '::1/1a', '::1/2/3', "192.0.2.1/24\n", [], null] as $bad) {
            $iface['addresses'] = ['192.0.2.2/24', $bad];
            $this->assertNotEmpty($validator->validate($config));
        }
        unset($iface['addresses']);
        $iface['address'] = '192.0.2.1/300';
        $this->assertNotEmpty($validator->validate($config));
    }

    public function testDhcpInstallerAndNetworkOverrides(): void
    {
        $config = (new ConfigLoader())->loadFromString(
            '{"system":{"hostname":"gateway","nameservers":[""]},"network":{"interfaces":[{"name":"eth0","type":"dhcp"}]}}'
        );
        $validator = new ConfigValidator();
        self::assertSame([], $config['system']['nameservers']);
        self::assertSame([], $validator->validate($config));
        foreach ([['mtu' => 0], ['vlans' => [4095]], ['vlans' => '1'], ['mac_override' => 'invalid']] as $bad) {
            $candidate = $config;
            $candidate['network']['interfaces'][0] += $bad;
            self::assertNotEmpty($validator->validate($candidate));
        }
        $config['network']['routes'] = [['destination' => 'default', 'interface' => 'bad name', 'metric' => -1]];
        self::assertCount(2, $validator->validate($config));
    }

    public function testMalformedSectionsAreRejectedWithoutTypeErrors(): void
    {
        $validator = new ConfigValidator();
        $this->assertNotEmpty($validator->validate([]));
        foreach (['system', 'system.hostname', 'system.nameservers', 'network', 'network.interfaces',
                  'network.interfaces.0', 'network.routes', 'users', 'users.0', 'services', 'services.dhcpd',
                  'services.dns', 'firewall', 'firewall.acls', 'firewall.acls.0', 'vpn', 'loadbalancer'] as $key) {
            $config = new RunningConfig((new ConfigManager())->getDefaults());
            $config->set($key, false);
            $this->assertNotEmpty($validator->validate($config->toArray()), $key);
        }
    }

    public function testInspectionRedactsNestedCredentialsWithoutMutatingConfig(): void
    {
        $secret = 'this must not appear';
        $config = new RunningConfig([
            'system' => ['hostname' => 'router', 'root_password_hash' => $secret],
            'users' => [['password_hash' => $secret]],
            'network' => ['interfaces' => [['pppoe_password' => $secret]]],
            'services' => ['snmp' => ['community' => $secret]],
            'vpn' => ['peers' => [['private_key' => $secret, 'preshared_key' => $secret, 'psk' => $secret]]],
            'addons' => ['client_secret' => $secret, 'token' => $secret],
        ]);
        $this->assertStringNotContainsString($secret, json_encode($config->redacted()));
        $this->assertSame('router', $config->redacted()['system']['hostname']);
        $this->assertSame($secret, $config->get('vpn.peers.0.private_key'));
    }
}
