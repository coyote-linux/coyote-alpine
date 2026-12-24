<?php

namespace Coyote\Tests\Integration;

use Coyote\System\FirmwareManager;
use Coyote\System\PrivilegedExecutor;
use RuntimeException;

$work = getenv('FIRMWARE_TEST_DIR');
check($work && is_dir("$work/stage"), 'Run via firmware-runtime-test.sh');
define('COYOTE_RUNNING_CONFIG', $work);
require_once __DIR__ . '/bootstrap.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

class FirmwareTestExecutor extends PrivilegedExecutor
{
    public bool $writable = false;
    public bool $canReboot = false;
    public int $reboots = 0;

    public function execute(string $command, array $args = [], string $content = ''): array
    {
        $success = true;
        if ($command === 'reboot') {
            check(!$this->writable, 'Reboot called with writable config');
            $this->reboots++;
            $success = $this->canReboot;
        } else {
            check($command === ($this->writable ? 'mount-ro' : 'mount-rw'), 'Unexpected helper operation ' . $command);
            $this->writable = !$this->writable;
        }
        return ['success' => $success, 'output' => 'test helper'];
    }
}

$executor = new FirmwareTestExecutor();
$manager = new FirmwareManager(
    $executor, "$work/stage", getenv('FIRMWARE_TEST_KEY') ?: "$work/public", "$work/boot", "$work/progress"
);

if (PHP_SAPI !== 'cli') {
    check(ini_parse_quantity(ini_get('upload_max_filesize')) === FirmwareManager::MAX_SIZE, 'Upload limit disagrees with firmware manager');
    check(ini_parse_quantity(ini_get('post_max_size')) > FirmwareManager::MAX_SIZE, 'Missing multipart overhead allowance');
    check(($_POST['_csrf_token'] ?? '') === 'csrf-test', 'PHP dropped the multipart POST');
    foreach (['firmware_file', 'firmware_checksum', 'firmware_signature'] as $field) {
        check(dirname($_FILES[$field]['tmp_name']) === '/var/tmp', 'Wrong upload temporary directory');
    }
    $archive = $_FILES['firmware_file'];
    $checksum = $_FILES['firmware_checksum'];
    $signature = $_FILES['firmware_signature'];
    check(!$manager->uploadUpdate($archive)['success'], 'Accepted an unsigned upload');
    check(!$manager->uploadUpdate($archive, $checksum, $checksum)['success'], 'Accepted mismatched filenames');
    $result = $manager->uploadUpdate($archive, $checksum, $signature);
    check($result['success'], $result['error'] ?? 'Could not stage upload');
    check($manager->verifyFirmware('staged')['success'], 'Uploaded release failed verification');
    echo "PASS multipart upload ({$result['size']} archive bytes)\n";
    exit;
}

check(!$manager->uploadUpdate(['error' => UPLOAD_ERR_INI_SIZE])['success'], 'Ignored PHP upload limit');
check(!$manager->uploadUpdate(['name' => 'a.tar.gz', 'error' => 0, 'tmp_name' => "$work/signed.tar.gz"])['success'],
    'Accepted a forged file upload');
foreach (['duplicate', 'incomplete', 'link', 'wrong-key', 'bad-hash', 'untrusted', 'large'] as $name) {
    $result = $manager->stageLocalUpdate("$work/$name.tar.gz");
    check(!$result['success'], "Staged $name archive");
    check(!$executor->writable && !glob("$work/stage/*"), "Failed to clean up $name archive");
}

$archive = "$work/signed.tar.gz";
$staged = "$work/stage/signed.tar.gz";
$flag = "$work/stage/.apply";
$lock = fopen($work, 'r');
flock($lock, LOCK_EX);
check(!$manager->stageLocalUpdate($archive)['success'], 'Ignored concurrent operation');
fclose($lock);
touch($flag);
$result = $manager->stageLocalUpdate($archive);
check(!file_exists($flag), 'Orphaned .apply flag would activate a new release');
check($result['success'], $result['error'] ?? 'Valid archive rejected');
check(!$manager->stageLocalUpdate($archive)['success'], 'Replaced another staged update');
check($manager->verifyFirmware('staged')['success'], 'Staged signature check failed');
foreach (['.sha256', '.sig'] as $suffix) {
    unlink($staged . $suffix);
    check(!$manager->applyUpdate()['success'], 'Applied without ' . $suffix);
    file_put_contents($staged . $suffix, str_repeat('0', 64));
    check(!$manager->applyUpdate()['success'], 'Applied with invalid ' . $suffix);
    copy($archive . $suffix, $staged . $suffix);
}
copy($archive, "$work/stage/other.tar.gz");
check(!$manager->applyUpdate()['success'], 'Applied ambiguous archive set');
unlink("$work/stage/other.tar.gz");
foreach (['', '.sha256', '.sig'] as $suffix) {
    copy("$work/wrong-key.tar.gz" . $suffix, $staged . $suffix);
}
check(!$manager->applyUpdate()['success'], 'Did not recheck component signatures on apply');
check($executor->reboots === 0 && !file_exists($flag), 'Invalid release triggered reboot');
check($manager->clearStaged(), 'Could not clear staged release');

