<?php

namespace Coyote\WebAdmin\Controller;

use Coyote\Certificate\CertificateInfo;
use Coyote\Certificate\CertificateStore;
use Coyote\Config\RunningConfig;
use Coyote\LoadBalancer\HaproxyConfig;
use Coyote\System\Services;
use Coyote\WebAdmin\Service\ConfigService;
use InvalidArgumentException;

/**
 * Load balancer configuration controller.
 *
 * Manages HAProxy frontends, backends, and global settings via the web admin.
 */
class LoadBalancerController extends BaseController
{
    private ConfigService $configService;

    public function __construct()
    {
        parent::__construct();
        $this->configService = new ConfigService();
    }

    // ── Overview ───────────────────────────────────────────────────────

    public function index(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);
        $services = new Services();

        $data = [
            'enabled' => $lb['enabled'] ?? false,
            'haproxy_running' => $services->isRunning('haproxy'),
            'frontends' => $lb['frontends'] ?? [],
            'backends' => $lb['backends'] ?? [],
            'stats_enabled' => $lb['stats']['enabled'] ?? false,
            'defaults' => $lb['defaults'] ?? [],
        ];

        $this->render('pages/loadbalancer', $data);
    }

    // ── Global Settings ───────────────────────────────────────────────

    public function settings(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);

        $data = [
            'enabled' => $lb['enabled'] ?? false,
            'defaults' => $lb['defaults'] ?? [
                'mode' => 'http',
                'timeout_connect' => '5s',
                'timeout_client' => '50s',
                'timeout_server' => '50s',
            ],
            'stats' => $lb['stats'] ?? [
                'enabled' => true,
                'port' => 8404,
                'uri' => '/stats',
            ],
        ];

        $this->render('pages/loadbalancer/settings', $data);
    }

    public function saveSettings(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);

        try {
            $lb['enabled'] = $this->checked('enabled');
            $lb['defaults'] = [
                'mode' => $this->post('default_mode', 'http'),
                'timeout_connect' => $this->post('timeout_connect', '5s'),
                'timeout_client' => $this->post('timeout_client', '50s'),
                'timeout_server' => $this->post('timeout_server', '50s'),
            ];
            $lb['stats'] = [
                'enabled' => $this->checked('stats_enabled'),
                'port' => $this->number($this->post('stats_port', '8404'), 'statistics port'),
                'uri' => $this->post('stats_uri', '/stats'),
            ];
            $this->save($config, $lb, 'Load balancer settings saved');
        } catch (InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect('/loadbalancer/settings');
    }

    // ── Frontends ─────────────────────────────────────────────────────

    public function newFrontend(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $backends = $config->get('loadbalancer.backends', []);

        $data = [
            'frontend' => ['mode' => $config->get('loadbalancer.defaults.mode', 'http')],
            'isNew' => true,
            'backendNames' => array_keys($backends),
            'serverCerts' => $this->getServerCertificates(),
        ];

        $this->render('pages/loadbalancer/frontend-edit', $data);
    }

    public function editFrontend(array $params = []): void
    {
        $name = $params['name'] ?? '';
        $config = $this->configService->getWorkingConfig();
        $frontends = $config->get('loadbalancer.frontends', []);
        $backends = $config->get('loadbalancer.backends', []);

        if (!isset($frontends[$name])) {
            $this->flash('error', 'Frontend not found: ' . $name);
            $this->redirect('/loadbalancer');
            return;
        }

        $data = [
            'frontend' => array_merge(['name' => $name], $frontends[$name]),
            'isNew' => false,
            'backendNames' => array_keys($backends),
            'serverCerts' => $this->getServerCertificates(),
        ];

        $this->render('pages/loadbalancer/frontend-edit', $data);
    }

    public function saveFrontend(array $params = []): void
    {
        $this->saveProxy('frontend', $params);
    }

    private function frontendInput(array $existing): array
    {
        $frontend = [
            'bind' => $this->post('bind', ''),
            'mode' => $this->post('mode', 'http'),
            'backend' => $this->post('default_backend', ''),
            'http_request_add_header' => $this->checked('forward_headers'),
            'acls' => $existing['acls'] ?? [],
            'use_backend' => $existing['use_backend'] ?? [],
        ];
        if (isset($existing['timeout_client'])) {
            $frontend['timeout_client'] = $existing['timeout_client'];
        }
        $cert = $this->post('ssl_cert', '');
        if ($cert !== '') {
            if (!is_string($cert) || ((new CertificateStore())->get($cert)['type'] ?? '') !== CertificateStore::DIR_SERVER) {
                throw new InvalidArgumentException('Select an available server certificate or explicitly disable TLS');
            }
            $frontend['ssl_cert'] = $cert;
        }
        $limit = $this->post('maxconn', '');
        if ($limit !== '' && $limit !== '0') {
            $frontend['maxconn'] = $this->number($limit, 'maximum connections');
        }
        return $frontend;
    }

    public function deleteFrontend(array $params = []): void
    {
        $name = $params['name'] ?? '';
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);

        if (!isset($lb['frontends'][$name])) {
            $this->flash('error', 'Frontend not found: ' . $name);
            $this->redirect('/loadbalancer');
            return;
        }

        unset($lb['frontends'][$name]);
        try {
            $this->save($config, $lb, "Frontend '$name' deleted");
        } catch (InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        }

        $this->redirect('/loadbalancer');
    }

    // ── Backends ──────────────────────────────────────────────────────

    public function newBackend(array $params = []): void
    {
        $data = [
            'backend' => ['mode' => $this->configService->getWorkingConfig()->get('loadbalancer.defaults.mode', 'http')],
            'isNew' => true,
        ];

        $this->render('pages/loadbalancer/backend-edit', $data);
    }

    public function editBackend(array $params = []): void
    {
        $name = $params['name'] ?? '';
        $config = $this->configService->getWorkingConfig();
        $backends = $config->get('loadbalancer.backends', []);

        if (!isset($backends[$name])) {
            $this->flash('error', 'Backend not found: ' . $name);
            $this->redirect('/loadbalancer');
            return;
        }

        $data = [
            'backend' => array_merge(['name' => $name], $backends[$name]),
            'isNew' => false,
        ];

        $this->render('pages/loadbalancer/backend-edit', $data);
    }

    public function saveBackend(array $params = []): void
    {
        $this->saveProxy('backend', $params);
    }

    private function backendInput(array $existing): array
    {
        $backend = [
            'mode' => $this->post('mode', 'http'),
            'balance' => $this->post('balance', 'roundrobin'),
            'health_check' => $this->checked('health_check'),
            'servers' => $this->parseServersInput(),
        ] + array_intersect_key($existing, array_flip(['timeout_connect', 'timeout_server', 'check_interval', 'retries']));
        if ($backend['health_check'] && $backend['mode'] === 'http') {
            $backend['health_check_path'] = $this->post('health_check_path', 'GET /');
        }
        $cookie = $this->post('cookie', '');
        if ($cookie !== '') {
            $backend['cookie'] = $cookie;
        }
        return $backend;
    }

    public function deleteBackend(array $params = []): void
    {
        $name = $params['name'] ?? '';
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);

        if (!isset($lb['backends'][$name])) {
            $this->flash('error', 'Backend not found: ' . $name);
            $this->redirect('/loadbalancer');
            return;
        }

        foreach ($lb['frontends'] ?? [] as $feName => $fe) {
            if (($fe['backend'] ?? '') === $name || in_array($name, array_column($fe['use_backend'] ?? [], 'backend'), true)) {
                $this->flash('error', "Cannot delete backend '{$name}': it is used by frontend '{$feName}'.");
                $this->redirect('/loadbalancer/backend/' . urlencode($name));
                return;
            }
        }

        unset($lb['backends'][$name]);
        try {
            $this->save($config, $lb, "Backend '$name' deleted");
        } catch (InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        }

        $this->redirect('/loadbalancer');
    }

    // ── Stats ─────────────────────────────────────────────────────────

    public function stats(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);
        $services = new Services();

        $data = [
            'haproxy_running' => $services->isRunning('haproxy'),
            'frontends' => $lb['frontends'] ?? [],
            'backends' => $lb['backends'] ?? [],
            'stats_enabled' => $lb['stats']['enabled'] ?? false,
            'stats_port' => $lb['stats']['port'] ?? 8404,
            'stats_uri' => $lb['stats']['uri'] ?? '/stats',
        ];

        $this->render('pages/loadbalancer/stats', $data);
    }

    // ── Validation Helpers ────────────────────────────────────────────

    private function saveProxy(string $type, array $params): void
    {
        $config = $this->configService->getWorkingConfig();
        $lb = $config->get('loadbalancer', []);
        $key = $type . 's';
        $isNew = !isset($params['name']);
        $url = "/loadbalancer/$type/" . urlencode($params['name'] ?? 'new');
        try {
            $name = $this->post('name');
            if (!is_string($name) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,31}\z/', $name)) {
                throw new InvalidArgumentException("Invalid $type name");
            }
            if ($isNew && isset($lb[$key][$name])) {
                throw new InvalidArgumentException("A $type with that name already exists");
            }
            if (!$isNew && ($name !== $params['name'] || !isset($lb[$key][$name]))) {
                throw new InvalidArgumentException("Unknown $type");
            }
            $existing = $lb[$key][$name] ?? [];
            $lb[$key][$name] = $type === 'frontend'
                ? $this->frontendInput($existing)
                : $this->backendInput($existing);
            $this->save($config, $lb, ucfirst($type) . " '$name' saved");
            $url = "/loadbalancer/$type/" . urlencode($name);
        } catch (InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect($url);
    }

    private function save(RunningConfig $config, array $lb, string $message): void
    {
        HaproxyConfig::check($lb);
        $config->set('loadbalancer', $lb);
        if (!$this->configService->saveWorkingConfig($config)) {
            throw new InvalidArgumentException($this->configService->getLastError() ?: 'Cannot save configuration');
        }
        $this->flash('success', $message);
    }

    private function checked(string $field): bool
    {
        return match ($this->post($field)) {
            '1' => true,
            null, '0' => false,
            default => throw new InvalidArgumentException("Invalid $field flag"),
        };
    }

    private function number(mixed $value, string $field): int
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{1,9}\z/', $value)) {
            throw new InvalidArgumentException("Invalid $field");
        }
        return (int)$value;
    }

    private function parseServersInput(): array
    {
        $addresses = $this->post('server_address', []);
        $ports = $this->post('server_port', []);
        $weights = $this->post('server_weight', []);
        $names = $this->post('server_name', []);
        $backups = $this->post('server_backup', []);
        if (!is_array($addresses) || !is_array($ports) || !is_array($weights) || !is_array($names)
            || !is_array($backups) || array_diff_key($backups, $addresses)
            || array_keys($addresses) !== array_keys($ports) || array_keys($addresses) !== array_keys($weights)
            || array_keys($addresses) !== array_keys($names)) {
            throw new InvalidArgumentException('Incomplete server rows');
        }

        $servers = [];
        foreach ($addresses as $i => $address) {
            if (!is_int($i) || $i < 0 || (array_key_exists($i, $backups) && $backups[$i] !== '1')) {
                throw new InvalidArgumentException('Invalid server row or backup selection');
            }
            $server = [
                'address' => $address,
                'port' => $this->number($ports[$i], 'server port'),
                'weight' => $this->number($weights[$i], 'server weight'),
                'backup' => isset($backups[$i]),
            ];
            if ($names[$i] !== '') {
                $server['name'] = $names[$i];
            }
            $servers[] = $server;
        }
        return $servers;
    }

    private function getServerCertificates(): array
    {
        $store = new CertificateStore();
        if (!$store->initialize()) {
            return [];
        }

        $certificates = [];

        foreach ($store->listByType(CertificateStore::DIR_SERVER) as $entry) {
            $id = (string)($entry['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $content = $store->getContent($id);
            $entry['info'] = is_string($content) ? CertificateInfo::parse($content) : null;
            $certificates[] = $entry;
        }

        usort($certificates, static function (array $left, array $right): int {
            return strcmp((string)($left['name'] ?? ''), (string)($right['name'] ?? ''));
        });

        return $certificates;
    }
}
