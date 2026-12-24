# Coyote Linux 4 administrator guide

Keep local console access while changing management settings or firmware.
Protect the console and boot media as carefully as a root login. The installed
recovery menu includes a privileged shell.

## Establish management access

1. Remove the installer and boot the installed disk. On a fresh installation,
   choose separate passwords for WebAdmin `admin` and local `root` at the
   console. Each must be 12–72 bytes with no control characters. An existing
   configured appliance can boot unattended with a provisioned login.
2. Sign in as `root`. Use `ip addr` and `ip route` to find the management
   address and route. If the installer used DHCP, check the upstream lease.
   To change the address locally, run `coyote-config` and select **Network
   Configuration → Configure Interfaces**. Check **Static Routes** as well.
3. In `coyote-config`, choose **Firewall Settings → Web Admin Hosts → Add
   Host/Network**. Enter the address of the **client** that will manage the
   appliance, or a narrow trusted subnet. Apply, then answer **Keep these
   settings?** within 60 seconds after checking access. Use **SSH Access
   Hosts** separately for SSH. Empty lists block management under the default
   firewall policy.
4. Open `https://<management-address>/`. Compare the browser's SHA-256
   certificate fingerprint with the result of this local command before
   entering credentials.

   ```sh
   openssl x509 -in /mnt/config/ssl/server.pem -noout -fingerprint -sha256
   ```

5. Sign in as `admin`. If an upgrade prompts you to separate a shared
   password, complete the WebAdmin change and sign in again. Under **System**,
   download the saved configuration and secure it off the appliance.

## When settings take effect

WebAdmin and the API share one draft across sessions. **Apply Configuration**
acts on the whole draft. Coordinate with other operators. A console edit or
console restore requires a clean draft. During a trial, resolve that trial
before attempting further edits, password changes or saves.

| Action | Effect | What survives a reboot |
|---|---|---|
| Save a settings form, submit an API edit or stage a WebAdmin restore | Updates the shared draft. A restore replaces existing draft edits. | Only previously committed settings |
| Discard Changes | Removes the draft. Running services stay as they are. | Previously committed settings |
| Apply changes that require confirmation | Activates a 60-second trial. Test from a fresh connection, then choose **Confirm & Save** or **Cancel & Rollback**. | The new settings only after confirmation |
| Apply without a countdown | Activates and saves the draft on success. | The full applied configuration |
| Accept **Apply and save** or restore a backup at the console | Uses the same checks. Answer **Keep these settings?** when prompted. | Successful changes after any required confirmation |
| Start, stop or restart a service, or connect or disconnect an IPsec tunnel | Changes live state. A later Apply or restart can change it again. | Existing startup settings |
| Choose **Enable now and at boot** or **Disable now and at boot** at the console | Changes configuration through Apply. | The committed service setting |
| Change a password | Updates the selected account immediately. Changing the WebAdmin password signs you out and leaves unrelated draft edits alone. | The new password |
| Create or delete a backup, upload a certificate or manage OpenVPN PKI material | Changes stored files directly. Certificate assignment also switches the HTTPS listener immediately. | Stored files and successful assignments |
| Upload or download a firmware archive | Verifies and stages the files. **Apply Update & Reboot** requests installation. | Staged files until cleared or consumed, then the release that completes boot successfully |

**Expect a countdown** for interface and route changes, firewall rules, NAT,
management allowlists, SSH port, VPN, and changes that affect DHCP or DNS
firewall access. Switching between automatic and static appliance DNS with
an active DHCP interface also changes the network configuration. Hostname,
timezone, NTP, UDP logging, DHCP reservation and HAProxy edits alone normally
save on successful Apply. If any part needs confirmation, the entire change
does. Check the Apply page before proceeding.

Use `coyote-cli config show` for a redacted view of the running configuration
and `coyote-cli config validate` to check it. During a confirmation trial,
the running file still holds the earlier settings. Use `ip addr`, `ip route`
and a new management connection to check live changes. Treat diagnostic output
as sensitive. `coyote-cli config save` validates and persists the running copy,
making a pre-save backup when there is an existing saved file. It does not
commit the WebAdmin draft. `coyote-cli config load` replaces the running
configuration file from storage or defaults. It does not reconfigure live
interfaces or restart services. Use the guided Apply workflow for live edits.

## Recover management access

### A change disconnected the client

1. During a trial, leave it unconfirmed. The local watchdog restores the
   earlier settings after 60 seconds without needing a browser connection.
   Reconnect to the **previous** address and port. If connected, you can
   choose **Cancel & Rollback** sooner.
2. If the connection still fails, sign in locally. Check the interface, route,
   management allowlists and listeners using the checks below. Re-add the
   client's address before removing an old entry. Test from a second session.
