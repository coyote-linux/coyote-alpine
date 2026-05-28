<?php

namespace Coyote\System;

/**
 * Privileged command executor for system configuration.
 *
 * This class provides a safe interface for executing privileged operations
 * via the coyote-apply-helper script and doas. It handles:
 * - Writing to protected system files (/etc/*)
 * - Running privileged network commands (ip, sysctl)
 * - Managing network daemons (udhcpc, pppd)
 *
 * All operations are logged via syslog for audit purposes.
 */
class PrivilegedExecutor
{
    /** @var string Path to the apply helper script */
    private const HELPER = '/opt/coyote/bin/coyote-apply-helper';

    /** @var string Temporary directory for staging files */
    private const TEMP_DIR = '/tmp/coyote-apply';

    /**
     * Execute a privileged command via the apply helper.
     *
     * @param string $command The helper command to run
     * @param array $args Arguments for the command
     * @return array{success: bool, output: string, code: int}
     */
    public function execute(string $command, array $args = []): array
    {
        // Build the command line
        $cmdLine = escapeshellarg(self::HELPER) . ' ' . escapeshellarg($command);
        if (posix_getuid() !== 0) {
            $cmdLine = 'doas ' . $cmdLine;
        }

        foreach ($args as $arg) {
            $cmdLine .= ' ' . escapeshellarg($arg);
        }

        // Execute
        $output = [];
        $returnCode = 0;
        exec($cmdLine . ' 2>&1', $output, $returnCode);

        return [
            'success' => $returnCode === 0,
            'output' => implode("\n", $output),
            'code' => $returnCode,
        ];
    }

    /**
     * Write content to a protected system file.
     *
     * The content is first written to a temp file, then the helper
     * copies it to the destination with proper permissions.
     *
     * @param string $destination The target file path (must be in allowlist)
     * @param string $content The content to write
     * @return array{success: bool, output: string}
     */
    public function writeFile(string $destination, string $content): array
    {
        // Ensure temp directory exists
        if (!is_dir(self::TEMP_DIR)) {
            mkdir(self::TEMP_DIR, 0755, true);
        }

        // Write to temp file
        $tempFile = self::TEMP_DIR . '/file-' . uniqid() . '.tmp';

        if (file_put_contents($tempFile, $content) === false) {
            return [
                'success' => false,
                'output' => 'Failed to write temp file',
            ];
        }

        // Make readable by root
        chmod($tempFile, 0644);

        // Call helper to copy to destination
        $result = $this->execute('write-file', [$destination, $tempFile]);

        // Clean up temp file on failure (helper removes it on success)
        if (!$result['success'] && file_exists($tempFile)) {
            unlink($tempFile);
        }

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Persist the validated running system configuration to /mnt/config/system.json.
     *
     * @param string $sourcePath Source config path, normally /tmp/running-config/system.json
     * @return array{success: bool, output: string}
     */
    public function writeSystemConfig(string $sourcePath): array
    {
        $result = $this->execute('write-system-config', [$sourcePath]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Create a symlink at a protected location.
     *
     * @param string $destination The symlink path (must be in allowlist)
     * @param string $target The target the symlink points to
     * @return array{success: bool, output: string}
     */
    public function writeSymlink(string $destination, string $target): array
    {
        $result = $this->execute('write-symlink', [$destination, $target]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Set the Linux root password hash in /etc/shadow.
     *
     * @param string $hash SHA-512 crypt password hash
     * @return array{success: bool, output: string}
     */
    public function setRootPasswordHash(string $hash): array
    {
        if (!is_dir(self::TEMP_DIR)) {
            mkdir(self::TEMP_DIR, 0755, true);
        }

        $tempFile = self::TEMP_DIR . '/root-password-' . uniqid('', true) . '.hash';
        if (file_put_contents($tempFile, $hash . "\n") === false) {
            return [
                'success' => false,
                'output' => 'Failed to write root password hash temp file',
            ];
        }

        chmod($tempFile, 0600);

        $result = $this->execute('set-root-password-hash', [$tempFile]);

        if (file_exists($tempFile)) {
            unlink($tempFile);
        }

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Set the system hostname.
     *
     * @param string $hostname The hostname to set
     * @return array{success: bool, output: string}
     */
    public function setHostname(string $hostname): array
    {
        $result = $this->execute('set-hostname', [$hostname]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Run an ip command.
     *
     * @param string ...$args Arguments for the ip command
     * @return array{success: bool, output: string, code: int}
     */
    public function ip(string ...$args): array
    {
        return $this->execute('ip', $args);
    }

    /**
     * Run a sysctl command.
     *
     * @param string ...$args Arguments for the sysctl command
     * @return array{success: bool, output: string, code: int}
     */
    public function sysctl(string ...$args): array
    {
        return $this->execute('sysctl', $args);
    }

    /**
     * Load a kernel module.
     *
     * @param string $module Module name (must be in allowlist)
     * @return array{success: bool, output: string}
     */
    public function modprobe(string $module): array
    {
        $result = $this->execute('modprobe', [$module]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Control a service via rc-service.
     *
     * @param string $service Service name (must be in allowlist)
     * @param string $action Action to perform (start, stop, restart, reload)
     * @return array{success: bool, output: string, code: int}
     */
    public function rcService(string $service, string $action): array
    {
        return $this->execute('rc-service', [$service, $action]);
    }

    /**
     * Start/stop dhcpcd DHCP client.
     *
     * @param string ...$args Arguments for dhcpcd
     * @return array{success: bool, output: string, code: int}
     */
    public function dhcpcd(string ...$args): array
    {
        return $this->execute('dhcpcd', $args);
    }

    /**
     * Start a PPPoE client.
     *
     * @param string ...$args Arguments for pppd
     * @return array{success: bool, output: string, code: int}
     */
    public function pppd(string ...$args): array
    {
        return $this->execute('pppd', $args);
    }

    /**
     * Kill a process by PID.
     *
     * @param int $pid Process ID
     * @return array{success: bool, output: string}
     */
    public function killPid(int $pid): array
    {
        $result = $this->execute('kill-pid', [(string)$pid]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Kill processes matching a pattern.
     *
     * @param string $pattern Pattern to match
     * @return array{success: bool, output: string}
     */
    public function pkillPattern(string $pattern): array
    {
        $result = $this->execute('pkill-pattern', [$pattern]);

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Reboot the system.
     *
     * @return array{success: bool, output: string}
     */
    public function reboot(): array
    {
        $result = $this->execute('reboot');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Shutdown the system.
     *
     * @return array{success: bool, output: string}
     */
    public function poweroff(): array
    {
        $result = $this->execute('poweroff');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Create the certificate store directory tree and index file.
     *
     * @return array{success: bool, output: string}
     */
    public function initCertStore(): array
    {
        $result = $this->execute('init-cert-store');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    public function initFirmwareStaging(): array
    {
        $result = $this->execute('init-firmware-staging');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Remount /mnt/config read-write.
     *
     * @return array{success: bool, output: string}
     */
    public function mountConfigRw(): array
    {
        $result = $this->execute('mount-rw');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }

    /**
     * Remount /mnt/config read-only.
     *
     * @return array{success: bool, output: string}
     */
    public function mountConfigRo(): array
    {
        $result = $this->execute('mount-ro');

        return [
            'success' => $result['success'],
            'output' => $result['output'],
        ];
    }
}
