<?php
$pageTitle = 'Router Service Access';
$page = 'firewall';
$editing = $index !== null;
$rule = $editing ? $grants[$index] : [];
?>
<div class="page-header">
    <a href="/firewall" class="btn btn-small">&larr; Back to Firewall</a>
</div>
<div class="dashboard-grid">
    <div class="card full-width">
        <h3>Allowed connections to this router</h3>
        <p>These permissions allow clients to reach local listeners such as OpenVPN or HAProxy.
            They do not start a service or forward traffic through the router. Unmatched connections remain subject to the firewall policy.</p>
        <p>Manage <a href="/firewall/access">WebAdmin and SSH</a>, <a href="/dns">DNS forwarding</a> and <a href="/dhcp">DHCP</a> separately.</p>
        <?php if ($otherRules): ?>
            <p class="alert alert-warning">Other direct firewall rules are present. This editor leaves them unchanged.</p>
        <?php endif; ?>
        <?php if (!$grants): ?>
            <p class="text-muted">No router service permissions configured here.</p>
        <?php else: ?>
            <div class="table-scroll" role="region" aria-label="Router service permissions" tabindex="0">
                <table class="data-table">
                    <thead><tr><th>Incoming interface</th><th>Source</th><th>Router IP</th><th>Service</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($grants as $id => $grant): ?>
                        <tr>
                            <td><?= htmlspecialchars($grant['interface']) ?></td>
                            <td><?= htmlspecialchars($grant['source']) ?></td>
                            <td><?= htmlspecialchars($grant['destination']) ?></td>
                            <td><?= strtoupper($grant['protocol']) ?>/<?= (int)$grant['destination_port'] ?></td>
                            <td>
                                <form method="post" action="/firewall/services" class="form-inline">
                                    <a class="btn btn-small" href="/firewall/services/<?= $id ?>">Edit</a>
                                    <input type="hidden" name="index" value="<?= $id ?>">
                                    <input type="hidden" name="revision" value="<?= $revision ?>">
                                    <button type="submit" name="operation" value="delete" class="btn btn-danger btn-small">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <div class="card full-width">
        <h3><?= $editing ? 'Edit' : 'Add' ?> service permission</h3>
        <form method="post" action="/firewall/services">
            <div class="form-group">
                <label for="interface">Incoming interface</label>
                <select id="interface" name="interface" required>
                    <option value="">Select an interface</option>
                    <?php foreach ($interfaces as $name): ?>
                        <option value="<?= htmlspecialchars($name) ?>" <?= ($rule['interface'] ?? '') === $name ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="source">Client IP or network (CIDR)</label>
                <input type="text" id="source" name="source" required placeholder="198.51.100.2" value="<?= htmlspecialchars($rule['source'] ?? '') ?>">
                <small>Use the smallest trusted network. A /0 prefix permits every source in that address family.</small>
            </div>
            <div class="form-group">
                <label for="destination">Router IP address</label>
                <input type="text" id="destination" name="destination" required placeholder="198.51.100.1" value="<?= htmlspecialchars($rule['destination'] ?? '') ?>">
                <small>Use the local address clients connect to. Update this rule if the address changes.</small>
            </div>
            <div class="form-group">
                <label for="protocol">Protocol</label>
                <select id="protocol" name="protocol">
                    <option value="tcp">TCP</option>
                    <option value="udp" <?= ($rule['protocol'] ?? '') === 'udp' ? 'selected' : '' ?>>UDP</option>
                </select>
            </div>
            <div class="form-group">
                <label for="destination_port">Listener port</label>
                <input type="number" id="destination_port" name="destination_port" required min="1" max="65535" value="<?= htmlspecialchars((string)($rule['destination_port'] ?? '')) ?>">
            </div>
            <?php if ($editing): ?>
                <input type="hidden" name="index" value="<?= (int)$index ?>">
                <a href="/firewall/services" class="btn">Cancel edit</a>
            <?php endif; ?>
            <input type="hidden" name="revision" value="<?= $revision ?>">
            <button type="submit" name="operation" value="<?= $editing ? 'edit' : 'add' ?>" class="btn btn-primary"><?= $editing ? 'Save' : 'Add' ?> Permission</button>
            <small class="form-note">Choose Apply Configuration to activate the draft.</small>
        </form>
    </div>
</div>
