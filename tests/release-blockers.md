# Coyote 4 release blocker checks

## Automated release gate

Use a Linux host and run the following commands from `build/`. Build the release
profile with HAProxy, WireGuard, IPsec and OpenVPN enabled. Build both installers
in one invocation so they share a version. Start a new invocation for the gate
so Make reads the updated build number.

```sh
make iso installer
make release-gate BASELINE_ISO=/path/to/older-installer.iso
```

The last command is the automation entry point. It neither builds nor signs
anything. It exits nonzero on failure, missing inputs or skipped checks.
Keep its log with the candidate. A pass includes the SHA-256 hashes of the
firmware, update archive and both installers. Re-run after any rebuild.

| Target | Coverage |
|---|---|
| `make test-release` | Verify signed artifacts, run PHPUnit and all standalone `*-test.sh` and `*-test.php` suites, including a PHP CGI upload of this update archive. |
| `make test-qemu BASELINE_ISO=/path/to/older-installer.iso` | Verify artifacts and run the installed-system scenarios below. |
| `make release-gate BASELINE_ISO=/path/to/older-installer.iso QEMU_JOBS=3` | Require both stages and run the three guest scenarios in parallel. Omit `QEMU_JOBS` for serial execution. |

### Prerequisites

- Both stages require Bash, GNU coreutils and diffutils, OpenSSL and `unsquashfs`.
  Keep the signed kernel, both initramfs files, SquashFS and update archive
  together with their `.sha256` and `.sig` files. Paths are relative to `build/`.
  `GATE_OUTPUT` defaults to `../output` and `GATE_PUBLIC_KEY` defaults to
  `../rootfs/etc/coyote/keys/firmware-signing.pub`. Use an independently trusted
  public key. The gate checks it against the packaged key and compares the
  application in the signed SquashFS with the checkout. Packaged tests use a
  fresh extraction of that SquashFS.
- For `test-release`, install the dependencies listed under individual tests.
  Set `PHPUNIT` to the path of a PHPUnit 11 executable or wrapper if it is
  outside `PATH`. It must pass through the arguments, normal summary and exit
  status. The HAProxy privilege test requires working `unshare --map-auto`.
- For `test-qemu`, install `qemu-system-x86_64` with PC BIOS and user networking,
  `mtools`, `xorriso` and Python 3 with `requests` and `urllib3`. Supply both
  candidate installers and the ISO checksum. Use a trusted, older `BASELINE_ISO`
  with its adjacent `.sha256` file. It must support local enrollment, console
  management access, the `coyote-boot-success` service, WebAdmin and signed
  upgrades with the candidate's key. Prefer an earlier kernel to exercise
  kernel replacement.

### First run without a compatible baseline

