<?php $pageTitle = 'System'; $page = 'system'; ?>

<?php
$applyStatus = $applyStatus ?? ['pending' => false, 'remaining' => 0, 'hasChanges' => false];
$forcePasswordChange = $forcePasswordChange ?? false;
?>

<?php if (!$forcePasswordChange && ($applyStatus['recovering'] ?? false)): ?>
<div class="alert alert-danger">Configuration recovery is in progress. The watchdog will retry automatically.</div>
<?php elseif (!$forcePasswordChange && $applyStatus['pending']): ?>
<div class="apply-countdown-overlay" id="countdown-overlay">
    <div class="apply-countdown-modal">
        <h3>Configuration Applied</h3>
        <p>Please verify your settings are working correctly.</p>
        <p class="countdown-timer">
            Time remaining: <span id="countdown"><?= $applyStatus['remaining'] ?></span> seconds
        </p>
        <p>If you don't confirm, the previous configuration will be restored automatically.</p>
        <div class="countdown-actions">
            <form method="post" action="/system/config/confirm" style="display: inline;">
                <input type="hidden" name="transaction" value="<?= htmlspecialchars($applyStatus['transaction']) ?>">
                <button type="submit" class="btn btn-primary btn-large">Confirm &amp; Save</button>
            </form>
            <form method="post" action="/system/config/cancel" style="display: inline;">
                <input type="hidden" name="transaction" value="<?= htmlspecialchars($applyStatus['transaction']) ?>">
                <button type="submit" class="btn btn-danger">Cancel &amp; Rollback</button>
            </form>
        </div>
    </div>
</div>

<script>
(function() {
    var remaining = <?= $applyStatus['remaining'] ?>;
    var countdownEl = document.getElementById('countdown');

    var timer = setInterval(function() {
        remaining--;
        if (countdownEl) {
            countdownEl.textContent = remaining;
        }
        if (remaining <= 0) {
            clearInterval(timer);
            window.location.reload();
        }
    }, 1000);
})();
</script>
<?php endif; ?>

<?php if ($forcePasswordChange): ?>
<div class="alert alert-warning">Your WebAdmin password also grants local root access. Choose a separate WebAdmin password to continue.</div>
<?php endif; ?>

