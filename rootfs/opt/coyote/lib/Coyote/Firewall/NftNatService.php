<?php

namespace Coyote\Firewall;

use Coyote\Util\Logger;

/**
 * NAT service for nftables.
 *
 * Handles masquerade, SNAT, DNAT, and NAT bypass rules
 * with interface resolution support.
 */
class NftNatService
{
    /** @var InterfaceResolver */
    private InterfaceResolver $resolver;

    /** @var Logger */
    private Logger $logger;

    /** @var array Masquerade rules */
    private array $masqueradeRules = [];

    /** @var array SNAT rules */
    private array $snatRules = [];

    /** @var array DNAT/port forward rules */
    private array $dnatRules = [];

    /** @var array NAT bypass rules */
    private array $bypassRules = [];

    /** @var array Filter rules for forwarded traffic */
    private array $forwardAclRules = [];

    /**
     * Create a new NftNatService instance.
     *
     * @param InterfaceResolver|null $resolver Optional resolver instance
     */
    public function __construct(?InterfaceResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new InterfaceResolver();
        $this->logger = new Logger('nft-nat');
    }

    /**
     * Load and process NAT configuration.
     *
     * @param array $firewallConfig Firewall configuration section
     * @param array $networkConfig Network configuration section
     * @return self
     */
    public function loadConfig(array $firewallConfig, array $networkConfig = []): self
    {
        $this->reset();

        if (!empty($networkConfig)) {
            $this->resolver->loadConfig($networkConfig);
        }

        $natConfig = $firewallConfig['nat'] ?? [];

        // Process bypass rules first (they take priority)
        $this->processBypassRules($natConfig['bypass'] ?? []);

        // Process masquerade rules
        $this->processMasqueradeRules($natConfig['masquerade'] ?? [], $natConfig);

        // Process SNAT rules
        $this->processSnatRules($natConfig['snat'] ?? []);

        // Process port forwards (DNAT)
        $this->processPortForwards($firewallConfig['port_forwards'] ?? []);

        return $this;
    }

    /**
     * Build NAT chain rules for RulesetBuilder.
     *
     * @return array Chain rules keyed by chain identifier
     */
    public function buildNatRules(): array
    {
        $chains = [];

        // Postrouting bypass rules
        if (!empty($this->bypassRules)) {
            $chains['inet nat/postrouting-bypass'] = $this->bypassRules;
        }

        // Postrouting masquerade rules
        $postroutingMasq = array_merge($this->masqueradeRules, $this->snatRules);
        if (!empty($postroutingMasq)) {
            $chains['inet nat/postrouting-masq'] = $postroutingMasq;
        }

        // Port forward (DNAT) rules
        if (!empty($this->dnatRules)) {
            $chains['inet nat/port-forward'] = $this->dnatRules;
        }

        // Filter rules for forwarded traffic
        if (!empty($this->forwardAclRules)) {
            $chains['inet filter/auto-forward-acl'] = $this->forwardAclRules;
        }

        return $chains;
    }

    /**
     * Process NAT bypass rules.
     *
     * Bypass rules prevent NAT from being applied to specific traffic,
     * typically used for site-to-site VPN or internal routing.
     *
     * @param array $bypassConfig Bypass rule configurations
     */
    private function processBypassRules(array $bypassConfig): void
    {
        foreach ($bypassConfig as $bypass) {
            $rule = $this->buildBypassRule($bypass);
            if ($rule) {
                $this->bypassRules[] = $rule;
            }
        }
    }

    /**
     * Build a single bypass rule.
     *
     * @param array $config Bypass rule configuration
     * @return string|null nftables rule or null if invalid
     */
    private function buildBypassRule(array $config): ?string
    {
        $source = $config['source'] ?? $config['src'] ?? null;
        $destination = $config['destination'] ?? $config['dst'] ?? null;
        $comment = $config['comment'] ?? null;

        if (!$source || !$destination) {
            $this->logger->warning('NAT bypass rule missing source or destination');
            return null;
        }

        $parts = [];

        // Source network
        $parts[] = "ip saddr {$source}";

        // Destination network
        $parts[] = "ip daddr {$destination}";

        // Return (skip NAT)
        $parts[] = 'return';

        // Comment (must come after action in nftables)
        if ($comment) {
            $parts[] = "comment \"{$comment}\"";
        }

        return implode(' ', $parts);
    }

