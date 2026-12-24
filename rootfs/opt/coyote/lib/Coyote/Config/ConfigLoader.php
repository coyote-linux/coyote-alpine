<?php

namespace Coyote\Config;

/**
 * Decode system configuration without modifying its source.
 */
class ConfigLoader
{
    public function load(string $path): array
    {
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException("Not a regular configuration file: {$path}");
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Cannot read configuration file: {$path}");
        }

        return $this->loadFromString($content);
    }

    public function loadFromString(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new \RuntimeException('Expected a configuration object');
        }

        // Normalize legacy keys once so boot and live Apply see the same data.
        if (is_array($data['network']['interfaces'] ?? null)) {
            foreach ($data['network']['interfaces'] as &$iface) {
                if (is_array($iface) && isset($iface['address']) && $iface['address'] !== ''
                    && (!array_key_exists('addresses', $iface) || $iface['addresses'] === [])) {
                    $iface['addresses'] = [$iface['address']];
                    unset($iface['address']);
                }
            }
            unset($iface);
        }

        if (is_array($data['system'] ?? null) && !array_key_exists('nameservers', $data['system'])
            && isset($data['network']['dns'])) {
            $dns = $data['network']['dns'];
            $data['system']['nameservers'] = $dns['nameservers'] ?? $dns;
        }
        if (is_string($data['system']['nameservers'] ?? null)) {
            $data['system']['nameservers'] = [$data['system']['nameservers']];
        }

        // Earlier DHCP installers serialized a missing DNS server as [""].
        if (($data['system']['nameservers'] ?? null) === ['']) {
            $data['system']['nameservers'] = [];
        }

        return $data;
    }
}
