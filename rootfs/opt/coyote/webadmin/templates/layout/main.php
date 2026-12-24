<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= htmlspecialchars((string)($csrfToken ?? '')) ?>">
    <title><?= htmlspecialchars($pageTitle ?? 'Coyote Linux') ?></title>
    <link rel="icon" href="/assets/img/logo.png">
    <link rel="stylesheet" href="/assets/css/style.css">
</head>
<body>
    <div id="sidebar-overlay" class="sidebar-overlay"></div>
    <nav class="sidebar" id="sidebar">
        <div class="logo">
            <img src="/assets/img/logo.png" alt="Coyote Linux" class="logo-img">
            <span class="logo-text">Coyote Linux</span>
            <span class="logo-version"><?= trim(@file_get_contents('/etc/coyote/version') ?: '4.0') ?></span>
        </div>
        <ul class="nav-menu">
            <li><a href="/dashboard" class="<?= ($page ?? '') === 'dashboard' ? 'active' : '' ?>">Dashboard</a></li>
            <li><a href="/network" class="<?= ($page ?? '') === 'network' ? 'active' : '' ?>">Network</a></li>
            <li><a href="/firewall" class="<?= ($page ?? '') === 'firewall' ? 'active' : '' ?>">Firewall</a></li>
            <li><a href="/nat" class="<?= ($page ?? '') === 'nat' ? 'active' : '' ?>">NAT</a></li>
            <?php if (($features['vpn'] ?? false)): ?>
            <li><a href="/vpn" class="<?= ($page ?? '') === 'vpn' ? 'active' : '' ?>">VPN</a></li>
            <?php endif; ?>
            <?php if (($features['loadbalancer'] ?? false)): ?>
            <li><a href="/loadbalancer" class="<?= ($page ?? '') === 'loadbalancer' ? 'active' : '' ?>">Load Balancer</a></li>
            <?php endif; ?>
            <li><a href="/services" class="<?= ($page ?? '') === 'services' ? 'active' : '' ?>">Services</a></li>
            <li><a href="/dhcp" class="<?= ($page ?? '') === 'dhcp' ? 'active' : '' ?>">DHCP</a></li>
            <li><a href="/dns" class="<?= ($page ?? '') === 'dns' ? 'active' : '' ?>">DNS Forwarding</a></li>
            <li><a href="/certificates" class="<?= ($page ?? '') === 'certificates' ? 'active' : '' ?>">Certificates</a></li>
            <li><a href="/system" class="<?= ($page ?? '') === 'system' ? 'active' : '' ?>">System</a></li>
            <li><a href="/firmware" class="<?= ($page ?? '') === 'firmware' ? 'active' : '' ?>">Firmware</a></li>
        </ul>
        <div class="nav-footer">
            <ul class="nav-menu nav-menu-footer">
                <li><a href="/apply" class="<?= ($page ?? '') === 'apply' ? 'active' : '' ?><?= ($hasUncommittedChanges ?? false) ? ' apply-pending' : '' ?>">Apply Configuration</a></li>
                <li><a href="/tools" class="<?= ($page ?? '') === 'tools' ? 'active' : '' ?>">Tools</a></li>
            </ul>
            <form method="post" action="/logout">
                <button type="submit" class="nav-logout-button">Logout</button>
            </form>
        </div>
    </nav>

    <main class="content">
        <header class="content-header">
            <button id="sidebar-toggle" class="sidebar-toggle" aria-label="Toggle Navigation">
                <span class="icon">☰</span>
            </button>
            <h1><?= htmlspecialchars($pageTitle ?? 'Dashboard') ?></h1>
        </header>

        <?php if ($timedOut): ?>
            <div class="alert alert-warning" role="alert">Confirmation timed out. The previous configuration was restored.</div>
        <?php endif; ?>

        <?php foreach ($this->getFlashMessages() as $flash): ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type']) ?>" data-auto-dismiss="5000">
                <?= htmlspecialchars($flash['message']) ?>
            </div>
        <?php endforeach; ?>

        <div class="content-body">
            <?= $pageContent ?>
        </div>
    </main>

    <script src="/assets/js/app.js"></script>
</body>
</html>