    /**
     * Process masquerade rules.
     *
     * @param array $masqConfig Masquerade configurations
     * @param array $fullNatConfig Full NAT config for legacy format support
     */
    private function processMasqueradeRules(array $masqConfig, array $fullNatConfig = []): void
    {
        // Handle new format
        foreach ($masqConfig as $masq) {
            $rule = $this->buildMasqueradeRule($masq);
            if ($rule) {
                $this->masqueradeRules[] = $rule;
            }
        }

        // Handle legacy format (array without 'masquerade' key)
        if (empty($masqConfig) && !isset($fullNatConfig['masquerade'])) {
            foreach ($fullNatConfig as $key => $nat) {
                if (is_numeric($key) && is_array($nat) && isset($nat['interface'])) {
                    $rule = $this->buildMasqueradeRule($nat);
                    if ($rule) {
                        $this->masqueradeRules[] = $rule;
                    }
                }
            }
        }
    }

    /**
     * Build a single masquerade rule.
     *
     * @param array $config Masquerade configuration
     * @return string|null nftables rule or null if invalid
     */
    private function buildMasqueradeRule(array $config): ?string
    {
        $interface = $config['interface'] ?? $config['out_interface'] ?? null;
        $source = $config['source'] ?? $config['src'] ?? null;
        $enabled = $config['enabled'] ?? true;
        $comment = $config['comment'] ?? null;

        if (!$enabled) {
            return null;
        }

        if (!$interface) {
            $this->logger->warning('Masquerade rule missing interface');
            return null;
        }

        $parts = [];

        // Resolve interface (supports roles like 'wan')
        $interfaces = $this->resolver->resolve($interface);
        if (empty($interfaces)) {
            $interfaces = [$interface];
        }

        // Build rule for each resolved interface
        $rules = [];
        foreach ($interfaces as $iface) {
            $ruleParts = [];
            $ruleParts[] = "oifname \"{$iface}\"";

            // Source restriction
            if ($source) {
                $ruleParts[] = "ip saddr {$source}";
            }

            // Masquerade action
            $ruleParts[] = 'masquerade';

            // Comment (must come after action in nftables)
            if ($comment) {
                $ruleParts[] = "comment \"{$comment}\"";
            }

            $rules[] = implode(' ', $ruleParts);
        }

        // Return first rule (typically only one WAN interface)
        return $rules[0] ?? null;
    }

    /**
     * Process SNAT rules.
     *
     * @param array $snatConfig SNAT configurations
     */
    private function processSnatRules(array $snatConfig): void
    {
        foreach ($snatConfig as $snat) {
            $rule = $this->buildSnatRule($snat);
            if ($rule) {
                $this->snatRules[] = $rule;
            }
        }
    }

    /**
     * Build a single SNAT rule.
     *
     * @param array $config SNAT configuration
     * @return string|null nftables rule or null if invalid
     */
    private function buildSnatRule(array $config): ?string
    {
        $interface = $config['interface'] ?? $config['out_interface'] ?? null;
        $source = $config['source'] ?? $config['src'] ?? null;
        $toAddress = $config['to_address'] ?? $config['snat_to'] ?? null;
        $enabled = $config['enabled'] ?? true;
        $comment = $config['comment'] ?? null;

        if (!$enabled) {
            return null;
        }

        if (!$toAddress) {
            $this->logger->warning('SNAT rule missing to_address');
            return null;
        }

        $parts = [];

        // Output interface
        if ($interface) {
            $interfaces = $this->resolver->resolve($interface);
            $iface = $interfaces[0] ?? $interface;
            $parts[] = "oifname \"{$iface}\"";
        }

        // Source restriction
        if ($source) {
            $parts[] = "ip saddr {$source}";
        }

        // SNAT action (use 'snat ip to' for inet table disambiguation)
        $parts[] = "snat ip to {$toAddress}";

        // Comment (must come after action in nftables)
        if ($comment) {
            $parts[] = "comment \"{$comment}\"";
        }

        return implode(' ', $parts);
    }

