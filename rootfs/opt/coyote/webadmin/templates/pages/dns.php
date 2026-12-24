<?php
$pageTitle = 'DNS Forwarding';
$page = 'dns';
$trusted = $dns['interfaces'] ?? [];
?>
<div class="card">
    <h3>DNS forwarding for clients</h3>
    <p>Clients on trusted interfaces can query this router on TCP and UDP port 53.
        Select only networks you trust. Public access can turn the router into an open resolver.</p>
    <?php if ($dns['allow_all'] ?? false): ?>
        <div class="alert alert-warning">The current configuration allows all interfaces. Saving replaces that access with the selection below.</div>
    <?php endif; ?>
    <?php if (array_diff($trusted, $interfaces)): ?>
        <div class="alert alert-warning">Saving removes unavailable interfaces from the trusted list.</div>
    <?php endif; ?>
    <form method="post" action="/dns">
        <div class="form-group">
            <label for="enabled">DNS forwarding</label>
            <select id="enabled" name="enabled">
                <option value="0" <?= empty($dns['enabled']) ? 'selected' : '' ?>>Disabled</option>
                <option value="1" <?= !empty($dns['enabled']) ? 'selected' : '' ?>>Enabled</option>
            </select>
        </div>
        <fieldset class="address-fieldset">
            <legend>Trusted interfaces</legend>
            <?php foreach ($interfaces as $name): ?>
                <div class="form-group-inline">
                    <label><input type="checkbox" name="interfaces[]" value="<?= htmlspecialchars($name) ?>"
                        <?= in_array($name, $trusted, true) ? 'checked' : '' ?>> <?= htmlspecialchars($name) ?></label>
                </div>
            <?php endforeach; ?>
            <?php if (!$interfaces): ?>
                <p>Enable an interface under <a href="/network">Network</a> first.</p>
            <?php endif; ?>
        </fieldset>
        <div class="form-group">
            <label for="forwarders">Upstream DNS servers</label>
            <textarea id="forwarders" name="forwarders" rows="3" placeholder="One IP address per line"><?= htmlspecialchars(implode("\n", $dns['forwarders'] ?? [])) ?></textarea>
            <small>Enter IPv4 or IPv6 addresses separated by commas or whitespace. Leave blank to use the router's own resolvers.</small>
        </div>
        <input type="hidden" name="revision" value="<?= $revision ?>">
        <button type="submit" class="btn btn-primary">Save DNS Forwarding</button>
        <small class="form-note">Choose Apply Configuration to activate the draft.</small>
    </form>
    <p>Set the router's own resolvers in <a href="/system">System</a> and the addresses advertised to clients in <a href="/dhcp">DHCP</a>.</p>
</div>
