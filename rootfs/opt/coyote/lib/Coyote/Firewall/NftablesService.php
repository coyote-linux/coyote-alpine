<?php

namespace Coyote\Firewall;

use Coyote\Util\Logger;
use Coyote\System\PrivilegedExecutor;

/**
 * Core interface to nftables command.
 *
 * Handles atomic ruleset loading, JSON queries, validation, and basic operations.
 * This replaces the legacy iptables approach with nftables for Coyote Linux 4.
 */
class NftablesService
{
    /** @var string Path to nft binary */
    private string $nft = '/usr/sbin/nft';

    /** @var string Directory for storing ruleset files */
    private string $rulesetDir = '/var/lib/coyote/firewall';

    /** @var Logger */
    private Logger $logger;

    private PrivilegedExecutor $executor;

    private string $lastError = '';

    /**
     * Create a new NftablesService instance.
     */
    public function __construct()
    {
        $this->logger = new Logger('coyote-nftables');

        $this->executor = new PrivilegedExecutor();
    }

    /** Validate and apply the same in-memory bytes without any privileged path lookup. */
    public function submitRuleset(string $rules, bool $checkOnly = false): bool
    {
        $this->lastError = '';
        $operation = $checkOnly ? 'nft-check' : 'nft-load';
        $result = $this->executor->execute($operation, [], $rules);
        if (!$result['success']) {
            $this->lastError = $result['output'];
            $this->logger->error("{$operation} failed: " . $this->lastError);
        }
        return $result['success'];
    }

    public function loadRuleset(string $path, bool $checkOnly = false): bool
    {
        $rules = !is_link($path) && is_file($path) ? file_get_contents($path) : false;
        if ($rules === false) {
            $this->lastError = "Cannot read ruleset file: {$path}";
            return false;
        }
        return $this->submitRuleset($rules, $checkOnly);
    }

