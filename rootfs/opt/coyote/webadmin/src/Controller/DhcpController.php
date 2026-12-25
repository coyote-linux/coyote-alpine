<?php

namespace Coyote\WebAdmin\Controller;

use Coyote\Config\BridgeConfig;
use Coyote\Config\DhcpValidator;
use Coyote\Config\RunningConfig;
use Coyote\WebAdmin\Service\ConfigService;

class DhcpController extends BaseController
{
    private ConfigService $configService;

    public function __construct()
    {
        parent::__construct();
        $this->configService = new ConfigService();
    }

    private function availableInterfaces(RunningConfig $config): array
    {
        $available = [];
        foreach ($config->get('network.interfaces', []) as $iface) {
            if (!empty($iface['name']) && ($iface['enabled'] ?? true) && empty($iface['bridge'])
                && ($iface['type'] ?? '') !== 'disabled'
                && (($iface['type'] ?? '') !== 'bridge' || BridgeConfig::hasIpv4($iface))) {
                $available[] = $iface['name'];
            }
        }
        return $available;
    }

    public function index(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $dhcp = $config->get('services.dhcpd', []);
        $this->render('pages/dhcp', [
            'page' => 'dhcp',
            'title' => 'DHCP Server',
            'dhcpConfig' => $dhcp,
            'availableInterfaces' => $this->availableInterfaces($config),
            'reservationCount' => count($dhcp['reservations'] ?? []),
        ]);
    }

    public function save(array $params = []): void
    {
        $post = $this->getPostData();
        $config = $this->configService->getWorkingConfig();
        $dhcp = $config->get('services.dhcpd', []);
        if (!in_array($post['enabled'] ?? '0', ['0', '1', 0, 1, false, true], true)) {
            $this->flash('error', 'Invalid DHCP enabled flag');
            $this->redirect('/dhcp');
            return;
        }
        $dhcp['enabled'] = (bool)($post['enabled'] ?? false);
        foreach (['interface', 'domain', 'range_start', 'range_end', 'subnet_mask', 'gateway', 'dns1', 'dns2'] as $key) {
            if (array_key_exists($key, $post) && !is_string($post[$key])) {
                $this->flash('error', 'Invalid DHCP field');
                $this->redirect('/dhcp');
                return;
            }
            $post[$key] = trim($post[$key] ?? '', ' ');
        }
        if ($dhcp['enabled'] && !in_array($post['interface'], $this->availableInterfaces($config), true)) {
            $this->flash('error', 'Select an enabled network interface for DHCP');
            $this->redirect('/dhcp');
            return;
        }
        foreach (['interface', 'domain', 'range_start', 'range_end', 'subnet_mask', 'gateway'] as $key) {
            $dhcp[$key] = $post[$key];
        }
        $dhcp['dns_servers'] = array_values(array_filter([$post['dns1'], $post['dns2']], 'strlen'));
        $dhcp['lease_time'] = filter_var($post['lease_time'] ?? 86400, FILTER_VALIDATE_INT);
        $this->saveDraft($config, $dhcp, '/dhcp', 'DHCP settings');
    }

    public function reservations(array $params = []): void
    {
        $config = $this->configService->getWorkingConfig();
        $this->render('pages/dhcp/reservations', [
            'page' => 'dhcp',
            'title' => 'DHCP Reservations',
            'reservations' => $config->get('services.dhcpd.reservations', []),
        ]);
    }

    public function saveReservations(array $params = []): void
    {
        $post = $this->getPostData();
        $config = $this->configService->getWorkingConfig();
        $dhcp = $config->get('services.dhcpd', []);
        $existing = count($dhcp['reservations'] ?? []);
        $rows = $this->reservationRows($post, $existing);
        if ($rows === null) {
            $this->flash('error', 'Incomplete DHCP reservation form. Reload the page and try again.');
            $this->redirect('/dhcp/reservations');
            return;
        }
        $dhcp['reservations'] = $rows;
        $this->saveDraft($config, $dhcp, '/dhcp/reservations', 'DHCP reservations');
    }

    private function reservationRows(array $post, int $existing): ?array
    {
        // The final hidden field is also lost when PHP truncates a large POST.
        // A partial submission must never silently erase saved rows.
        $count = filter_var($post['row_count'] ?? null, FILTER_VALIDATE_INT);
        if ($count === false || $count < $existing || $count < 1) {
            return null;
        }
        foreach (['mac', 'ip', 'hostname'] as $field) {
            if (!is_array($post[$field] ?? null) || !array_is_list($post[$field]) || count($post[$field]) !== $count) {
                return null;
            }
        }
        $remove = $post['remove'] ?? [];
        if (!is_array($remove) || !array_is_list($remove)) {
            return null;
        }
        $deleted = [];
        foreach ($remove as $index) {
            $index = filter_var($index, FILTER_VALIDATE_INT);
            if ($index === false || $index < 0 || $index >= $existing) {
                return null;
            }
            $deleted[$index] = true;
        }

        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            if (isset($deleted[$i])) {
                continue;
            }
            $row = [];
            foreach (['mac', 'ip', 'hostname'] as $field) {
                if (!is_string($post[$field][$i])) {
                    return null;
                }
                $row[$field] = trim($post[$field][$i], ' ');
            }
            if ($row['mac'] === '' && $row['ip'] === '' && $row['hostname'] === '') {
                continue;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    private function saveDraft(RunningConfig $config, array $dhcp, string $url, string $label): void
    {
        $errors = DhcpValidator::validate($dhcp);
        if ($errors) {
            $this->flash('error', implode('. ', $errors));
        } else {
            foreach ($dhcp['reservations'] ?? [] as $i => $row) {
                $dhcp['reservations'][$i]['mac'] = DhcpValidator::normalizeMac($row['mac']);
            }
            $config->set('services.dhcpd', $dhcp);
            if ($this->configService->saveWorkingConfig($config)) {
                $this->flash('success', $label . ' saved. Click "Apply Configuration" to activate changes.');
            } else {
                $this->flash('error', $this->configService->getLastError() ?: 'Failed to save configuration');
            }
        }
        $this->redirect($url);
    }
}
