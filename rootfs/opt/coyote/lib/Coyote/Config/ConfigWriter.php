<?php

namespace Coyote\Config;

/**
 * Publish a complete private configuration with a same-directory rename.
 */
class ConfigWriter
{
    public function write(string $path, array $data): bool
    {
        $json = $this->toString($data);
        $dir = dirname($path);
        $runtime = in_array($dir, ['/tmp/running-config', '/tmp/working-config', '/mnt/config/backups'], true);
        $persistent = $path === '/mnt/config/system.json';
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;

        if (is_link($dir) || is_link($path)) {
            throw new \RuntimeException("Refusing symlink in configuration path: {$path}");
        }
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0700, true)) {
                throw new \RuntimeException("Cannot create directory: {$dir}");
            }
            if ($runtime && $root && (!lchgrp($dir, 'lighttpd') || !lchown($dir, 'lighttpd'))) {
                throw new \RuntimeException("Cannot set directory ownership: {$dir}");
            }
        }

        $tempPath = $dir . '/.config-' . bin2hex(random_bytes(12));
        $mask = umask(0077);
        try {
            $file = fopen($tempPath, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new \RuntimeException("Cannot create temporary configuration in {$dir}");
        }

        try {
            if (fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                throw new \RuntimeException("Cannot write configuration file: {$path}");
            }
            if ($persistent && (!$root || !chgrp($tempPath, 'lighttpd'))) {
                throw new \RuntimeException('Cannot set persistent configuration ownership');
            }
            if ($runtime && $root && (!lchgrp($tempPath, 'lighttpd') || !lchown($tempPath, 'lighttpd'))) {
                throw new \RuntimeException("Cannot set configuration ownership: {$path}");
            }
            // The exclusive create already restricts runtime files to 0600.
            // Avoid privileged chmod following paths in web-writable directories.
            if (($persistent && !chmod($tempPath, 0640))
                || (fstat($file)['mode'] & 0777) !== ($persistent ? 0640 : 0600) || !fsync($file)) {
                throw new \RuntimeException("Cannot secure and sync configuration file: {$path}");
            }
            if (!rename($tempPath, $path)) {
                throw new \RuntimeException("Cannot finalize configuration file: {$path}");
            }
        } finally {
            fclose($file);
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }

        return true;
    }

    public function toString(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
