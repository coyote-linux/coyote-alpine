<?php

namespace Coyote\WebAdmin\Controller;

use Coyote\Certificate\AcmeService;
use Coyote\Certificate\CertificateInfo;
use Coyote\Certificate\CertificateStore;
use Coyote\Certificate\CertificateValidator;
use Coyote\Certificate\WebAdminCertificate;
use Coyote\System\ConfigLock;
use Coyote\System\PrivilegedExecutor;

class CertificateController extends BaseController
{
    private CertificateStore $store;

    public function __construct()
    {
        parent::__construct();
        $this->store = new CertificateStore();
    }

    public function index(array $params = []): void
    {
        if (!ConfigLock::run(fn() => $this->store->initialize())) {
            $this->flash('error', 'Unable to initialize certificate store');
            $this->render('pages/certificates', [
                'certificates' => [],
                'caCount' => 0,
                'serverCount' => 0,
                'clientCount' => 0,
                'privateCount' => 0,
                'totalCount' => 0,
            ]);
            return;
        }

        $status = (new PrivilegedExecutor())->execute('webadmin-acme', ['status']);
        $served = WebAdminCertificate::servedCertificate();
        $current = $served ? CertificateInfo::parse($served) : null;
        $currentId = '';
        $serverCerts = [];
        $entries = $this->store->list();
        $certificates = [];
        $counts = [
            CertificateStore::DIR_CA => 0,
            CertificateStore::DIR_SERVER => 0,
            CertificateStore::DIR_CLIENT => 0,
            CertificateStore::DIR_PRIVATE => 0,
        ];

        foreach ($entries as $entry) {
            $type = (string)($entry['type'] ?? '');
            $id = (string)($entry['id'] ?? '');

            if (isset($counts[$type])) {
                $counts[$type]++;
            }

            $info = null;
            if ($type !== CertificateStore::DIR_PRIVATE && $id !== '') {
                $content = $this->store->getContent($id);
                if (is_string($content)) {
                    $info = CertificateInfo::parse($content);
                }
            }

            $entry['info'] = $info;
            $certificates[] = $entry;
            if ($type === CertificateStore::DIR_SERVER) {
                $serverCerts[] = $entry;
                if (!empty($current['fingerprint_sha256'])
                    && $current['fingerprint_sha256'] === ($info['fingerprint_sha256'] ?? null)) {
                    $currentId = $id;
                }
            }
        }

        usort($certificates, static function (array $left, array $right): int {
            return ((int)($right['created_at'] ?? 0)) <=> ((int)($left['created_at'] ?? 0));
        });

        usort($serverCerts, static fn(array $a, array $b): int => strcasecmp($a['name'] ?? '', $b['name'] ?? ''));

        $this->render('pages/certificates', [
            'acme' => $status['success'] ? json_decode($status['output'], true) : null,
            'serverCerts' => $serverCerts,
            'currentSslCertId' => $currentId,
            'currentSslCertInfo' => $current,
            'certificates' => $certificates,
            'caCount' => $counts[CertificateStore::DIR_CA],
            'serverCount' => $counts[CertificateStore::DIR_SERVER],
            'clientCount' => $counts[CertificateStore::DIR_CLIENT],
            'privateCount' => $counts[CertificateStore::DIR_PRIVATE],
            'totalCount' => count($certificates),
        ]);
    }

    public function upload(array $params = []): void
    {
        $this->render('pages/certificates/upload', [
            'types' => CertificateStore::VALID_TYPES,
        ]);
    }