    /**
     * Process port forward (DNAT) rules.
     *
     * @param array $portForwards Port forward configurations
     */
    private function processPortForwards(array $portForwards): void
    {
        foreach ($portForwards as $fwd) {
            if (!is_array($fwd) || (array_key_exists('enabled', $fwd) && !is_bool($fwd['enabled']))) {
                throw new \InvalidArgumentException('Invalid port forward entry or enabled flag.');
            }
            if (!($fwd['enabled'] ?? true)) {
                continue;
            }
            $errors = $this->validatePortForward($fwd);
            if ($errors) {
                throw new \InvalidArgumentException(implode(' ', $errors));
            }

            $protocol = strtolower($fwd['protocol'] ?? 'tcp');
            $external = (int)($fwd['external_port'] ?? $fwd['port']);
            $internal = (int)($fwd['internal_port'] ?? $external);
            $ip = $fwd['internal_ip'] ?? $fwd['destination'];
            $target = $external === $internal ? $ip : "{$ip}:{$internal}";
            $comment = $fwd['comment'] ?? $fwd['description'] ?? '';

            // Share the exact same ingress constraints before and after DNAT.
            $matches = [];
            $interface = $fwd['interface'] ?? $fwd['in_interface'] ?? '';
            if ($interface !== '') {
                $interfaces = $this->resolver->resolve($interface);
                if (!$interfaces) {
                    throw new \InvalidArgumentException('Port forward input interface did not resolve.');
                }
                foreach ($interfaces as $name) {
                    if (!preg_match('/\A[a-zA-Z0-9_][a-zA-Z0-9_.:-]{0,14}\z/', $name)) {
                        throw new \InvalidArgumentException('Invalid resolved port forward interface.');
                    }
                }
                $names = '"' . implode('", "', $interfaces) . '"';
                $matches[] = count($interfaces) === 1 ? "iifname {$names}" : "iifname { {$names} }";
            }

            $sources = $fwd['source'] ?? $fwd['allowed_sources'] ?? '';
            if (is_array($sources) && $sources) {
                $matches[] = 'ip saddr { ' . implode(', ', $sources) . ' }';
            } elseif (is_string($sources) && $sources !== '') {
                $matches[] = "ip saddr {$sources}";
            }

            foreach ($protocol === 'both' ? ['tcp', 'udp'] : [$protocol] as $transport) {
                // Avoid redirecting unrelated transit traffic on the same port.
                $dnat = [...$matches, 'meta nfproto ipv4 fib daddr type local',
                    "{$transport} dport {$external}", "dnat ip to {$target}"];
                if ($comment !== '') {
                    $dnat[] = "comment \"{$comment}\"";
                }
                $this->dnatRules[] = implode(' ', $dnat);

                // Direct traffic to the private host must still pass the user's ACLs.
                $this->forwardAclRules[] = implode(' ', [...$matches, 'ct status dnat',
                    "{$transport} dport {$internal}", "ct original proto-dst {$external}", "ip daddr {$ip}", 'accept']);
            }
        }
    }

    /**
     * Add a masquerade rule dynamically.
     *
     * @param string $interface Output interface
     * @param string|null $source Source network (CIDR)
     * @return self
     */
    public function addMasquerade(string $interface, ?string $source = null): self
    {
        $config = [
            'interface' => $interface,
            'source' => $source,
        ];

        $rule = $this->buildMasqueradeRule($config);
        if ($rule) {
            $this->masqueradeRules[] = $rule;
        }

        return $this;
    }

    /**
     * Add a port forward dynamically.
     *
     * @param string $protocol Protocol (tcp, udp)
     * @param int $externalPort External port
     * @param string $internalIp Internal IP address
     * @param int|null $internalPort Internal port (defaults to external)
     * @param string|null $interface Input interface
     * @return self
     */
    public function addPortForward(
        string $protocol,
        int $externalPort,
        string $internalIp,
        ?int $internalPort = null,
        ?string $interface = null
    ): self {
        $config = [
            'protocol' => $protocol,
            'external_port' => $externalPort,
            'internal_ip' => $internalIp,
            'internal_port' => $internalPort ?? $externalPort,
            'interface' => $interface,
        ];

        $this->processPortForwards([$config]);

        return $this;
    }