class FirmwareDownloadFixture
{
    public $context;
    private $file;

    public function stream_open(string $url, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->file = @fopen(getenv('FIRMWARE_TEST_DIR') . '/' . basename($url), 'rb');
        return (bool)$this->file;
    }

    public function stream_read(int $bytes): string { return fread($this->file, $bytes); }
    public function stream_eof(): bool { return feof($this->file); }
    public function stream_stat(): array { return fstat($this->file); }
    public function stream_close(): void { fclose($this->file); }
}

stream_wrapper_unregister('https');
stream_wrapper_register('https', FirmwareDownloadFixture::class);
$url = 'https://updates.example/signed.tar.gz';
$hash = 'sha256:' . hash_file('sha256', $archive);
check(!$manager->downloadUpdate($url, 'sha256:' . str_repeat('0', 64))['success'], 'Ignored manifest checksum');
check(!$manager->downloadUpdate($url, $hash, filesize($archive) - 1)['success'], 'Ignored manifest size');
check(!$manager->downloadUpdate('https://updates.example/untrusted.tar.gz')['success'], 'Downloaded untrusted release');
check($manager->getDownloadProgress()['phase'] === 'error', 'Failed download reported success');
$result = $manager->downloadUpdate($url, $hash, filesize($archive));
check($result['success'], $result['error'] ?? 'Valid download rejected');
check($manager->getDownloadProgress()['phase'] === 'completed', 'Download progress incomplete');
stream_wrapper_restore('https');
check(!$manager->applyUpdate()['success'] && !file_exists($flag) && $executor->reboots === 1, 'Failed reboot left apply flag');
$executor->canReboot = true;
check($manager->applyUpdate()['success'] && file_exists($flag) && $executor->reboots === 2, 'Verified update did not request reboot');
check(!$manager->applyUpdate()['success'] && file_exists($flag) && $executor->reboots === 2, 'Duplicate apply cancelled the first request');
check($manager->clearStaged() && !file_exists($flag) && !$executor->writable, 'Clear left stale flag or writable config');

foreach (['vmlinuz' => 'boot/vmlinuz', 'initramfs.img' => 'boot/initramfs.gz', 'firmware.squashfs' => 'firmware/current.squashfs'] as $component => $target) {
    foreach (['', '.sha256', '.sig'] as $suffix) {
        copy("$work/release/$component" . $suffix, "$work/boot/$target" . $suffix);
    }
}
check($manager->verifyFirmware()['success'], 'Installed firmware failed verification');
check(!$manager->hasPreviousFirmware(), 'Found a nonexistent previous release');
foreach (['boot/vmlinuz' => 'boot/vmlinuz.prev', 'boot/initramfs.gz' => 'boot/initramfs.gz.prev',
          'firmware/current.squashfs' => 'firmware/backup.squashfs'] as $source => $target) {
    foreach (['', '.sha256', '.sig'] as $suffix) {
        copy("$work/boot/$source" . $suffix, "$work/boot/$target" . $suffix);
    }
}
check($manager->hasPreviousFirmware() && $manager->verifyFirmware('previous')['success'], 'Legacy signed previous set rejected');
unlink("$work/boot/boot/vmlinuz.prev.sig");
check(!$manager->verifyFirmware('previous')['success'], 'Accepted incomplete previous release');
file_put_contents("$work/boot/boot/vmlinuz", 'changed');
check(!$manager->verifyFirmware()['success'], 'Accepted a kernel with an existing but mismatched hash');
file_put_contents("$work/boot/boot/vmlinuz.sha256", hash_file('sha256', "$work/boot/boot/vmlinuz"));
check(!$manager->verifyFirmware()['success'], 'Accepted a locally recomputed hash with a stale signature');
echo "PASS firmware staging, verification, download, apply and cleanup\n";