<div class="dashboard-grid">
    <?php if (!$forcePasswordChange && $applyStatus['hasChanges'] && !$applyStatus['pending']): ?>
    <div class="card apply-config-card <?= $applyStatus['requiresCountdown'] ? 'countdown-required' : 'no-countdown' ?>">
        <h3>Pending Configuration Changes</h3>
        <?php if ($applyStatus['requiresCountdown']): ?>
        <p>The shared draft requires confirmation.</p>
        <p class="countdown-warning">These changes could affect remote access. After applying, you will have <strong>60 seconds</strong> to confirm before automatic rollback.</p>
        <?php else: ?>
        <p>You have uncommitted changes that have not been applied to the system.</p>
        <p class="safe-apply-note">Apply Configuration will activate and save the entire draft without a countdown.</p>
        <?php endif; ?>
        <div class="apply-actions">
            <form method="post" action="/system/config/apply" style="display: inline;">
                <?php if ($applyStatus['requiresCountdown']): ?>
                <button type="submit" class="btn btn-primary btn-large" data-confirm="Apply configuration changes? You will have 60 seconds to confirm before automatic rollback.">Apply Configuration</button>
                <?php else: ?>
                <button type="submit" class="btn btn-primary btn-large" data-confirm="Apply configuration changes?">Apply Configuration</button>
                <?php endif; ?>
            </form>
            <form method="post" action="/system/config/discard" style="display: inline;">
                <button type="submit" class="btn btn-danger" data-confirm="Discard all uncommitted changes?">Discard Changes</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$forcePasswordChange): ?>
    <div class="card">
        <h3>Basic Settings</h3>
        <form method="post" action="/system">
            <div class="form-group">
                <label for="hostname">Hostname</label>
                <input type="text" id="hostname" name="hostname" value="<?= htmlspecialchars($hostname ?? 'coyote') ?>" required pattern="[a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?" title="Valid hostname (letters, numbers, hyphens)">
            </div>
            <div class="form-group">
                <label for="domain">Domain</label>
                <input type="text" id="domain" name="domain" value="<?= htmlspecialchars($domain ?? '') ?>" placeholder="local.lan">
            </div>
            <div class="form-group">
                <label for="timezone">Timezone</label>
                <select id="timezone" name="timezone">
                    <?php foreach ($timezones ?? [] as $tz): ?>
                    <option value="<?= htmlspecialchars($tz) ?>" <?= ($tz === ($timezone ?? 'UTC')) ? 'selected' : '' ?>><?= htmlspecialchars($tz) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="nameservers">DNS Servers</label>
                <input type="text" id="nameservers" name="nameservers" value="<?= htmlspecialchars(implode(', ', $nameservers ?? ['1.1.1.1'])) ?>" placeholder="1.1.1.1, 8.8.8.8">
                <small>Separate addresses with commas. Clear the field to use DNS from a DHCP interface. Configure DNS for clients separately.</small>
            </div>
            <div class="form-group">
                <label for="ssh_port">SSH port</label>
                <input type="number" id="ssh_port" name="ssh_port" min="1" max="65535" required value="<?= (int)($sshPort ?? 22) ?>">
                <small>Changing the port moves the SSH listener and its <a href="/firewall/access">access rules</a>. Port 443 is reserved for HTTPS.</small>
            </div>
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <small class="form-note">Save updates the shared draft. Choose Apply Configuration to activate it before rebooting.</small>
        </form>
    </div>

    <div class="card">
        <h3>Remote Syslog</h3>
        <form method="post" action="/system/syslog">
            <div class="form-group-inline">
                <label>
                    <input type="checkbox" name="syslog_remote_enabled" value="1" <?= ($syslogRemoteEnabled ?? false) ? 'checked' : '' ?>>
                    Enable Remote Syslog
                </label>
            </div>
            <div class="form-group">
                <label for="syslog_remote_host">Remote Host</label>
                <input type="text" id="syslog_remote_host" name="syslog_remote_host" value="<?= htmlspecialchars($syslogRemoteHost ?? '') ?>" placeholder="syslog.example.com">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="syslog_remote_port">Port</label>
                    <input type="number" id="syslog_remote_port" min="1" max="65535" required name="syslog_remote_port" value="<?= htmlspecialchars($syslogRemotePort ?? '514') ?>" placeholder="514">
                </div>
                <div class="form-group">
                    <label for="syslog_remote_protocol">Protocol</label>
                    <select id="syslog_remote_protocol" name="syslog_remote_protocol">
                        <option value="udp" <?= ($syslogRemoteProtocol ?? 'udp') === 'udp' ? 'selected' : '' ?>>UDP</option>
                        <option value="tcp" <?= ($syslogRemoteProtocol ?? 'udp') === 'tcp' ? 'selected' : '' ?>>TCP</option>
                    </select>
                </div>
            </div>
            <small class="form-note">UDP and TCP send logs without encryption. Use a trusted network. Local logging stays on.</small>
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <small class="form-note">Save updates the shared draft. Choose Apply Configuration to activate it before rebooting.</small>
        </form>
    </div>

    <div class="card">
        <h3>Time Synchronization</h3>
        <form method="post" action="/system/ntp">
            <div class="form-group-inline">
                <label>
                    <input type="checkbox" name="ntp_enabled" value="1" <?= ($ntpEnabled ?? true) ? 'checked' : '' ?>>
                    Enable NTP Time Synchronization
                </label>
            </div>
            <div class="form-group">
                <label for="ntp_servers">NTP Servers</label>
                <input type="text" id="ntp_servers" name="ntp_servers" value="<?= htmlspecialchars(implode(', ', $ntpServers ?? ['pool.ntp.org'])) ?>" placeholder="pool.ntp.org, time.nist.gov">
                <small>Comma-separated list of NTP server hostnames or IP addresses</small>
            </div>
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <small class="form-note">Save updates the shared draft. Choose Apply Configuration to activate it before rebooting.</small>
        </form>
    </div>

    <?php endif; ?>

    <div class="card" id="password">
        <h3>Change WebAdmin Password</h3>
        <form method="post" action="/system/password">
            <div class="form-group">
                <label for="current_password">Current Admin Password</label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
            </div>
            <div class="form-group">
                <label for="new_password">New Admin Password</label>
                <input type="password" id="new_password" name="new_password" autocomplete="new-password" required minlength="12" maxlength="72">
                <small>Use 12–72 bytes. This changes only WebAdmin access and signs you out on all devices.</small>
            </div>
            <div class="form-group">
                <label for="confirm_password">Confirm New Password</label>
                <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required minlength="12" maxlength="72">
            </div>
            <button type="submit" class="btn btn-primary">Change Password and Sign Out</button>
        </form>
    </div>

    <?php if (!$forcePasswordChange): ?>

    <div class="card">
        <h3>Backup Configuration</h3>
        <p>Backups contain the saved settings and secrets. They exclude pending edits and separate certificate files.</p>
        <form method="post" action="/system/backup" style="display: inline;">
            <button type="submit" class="btn btn-primary">Create Backup</button>
        </form>
        <form method="post" action="/system/backup/download" style="display: inline;">
            <button type="submit" class="btn btn-primary" data-confirm="This backup contains passwords or keys. Store it securely. Continue?">Download Saved Config (includes secrets)</button>
        </form>

        <h4 style="margin-top: 1.5rem;">Restore Configuration</h4>
        <p>Restoring replaces the shared draft and keeps current login credentials. Choose Apply Configuration to activate it.</p>
        <form method="post" action="/system/restore/upload" enctype="multipart/form-data">
            <div class="form-group">
                <label for="config_file">Upload Configuration File</label>
                <input type="file" id="config_file" name="config_file" accept=".json">
            </div>
            <button type="submit" class="btn btn-primary" data-confirm="Replace the shared draft with the uploaded settings and keep current login credentials?">Upload &amp; Stage Restore</button>
        </form>

        <?php if (!empty($backups)): ?>
        <h4 style="margin-top: 1.5rem;">Available Backups</h4>
        <table>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Date</th>
                    <th>Size</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($backups as $backup): ?>
                <tr>
                    <td><?= htmlspecialchars($backup['name']) ?></td>
                    <td><?= htmlspecialchars($backup['date']) ?></td>
                    <td><?= number_format($backup['size']) ?> bytes</td>
                    <td>
                        <form method="post" action="/system/restore" style="display: inline;">
                            <input type="hidden" name="backup_name" value="<?= htmlspecialchars($backup['name']) ?>">
                            <button type="submit" class="btn btn-small" data-confirm="Replace the shared draft with this backup and keep current login credentials?">Stage Restore</button>
                        </form>
                        <form method="post" action="/system/backup/delete" style="display: inline;">
                            <input type="hidden" name="backup_name" value="<?= htmlspecialchars($backup['name']) ?>">
                            <button type="submit" class="btn btn-small btn-danger" data-confirm="Delete backup <?= htmlspecialchars($backup['name']) ?>?">Delete</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p><em>No backups available.</em></p>
        <?php endif; ?>
    </div>

    <div class="card">
        <h3>System Actions</h3>
        <p>These actions affect the running system.</p>
        <form method="post" action="/system/reboot" style="display: inline;">
            <div class="button-group">
                <button type="submit" class="btn btn-danger" data-confirm="Are you sure you want to reboot the system?">Reboot System</button>
            </div>
        </form>
        <form method="post" action="/system/shutdown" style="display: inline;">
            <div class="button-group">
                <button type="submit" class="btn btn-danger" data-confirm="Are you sure you want to shutdown the system? You will need physical access to turn it back on.">Shutdown System</button>
            </div>
        </form>
    </div>

    <?php endif; ?>
</div>
