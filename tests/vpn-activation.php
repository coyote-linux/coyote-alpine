<?php

use Coyote\System\PrivilegedExecutor;
use Coyote\System\Subsystem\VpnSubsystem;
use Coyote\Vpn\EasyRsaService;
use Coyote\Vpn\OpenVpnService;
use Coyote\Vpn\VpnManager;
use Coyote\Vpn\WireGuardService;

if (__FILE__ !== '/tmp/test.php' || !is_file('/tmp/wg-real') || !is_file('/tmp/easy.log')) {
    throw new RuntimeException('Only run with vpn-activation-test.sh in its isolated Alpine root');
}
define('COYOTE_WEBADMIN_ROOT', '/opt/coyote/webadmin');
define('COYOTE_WORKING_CONFIG', '/tmp/vpn-test-draft');
require '/opt/coyote/lib/autoload.php';
require COYOTE_WEBADMIN_ROOT . '/src/FeatureFlags.php';
require COYOTE_WEBADMIN_ROOT . '/src/Service/ConfigService.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/BaseController.php';
require COYOTE_WEBADMIN_ROOT . '/src/Controller/VpnController.php';
function check(bool $ok, string $why): void
{
    if (!$ok) {
        throw new RuntimeException($why);
    }
}
$form = new class extends Coyote\WebAdmin\Controller\VpnController {
    public string $result = '';

    protected function flash(string $type, string $message): void
    {
        $this->result = $type;
    }

    protected function redirect(string $url): void {}
};
$config = new Coyote\WebAdmin\Service\ConfigService();
$_POST = ['name' => 'office', 'enabled' => '1', 'remote_address' => '192.0.2.10',
    'local_ts' => '10.10.0.0/24', 'remote_ts' => '10.20.0.0/24', 'psk' => 'test-only'];
$form->saveIpsecTunnel();
check($form->result === 'success' && $config->getWorkingConfig()->get('vpn.ipsec.enabled') === true,
    'Creating enabled IPsec tunnel left global switch off');
$form->deleteIpsecTunnel(['name' => 'office']);
check($form->result === 'success' && $config->getWorkingConfig()->get('vpn.ipsec.enabled') === false,
    'Removing last tunnel left IPsec enabled');
$_POST = ['name' => 'server', 'enabled' => '1', 'protocol' => 'udp', 'port' => '1194bad',
    'certificate_name' => 'first', 'public_host' => 'vpn.example.net'];
$form->saveOpenvpnInstance();
check($form->result === 'error', 'Accepted malformed web input');
$_POST['port'] = '1194';
$form->saveOpenvpnInstance();
$saved = $config->getWorkingConfig()->get('vpn.openvpn.instances.server');
check($form->result === 'success' && $saved['public_host'] === 'vpn.example.net' && $saved['certificate_name'] === 'first',
    'OpenVPN public address or certificate lost on save');
check(!$config->getRunningConfig()->has('vpn.openvpn'), 'Saving a draft changed the running configuration');
$base = '/mnt/config/certificates';
$pki = EasyRsaService::PKI_DIR;
$index = [];
foreach (['cert_11111111' => 'first', 'cert_22222222' => 'second'] as $id => $name) {
    $keyId = str_replace('cert_', 'cert_a', substr($id, 0, -1));
    $index[$id] = ['id' => $id, 'type' => 'server', 'path' => '/invalid'];
    $index[$keyId] = ['id' => $keyId, 'type' => 'private'];
    copy("$pki/issued/$name.crt", "$base/server/$id.pem");
    copy("$pki/private/$name.key", "$base/private/$keyId.pem");
}
$index['cert_33333333'] = ['id' => 'cert_33333333', 'type' => 'ca'];
copy("$pki/ca.crt", "$base/ca/cert_33333333.pem");
file_put_contents("$base/index.json", json_encode($index));
$easy = new EasyRsaService();
check(count($easy->listClientCerts()) === 1 && count($easy->listServerCerts()) === 2, 'Easy-RSA certificate purposes');
$wg = new WireGuardService();
$interface = $wg->generateKeyPair() + ['address' => '10.0.0.1/24', 'dns' => '10.0.0.1',
    'peers' => [$wg->generateKeyPair() + ['name' => 'desktop', 'allowed_ips' => '10.0.0.2/32']]];
$server = ['mode' => 'server', 'certificate_name' => 'first', 'public_host' => 'vpn.example.net', 'port' => 1195, 'protocol' => 'tcp'];
$tunnel = ['remote_address' => '192.0.2.10', 'local_ts' => '10.10.0.0/24', 'remote_ts' => '10.20.0.0/24',
    'local_auth' => 'pubkey', 'remote_auth' => 'pubkey', 'certificate_id' => 'cert_11111111'];
