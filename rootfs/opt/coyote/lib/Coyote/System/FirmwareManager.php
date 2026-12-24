<?php

namespace Coyote\System;

use RuntimeException;

class FirmwareManager
{
    private const VERSION_FILE = '/etc/coyote/version';
    private const UPDATE_CHECK_URL = 'https://update.coyotelinux.com/latest.json';
    private const DOWNLOAD_CHUNK_SIZE = 1048576;
    public const MIN_SIZE = 10 * 1048576;
    public const MAX_SIZE = 128 * 1048576;
    public const MAX_CHECKSUM_SIZE = 4096;
    public const SIGNATURE_SIZE = 64;
    private const MAX_EXPANDED_SIZE = 160 * 1048576;
    private const COMPONENTS = ['vmlinuz', 'initramfs.img', 'firmware.squashfs'];
    private const TEMP_DIR = '/var/tmp';

    public function __construct(
        private readonly PrivilegedExecutor $priv = new PrivilegedExecutor(),
        private readonly string $stagingDir = '/mnt/config/firmware-staging',
        private readonly string $publicKey = '/etc/coyote/keys/firmware-signing.pub',
        private readonly string $bootDir = '/mnt/boot',
        private readonly string $progressFile = '/tmp/coyote-firmware-download-progress.json'
    ) {
    }

    public function getCurrentVersion(): string
    {
        if (file_exists(self::VERSION_FILE)) {
            $version = trim(file_get_contents(self::VERSION_FILE));
            return $version ?: '4.0.0';
        }
        return '4.0.0';
    }

