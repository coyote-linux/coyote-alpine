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
timezone, NTP, remote logging, DHCP reservation and HAProxy edits alone normally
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

## Allow connections to a router service

Use **Firewall → Router Service Access** in WebAdmin, **Firewall Settings →
Router Service Access** in `coyote-config`, or run `coyote-cli firewall services`.
Enable the listener separately. Forwarding ACLs control traffic through the
router. These permissions apply to connections that terminate on the router.

1. Choose the incoming interface and enter a trusted client IP or CIDR.
   Enter the exact local IP the client will contact, using the same address
   family. Use a single TCP or UDP port for each permission.
2. For example, to let one client reach an OpenVPN TCP listener, select
   `eth2`, source `198.51.100.2`, router IP `198.51.100.1` and TCP port
   `1194`. Replace these example values with your actual endpoint and client.
   A `/0` source permits every address in that family on the chosen interface.
3. Apply the change. Before confirming, open a fresh connection from the
   permitted client and check that a second client is still blocked. Existing
   connections can stay open after a rule is removed.

Select an existing entry to edit or delete it. Update permissions when the
router IP or listener changes. The editor preserves other direct firewall
rules and their relative order. Review **Firewall Settings → View Rules** at
the console if an existing rule also covers the service.

Use the dedicated access controls for WebAdmin and SSH. The default HTTPS
allowlist covers TCP 443 only. An HTTP service such as HAProxy on TCP 80
needs its own permission. If upgrading from a preview that relied on implicit
port 80 access for management clients, add an explicit permission for those
clients. Explicit legacy WebAdmin HTTP settings remain honored.

## Forward DNS queries from trusted networks

Use **DNS Forwarding** in WebAdmin, **Services → DNS Forwarding** in
`coyote-config`, or run `coyote-cli dns`. Enable forwarding and select the
interfaces where clients should be able to reach TCP and UDP port 53.
Choose only trusted networks. Saving replaces any legacy unrestricted
access with the selected interfaces.

Enter upstream IPv4 or IPv6 addresses separated by commas or whitespace.
Leave the WebAdmin field blank or enter `-` at the console to use the
router's own resolvers. Pressing Enter at a console prompt accepts its
displayed default. Apply the change and test a lookup from a trusted
client. Verify an untrusted client cannot use the router as a resolver.

**System → DNS Servers** sets the appliance's own resolvers. **DHCP** sets
the resolver addresses advertised to clients. With both DHCP DNS fields
blank, clients receive the router as their resolver only when forwarding
is available on their DHCP interface. Otherwise they receive no resolver.
Adding a trusted DNS interface does not extend the DHCP pool to that network.

## Bridge Ethernet ports

**Only bridge ports on the same trusted network.** A bridge switches frames
directly between its members. Routed firewall rules and NAT do not separate
those ports. Keep the management connection on a separate interface while
making changes.

1. Open **Network → Add Bridge** in WebAdmin or **Network Configuration →
   Ethernet Bridges** in `coyote-config`. Use a name such as `br0`.
2. Select unused Ethernet ports. Each member must belong to one bridge only.
   Remove previous interface settings, VLANs, routes and service bindings
   before adding a port. Apply and confirm those changes first.
3. Enter static addresses with prefixes on the bridge, such as
   `192.0.2.1/24` and `2001:db8:1::1/64`. Leave the field blank for an
   unnumbered bridge. Bind services to the numbered bridge itself.
4. Apply and test traffic from a client before confirming the 60-second
   trial. Allow about eight seconds for Spanning Tree to start forwarding.
   Check `ip -d link show br0` and `ip link show master br0` at the console.

To release a port, edit or remove the bridge, apply and confirm. Move
dependent routes and services before deleting the bridge.

## Forward system logs

Under **System → Remote Syslog**, enable forwarding, enter the collector's
hostname or IP address and port, and select UDP or TCP. Save and apply, then
check the collector for a test message sent with `logger coyote-test`.
Local logging to `/var/log/messages` continues when forwarding is enabled.

Both transports send **unencrypted logs**. Use a trusted network or VPN.
UDP is the default. TCP uses newline-delimited records and retries during
an outage. Its 1,024-message queue is held in memory. A long outage or a
restart can discard queued records.

## Automate WebAdmin certificate renewal

WebAdmin supports one public DNS name with Let's Encrypt HTTP-01. This
feature is off until you request and install a production certificate.
Use manual upload for private names, wildcards, or when port 80 is in use.

1. Verify the clock, DNS resolution and outbound HTTPS. Point the public A
   and any AAAA records at this router. Every advertised address must reach
   it on TCP 80. Forward the port on any upstream router as needed.
2. Check that TCP 80 is free. Use **Firewall → Router Service Access** to
   allow validation traffic to the router's address on the incoming interface.
   The CA can use multiple source networks. Review the scope carefully.
   Coyote never opens this port automatically. Keep management HTTPS restricted.
3. Open **Certificates**, enter the public hostname, review the subscriber
   agreement and choose **Test staging**. This contacts the staging CA and
   tests the temporary challenge listener. The active certificate stays in
   place. A successful test is valid for one hour or until reboot.
4. Review the name and agreement again, then choose **Issue, install and
   auto-renew**. Public certificates disclose the hostname in certificate
   transparency logs. The new certificate takes effect immediately. Check
   the served fingerprint and open a new HTTPS connection using that name.

Keep the DNS records and TCP 80 permission in place for renewal. The
temporary HTTP listener serves challenge tokens only. It never serves
WebAdmin. Each day at 02:00 the router checks whether the certificate has
entered the final third of its lifetime, up to 30 days before expiry.
It checks the name, key and trust chain before installing a replacement
and verifies the live HTTPS fingerprint. If activation fails, Coyote tries
to restore the previous certificate. Check the system log for
`coyote-acme` errors.

**Stop automatic renewal** keeps the current certificate. Assigning a
manual certificate or performing a factory reset also stops renewal.
Remove the TCP 80 permission if you no longer need it. The account key
and WebAdmin identity are separate from the system configuration backup.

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
