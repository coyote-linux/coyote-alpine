<?php

namespace Coyote\Tests\Unit;

use Coyote\System\Subsystem\VpnSubsystem;
use Coyote\Vpn\OpenVpnService;
use Coyote\Vpn\SwanctlConfig;
use Coyote\Vpn\VpnValidator;
use Coyote\Vpn\WireGuardService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VpnTest extends TestCase
{
    private const TUNNEL = [
        'remote_address' => 'office.example.net',
        'remote_ts' => '192.0.2.0/24',
        'local_ts' => '198.51.100.0/24',
    ];

    public function testDefaultsAndRemoval(): void
    {
        VpnValidator::validate(['ipsec' => ['enabled' => false, 'tunnels' => []]]);
        $subsystem = new VpnSubsystem();
        self::assertTrue($subsystem->hasChanges([], ['vpn' => ['wireguard' => ['enabled' => true]]]));
        self::assertTrue($subsystem->requiresCountdown());
    }

    public function testIpsecBindsEachIdentityAndEncodesSecrets(): void
    {
        $cert = self::TUNNEL + ['local_auth' => 'pubkey', 'remote_auth' => 'pubkey'];
        $psk = 'secret#"{}\\';
        $out = (new SwanctlConfig())->generate(['tunnels' => [
            'office' => $cert + ['certificate_id' => 'cert_12345678'],
            'home' => $cert + ['certificate_id' => 'cert_abcd1234'],
            'password' => self::TUNNEL + ['psk' => $psk],
            'disabled' => self::TUNNEL + ['enabled' => false, 'psk' => 'unused'],
        ]]);
        self::assertStringContainsString("local {\n            auth = pubkey\n            certs = coyote-cert_12345678.pem", $out);
        self::assertStringContainsString('certs = coyote-cert_abcd1234.pem', $out);
        self::assertStringContainsString('secret = 0s' . base64_encode($psk), $out);
        self::assertStringNotContainsString($psk, $out);
        self::assertStringNotContainsString('disabled', $out);
    }

    public function testWireGuardUsesOnlyLocalPrivateKey(): void
    {
        $out = (new WireGuardService())->generateConfig('wg0', [
            'address' => '10.0.0.1/24', 'private_key' => base64_encode(str_repeat('a', 32)), 'dns' => '10.0.0.1',
            'peers' => [[
                'private_key' => base64_encode(str_repeat('b', 32)),
                'public_key' => base64_encode(str_repeat('c', 32)),
                'endpoint' => '[2001:db8::2]:51820', 'allowed_ips' => '10.0.0.2/32, 2001:db8::2/128',
            ]],
        ]);
        self::assertStringContainsString('Endpoint = [2001:db8::2]:51820', $out);
        self::assertStringNotContainsString(base64_encode(str_repeat('b', 32)), $out);
        self::assertStringNotContainsString('DNS = ', $out);
    }

    public function testNoLocalNameFallbackInExport(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('public host');
        (new OpenVpnService())->generateClientOvpn('office', 'client', [], '', '', '');
    }

    public static function invalid(): iterable
    {
        yield 'unknown group' => [['raw' => 'text']];
        yield 'invalid enabled' => [['ipsec' => ['enabled' => 'false']]];
        yield 'list shape' => [['wireguard' => ['interfaces' => [false]]]];
        $wg = ['address' => '10.0.0.1/24', 'private_key' => base64_encode(str_repeat('a', 32))];
        foreach ([
            ['post_up' => 'custom'], ['private_key' => 'not a key'], ['address' => "10.0.0.1/24\nPostUp = custom"],
            ['mtu' => '1500'], ['dns' => 'domain.invalid'], ['listen_port' => 65536], ['peers' => [false]],
            ['peers' => [['public_key' => $wg['private_key'], 'allowed_ips' => '10.0.0.1/33']]],
            ['peers' => [['public_key' => $wg['private_key'], 'allowed_ips' => '10.0.0.1/32', 'endpoint' => 'host:99999']]],
        ] as $i => $bad) {
            yield "wg $i" => [['wireguard' => ['interfaces' => ['wg0' => $bad + $wg]]]];
        }
        foreach ([
            ['private_key' => '/tmp/key'], ['remote_address' => "host\ninclude foo"], ['local_id' => 'extra }'],
            ['proposals' => ['foo,bar']], ['psk' => "foo\nbar"], ['start_action' => 'exec'],
            ['certificate_id' => 'cert_87654321'], ['local_ts' => '192.0.2.1/2x'],
        ] as $i => $bad) {
            yield "ipsec $i" => [['ipsec' => ['tunnels' => ['site' => $bad + self::TUNNEL + ['psk' => 'valid']]]]];
        }
        foreach ([
            ['up' => 'hook'], ['certificate_name' => '../client'], ['mode' => 'client'], ['protocol' => 'udp6'],
            ['public_host' => "name\nup script"], ['push_dns' => ['invalid']], ['push_routes' => ['10.0.0.0/abc']],
            ['cipher' => "AES-256-GCM\nplugin foo"], ['network' => '10.0.0.1/24'], ['port' => '1194'],
        ] as $i => $bad) {
            yield "openvpn $i" => [['openvpn' => ['instances' => ['office' => $bad]]]];
        }
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidInputEvenWhenDisabled(array $vpn): void
    {
        $this->expectException(InvalidArgumentException::class);
        VpnValidator::validate($vpn);
    }
}