$vpn = [
    'wireguard' => ['enabled' => true, 'interfaces' => ['wg0' => $interface]],
    'ipsec' => ['enabled' => true, 'tunnels' => ['branch' => $tunnel]],
    'openvpn' => ['enabled' => true, 'instances' => [
        'office' => $server,
        'outbound' => ['mode' => 'client', 'remote_host' => 'remote.example.org', 'certificate_name' => 'laptop'],
    ]],
];
$sub = new VpnSubsystem();
$apply = static function (array $vpn) use ($sub): void {
    $result = $sub->apply(['vpn' => $vpn]);
    check($result['success'], implode(', ', $result['errors']));
    clearstatcache();
};
$sub->preflight(['vpn' => $vpn]);
check(!file_exists('/tmp/calls') && !file_exists('/etc/openvpn/office.conf'), 'Preflight mutated runtime');
$exec = new PrivilegedExecutor();
foreach ([
    ['wireguard' => ['interfaces' => ['wg0' => ['address' => "10.0.0.1/24\nPostUp = something"] + $interface]]],
    ['ipsec' => ['tunnels' => ['branch' => ['private_key' => '/tmp/something'] + $tunnel]]],
    ['openvpn' => ['instances' => ['office' => ['certificate_name' => '../key'] + $server]]],
    ['openvpn' => ['enabled' => true, 'instances' => ['office' => ['certificate_name' => 'laptop'] + $server]]],
] as $invalid) {
    check(!$exec->execute('vpn-apply', [], json_encode($invalid))['success'], 'Unsafe configuration accepted');
}
rename("$pki/private/first.key", '/tmp/real.key');
symlink('/tmp/real.key', "$pki/private/first.key");
check(!$sub->apply(['vpn' => $vpn])['success'], 'Followed a symlink to private material');
unlink("$pki/private/first.key");
rename('/tmp/real.key', "$pki/private/first.key");
check(!file_exists('/tmp/calls'), 'Invalid candidate reached network/service tools');
$apply($vpn);
check(file_exists('/tmp/wg0') && str_contains(file_get_contents('/tmp/wg0.conf'), $interface['private_key']), 'wg-quick activation');
check(!str_contains(file_get_contents('/tmp/wg0.conf'), $interface['peers'][0]['private_key']), 'Peer private key exposed');
check(is_link('/etc/init.d/openvpn.office') && file_exists('/tmp/openvpn.outbound'), 'OpenVPN per-instance activation');
check(str_contains(file_get_contents('/etc/openvpn/office.conf'), 'proto tcp-server'), 'Server mode');
check(str_contains(file_get_contents('/etc/openvpn/outbound.conf'), 'remote remote.example.org 1194'), 'Client mode');
foreach (['/run/coyote-vpn/wireguard/wg0.conf', '/etc/openvpn/office.conf', '/etc/swanctl/private/coyote-cert_11111111.pem'] as $path) {
    check((fileperms($path) & 0777) === 0600, "Permissions on $path");
}
check(str_contains(file_get_contents('/etc/swanctl/swanctl.conf'), 'certs = coyote-cert_11111111.pem'), 'First IPsec certificate');
$export = (new OpenVpnService())->generateClientOvpn('office', 'laptop', $server, $easy->getCaCertContent(),
    $easy->getClientCertContent('laptop'), $easy->getClientKeyContent('laptop'));
check(str_contains($export, 'remote vpn.example.net 1195') && str_contains($export, 'proto tcp-client')
    && str_contains($export, 'verify-x509-name first name'), 'Public endpoint and TLS identity');
file_put_contents('/tmp/export.ovpn', $export);
// --show-ciphers parses supplied options and exits without opening a tunnel.
foreach (['/etc/openvpn/office.conf', '/etc/openvpn/outbound.conf', '/tmp/export.ovpn'] as $profile) {
    $process = proc_open(['/usr/sbin/openvpn', '--config', $profile, '--show-ciphers'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes);
    check(proc_close($process) === 0, "Packaged OpenVPN rejected $profile");
}
file_put_contents('/tmp/running-config/system.json', json_encode(['vpn' => $vpn]));
$status = (new VpnManager())->getStatus();
check($status['wireguard']['wg0']['state'] === 'active' && $status['tunnels']['branch']['state'] === 'idle'
    && $status['openvpn']['instances']['office']['state'] === 'active', 'Configured and runtime status');
$vpn['ipsec']['tunnels']['branch']['certificate_id'] = 'cert_22222222';
$vpn['wireguard']['interfaces']['wg0']['listen_port'] = 52525;
unset($vpn['openvpn']['instances']['outbound']);
$apply($vpn);
check(!file_exists('/tmp/openvpn.outbound') && !is_link('/etc/init.d/openvpn.outbound'), 'Deleted instance still present');
check(!file_exists('/etc/swanctl/private/coyote-cert_11111111.pem') && file_exists('/etc/swanctl/private/coyote-cert_22222222.pem'), 'IPsec key rotation');
check(str_contains(file_get_contents('/tmp/wg0.conf'), 'ListenPort = 52525'), 'WireGuard update');
$apply([]);
check(!file_exists('/tmp/wg0') && !file_exists('/tmp/openvpn.office') && !file_exists('/tmp/strongswan')
    && !file_exists('/etc/openvpn/office.conf') && !file_exists('/etc/swanctl/private/coyote-cert_22222222.pem'), 'Incomplete cleanup');
$apply([]);
$status = (new VpnManager())->getStatus();
check($status['wireguard']['wg0']['state'] === 'failed' && $status['openvpn']['instances']['office']['state'] === 'failed',
    'Configured instances disappeared from status when daemons stopped');
$features = file_get_contents('/etc/coyote/features.json');
file_put_contents('/etc/coyote/features.json', '{}');
check(!$sub->apply(['vpn' => $vpn])['success'], 'Disabled build feature activated');
check((new VpnManager())->getStatus()['tunnels']['branch']['state'] === 'unavailable', 'Missing feature status');
file_put_contents('/etc/coyote/features.json', $features);
$apply($vpn);
touch('/tmp/fail');
$vpn['openvpn']['instances']['office']['port']++;
check(!$sub->apply(['vpn' => $vpn])['success'], 'Failed instance startup was reported as success');
$apply([]);
echo "VPN helper, preflight, key selection, export, activation, status and removal passed\n";
