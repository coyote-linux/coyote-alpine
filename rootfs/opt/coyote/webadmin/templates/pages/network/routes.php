<?php
$pageTitle = 'Static Routes';
$page = 'network';
$rows = array_merge($routes, [[], [], []]);
?>

<div class="dashboard-grid">
    <div class="card full-width">
        <h3>Static Routes</h3>
        <p>Enter an IPv4 or IPv6 network with its prefix length, or <code>default</code> to use the gateway’s address family.
            For an on-link route, select a device and leave the gateway blank. Use <code>::/0</code> for an on-link IPv6 default.</p>
        <p>Lower metrics take priority. Leave the metric blank for the system default. Check Delete to remove a saved route.</p>
        <form method="post" action="/network/routes">
            <input type="hidden" name="row_count" value="<?= count($rows) ?>">
            <table>
                <thead>
                    <tr>
                        <th>Destination</th>
                        <th>Gateway</th>
                        <th>Metric</th>
                        <th>Device</th>
                        <th>Delete</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $idx => $route):
                        $device = $route['interface'] ?? $route['device'] ?? '';
                        $destination = $route['destination'] ?? '';
                        if ($destination === 'default' && empty($route['gateway']) && ($route['family'] ?? '') === 'ipv6') {
                            $destination = '::/0';
                        }
                    ?>
                    <tr>
                        <td>
                            <input type="text" name="destination[]" value="<?= htmlspecialchars($destination) ?>" placeholder="default or CIDR" style="width: 100%;">
                        </td>
                        <td>
                            <input type="text" name="gateway[]" value="<?= htmlspecialchars($route['gateway'] ?? '') ?>" placeholder="Gateway IP" style="width: 100%;">
                        </td>
                        <td>
                            <input type="number" name="metric[]" value="<?= htmlspecialchars($route['metric'] ?? '') ?>" min="0" max="4294967295" style="width: 100%;">
                        </td>
                        <td>
                            <select name="device[]" style="width: 100%;">
                                <option value="">Automatic</option>
                                <?php foreach ($interfaceNames as $iface): ?>
                                <option value="<?= htmlspecialchars($iface) ?>" <?= $device === $iface ? 'selected' : '' ?>><?= htmlspecialchars($iface) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td>
                            <?php if (isset($routes[$idx])): ?>
                            <input type="checkbox" name="delete[<?= $idx ?>]" value="1" aria-label="Delete route <?= $idx + 1 ?>">
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div style="margin-top: 1rem;">
                <button type="submit" class="btn btn-primary">Save Routes</button>
                <a href="/network" class="btn">Back to Network</a>
                <small class="form-note">Use Apply Configuration to activate and confirm your changes.</small>
            </div>
        </form>
    </div>
</div>
