<?php
/** Private subprocess for HaproxyActivation. Read the same files as the web account. */
use Coyote\Certificate\CertificateInfo;
use Coyote\Certificate\CertificateStore;

require dirname(__DIR__, 2) . '/autoload.php';

$account = posix_getpwnam('lighttpd');
if (!$account || !$account['uid'] || !posix_initgroups('lighttpd', $account['gid'])
    || !posix_setgid($account['gid']) || !posix_setuid($account['uid'])) {
    exit(1);
}
$id = $argv[1] ?? '';
$store = new CertificateStore();
if (!preg_match('/\Acert_[a-f0-9]{8}\z/', $id) || ($store->get($id)['type'] ?? '') !== CertificateStore::DIR_SERVER) {
    exit(1);
}
$pem = $store->getContent($id);
if (!$pem || !str_contains($pem, '-----BEGIN CERTIFICATE-----')) {
    exit(1);
}
if (CertificateInfo::certMatchesKey($pem, $pem)) {
    echo $pem;
    exit(0);
}
foreach ($store->listByType(CertificateStore::DIR_PRIVATE) as $entry) {
    $key = $store->getContent($entry['id']);
    if ($key && CertificateInfo::certMatchesKey($pem, $key)) {
        echo trim($pem) . "\n" . trim($key) . "\n";
        exit(0);
    }
}
exit(1);
