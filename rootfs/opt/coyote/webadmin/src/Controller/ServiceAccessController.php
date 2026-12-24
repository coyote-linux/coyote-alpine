<?php

namespace Coyote\WebAdmin\Controller;

use Coyote\Config\RunningConfig;
use Coyote\Config\ServiceAccess;
use Coyote\System\ConfigLock;
use Coyote\WebAdmin\Service\ConfigService;
use InvalidArgumentException;

class ServiceAccessController extends BaseController
{
    public function __construct(private ConfigService $config = new ConfigService())
    {
        parent::__construct();
    }

    public function dns(array $params = []): void
    {
        $config = $this->config->getWorkingConfig();
        $dns = $config->get('services.dns', []);
        $this->render('pages/dns', [
            'dns' => $dns,
            'interfaces' => ServiceAccess::interfaces($config),
            'revision' => self::revision($dns),
        ]);
    }

    public function saveDns(array $params = []): void
    {
        $this->stage('/dns', 'services.dns', static function (RunningConfig $config, array $post) {
            if (!in_array($post['enabled'] ?? null, ['0', '1'], true)
                || !is_array($post['interfaces'] ?? []) || !is_string($post['forwarders'] ?? null)) {
                throw new InvalidArgumentException('Incomplete DNS forwarding form. Reload the page.');
            }
            ServiceAccess::setDns($config, $post['enabled'] === '1', $post['interfaces'] ?? [], $post['forwarders']);
        });
    }

    public function grants(array $params = []): void
    {
        $config = $this->config->getWorkingConfig();
        $rules = $config->get('firewall.rules', []);
        $grants = ServiceAccess::grants($config);
        $index = $params['index'] ?? null;
        if ($index !== null && !isset($grants[$index])) {
            $this->renderError('Service permission not found.', 404);
            return;
        }
        $this->render('pages/firewall/services', [
            'grants' => $grants,
            'otherRules' => count($rules) - count($grants),
            'index' => $index,
            'interfaces' => ServiceAccess::interfaces($config),
            'revision' => self::revision($rules),
        ]);
    }

    public function saveGrant(array $params = []): void
    {
        $this->stage('/firewall/services', 'firewall.rules', static function (RunningConfig $config, array $post) {
            $action = $post['operation'] ?? '';
            if ($action === 'add') {
                ServiceAccess::saveGrant($config, null, $post);
                return;
            }
            $index = $post['index'] ?? null;
            if (!is_string($index) || !isset(ServiceAccess::grants($config)[$index])) {
                throw new InvalidArgumentException('Select an existing service permission.');
            }
            if ($action === 'delete') {
                ServiceAccess::removeGrant($config, (int)$index);
            } elseif ($action === 'edit') {
                ServiceAccess::saveGrant($config, (int)$index, $post);
            } else {
                throw new InvalidArgumentException('Invalid service permission action.');
            }
        });
    }

    private static function revision(array $section): string
    {
        return hash('sha256', json_encode($section, JSON_THROW_ON_ERROR));
    }

    private function stage(string $url, string $section, callable $update): void
    {
        $post = $this->getPostData();
        try {
            ConfigLock::run(function () use ($section, $post, $update) {
                $config = $this->config->getWorkingConfig();
                // An earlier deletion can shift every following row in the shared draft.
                if (($post['revision'] ?? null) !== self::revision($config->get($section, []))) {
                    throw new InvalidArgumentException('Settings changed or form incomplete. Reload the page and try again.');
                }
                $update($config, $post);
                if (!$this->config->saveWorkingConfig($config)) {
                    throw new InvalidArgumentException($this->config->getLastError() ?: 'Failed to save configuration.');
                }
            });
            $this->flash('success', 'Draft saved. Choose Apply Configuration to activate changes.');
        } catch (InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect($url);
    }
}