    public function validateRuleset(string $path): bool
    {
        return $this->loadRuleset($path, true);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * Flush all rules (emergency/reset).
     *
     * @return bool True if successful
     */
    public function flush(): bool
    {
        return $this->executor->execute('nft-flush')['success'];
    }

    /** @return array Ruleset as associative array, empty on failure */
    public function getRulesetJson(): array
    {
        $result = $this->executor->execute('nft-json');
        $data = $result['success'] ? json_decode($result['output'], true) : null;
        return is_array($data['nftables'] ?? null) && array_is_list($data['nftables']) ? $data : [];
    }

    public function getRulesetText(): ?string
    {
        $result = $this->executor->execute('nft-list');
        return $result['success'] ? $result['output'] : null;
    }

    /**
     * Check if nftables is available and working.
     *
     * @return bool True if available
     */
    public function isAvailable(): bool
    {
        if (!file_exists($this->nft)) {
            return false;
        }

        $cmd = sprintf('%s -v 2>&1', $this->nft);
        exec($cmd, $output, $returnCode);

        return $returnCode === 0;
    }

    /**
     * Get nftables version.
     *
     * @return string Version string or empty on failure
     */
    public function getVersion(): string
    {
        $cmd = sprintf('%s -v 2>&1', $this->nft);
        exec($cmd, $output, $returnCode);

        if ($returnCode === 0 && !empty($output)) {
            return trim($output[0]);
        }

        return '';
    }

    /**
     * Save current ruleset to file.
     *
     * @param string $path File path to save to
     * @return bool True if successful
     */
    public function saveRuleset(string $path): bool
    {
        $result = $this->executor->execute('nft-list');
        if (!$result['success']) {
            return false;
        }
        $ruleset = "flush ruleset\n\n" . $result['output'];

        $header = sprintf(
            "#!/usr/sbin/nft -f\n# Coyote Linux Firewall - Saved ruleset\n# Date: %s\n\n",
            date('Y-m-d H:i:s')
        );

        return $this->writeRuleset($path, $header . $ruleset);
    }

    /** The firewall state directory is shared with lighttpd, including during root CLI operations. */
    public function writeRuleset(string $path, string $rules): bool
    {
        $tmp = dirname($path) . '/.rules-' . bin2hex(random_bytes(12));
        $handle = fopen($tmp, 'xb');
        if (!$handle) {
            return false;
        }
        try {
            if (fwrite($handle, $rules) !== strlen($rules) || !fflush($handle) || !rename($tmp, $path)) {
                unlink($tmp);
                return false;
            }
            return true;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Inspect a single kernel snapshot. A failed query is different from an
     * empty ruleset. Only explicit inline rule counters measure traffic.
     */
    public function getRulesetStatus(): ?array
    {
        $ruleset = $this->getRulesetJson();
        if (!isset($ruleset['nftables'])) {
            return null;
        }

        $objects = ['tables' => 0, 'chains' => 0, 'rules' => 0, 'sets' => 0];
        $policies = $jumps = $counters = [];
        $nat = ['dnat' => 0, 'masquerade' => 0, 'snat' => 0];
        foreach ($ruleset['nftables'] as $item) {
            if (isset($item['table'])) {
                $objects['tables']++;
            } elseif (isset($item['set'])) {
                $objects['sets']++;
            } elseif (isset($item['chain'])) {
                $objects['chains']++;
                $chain = $item['chain'];
                $name = $chain['name'] ?? '';
                if (($chain['family'] ?? '') === 'inet' && ($chain['table'] ?? '') === 'filter'
                    && ($chain['type'] ?? '') === 'filter' && ($chain['hook'] ?? '') === $name
                    && in_array($name, ['input', 'forward'], true)) {
                    $policies[$name] = $chain['policy'] ?? null;
                }
            } elseif (isset($item['rule'])) {
                $objects['rules']++;
                $rule = $item['rule'];
                $table = ($rule['family'] ?? '') . ' ' . ($rule['table'] ?? '');
                $chain = $rule['chain'] ?? '';
                $key = "{$table}/{$chain}";
                foreach ($rule['expr'] ?? [] as $expr) {
                    if ($table === 'inet filter' && isset($expr['jump']['target'])) {
                        $jumps[$chain][$expr['jump']['target']] = true;
                    }
                    if ($table === 'inet nat' && is_array($expr)) {
                        foreach (array_intersect_key($expr, $nat) as $action => $_) {
                            $nat[$action]++;
                        }
                    }
                    $counter = $expr['counter'] ?? null;
                    if (isset($counter['packets'], $counter['bytes'])) {
                        $counters[$key] ??= ['packets' => 0, 'bytes' => 0];
                        $counters[$key]['packets'] += $counter['packets'];
                        $counters[$key]['bytes'] += $counter['bytes'];
                    }
                }
            }
        }

        // Match RulesetBuilder's hooked chains and both ACL dispatches.
        // A foreign table or flushed chains alone do not protect the router.
        return [
            'active' => isset($policies['input'], $policies['forward'],
                $jumps['input']['coyote-local-acls'], $jumps['forward']['coyote-user-acls']),
            'policies' => $policies,
            'object_counts' => $objects,
            'counters' => $counters,
            'nat' => $nat,
        ];
    }

    public function getCounters(): array
    {
        return $this->getRulesetStatus()['counters'] ?? [];
    }

    /**
     * Get rule counts by chain.
     *
     * @return array Chain names mapped to rule counts
     */
    public function getRuleCountsByChain(): array
    {
        $counts = [];
        $ruleset = $this->getRulesetJson();

        if (empty($ruleset) || !isset($ruleset['nftables'])) {
            return $counts;
        }

        foreach ($ruleset['nftables'] as $item) {
            if (isset($item['rule'])) {
                $chain = $item['rule']['chain'] ?? 'unknown';
                $table = $item['rule']['table'] ?? 'unknown';
                $key = "{$table}/{$chain}";

                if (!isset($counts[$key])) {
                    $counts[$key] = 0;
                }
                $counts[$key]++;
            }
        }

        return $counts;
    }

    /**
     * List all tables.
     *
     * @return array Table information
     */
    public function listTables(): array
    {
        $tables = [];
        $ruleset = $this->getRulesetJson();

        if (empty($ruleset) || !isset($ruleset['nftables'])) {
            return $tables;
        }

        foreach ($ruleset['nftables'] as $item) {
            if (isset($item['table'])) {
                $tables[] = [
                    'family' => $item['table']['family'],
                    'name' => $item['table']['name'],
                ];
            }
        }

        return $tables;
    }

    /**
     * List all chains in a table.
     *
     * @param string $family Address family (inet, ip, ip6)
     * @param string $table Table name
     * @return array Chain information
     */
    public function listChains(string $family, string $table): array
    {
        $chains = [];
        $ruleset = $this->getRulesetJson();

        if (empty($ruleset) || !isset($ruleset['nftables'])) {
            return $chains;
        }

        foreach ($ruleset['nftables'] as $item) {
            if (isset($item['chain'])) {
                $chain = $item['chain'];
                if ($chain['family'] === $family && $chain['table'] === $table) {
                    $chains[] = [
                        'name' => $chain['name'],
                        'type' => $chain['type'] ?? null,
                        'hook' => $chain['hook'] ?? null,
                        'priority' => $chain['prio'] ?? null,
                        'policy' => $chain['policy'] ?? null,
                    ];
                }
            }
        }

        return $chains;
    }

    /**
     * List elements in a set.
     *
     * @param string $family Address family
     * @param string $table Table name
     * @param string $set Set name
     * @return array Set elements
     */
    public function listSetElements(string $family, string $table, string $set): array
    {
        if ($family !== 'inet' || $table !== 'filter') {
            return [];
        }
        $result = $this->executor->execute('nft-set', [$set]);
        $data = $result['success'] ? json_decode($result['output'], true) : [];
        if (!isset($data['nftables'])) {
            return [];
        }

        foreach ($data['nftables'] as $item) {
            if (isset($item['set']['elem'])) {
                return $item['set']['elem'];
            }
        }

        return [];
    }

    /**
     * Add an element to a set dynamically.
     *
     * @param string $family Address family
     * @param string $table Table name
     * @param string $set Set name
     * @param string $element Element to add
     * @return bool True if successful
     */
    public function addSetElement(string $family, string $table, string $set, string $element): bool
    {
        return $family === 'inet' && $table === 'filter'
            && $this->executor->execute('nft-add', [$set, $element])['success'];
    }

    /**
     * Delete an element from a set dynamically.
     *
     * @param string $family Address family
     * @param string $table Table name
     * @param string $set Set name
     * @param string $element Element to delete
     * @return bool True if successful
     */
    public function deleteSetElement(string $family, string $table, string $set, string $element): bool
    {
        return $family === 'inet' && $table === 'filter'
            && $this->executor->execute('nft-delete', [$set, $element])['success'];
    }

    private function readConntrack(string $name): ?int
    {
        $value = @file_get_contents('/proc/sys/net/netfilter/nf_conntrack_' . $name);
        return $value !== false && preg_match('/^[0-9]+$/D', trim($value)) ? (int)$value : null;
    }

    public function getConnectionCount(): ?int
    {
        return $this->readConntrack('count');
    }

    public function getConnectionMax(): ?int
    {
        return $this->readConntrack('max');
    }

    /**
     * Get the ruleset directory path.
     *
     * @return string Directory path
     */
    public function getRulesetDir(): string
    {
        return $this->rulesetDir;
    }

    /**
     * Ensure the ruleset directory exists.
     *
     * @return bool True if directory exists or was created
     */
    public function ensureRulesetDir(): bool
    {
        if (is_dir($this->rulesetDir)) {
            return true;
        }

        return mkdir($this->rulesetDir, 0750, true);
    }
}