    /**
     * Add a NAT bypass rule dynamically.
     *
     * @param string $source Source network (CIDR)
     * @param string $destination Destination network (CIDR)
     * @param string|null $comment Optional comment
     * @return self
     */
    public function addBypass(string $source, string $destination, ?string $comment = null): self
    {
        $config = [
            'source' => $source,
            'destination' => $destination,
            'comment' => $comment,
        ];

        $rule = $this->buildBypassRule($config);
        if ($rule) {
            $this->bypassRules[] = $rule;
        }

        return $this;
    }

    /**
     * Get all masquerade rules.
     *
     * @return array Masquerade rules
     */
    public function getMasqueradeRules(): array
    {
        return $this->masqueradeRules;
    }

    /**
     * Get all port forward rules.
     *
     * @return array DNAT rules
     */
    public function getPortForwardRules(): array
    {
        return $this->dnatRules;
    }

    /**
     * Get all bypass rules.
     *
     * @return array Bypass rules
     */
    public function getBypassRules(): array
    {
        return $this->bypassRules;
    }

    /**
     * Get filter rules for forwarded traffic.
     *
     * @return array Filter rules
     */
    public function getForwardAclRules(): array
    {
        return $this->forwardAclRules;
    }

    /**
     * Reset all rules.
     *
     * @return self
     */
    public function reset(): self
    {
        $this->masqueradeRules = [];
        $this->snatRules = [];
        $this->dnatRules = [];
        $this->bypassRules = [];
        $this->forwardAclRules = [];

        return $this;
    }

    /**
     * Get the interface resolver.
     *
     * @return InterfaceResolver
     */
    public function getResolver(): InterfaceResolver
    {
        return $this->resolver;
    }

    /**
     * Set the interface resolver.
     *
     * @param InterfaceResolver $resolver
     * @return self
     */
    public function setResolver(InterfaceResolver $resolver): self
    {
        $this->resolver = $resolver;
        return $this;
    }

    /**
     * Validate a port forward configuration.
     *
     * @param array $config Port forward configuration
     * @return array Validation errors (empty if valid)
     */
    public function validatePortForward(array $config): array
    {
        $errors = [];
        $protocol = $config['protocol'] ?? 'tcp';
        if (!is_string($protocol) || !in_array(strtolower($protocol), ['tcp', 'udp', 'both'], true)) {
            $errors[] = 'Choose TCP, UDP or both.';
        }

        $external = $config['external_port'] ?? $config['port'] ?? null;
        foreach (['External' => $external, 'Internal' => $config['internal_port'] ?? $external] as $label => $port) {
            if ((!is_int($port) && !is_string($port)) || !preg_match('/\A[0-9]{1,5}\z/', (string)$port)
                || (int)$port < 1 || (int)$port > 65535) {
                $errors[] = "{$label} port must be a whole number between 1 and 65535.";
            }
        }

        $internalIp = $config['internal_ip'] ?? $config['destination'] ?? null;
        if (!is_string($internalIp) || !filter_var($internalIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $errors[] = 'Port forwarding requires an internal IPv4 address.';
        }
        $interface = $config['interface'] ?? $config['in_interface'] ?? '';
        if (!is_string($interface) || ($interface !== '' && !preg_match('/\A@?[a-zA-Z0-9_][a-zA-Z0-9_.:-]*\z/', $interface))) {
            $errors[] = 'Invalid input interface.';
        }

        $sources = $config['source'] ?? $config['allowed_sources'] ?? '';
        if ($sources !== '') {
            foreach (is_array($sources) ? $sources : [$sources] as $source) {
                if (!is_string($source) || !preg_match('~\A([^/]+)(?:/(0|[1-9][0-9]?))?\z~', $source, $parts)
                    || !filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (int)($parts[2] ?? 0) > 32) {
                    $errors[] = 'Each source must be an IPv4 address or IPv4 network in CIDR notation.';
                    break;
                }
            }
        }
        $comment = $config['comment'] ?? $config['description'] ?? '';
        if (!is_string($comment) || strlen($comment) > 127 || preg_match('/["\\\\\x00-\x1f\x7f]/', $comment)) {
            $errors[] = 'Use a comment up to 127 bytes without double quotes, backslashes or control characters.';
        }
        return $errors;
    }
}
