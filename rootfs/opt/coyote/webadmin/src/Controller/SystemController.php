<?php

namespace Coyote\WebAdmin\Controller;

use Coyote\Config\ConfigManager;
use Coyote\Config\ConfigValidator;
use Coyote\System\ConfigLock;
use Coyote\WebAdmin\Csrf;
use Coyote\System\PrivilegedExecutor;
use Coyote\WebAdmin\Auth;
use Coyote\WebAdmin\Service\ConfigService;
use Coyote\WebAdmin\Service\ApplyService;

/**
 * System configuration controller.
 */
class SystemController extends BaseController
{
    /** @var ConfigService */
    private ConfigService $configService;

    /** @var ApplyService */
    private ApplyService $applyService;

    public function __construct()
    {
        parent::__construct();
        $this->configService = new ConfigService();
        $this->applyService = new ApplyService();
    }

    /**
     * Display system settings.
     */
    public function index(array $params = []): void
    {
        $this->render('pages/system', $this->buildSystemPageData());
    }

    /**
     * Save system settings to working configuration.
     *
     * Note: This saves to working-config only. Changes are NOT applied to
     * the running system until the user clicks "Apply Configuration".
     */
    public function save(array $params = []): void
    {
        $hostname = trim($this->post('hostname', ''));
        $domain = trim($this->post('domain', ''));
        $timezone = trim($this->post('timezone', 'UTC'));
        $nameservers = $this->post('nameservers', '');

        $errors = [];

        if (empty($hostname)) {
            $errors[] = 'Hostname is required';
        } elseif (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/', $hostname)) {
            $errors[] = 'Invalid hostname format';
        }

        if (!empty($domain) && !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$/', $domain)) {
            $errors[] = 'Invalid domain format';
        }

        $sshPort = $this->post('ssh_port', null);
        if ($sshPort !== null && (!is_string($sshPort)
            || !filter_var($sshPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || (int)$sshPort === 443)) {
            $errors[] = 'Choose an SSH port between 1 and 65535 other than HTTPS port 443';
        }
        $dnsServers = [];
        if (!empty($nameservers)) {
            $servers = preg_split('/[\s,]+/', $nameservers);
            foreach ($servers as $server) {
                $server = trim($server);
                if (empty($server)) continue;
                if (!filter_var($server, FILTER_VALIDATE_IP)) {
                    $errors[] = "Invalid DNS server: {$server}";
                } else {
                    $dnsServers[] = $server;
                }
            }
        }

        if (!empty($errors)) {
            $this->flash('error', implode('. ', $errors));
            $this->redirect('/system');
            return;
        }

        $config = $this->configService->getWorkingConfig();
        $config->set('system.hostname', $hostname);
        $config->set('system.domain', $domain);
        $config->set('system.timezone', $timezone);
        $config->set('system.nameservers', $dnsServers);
        if ($sshPort !== null) {
            $config->set('services.ssh.port', (int)$sshPort);
        }

        if ($this->configService->saveWorkingConfig($config)) {
            $this->flash('success', 'Settings saved. Click "Apply Configuration" to activate changes.');
        } else {
            $this->flash('error', 'Failed to save configuration');
        }

        $this->redirect('/system');
    }

    public function saveSyslog(array $params = []): void
    {
        $enabled = $this->post('syslog_remote_enabled', '0');
        $host = $this->post('syslog_remote_host', '');
        $port = $this->post('syslog_remote_port', 514);
        $settings = [
            'remote_enabled' => match ($enabled) {
                '1', 1 => true,
                '0', 0 => false,
                default => $enabled,
            },
            'remote_host' => is_string($host) ? trim($host) : $host,
            'remote_port' => is_string($port) ? filter_var($port, FILTER_VALIDATE_INT) : $port,
            'remote_protocol' => $this->post('syslog_remote_protocol', 'udp'),
        ];
        if (!ConfigValidator::validSyslog($settings)) {
            $this->flash('error', 'Choose UDP or TCP and enter a valid syslog host and port (1–65535).');
            $this->redirect('/system');
            return;
        }

        $config = $this->configService->getWorkingConfig();
        foreach ($settings as $key => $value) {
            $config->set('services.syslog.' . $key, $value);
        }

        if ($this->configService->saveWorkingConfig($config)) {
            $this->flash('success', 'Syslog settings saved. Click "Apply Configuration" to activate changes.');
        } else {
            $this->flash('error', 'Failed to save configuration');
        }

        $this->redirect('/system');
    }

    public function saveNtp(array $params = []): void
    {
        $enabled = (bool)$this->post('ntp_enabled', false);
        $ntpServers = $this->post('ntp_servers', '');

        $errors = [];
        $serverList = [];
        if (!empty($ntpServers)) {
            $servers = preg_split('/[\s,]+/', $ntpServers);
            foreach ($servers as $server) {
                $server = trim($server);
                if (empty($server)) continue;
                if (!filter_var($server, FILTER_VALIDATE_IP) && !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$/', $server)) {
                    $errors[] = "Invalid NTP server: {$server}";
                } else {
                    $serverList[] = $server;
                }
            }
        }

        if (!empty($errors)) {
            $this->flash('error', implode('. ', $errors));
            $this->redirect('/system');
            return;
        }

        $config = $this->configService->getWorkingConfig();
        $config->set('services.ntp.enabled', $enabled);
        if (!empty($serverList)) {
            $config->set('services.ntp.servers', $serverList);
        }

        if ($this->configService->saveWorkingConfig($config)) {
            $this->flash('success', 'NTP settings saved. Click "Apply Configuration" to activate changes.');
        } else {
            $this->flash('error', 'Failed to save configuration');
        }

        $this->redirect('/system');
    }

    /**
     * Display the password change form.
     *
     * Renders the system page scrolled to the password card.
     */
    public function showPasswordForm(array $params = []): void
    {
        $this->redirect('/system#password');
    }

    /** Rotate only the existing WebAdmin admin account. */
    public function changePassword(array $params = []): void
    {
        $current = $this->post('current_password', '');
        $password = $this->post('new_password', '');
        $confirm = $this->post('confirm_password', '');
        if (!is_string($current) || $current === '' || !is_string($password) || $password === '') {
            $this->flash('error', 'Current and new passwords are required');
        } elseif ($password !== $confirm) {
            $this->flash('error', 'Passwords do not match');
        } else {
            try {
                (new Auth())->changeAdminPassword($this->configService, $current, $password);
                $this->redirect('/login');
                return;
            } catch (\DomainException $e) {
                $this->renderError('Administrator access required', 403);
                return;
            } catch (\InvalidArgumentException $e) {
                $this->flash('error', $e->getMessage());
            } catch (\Throwable $e) {
                $this->flash('error', $this->configService->getLastError() ?: 'Failed to update WebAdmin credentials');
            }
        }

        $this->redirect('/system#password');
    }

    /**
     * Apply working configuration to the system.
     *
     * Starts the 60-second confirmation countdown.
     */
    public function applyConfig(array $params = []): void
    {
        $result = $this->applyService->apply();

        if ($result['success']) {
            $this->flash('warning', $result['message']);
        } else {
            $this->flash('error', $result['message']);
        }

        $this->redirect('/system');
    }

    /**
     * Confirm the applied configuration.
     *
     * Saves the configuration to persistent storage.
     */
    public function confirmConfig(array $params = []): void
    {
        $result = $this->applyService->confirm((string)$this->post('transaction', ''));

        if ($result['success']) {
            $this->flash('success', $result['message']);
        } else {
            $this->flash('error', $result['message']);
        }

        $this->redirect('/system');
    }

    /**
     * Cancel the pending configuration and rollback.
     */
    public function cancelConfig(array $params = []): void
    {
        $result = $this->applyService->cancel((string)$this->post('transaction', ''));

        if ($result['success']) {
            $this->flash('info', $result['message']);
        } else {
            $this->flash('error', $result['message']);
        }

        $this->redirect('/system');
    }

    /**
     * Discard uncommitted changes in working config.
     */
    public function discardChanges(array $params = []): void
    {
        if ($this->configService->discardWorkingConfig()) {
            $this->flash('info', 'Uncommitted changes discarded');
        } else {
            $this->flash('error', 'Failed to discard changes');
        }

        $this->redirect('/system');
    }

    /**
     * Get configuration status (AJAX endpoint).
     */
    public function configStatus(array $params = []): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->applyService->getStatus());
        exit;
    }

    /**
     * Reboot the system.
     */
    public function reboot(array $params = []): void
    {
        $this->flash('info', 'System is rebooting...');

        $this->sendRedirectAndFinish('/system');

        $executor = new PrivilegedExecutor();
        $executor->reboot();
    }

    /**
     * Shutdown the system.
     */
    public function shutdown(array $params = []): void
    {
        $this->flash('info', 'System is shutting down...');

        $this->sendRedirectAndFinish('/system');

        $executor = new PrivilegedExecutor();
        $executor->poweroff();
    }

    public function backup(array $params = []): void
    {
        $name = 'backup-' . date('Y-m-d-His');
        try {
            if (!ConfigLock::run(fn() => (new ConfigManager())->backup($name))) {
                throw new \RuntimeException('No saved configuration or backup already exists');
            }
            $this->flash('success', "Backup created: {$name}");
        } catch (\Throwable $e) {
            $this->flash('error', 'Cannot create backup: ' . $e->getMessage());
        }
        $this->redirect('/system');
    }

    /** Full export is an explicit, authenticated action. It must not reload RAM. */
    public function downloadBackup(array $params = []): void
    {
        $auth = new Auth();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $auth->isBypassed()
            || !$auth->isAuthenticated() || !Csrf::validate(Csrf::getRequestToken())) {
            $this->renderError('Authenticated backup request required', 403);
            return;
        }

        try {
            $saved = (new ConfigManager())->readPersistent();
            $json = json_encode($saved->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->flash('error', 'Failed to export saved configuration');
            $this->redirect('/system');
            return;
        }

        $filename = 'coyote-config-' . date('Y-m-d-His') . '.json';
        header('Cache-Control: private, no-store');
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($json));
        echo $json;
    }

    public function restore(array $params = []): void
    {
        $name = $this->post('backup_name');
        $this->stageRestore(function (ConfigManager $manager) use ($name) {
            if (!is_string($name)) {
                throw new \InvalidArgumentException('No backup selected');
            }
            return $manager->loadBackup($name);
        });
    }

    public function uploadRestore(array $params = []): void
    {
        $this->stageRestore(function (ConfigManager $manager) {
            $upload = $_FILES['config_file'] ?? [];
            $file = $upload['tmp_name'] ?? null;
            if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file) || !is_uploaded_file($file)) {
                throw new \RuntimeException('No file uploaded or upload error');
            }
            return $manager->loadRestoreFile($file);
        });
    }

    private function stageRestore(callable $readCandidate): void
    {
        try {
            ConfigLock::run(function () use ($readCandidate) {
                if (ConfigLock::pending()) {
                    throw new \RuntimeException('Confirm or cancel the pending configuration first');
                }

                $candidate = $readCandidate(new ConfigManager());
                if (!$this->configService->saveWorkingConfig($candidate)) {
                    throw new \RuntimeException('Cannot save working configuration');
                }
            });
            $this->flash('success', 'Backup staged with current credentials. Click "Apply Configuration" to activate it.');
        } catch (\Throwable $e) {
            $this->flash('error', 'Cannot restore backup: ' . $e->getMessage());
        }
        $this->redirect('/system');
    }

    public function deleteBackup(array $params = []): void
    {
        $name = $this->post('backup_name');
        try {
            if (!is_string($name) || !ConfigLock::run(fn() => (new ConfigManager())->deleteBackup($name))) {
                throw new \RuntimeException('Backup missing or cannot be removed');
            }
            $this->flash('success', "Backup deleted: {$name}");
        } catch (\Throwable $e) {
            $this->flash('error', 'Cannot delete backup: ' . $e->getMessage());
        }
        $this->redirect('/system');
    }

    /**
     * Send a redirect response and flush it to the client without exiting.
     *
     * Used by reboot/shutdown so the browser receives the redirect
     * before the system goes down.
     *
     * @param string $uri Target URI
     * @return void
     */
    private function sendRedirectAndFinish(string $uri): void
    {
        header('Location: ' . $uri);
        http_response_code(302);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            if (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }

        sleep(1);
    }

    private function buildSystemPageData(): array
    {
        $auth = new Auth();
        $forcePasswordChange = $auth->needsPasswordChange();

        $config = $this->configService->getWorkingConfig()->toArray();
        $nameservers = $config['system']['nameservers'] ?? ($config['network']['dns'] ?? ['1.1.1.1']);
        if (is_array($nameservers) && isset($nameservers['nameservers']) && is_array($nameservers['nameservers'])) {
            $nameservers = $nameservers['nameservers'];
        }
        if (!is_array($nameservers)) {
            $nameservers = [$nameservers];
        }

        return [
            'hostname' => $config['system']['hostname'] ?? 'coyote',
            'domain' => $config['system']['domain'] ?? '',
            'timezone' => $config['system']['timezone'] ?? 'UTC',
            'sshPort' => $config['services']['ssh']['port'] ?? 22,
            'nameservers' => $nameservers,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'backups' => (new ConfigManager())->listBackups(),
            'applyStatus' => $this->applyService->getStatus(),
            'forcePasswordChange' => $forcePasswordChange,
            'syslogRemoteEnabled' => $config['services']['syslog']['remote_enabled'] ?? false,
            'syslogRemoteHost' => $config['services']['syslog']['remote_host'] ?? '',
            'syslogRemotePort' => $config['services']['syslog']['remote_port'] ?? 514,
            'syslogRemoteProtocol' => $config['services']['syslog']['remote_protocol'] ?? 'udp',
            'ntpEnabled' => $config['services']['ntp']['enabled'] ?? true,
            'ntpServers' => $config['services']['ntp']['servers'] ?? ['pool.ntp.org'],
        ];
    }

    /**
     * Apply configuration changes (legacy route).
     */
    public function apply(array $params = []): void
    {
        $this->flash('info', 'Configuration apply triggered');
        $this->redirect('/system');
    }

    /**
     * Confirm configuration changes (legacy route).
     */
    public function confirm(array $params = []): void
    {
        $this->flash('info', 'Configuration confirmed');
        $this->redirect('/system');
    }
}