3. If WebAdmin reports recovery in progress, let the watchdog retry. Check
   `rc-service coyote-watchdog status` and the Apply log. Leave the transaction
   files intact. A failed Apply can leave a draft for correction. Review or
   discard it once recovery finishes. A change already confirmed requires a
   new edit or restore.

### A password is lost

With authenticated root access, resolve outstanding edits, run `coyote-config`
and select **System Settings → Reset a Password**. Choose **WebAdmin admin**
or **Local root**. Use a separate password for each account. Test a fresh
login before closing the recovery session. A WebAdmin login alone cannot
reset local root. If both logins are lost, check for an authorized SSH key
and working SSH access first. The factory reset below is destructive.

### Restore a known configuration

1. On **System**, choose **Create Backup** for a local copy or **Download
   Saved Config (includes secrets)** for an off-device copy. These are saved
   settings, including sensitive material such as password hashes and VPN
   secrets. Secure them accordingly. Separate files such as TLS keys, SSH
   keys and the OpenVPN PKI need their own protected copies.
2. Select **Stage Restore** beside a local backup or use **Upload & Stage
   Restore** for a downloaded JSON file. Check interface names and optional
   features on the destination. Apply and confirm when prompted. Restores
   preserve the appliance's current login credentials.
3. If only the console works, use **System Settings → Restore Configuration**,
   choose a numbered local backup and confirm the restore. This starts Apply
   directly. Verify reachability, then accept **Keep these settings?** if
   prompted. Check again after a reboot.

## Recover from the installed boot menu

Choose **Rescue Mode** in the installed Syslinux menu or press **r** during
the three-second recovery prompt on normal startup. The installer media's
rescue entry opens a shell. It does not open the installed configuration menu.

- **Edit configuration** opens a private copy of the installed disk's
  `COYOTE_CFG` settings in `vi`. Use `:q!` to cancel or `:wq` and confirm to
  stage an edit. Select **Continue normal boot**. Startup validates the edit,
  preserves login credentials and makes a `pre-recovery-` backup before
  installing accepted settings. An invalid candidate is set aside and the
  old settings remain. Offline edits have no timed connectivity trial.
- **Rollback to previous firmware** verifies and restores the previous
  kernel, initramfs and filesystem together, then reboots. Configuration is
  separate. This requires a complete previous release. If the current kernel
  cannot start, **Previous Version (after upgrade)** in Syslinux selects the
  previous release for that boot. To restore it persistently, enter recovery
  with **r** during that boot and choose rollback. If neither boots, use
  trusted installer rescue media and preserve the configuration partition
  before considering a fresh installation.
- **Reset configuration to defaults** replaces network settings, firewall
  settings and login credentials, then reboots. Use it only as a last resort.
  Backups, SSH keys and other stored files remain. This is **not a secure
  erase**. Enroll new passwords locally. Before allowing SSH, review retained
  keys in `/mnt/config/root/.ssh/authorized_keys` and, if present,
  `/mnt/config/dropbear/authorized_keys`. Restore a local backup or configure
  the management interface and allowlists again. The normal console also
  offers **System Settings → Factory Reset**.

## Troubleshooting from the console

| Symptom | Check | Next step |
|---|---|---|
| HTTPS times out | `ip addr`, `ip route`, `ss -lnt`, `coyote-cli firewall status` | Check TCP 443, the client source address and **Web Admin Hosts**. For SSH, check its separate list and configured port. |
| Login rejected | Verify the correct account and address. Check the device certificate. | After repeated attempts, wait a minute before retrying. Use the console password reset if needed. |
| A service failed to start | `rc-status` and `rc-service coyote-config status`, then `rc-service coyote-services status` | Check configuration and missing interfaces first. A configured service can fail even when WebAdmin is reachable. |
| DNS or DHCP fails | `rc-service dnsmasq status`, `ss -lun`, `cat /etc/resolv.conf` | Check the assigned interface and range. Appliance resolvers and client DNS options are separate. DHCP-only mode has no DNS listener. |
| VPN or load balancing is missing | `cat /etc/coyote/features.json`, `coyote-cli vpn status`, `coyote-cli lb status` | Check the image includes the component and its dependencies. Enabling a service cannot install a missing package. |
| Firmware did not change or reverted | `coyote-cli version`, `firmware-update status`, `rc-service coyote-boot-success status` | Check the signed archive and both sidecars, free space with `df -h` and failed services. A failed trial returns to the prior release on the next normal boot. |

Capture relevant entries from `/var/log/messages`, `/var/log/coyote-apply.log`
and `/var/log/lighttpd/error.log` before rebooting. Logs in RAM are volatile.
Redact secrets before sharing diagnostics. For a beta report include the
build, `uname -r`, install medium, interface types and the last successful step.