    public function checkForUpdates(): array
    {
        $currentVersion = $this->getCurrentVersion();

        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'user_agent' => 'CoyoteLinux/' . $currentVersion,
            ],
        ]);

        $response = @file_get_contents(self::UPDATE_CHECK_URL, false, $context, 0, 65536);

        if ($response === false) {
            return [
                'success' => false,
                'error' => 'Failed to connect to update server',
            ];
        }

        $data = json_decode($response, true);

        if (!is_array($data) || !is_string($data['version'] ?? null)) {
            return [
                'success' => false,
                'error' => 'Invalid response from update server',
            ];
        }

        foreach (['url', 'checksum', 'checksum_url', 'sha256_url', 'signature_url'] as $field) {
            if (isset($data[$field]) && !is_string($data[$field])) {
                return ['success' => false, 'error' => 'Invalid update metadata'];
            }
        }
        if (isset($data['size']) && !is_int($data['size'])) {
            return ['success' => false, 'error' => 'Invalid update size'];
        }

        $available = version_compare($data['version'], $currentVersion, '>');
        $url = $data['url'] ?? '';

        return [
            'success' => true,
            'available' => $available,
            'current_version' => $currentVersion,
            'latest_version' => $data['version'],
            'url' => $url,
            'checksum' => $data['checksum'] ?? '',
            'checksum_url' => $data['checksum_url'] ?? $data['sha256_url'] ?? ($url !== '' ? $url . '.sha256' : ''),
            'signature_url' => $data['signature_url'] ?? ($url !== '' ? $url . '.sig' : ''),
            'size' => $data['size'] ?? 0,
        ];
    }

    public function getDownloadProgress(): array
    {
        $default = [
            'active' => false,
            'success' => null,
            'phase' => 'idle',
            'message' => 'No firmware download in progress',
            'percent' => 0.0,
            'downloaded_bytes' => 0,
            'total_bytes' => 0,
            'error' => null,
            'updated_at' => null,
        ];

        if (!is_file($this->progressFile)) {
            return $default;
        }

        $raw = @file_get_contents($this->progressFile);
        if (!is_string($raw) || $raw === '') {
            return $default;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $default;
        }

        return array_merge($default, $decoded);
    }

    public function downloadUpdate(
        string $url,
        ?string $expectedChecksum = null,
        ?int $expectedSize = null,
        ?string $checksumUrl = null,
        ?string $signatureUrl = null,
        ?callable $progressCallback = null
    ): array {
        $total = $expectedSize ?? 0;
        $size = 0;
        $progress = function (string $phase, string $message, float $percent) use ($progressCallback, $total, &$size): void {
            $this->publishDownloadProgress([
                'active' => !in_array($phase, ['completed', 'error'], true),
                'success' => $phase === 'error' ? false : ($phase === 'completed' ? true : null),
                'phase' => $phase,
                'message' => $message,
                'percent' => $percent,
                'downloaded_bytes' => $size,
                'total_bytes' => $total,
                'error' => $phase === 'error' ? $message : null,
            ], $progressCallback);
        };

        $temp = null;
        try {
            $progress('preparing', 'Downloading firmware checksum and signature', 1);
            $filename = basename((string)parse_url($url, PHP_URL_PATH));
            $this->checkFilename($filename);
            if ($total !== 0) {
                $this->checkSize($total);
            }

            $checksum = $this->downloadSidecar($checksumUrl ?: $url . '.sha256', self::MAX_CHECKSUM_SIZE);
            $digest = $this->parseChecksum($checksum);
            if ($expectedChecksum !== null && $expectedChecksum !== ''
                && !hash_equals('sha256:' . $digest, strtolower($expectedChecksum))) {
                throw new RuntimeException('Update metadata does not match the firmware checksum');
            }
            $signature = $this->downloadSidecar($signatureUrl ?: $url . '.sig', self::SIGNATURE_SIZE);
            if (strlen($signature) !== self::SIGNATURE_SIZE) {
                throw new RuntimeException('Invalid firmware signature size');
            }

            // Never keep the config partition writable while waiting for the network.
            $this->checkSpace(self::TEMP_DIR, $total ?: self::MAX_SIZE);
            $input = $this->openDownload($url, 300);
            $temp = self::TEMP_DIR . '/coyote-download-' . bin2hex(random_bytes(16));
            $output = @fopen($temp, 'xb');
            if (!$output) {
                fclose($input);
                throw new RuntimeException('Cannot create temporary firmware download in /var/tmp');
            }
            try {
                $lastPublished = 0;
                while (!feof($input)) {
                    $chunk = @fread($input, self::DOWNLOAD_CHUNK_SIZE);
                    if ($chunk === false || ($chunk === '' && !feof($input))) {
                        throw new RuntimeException('Firmware download interrupted');
                    }
                    $size += strlen($chunk);
                    if ($size > ($total ?: self::MAX_SIZE)) {
                        throw new RuntimeException('Firmware download exceeds the expected size or 128 MiB limit');
                    }
                    if (@fwrite($output, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('Insufficient space to download firmware in /var/tmp');
                    }
                    if (microtime(true) - $lastPublished >= 0.25) {
                        $progress('downloading', 'Downloading firmware archive', $total ? 5 + 80 * $size / $total : 5);
                        $lastPublished = microtime(true);
                    }
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            if ($total && $size !== $total) {
                throw new RuntimeException('Firmware download size does not match update metadata');
            }
            $progress('verifying_signature', 'Checking firmware signatures and checksums', 90);
            $result = $this->stageArchive($temp, $filename, $checksum, $signature);
            $progress('completed', 'Firmware verified and staged successfully', 100);
            return $result;
        } catch (RuntimeException $error) {
            $progress('error', $error->getMessage(), 0);
            return ['success' => false, 'error' => $error->getMessage()];
        } finally {
            if ($temp !== null) {
                @unlink($temp);
            }
        }
    }

    public function uploadUpdate(array $archive, array $checksum = [], array $signature = []): array
    {
        try {
            foreach (['archive' => $archive, 'checksum' => $checksum, 'signature' => $signature] as $label => $file) {
                $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
                if ($error !== UPLOAD_ERR_OK) {
                    $reason = match ($error) {
                        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'exceeds the upload size limit of 128 MiB',
                        UPLOAD_ERR_PARTIAL => 'was only partially uploaded',
                        UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'could not be saved in /var/tmp. Check free space',
                        UPLOAD_ERR_NO_FILE => 'is required',
                        default => 'upload failed',
                    };
                    throw new RuntimeException("Firmware $label $reason");
                }
                if (!is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
                    || !is_string($file['name'] ?? null)) {
                    throw new RuntimeException("Invalid firmware $label upload");
                }
            }

            $name = $archive['name'];
            $this->checkFilename($name);
            if ($checksum['name'] !== $name . '.sha256' || $signature['name'] !== $name . '.sig') {
                throw new RuntimeException('Select the matching .tar.gz.sha256 and .tar.gz.sig files');
            }
            return $this->stageArchive(
                $archive['tmp_name'],
                $name,
                $this->readSidecar($checksum['tmp_name'], self::MAX_CHECKSUM_SIZE),
                $this->readSidecar($signature['tmp_name'], self::SIGNATURE_SIZE)
            );
        } catch (RuntimeException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
    }

    /** CLI input must be a local file with adjacent release sidecars. */
    public function stageLocalUpdate(string $path): array
    {
        try {
            $this->checkFilename(basename($path));
            if (!stream_is_local($path) || !is_file($path) || is_link($path)) {
                throw new RuntimeException('A regular local firmware archive is required');
            }
            return $this->stageArchive(
                $path,
                basename($path),
                $this->readSidecar($path . '.sha256', self::MAX_CHECKSUM_SIZE),
                $this->readSidecar($path . '.sig', self::SIGNATURE_SIZE)
            );
        } catch (RuntimeException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
    }

    private function stageArchive(string $source, string $name, string $checksum, string $signature): array
    {
        $size = (int)filesize($source);
        $this->checkSize($size);
        $digest = $this->parseChecksum($checksum);
        if (strlen($signature) !== self::SIGNATURE_SIZE) {
            throw new RuntimeException('Invalid firmware signature size');
        }

        return $this->withStagingLock(function () use ($source, $name, $size, $digest, $signature): array {
            if ($this->stagedArchives()) {
                throw new RuntimeException('Discard the staged update before staging another one');
            }
            $this->checkSpace(dirname($this->stagingDir), $size);
            $path = $this->stagingDir . '/' . $name;
            $part = $path . '.part';
            $this->withConfigWritable(function () use ($source, $part, $size, $digest, $name, $signature): void {
                if (!is_dir($this->stagingDir) || !is_writable($this->stagingDir)) {
                    if (!$this->priv->initFirmwareStaging()['success']) {
                        throw new RuntimeException('Cannot initialize firmware staging directory');
                    }
                }

                // A stale flag must never activate a newly staged archive.
                $this->removeFiles([$this->stagingDir . '/.apply', $part, $part . '.sha256', $part . '.sig']);
                try {
                    $this->copyArchive($source, $part, $size);
                    $this->writeNewFile($part . '.sha256', $digest . '  ' . $name . "\n");
                    $this->writeNewFile($part . '.sig', $signature);
                } catch (RuntimeException $error) {
                    $this->removeFiles([$part, $part . '.sha256', $part . '.sig']);
                    throw $error;
                }
            });

            try {
                $this->verifyArchive($part);
                // Publish the archive last so a partial set is never selectable.
                $this->withConfigWritable(function () use ($part, $path): void {
                    foreach (['.sha256', '.sig', ''] as $suffix) {
                        if (!@rename($part . $suffix, $path . $suffix)) {
                            throw new RuntimeException('Failed to finalize staged firmware files');
                        }
                    }
                });
            } catch (RuntimeException $error) {
                $this->withConfigWritable(function () use ($part, $path): void {
                    $this->removeFiles([$part, $part . '.sha256', $part . '.sig', $path . '.sha256', $path . '.sig', $path]);
                });
                throw $error;
            }

            return ['success' => true, 'path' => $path, 'size' => $size];
        });
    }

    private function copyArchive(string $source, string $destination, int $size): void
    {
        $input = @fopen($source, 'rb');
        $output = @fopen($destination, 'xb');
        try {
            if (!$input || !$output || @stream_copy_to_stream($input, $output, $size + 1) !== $size
                || !fflush($output) || !chmod($destination, 0644)) {
                throw new RuntimeException('Failed to copy firmware to the config partition');
            }
        } finally {
            if ($input) {
                fclose($input);
            }
            if ($output) {
                fclose($output);
            }
        }
    }

    public function getStagedUpdate(): ?array
    {
        $files = $this->stagedArchives();
        if (!$files) {
            return null;
        }
        $path = $files[0];
        return [
            'path' => $path,
            'filename' => basename($path),
            'size' => (int)@filesize($path),
            'date' => date('Y-m-d H:i:s', (int)@filemtime($path)),
            'ambiguous' => count($files) !== 1,
        ];
    }

    private function stagedArchives(): array
    {
        return glob($this->stagingDir . '/*.tar.gz') ?: [];
    }

    public function clearStaged(): bool
    {
        if (!is_dir($this->stagingDir)) {
            return true;
        }
        try {
            $this->withStagingLock(function (): array {
                $this->withConfigWritable(function (): void {
                    $this->removeFiles([$this->stagingDir . '/.apply']);
                    $files = glob($this->stagingDir . '/*.tar.gz*');
                    if ($files === false) {
                        throw new RuntimeException('Cannot list staged firmware files');
                    }
                    $this->removeFiles($files);
                });
                return [];
            });
            return true;
        } catch (RuntimeException $error) {
            return false;
        }
    }

    public function applyUpdate(): array
    {
        try {
            return $this->withStagingLock(function (): array {
                $this->verifyStagedArchive();
                $flag = $this->stagingDir . '/.apply';
                if (file_exists($flag) || is_link($flag)) {
                    throw new RuntimeException('Firmware activation is already pending. Reboot or discard this update');
                }
                try {
                    $this->withConfigWritable(function () use ($flag): void {
                        $this->writeNewFile($flag, date('c'));
                    });
                    $result = $this->priv->reboot();
                    if (!$result['success']) {
                        throw new RuntimeException('Failed to trigger reboot: ' . $result['output']);
                    }
                } catch (RuntimeException $error) {
                    $this->withConfigWritable(fn() => $this->removeFiles([$flag]));
                    throw $error;
                }

                return ['success' => true];
            });
        } catch (RuntimeException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
    }

    public function hasPreviousFirmware(): bool
    {
        foreach (['boot/vmlinuz.prev', 'boot/initramfs.gz.prev', $this->previousImage()] as $path) {
            if (file_exists($this->bootDir . '/' . $path)) {
                return true;
            }
        }
        return false;
    }

    /** Match the boot menu's fallback for releases staged by older firmware. */
    private function previousImage(): string
    {
        if (!file_exists($this->bootDir . '/firmware/previous.squashfs')
            && is_file($this->bootDir . '/firmware/backup.squashfs')) {
            return 'firmware/backup.squashfs';
        }
        return 'firmware/previous.squashfs';
    }

    /** Check the actual on-disk boot set or the complete staged release. */
    public function verifyFirmware(string $slot = 'current'): array
    {
        try {
            if ($slot === 'staged') {
                return $this->withStagingLock(function (): array {
                    $this->verifyStagedArchive();
                    return ['success' => true];
                });
            }
            $paths = match ($slot) {
                'current' => ['boot/vmlinuz', 'boot/initramfs.gz', 'firmware/current.squashfs'],
                'previous' => ['boot/vmlinuz.prev', 'boot/initramfs.gz.prev', $this->previousImage()],
                default => throw new RuntimeException('Choose current, previous or staged firmware'),
            };
            foreach ($paths as $path) {
                $this->verifySignedFile($this->bootDir . '/' . $path, $path);
            }
            return ['success' => true];
        } catch (RuntimeException $error) {
            return ['success' => false, 'error' => $error->getMessage()];
        }
    }

    private function verifyStagedArchive(): void
    {
        $files = $this->stagedArchives();
        if (count($files) !== 1 || is_link($this->stagingDir)) {
            throw new RuntimeException('Exactly one staged firmware archive is required');
        }
        $this->checkFilename(basename($files[0]));
        $this->verifyArchive($files[0]);
    }

    private function verifySignedFile(string $path, string $label): void
    {
        if (!is_file($path) || is_link($path) || filesize($path) <= 0 || filesize($path) > self::MAX_EXPANDED_SIZE) {
            throw new RuntimeException("Missing or invalid $label");
        }
        try {
            $checksum = $this->parseChecksum($this->readSidecar($path . '.sha256', self::MAX_CHECKSUM_SIZE));
            $actual = @hash_file('sha256', $path);
            if (!$actual || !hash_equals($checksum, $actual)) {
                throw new RuntimeException('SHA-256 checksum mismatch');
            }
            if (!is_file($this->publicKey) || !is_readable($this->publicKey)) {
                throw new RuntimeException('Firmware signing public key is unavailable');
            }
            $signature = $this->readSidecar($path . '.sig', self::SIGNATURE_SIZE);
            if (strlen($signature) !== self::SIGNATURE_SIZE) {
                throw new RuntimeException('Invalid signature size');
            }
            exec(
                '/usr/bin/openssl pkeyutl -verify -pubin -inkey ' . escapeshellarg($this->publicKey)
                . ' -rawin -in ' . escapeshellarg($path) . ' -sigfile ' . escapeshellarg($path . '.sig') . ' 2>&1',
                $output,
                $status
            );
            if ($status !== 0) {
                throw new RuntimeException('Ed25519 signature verification failed');
            }
        } catch (RuntimeException $error) {
            throw new RuntimeException($label . ': ' . $error->getMessage());
        }
    }

    private function verifyArchive(string $path): void
    {
        $this->checkSize((int)@filesize($path));
        // Authenticate before passing any bytes to tar.
        $this->verifySignedFile($path, 'Firmware archive');

        $expected = [];
        foreach (self::COMPONENTS as $component) {
            $expected[$component] = self::MAX_EXPANDED_SIZE;
            $expected[$component . '.sha256'] = self::MAX_CHECKSUM_SIZE;
            $expected[$component . '.sig'] = self::SIGNATURE_SIZE;
        }
        $tar = 'LC_ALL=C /bin/tar ';
        $list = @popen($tar . '-tvzf ' . escapeshellarg($path) . ' 2>&1', 'r');
        if (!$list) {
            throw new RuntimeException('Cannot inspect the firmware archive');
        }

        $remaining = $expected;
        $expanded = 0;
        try {
            // Both BusyBox and GNU tar print mode, owner, size, date, time and name.
            while (($line = fgets($list, 512)) !== false) {
                if (!preg_match('/^-[^ ]+\s+\S+\s+(\d+)\s+\S+\s+\S+\s+(\S+)$/D', rtrim($line, "\r\n"), $match)) {
                    throw new RuntimeException('Invalid archive entry. Only regular files are allowed');
                }
                $name = $match[2];
                $size = (int)$match[1];
                if (!isset($remaining[$name]) || $size <= 0 || $size > $remaining[$name]) {
                    throw new RuntimeException('Unexpected, duplicated or incorrectly sized firmware archive entry');
                }
                $expanded += $size;
                if ($expanded > self::MAX_EXPANDED_SIZE) {
                    throw new RuntimeException('Expanded firmware archive exceeds 160 MiB');
                }
                unset($remaining[$name]);
            }
        } finally {
            $status = pclose($list);
        }
        if ($status !== 0 || $remaining) {
            throw new RuntimeException('Invalid archive or missing firmware components, signatures or checksums');
        }

        $this->checkSpace(self::TEMP_DIR, $expanded);
        $scratch = self::TEMP_DIR . '/coyote-verify-' . bin2hex(random_bytes(16));
        if (!@mkdir($scratch, 0700)) {
            throw new RuntimeException('Cannot create firmware verification directory in /var/tmp');
        }
        try {
            exec(
                $tar . '-xzf ' . escapeshellarg($path) . ' -C ' . escapeshellarg($scratch)
                . ' ' . implode(' ', array_keys($expected)) . ' 2>&1',
                $output,
                $status
            );
            if ($status !== 0) {
                throw new RuntimeException('Cannot extract firmware for verification. Check /var/tmp free space');
            }
            foreach (self::COMPONENTS as $component) {
                $this->verifySignedFile($scratch . '/' . $component, $component);
            }
        } finally {
            foreach ($expected as $name => $limit) {
                @unlink($scratch . '/' . $name);
            }
            @rmdir($scratch);
        }
    }

    private function checkFilename(string $name): void
    {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,180}\.tar\.gz\z/', $name)) {
            throw new RuntimeException('Select a signed firmware .tar.gz archive');
        }
    }

    private function checkSize(int $size): void
    {
        if ($size < self::MIN_SIZE || $size > self::MAX_SIZE) {
            throw new RuntimeException('Firmware archive must be between 10 and 128 MiB');
        }
    }

    private function checkSpace(string $directory, int $bytes): void
    {
        $free = @disk_free_space($directory);
        if ($free === false || $free < $bytes + 1048576) {
            throw new RuntimeException("Insufficient free space in $directory for firmware");
        }
    }

    private function readSidecar(string $path, int $limit): string
    {
        $label = $limit === self::SIGNATURE_SIZE ? 'signature (.sig)' : 'checksum (.sha256)';
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException("Missing firmware $label file");
        }
        $contents = @file_get_contents($path, false, null, 0, $limit + 1);
        if ($contents === false || $contents === '' || strlen($contents) > $limit) {
            throw new RuntimeException("Invalid firmware $label file");
        }
        return $contents;
    }

    private function parseChecksum(string $contents): string
    {
        // Build-time sha256sum paths can differ from installed/staged filenames.
        if (!preg_match('/\A([a-f0-9]{64})(?: +[^\r\n\x00]+)?\n?\z/', $contents, $match)) {
            throw new RuntimeException('Invalid firmware SHA-256 checksum file');
        }
        return $match[1];
    }

    private function openDownload(string $url, int $timeout)
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('A valid HTTPS firmware URL is required');
        }
        $context = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'follow_location' => 0,
                'user_agent' => 'CoyoteLinux/' . $this->getCurrentVersion(),
            ],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if (!$stream) {
            throw new RuntimeException('Cannot download firmware or verification files from the update server');
        }
        return $stream;
    }

    private function downloadSidecar(string $url, int $limit): string
    {
        $input = $this->openDownload($url, 30);
        try {
            $data = @stream_get_contents($input, $limit + 1);
            if ($data === false || $data === '' || strlen($data) > $limit || !feof($input)) {
                throw new RuntimeException('Missing, truncated or oversized firmware verification file');
            }
            return $data;
        } finally {
            fclose($input);
        }
    }

    private function withStagingLock(callable $operation): array
    {
        // A directory lock works on read-only ext4 and is shared by CLI, TUI and FastCGI.
        $lock = @fopen(dirname($this->stagingDir), 'r');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot lock firmware staging. Check the config partition or try again later');
        }
        try {
            clearstatcache();
            if (is_link($this->stagingDir)) {
                throw new RuntimeException('Invalid firmware staging directory');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    private function withConfigWritable(callable $operation): void
    {
        // Serialize the short remount windows with config saves and backups.
        ConfigLock::run(function () use ($operation): void {
            if (!$this->priv->mountConfigRw()['success']) {
                throw new RuntimeException('Cannot remount the config partition read-write');
            }
            try {
                $operation();
            } finally {
                if (!$this->priv->mountConfigRo()['success']) {
                    throw new RuntimeException('Cannot restore the config partition to read-only');
                }
            }
        });
    }

    private function removeFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
                throw new RuntimeException('Failed to remove staged firmware files');
            }
        }
    }

    private function writeNewFile(string $path, string $data): void
    {
        $file = @fopen($path, 'xb');
        if (!$file) {
            throw new RuntimeException('Cannot create firmware metadata file');
        }
        try {
            if (@fwrite($file, $data) !== strlen($data) || !fflush($file) || !chmod($path, 0644)) {
                throw new RuntimeException('Cannot save firmware metadata file');
            }
        } finally {
            fclose($file);
        }
    }

    private function publishDownloadProgress(array $progress, ?callable $progressCallback): void
    {
        $progress['updated_at'] = date('c');
        $json = json_encode($progress);
        $temp = is_string($json) ? @tempnam(dirname($this->progressFile), 'coyote-progress-') : false;
        if ($temp !== false) {
            if (@file_put_contents($temp, $json) !== strlen($json) || !@rename($temp, $this->progressFile)) {
                @unlink($temp);
            }
        }
        if ($progressCallback !== null) {
            $progressCallback($progress);
        }
    }
}
