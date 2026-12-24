<?php
$pageTitle = 'DHCP Reservations';
$page = 'dhcp';
$rows = array_merge($reservations, [[], [], []]);
?>

<div class="dashboard-grid">
    <div class="card full-width">
        <h3>DHCP Reservations</h3>
        <p>Enter one MAC address and IPv4 address per device. Check Remove to delete a reservation when you save.</p>

        <form method="post" action="/dhcp/reservations">
            <table>
                <thead>
                    <tr>
                        <th>MAC Address</th>
                        <th>IPv4 Address</th>
                        <th>Hostname (Optional)</th>
                        <th>Remove</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $idx => $reservation): ?>
                    <tr>
                        <td>
                            <input type="text" name="mac[]" value="<?= htmlspecialchars($reservation['mac'] ?? '') ?>" placeholder="00:11:22:33:44:55" maxlength="17" style="width: 100%;">
                        </td>
                        <td>
                            <input type="text" name="ip[]" value="<?= htmlspecialchars($reservation['ip'] ?? '') ?>" placeholder="192.168.1.50" maxlength="15" style="width: 100%;">
                        </td>
                        <td>
                            <input type="text" name="hostname[]" value="<?= htmlspecialchars($reservation['hostname'] ?? '') ?>" placeholder="device-name" maxlength="253" style="width: 100%;">
                        </td>
                        <td>
                            <?php if ($idx < count($reservations)): ?>
                            <input type="checkbox" name="remove[]" value="<?= $idx ?>" aria-label="Remove reservation <?= $idx + 1 ?>">
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <input type="hidden" name="row_count" value="<?= count($rows) ?>">
            <div style="margin-top: 1rem;">
                <button type="submit" class="btn btn-primary">Save Reservations</button>
                <a href="/dhcp" class="btn">Back to DHCP Settings</a>
                <small class="form-note">Click Apply Configuration to activate saved changes.</small>
            </div>
        </form>

        <div style="margin-top: 1.5rem;">
            <ul>
                <li>Use <code>00:11:22:33:44:55</code> or <code>00-11-22-33-44-55</code> for each MAC address.</li>
                <li>Choose an IPv4 address in your DHCP subnet.</li>
                <li>Completely empty rows are ignored.</li>
            </ul>
        </div>
    </div>
</div>