For development, use a disposable copy of the source with an empty output
directory and [test signing keys](../README.md#build-time-signing). From that
copy's `build/` directory, create an older fixture before building the candidate.
These example build numbers apply only to this isolated test.

```sh
make iso NO_BUMP=1 BUILD_NUMBER=1
make iso installer NO_BUMP=1 BUILD_NUMBER=2
make release-gate BUILD_NUMBER=2 BASELINE_ISO=../output/coyote-installer-4.0.1.iso
```

Only use this result for the fixture you tested. Keep the first qualified
beta ISO and checksum to test upgrades from that actual release in future.

### QEMU scenarios

QEMU uses KVM when accessible and otherwise uses software emulation. Allow 1 GiB
of guest RAM per job (`QEMU_JOBS=1` through `3`) and space in `TMPDIR` for four
sparse 8 GiB disks. Only private disk images and read-only media are attached.
Each guest uses restricted user networking with a random loopback HTTPS port.
The client accepts the guest's self-signed certificate on that isolated link.
Passwords are generated per install. The harness uses the real VGA console
and keyboard, waits for prompts with timeouts and removes temporary disks on exit.

1. **Fresh ISO and USB installs.** Check the installer initramfs, the default
   Back action and the only available target. Install with DHCP, remove the
   media and check all three installed boot files against the signed candidate.
   Enroll both accounts, check CLI version and configuration validation, check
   the OpenRC boot checkpoint and confirm management access from the console.
   Verify HTTPS login, rejection of anonymous and missing-CSRF requests, the
   installed version and persistence of the hostname and access after reboot.
   Check page titles, active navigation and the connected route on the
   management interface. Compare the dashboard, service list, VPN cards
   and direct HTTPS requests with the signed image's feature flags.
   Check that disabled actions leave no draft and that release builds
   reject debug and ACME requests.
2. **Unattended recovery on the ISO install.** Apply a guarded hostname and DNS
   change, verify it went live, then send no requests for 65 seconds. Require
   the prior hostname and automatic DNS to return with no pending changes.
   The session that viewed the countdown must see a single timeout notice.
3. **Recovery on the USB install.** Create a saved backup from WebAdmin. Reset
   the installed disk through Rescue Mode and enroll new passwords. Restore
   the numbered backup at the console and confirm the change. Check the saved
   hostname, management access and new WebAdmin password after another reboot.
4. **Upgrade and failed trial.** Install the baseline, save a hostname, upload
   the candidate and both sidecars through WebAdmin and apply. Check both boot
   sets offline and clone the pending disk. Require a healthy boot to confirm
   the update. Boot the clone without its configured NIC and require a failed
   configuration with an unconfirmed trial. Restore the NIC, check automatic
   rollback against the original kernel, initramfs and filesystem hashes and
   sign in with the original credentials.

`make test-boot` remains an interactive smoke test. The manual scenarios below
cover additional cases such as multi-interface changes, real peer traffic and
offline recovery edits.

### Optional Chromium checks

Set `COYOTE_TEST_BROWSER` to a Chrome or Chromium executable to run
[browser regression checks](browser-regression.cjs) on the fresh ISO guest.
The checks run during `test-qemu` and `release-gate`. A browser failure
fails the selected target. Without the variable, the existing HTTPS and
console tests run without a browser dependency.

Use Node.js with `playwright-core` installed outside the image. The following
example uses an isolated npm directory and runs from `build/`.

```sh
browser_tools=$(mktemp -d)
npm install --prefix "$browser_tools" --ignore-scripts playwright-core@1.58.2
NODE_PATH="$browser_tools/node_modules" COYOTE_TEST_BROWSER=/usr/bin/google-chrome \
    make release-gate BASELINE_ISO=/path/to/older-installer.iso
```

The browser uses a disposable profile with the guest's self-signed public
key accepted for that process. It signs in directly over HTTPS, opens each
sidebar destination at desktop and phone widths, checks titles, active links,
page width and access to the interface editor, and exercises native input
validation without saving changes. See the [browser acceptance report](browser-acceptance.md)
for the additional workflows and certificate trust limits.

### Optional features

The full gate runs `tests/feature-flags-test.sh` against packaged PHP and
the WebAdmin dispatcher. It checks all 16 combinations of HAProxy, IPsec,
OpenVPN and WireGuard while their packages remain installed. It also checks
missing or malformed flags, missing executable permissions, console menus
and privileged service requests. Signed-in requests use a valid CSRF token
so that a login redirect or CSRF error cannot pass as a disabled route.

To check the image with the packages actually removed, use another disposable
source copy with an empty output directory, the same test signing key and a
compatible older ISO. Run from that copy's `build/` directory.

```sh
make iso installer CONFIG_IPSEC=0 CONFIG_OPENVPN=0 CONFIG_WIREGUARD=0 CONFIG_LOADBALANCER=0
make test-qemu BASELINE_ISO=/path/to/older-installer.iso QEMU_JOBS=3
```

Check `/etc/coyote/build-config` and `/etc/coyote/features.json` in each image.
The reduced image should omit all four components from navigation and refuse
their direct page and service actions. Keep the full gate on the release
profile since several required suites exercise the installed VPN and HAProxy
programs.

## Individual tests

Run from the coyote-alpine directory. Use PHP 8.3 with PHPUnit 11 and PHP CGI, OpenSSL, BusyBox, Python 3, iproute2, nftables, util-linux and bubblewrap. The network tests need private user, mount and network namespaces. The HAProxy privilege and TLS checks need subordinate UID and GID mappings. Build the Alpine rootfs with HAProxy and all three VPNs enabled. Packaged checks default to `output/rootfs` and accept `ROOTFS_DIR` for an isolated build. Check the output for skipped tests.

```sh
set -e
phpunit --do-not-cache-result -c tests/phpunit.xml
php tests/auth-test.php
php tests/network-console-test.php
tests/api-test.sh
tests/boot-services-test.sh
tests/certificate-test.sh
tests/config-backup-test.sh
tests/config-recovery-test.sh
tests/console-status-test.sh
tests/dhcp-test.sh
tests/feature-flags-test.sh
tests/haproxy-test.sh
tests/network-forwarding-test.sh
tests/network-routes-test.sh
tests/privilege-helper-test.sh
tests/vpn-activation-test.sh
tests/installer-safety-test.sh
tests/firmware-boot-test.sh
tests/firmware-runtime-test.sh
sh tests/kernel-build-test.sh
```

To test a full-size multipart upload, pass the archive path and corresponding public key as the two arguments to `tests/firmware-runtime-test.sh`. Keep the archive's signature and checksum alongside it.

## Manual installed system checks

Use isolated guests, test keys and disposable virtual disks. Keep a local console open. The following scenarios were exercised with BIOS, a virtio disk and test-signed builds. A working web response alone does not establish that the correct settings were saved.

1. **Install and enroll.** Boot USB and ISO separately. Confirm the installer excludes its source and defaults to Back. Select an empty 8 GiB disk. Remove the media after installation. Boot the disk and complete local enrollment with two distinct passwords. Check that the firewall, watchdog, WebAdmin and Dropbear start. Verify that the saved configuration has mode 0640 with owner root and group lighttpd, and the running copy has mode 0600.
2. **Lose the management connection.** From the console, allow the test client's IP and confirm. Check HTTPS after reboot. Clear the WebAdmin allowlist, apply, then interrupt the console process at the confirmation prompt. Verify a new connection times out. Wait 65 seconds with no requests. The first connection must work and the transaction must be gone.
3. **Check candidate identity.** On a second NIC, apply a new address. Try editing it from a second session and submitting an obsolete confirmation. Both must fail. Confirm the original transaction. Verify the live address, edit form and next boot agree. Stage a hostname change, rotate the WebAdmin password and sign in again. The hostname must remain a draft.
4. **Exercise partial failure and cancel.** Save a backup. Stage a copy that changes the second NIC and adds a static route and a missing interface. Apply must report failure and restore the previous address and routes. Discard the draft. Repeat with a TCP and UDP port forward in place of the missing interface. Check the new address and route, then cancel. Compare the restored live state and downloaded backup with the originals.
5. **Upgrade and roll back.** Upload a signed archive built with a different kernel, together with both sidecars. Apply and allow both reboots. Confirm WebAdmin works, the version changed and the boot checkpoint cleared. On a clone taken before the trial, omit a configured NIC. Confirm that failed configuration prevents management startup and leaves the trial unconfirmed. Reattach the NIC and boot normally. Compare the restored kernel, initramfs and filesystem hashes with the original signed release and check the saved management address.

## Manual P1 checks on installed guests

Give two guests separate management links and a second NIC on the same private network. Use disposable credentials and certificates. Keep their clocks synchronized. Restrict test service rules to the private link. Reboot from the installed disks after saving each configuration that should persist.

1. **Network and NAT.** Resave the installer gateway. Add, edit and remove the final IPv4 and IPv6 routes. Compare `ip addr`, `ip -d link` and both route tables after Apply, rollback and reboot. Check that bridge membership is refused. Exercise a TCP and UDP forward from an allowed address and interface, then check denied sources and removal. The network scripts above exercise real kernel routes, links, nftables and packets in namespaces.
2. **DHCP and DNS.** Give the second guest a DHCP lease. Change the range, add a reservation and remove the last reservation. Renew after each change. Run `/opt/coyote/bin/dhcp-lease-sync` twice and compare the lease file on the configuration volume with the live file. Restart both guests and verify the client ID and address. Disable DHCP and check for offers. In DHCP-only mode verify that dnsmasq listens on UDP 67 and has no TCP or UDP listener on 53. Enable DNS forwarding on the private link with a controlled upstream. Resolve a test record, switch the client's static resolver on and off twice and verify the answering server each time. Disable forwarding and verify the port and firewall rules close.
3. **Services and status.** Compare `coyote-cli version` with the installed build. Check CLI and console status against `nft list ruleset`, `ss -ltunp` and OpenRC. Verify the SSH port and ACL together, stable host key fingerprints, key mode 0600, timezone and delivery to a UDP log collector. Enable and disable NTP at the console and check each state after boot. On a clone, configure DHCP on an absent interface. Verify a logged failure, stopped `coyote-services` and `coyote-boot-success`, and a reachable WebAdmin for repair.
4. **WebAdmin and certificates.** Check public health and anonymous rejection of protected settings. Sign in over HTTPS, check both protected status endpoints and require 403 on a change without the session CSRF token. Upload a certificate and matching key separately and assign it. Compare the uploaded and served SHA-256 fingerprints across reboot and verify the stored PEM is root-only. The packaged certificate test also exercises a failed reload and manual renewal.
5. **VPN and HAProxy.** Allow only the test peers and required protocols. Exchange WireGuard keys, use separate OpenVPN identities and test IPsec with both a shared secret and distinct CA-issued peer certificates. Check traffic in both directions, saved instances after reboot, reconnection or explicit initiation as configured, then removal. Apply a settings-only HAProxy change, confirm the statistics socket is on loopback and compare status after reboot. Run the HAProxy script for multi-backend routing, failover, TLS and rollback.
6. **Recovery.** Select Rescue on the installer and check for a shell. On an installed disk select Rescue and check that the recovery menu opens directly. Exercise unavailable Upgrade, Cancel and Back without writing a disk.

## Image audit and qualification limits

The P2 checks used test-signed x86_64 build 4.0.199 with Linux 7.4.0, Alpine
3.23.8, PHP 8.3.36, development mode off and .NET off. Both the full and
reduced images passed the installed-system scenarios above. The full image
also passed `make release-gate`. The upgrade source was a private 4.0.198
fixture with Linux 7.3.3. Repeat the gate on the exact distribution files
and use a published baseline when available.

| Component | Full image | Reduced image |
|---|---|---|
| Management | Console, CLI and HTTPS WebAdmin | Same |
| VPN | strongSwan, OpenVPN with Easy-RSA, WireGuard tools | Packages absent, WebAdmin routes unavailable |
| Load balancing | HAProxy with OpenRC | Package absent, WebAdmin routes unavailable |
| Certificates | Manual TLS management, ACME actions disabled | Same |

The [administrator guide](../docs/administration.md) covers the console and
WebAdmin procedures. For each candidate verify its recovery steps against
the installed menus. Include a reset with an existing authorized SSH key.
Expect fresh local enrollment and check that restoring the backup keeps
the new credentials. A configured key-only system should still boot unattended.

The automated runs used BIOS guests, HTTPS form submissions, PHP CGI and
scripted console input. The [interactive browser checks](browser-acceptance.md)
record separate WebAdmin results and remaining coverage. Physical hardware, UEFI,
power loss before the initramfs runs and the public update service require
separate qualification. ACME remains disabled pending staging tests.

### WebAdmin TLS startup

`tests/certificate-test.sh` checks the OpenRC output and the lighttpd error
log for the OpenSSL end-of-life warning during startup, certificate changes
and restart. A successful `lighttpd -tt` exit alone misses the warning.
The [module correction](../README.md#webadmin-tls-module) covers Alpine's
`lighttpd-1.4.85-r0` with OpenSSL 3.5. The test reproduced the warning with
the stock module and OpenSSL 3.5.10. Both image profiles passed with the
rebuilt module. On the full image an installed QEMU guest also completed
first boot, a WebAdmin restart and cold boot without the warning. TLS 1.2
and 1.3 connections succeeded and the served certificate survived reboot.
When Alpine updates the package, run the certificate test on the new image
before retiring the correction.