    public function saveUpload(array $params = []): void
    {
        $type = trim((string)$this->post('type', ''));
        $name = trim((string)$this->post('name', ''));
        $pemContentInput = trim((string)$this->post('pem_content', ''));

        if (!in_array($type, CertificateStore::VALID_TYPES, true)) {
            $this->flash('error', 'Invalid certificate type');
            $this->redirect('/certificates/upload');
            return;
        }

        if ($name === '') {
            $this->flash('error', 'Certificate name is required');
            $this->redirect('/certificates/upload');
            return;
        }

        $fileInfo = $_FILES['certificate'] ?? null;
        $hasUploadedFile = is_array($fileInfo)
            && ((int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

        $content = '';
        $metadata = [];

        if ($hasUploadedFile) {
            $uploadErrors = CertificateValidator::validateUpload($fileInfo);
            if (!empty($uploadErrors)) {
                $this->flash('error', implode('. ', $uploadErrors));
                $this->redirect('/certificates/upload');
                return;
            }

            $tmpName = (string)($fileInfo['tmp_name'] ?? '');
            $fileContent = file_get_contents($tmpName);
            if (!is_string($fileContent) || trim($fileContent) === '') {
                $this->flash('error', 'Unable to read uploaded file');
                $this->redirect('/certificates/upload');
                return;
            }

            $content = $fileContent;
            $metadata['source'] = 'upload';
            $metadata['filename'] = (string)($fileInfo['name'] ?? '');
        } else {
            if ($pemContentInput === '') {
                $this->flash('error', 'Upload a file or paste PEM content');
                $this->redirect('/certificates/upload');
                return;
            }

            $content = $pemContentInput;
            $metadata['source'] = 'paste';
        }

        $validationErrors = CertificateValidator::validate($content, $type);
        if (!empty($validationErrors)) {
            $this->flash('error', implode('. ', $validationErrors));
            $this->redirect('/certificates/upload');
            return;
        }

        if ($type !== CertificateStore::DIR_PRIVATE) {
            $parsedInfo = CertificateInfo::parse($content);
            if (is_array($parsedInfo)) {
                $metadata = array_merge($metadata, $parsedInfo);
            }
        }

        $storedId = ConfigLock::run(fn() => $this->store->store($type, $name, $content, $metadata));
        if ($storedId === false) {
            $this->flash('error', 'Failed to store certificate');
            $this->redirect('/certificates/upload');
            return;
        }

        $this->flash('success', 'Certificate stored successfully');
        $this->redirect('/certificates');
    }

    public function view(array $params = []): void
    {
        // Only generated certificate IDs may enter the store via the wildcard route.
        $id = (string)($params['id'] ?? '');
        if (!preg_match('/^cert_[0-9a-f]{8}$/D', $id)) {
            $this->renderError('Certificate not found', 404);
            return;
        }

        if (!ConfigLock::run(fn() => $this->store->initialize())) {
            $this->flash('error', 'Unable to initialize certificate store');
            $this->redirect('/certificates');
            return;
        }

        $entry = $this->store->get($id);
        if ($entry === null) {
            $this->flash('error', 'Certificate not found');
            $this->redirect('/certificates');
            return;
        }

        $content = $this->store->getContent($id) ?? '';
        $info = null;

        if (($entry['type'] ?? '') !== CertificateStore::DIR_PRIVATE && $content !== '') {
            $info = CertificateInfo::parse($content);
        }

        // Return only public certificate blocks. A server upload can contain a key too.
        $public = [];
        if ($info) {
            preg_match_all('/-----BEGIN CERTIFICATE-----[a-zA-Z0-9+\/=\s]+-----END CERTIFICATE-----/', $content, $public);
        }

        $this->render('pages/certificates/view', [
            'entry' => $entry,
            'info' => $info,
            'content' => implode("\n", $public[0] ?? []),
        ]);
    }

    public function delete(array $params = []): void
    {
        $id = (string)($params['id'] ?? '');
        if (!preg_match('/^cert_[0-9a-f]{8}$/D', $id)) {
            $this->renderError('Certificate not found', 404);
            return;
        }

        if (ConfigLock::run(fn() => $this->store->initialize() && $this->store->delete($id))) {
            $this->flash('success', 'Certificate deleted successfully');
        } else {
            $this->flash('error', 'Failed to delete certificate');
        }

        $this->redirect('/certificates');
    }

    public function acme(array $params = []): void
    {
        $action = $this->post('action');
        $value = $this->post('domain');
        $domain = is_string($value) ? strtolower(trim($value)) : '';
        $messages = [
            'stage' => 'Staging succeeded. Your current certificate is unchanged. You can now request a production certificate.',
            'issue' => 'WebAdmin is serving the new certificate. Automatic renewal is enabled.',
            'disable' => 'Automatic renewal disabled. WebAdmin will keep serving the current certificate.',
        ];
        if (!is_string($action) || !isset($messages[$action])) {
            $this->flash('error', 'Invalid certificate operation');
        } elseif ($action !== 'disable' && (!AcmeService::validDomain($domain) || $this->post('agree') !== '1')) {
            $this->flash('error', 'Enter a fully qualified hostname and accept the subscriber agreement.');
        } else {
            $args = $action === 'disable' ? [$action] : [$action, $domain];
            $result = (new PrivilegedExecutor())->execute('webadmin-acme', $args);
            $this->flash($result['success'] ? 'success' : 'error',
                $result['success'] ? $messages[$action] : ($result['output'] ?: 'Certificate request failed'));
        }
        $this->redirect('/certificates#acme');
    }

    /**
     * Apply a server certificate as the web admin SSL certificate.
     */
    public function saveSslCertificate(array $params = []): void
    {
        $certificateId = trim((string)$this->post('ssl_cert_id', ''));
        if ($certificateId === '') {
            $this->flash('error', 'Please select a server certificate');
            $this->redirect('/certificates#ssl-certificate');
            return;
        }

        try {
            ConfigLock::run(function () use ($certificateId): void {
                if (!$this->store->initialize()) {
                    throw new \RuntimeException('Unable to initialize certificate store');
                }
                if (($this->store->get($certificateId)['type'] ?? null) !== CertificateStore::DIR_SERVER) {
                    throw new \RuntimeException('Selected server certificate is unavailable');
                }
                $combined = $this->buildCombinedPem($this->store->getContent($certificateId) ?? '');
                if ($combined === '') {
                    throw new \RuntimeException('Upload a matching private key for this server certificate');
                }

                WebAdminCertificate::validate($combined);
                $result = (new PrivilegedExecutor())->writeWebAdminSslPem($combined);
                if (!$result['success']) {
                    throw new \RuntimeException($result['output'] ?: 'WebAdmin certificate installation failed');
                }
            });
            $this->flash('success', 'WebAdmin is serving the selected certificate. It will persist after reboot.');
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect('/certificates#ssl-certificate');
    }

    /**
     * Build a combined PEM (certificate + private key) for lighttpd.
     */
    private function buildCombinedPem(string $certificateContent): string
    {
        $certificateContent = trim($certificateContent);
        if ($certificateContent === '') {
            return '';
        }

        if (CertificateInfo::isPemPrivateKey($certificateContent)) {
            return $certificateContent . "\n";
        }

        foreach ($this->store->listByType(CertificateStore::DIR_PRIVATE) as $entry) {
            $keyId = (string)($entry['id'] ?? '');
            if ($keyId === '') {
                continue;
            }

            $keyContent = $this->store->getContent($keyId);
            if (!is_string($keyContent) || !CertificateInfo::isPemPrivateKey($keyContent)) {
                continue;
            }

            if (CertificateInfo::certMatchesKey($certificateContent, $keyContent)) {
                return $certificateContent . "\n" . trim($keyContent) . "\n";
            }
        }

        return '';
    }
}
