<?php
$pageTitle = $bridge ? 'Edit Bridge' : 'Add Bridge';
$page = 'network';
$name = $bridge['name'] ?? '';
?>
<div class="dashboard-grid">
    <div class="card full-width">
        <h3><?= $pageTitle ?></h3>
        <div class="alert alert-warning">
            Only join ports on the same trusted network. Traffic between bridge ports can bypass routed firewall rules.
            Spanning Tree prevents loops and can delay forwarding for about eight seconds.
        </div>
        <form method="post" action="/network/bridge">
            <input type="hidden" name="original" value="<?= htmlspecialchars($name) ?>">
            <div class="form-group">
                <label for="bridge-name">Bridge name</label>
                <input type="text" id="bridge-name" name="name" required maxlength="15" placeholder="br0"
                       value="<?= htmlspecialchars($name) ?>" <?= $bridge ? 'readonly' : '' ?>>
                <small>Start with br, then use letters, digits, underscores or dashes.</small>
            </div>
            <fieldset class="form-group">
                <legend>Ethernet ports</legend>
                <?php foreach ($available as $port): ?>
                <label><input type="checkbox" name="members[]" value="<?= htmlspecialchars($port) ?>"
                    <?= in_array($port, $bridge['members'] ?? [], true) ? 'checked' : '' ?>> <?= htmlspecialchars($port) ?></label>
                <?php endforeach; ?>
                <small>Choose at least one unconfigured port. Remove existing interface settings and move any routes and services first.</small>
            </fieldset>
            <div class="form-group">
                <label for="bridge-addresses">Static addresses (optional)</label>
                <input type="text" id="bridge-addresses" name="addresses" value="<?= htmlspecialchars(implode(', ', $bridge['addresses'] ?? [])) ?>"
                       placeholder="192.0.2.1/24, 2001:db8::1/64">
                <small>Enter comma-separated IPv4 or IPv6 addresses with prefixes. Leave blank for Layer 2 only.</small>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save Bridge</button>
                <a href="/network" class="btn">Cancel</a>
            </div>
            <p class="text-muted">Save updates the draft. Apply and confirm changes within 60 seconds to keep them.</p>
        </form>
    </div>
    <?php if ($bridge): ?>
    <div class="card">
        <h3>Remove Bridge</h3>
        <form method="post" action="/network/interface/<?= urlencode($name) ?>/delete">
            <button type="submit" class="btn btn-danger" data-confirm="Remove the bridge and release its ports on Apply?">Remove Bridge</button>
        </form>
    </div>
    <?php endif; ?>
</div>
