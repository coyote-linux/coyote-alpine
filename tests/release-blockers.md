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
| `make test-network` | Verify signed artifacts and run the [three-VM network checks](#three-vm-network-checks) using the candidate ISO alone as installation media. |
| `make test-qemu BASELINE_ISO=/path/to/older-installer.iso` | Verify artifacts and run the installed-system scenarios below. |
| `make release-gate BASELINE_ISO=/path/to/older-installer.iso QEMU_JOBS=3` | Run the required suites, then the ISO, USB and upgrade jobs in parallel, followed by the three-VM checks. Omit `QEMU_JOBS` for serial jobs. |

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
  status. The HAProxy and ACME tests require working `unshare --map-auto`.
- For `test-network` and `test-qemu`, install `qemu-system-x86_64` with PC BIOS,
  user networking and socket networking, `mtools`, `xorriso`, GNU `cpio`,
  `find` and Python 3 with `requests` and `urllib3`. Supply the candidate
  ISO with its checksum. The peer guests use the custom kernel's built-in
  serial console, virtio networking and initramfs support.
- For `test-qemu` also supply the USB image and a trusted, older `BASELINE_ISO`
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

QEMU uses KVM when accessible and otherwise uses software emulation. Allow
1 GiB per parallel job (`QEMU_JOBS=1` through `3`) and 2.5 GiB for the separate
network stage. The full run uses five sparse 8 GiB disks in `TMPDIR` plus a
temporary peer initramfs. Only private disk images and read-only media are
attached. Each appliance uses restricted user networking with a random
loopback HTTPS port.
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
   reject debug requests and production ACME issuance without staging.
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
5. **Three-VM network checks.** Install a separate copy of the candidate and
   exercise traffic across the appliance as described below. The same scenario
   runs standalone with `make test-network`.

### Three-VM network checks

From `build/`, run `make iso` and then `make test-network` in separate
invocations. To retest existing artifacts, run only the second command.
The [network harness](qemu_network.py) uses the signed kernel and a temporary
initramfs made from the verified Alpine filesystem and [peer scripts](qemu-peer/).
The two diskless peers use private serial consoles. The router boots its
unmodified installed disk. No TAP devices, host routing changes, external
DNS servers or Internet access are needed.

| Link | Coyote | Other endpoint |
|---|---|---|
| Management | `eth0` via DHCP | Restricted QEMU user network, HTTPS on a random host loopback port |
| LAN | `eth1` at `192.0.2.1/24` | DHCP client, TCP and UDP responder, two HTTP backends |
| WAN | `eth2` at `198.51.100.1/24` | DNS upstream, log collector, VPN peer and test client at `.2` with a second address `.3` |
| Bridge | `eth3` and `eth4` joined by `br0` | Second interfaces on the two peers at `203.0.113.11` and `203.0.113.12` |

Each data link is a separate Unix socket pair. The peers have no direct
connection. The harness enrolls at the console, downloads the saved
configuration over authenticated HTTPS and stages the base network through
WebAdmin restore. DNS forwarding and router service permissions use their
own forms and CLI editors. The harness checks the resulting saved settings
and makes fresh connections across the live router.

- Send a WebAdmin audit event over TCP to the WAN collector. Verify delivery
  again after cold boot and switch to UDP. Disable forwarding and check that
  neither collector receives the next event.
- Join the spare ports using WebAdmin. Verify peer traffic across the bridge
  after Spanning Tree converges and after reboot. Remove the bridge, check
  isolation, cancel to restore traffic and repeat with confirmation.
- Obtain a lease, verify its gateway and resolver, change the pool, add and
  remove the last reservation, then force a renewal. Require the DHCP client
  renewal hook to report the reserved address and correct options.
- Look up a unique test name and verify the query source at the WAN resolver.
  Check that the WAN cannot use the router as a resolver. Finally disable
  DNS, verify DHCP still works, then disable DHCP and require no lease.
- Verify default denial in both directions. Permit outbound TCP and UDP
  to one address and confirm the WAN sees the masqueraded source. Restrict
  a forward from WAN port 8080 to LAN port 9080 by source. Reject the other
  address and direct WAN connections. Withdraw both permissions, confirm
  fresh flows fail, cancel the change and require both to work again.
- Check management isolation and SSH access from the reserved address.
  Upload and assign a new WebAdmin certificate and matching key separately.
  Compare the served certificate before and after a cold boot. Reacquire
  the lease and repeat the routing, access and translation checks.
- When packaged, test a router-initiated WireGuard session and an IKEv2
  tunnel with UDP encapsulation. Require live traffic after reboot. Switch
  IPsec from a shared secret to separate CA-issued identities and require
  the inbound and outbound IPsec packet counts to increase.
- When packaged, use an exported OpenVPN TCP client profile and exercise
  HAProxy primary failure, backup selection and recovery. First verify both
  listeners are closed to WAN clients by default. Apply temporary INPUT rules
  restricted to one WAN interface, source, destination and port per service.
  Check the second source remains blocked, test the permitted client, then
  cancel and check that new connections are blocked again.

**Management checks**

- Use the DNS Forwarding form to enable a LAN-only resolver with a private
  upstream. With `coyote-cli dns`, temporarily move trust to the isolated WAN
  link. Verify the LAN loses DNS and the other peer receives answers. Cancel
  and verify the original saved configuration and LAN-only access. Disable
  forwarding through WebAdmin after reboot.
- Use `coyote-cli firewall services` to grant a single source access to a
  listener. Confirm from the console. Edit the source in WebAdmin and delete
  the permission. Compare the full saved configuration after each operation.
  When packaged, probe the actual HAProxy HTTP or OpenVPN TCP listener from
  both addresses and check new connections after deletion. Use the WebAdmin
  form to add the permissions for the post-reboot listener trial.

`make test-boot` remains an interactive smoke test. Use the manual scenarios
below for additional cases such as offline recovery, physical NICs, VLANs,
lease-file synchronization and alternative VPN connection modes.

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
validation. At phone width it checks that ACME requires agreement and
staging, the bridge editor excludes the configured management link, and
the draft retains the TCP syslog selection. It also checks DNS trust
validation, stages DNS settings, adds, edits and deletes a router service
permission, then discards the draft and checks that forwarding is still
disabled. See the
[browser acceptance report](browser-acceptance.md) for the additional
workflows and certificate trust limits.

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

The forwarding suite uses Linux network namespaces to test the generated
router INPUT rules for IPv4 and IPv6 UDP. It checks a permitted source, a
second source, another local address and a different listener port, then
withdraws the grants and checks that new traffic is denied.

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

1. **Network and NAT.** Resave the installer gateway. Add, edit and remove the final IPv4 and IPv6 routes. Compare `ip addr`, `ip -d link` and both route tables after Apply, rollback and reboot. Check that duplicate or already configured bridge ports are refused. Exercise a TCP and UDP forward from an allowed address and interface, then check denied sources and removal. The network scripts above exercise real kernel routes, links, nftables and packets in namespaces.
2. **DHCP and DNS.** Give the second guest a DHCP lease. Change the range, add a reservation and remove the last reservation. Renew after each change. Run `/opt/coyote/bin/dhcp-lease-sync` twice and compare the lease file on the configuration volume with the live file. Restart both guests and verify the client ID and address. Disable DHCP and check for offers. In DHCP-only mode verify that dnsmasq listens on UDP 67 and has no TCP or UDP listener on 53. Enable DNS forwarding on the private link with a controlled upstream. Resolve a test record, switch the client's static resolver on and off twice and verify the answering server each time. Disable forwarding and verify the port and firewall rules close.
3. **Services and status.** Compare `coyote-cli version` with the installed build. Check CLI and console status against `nft list ruleset`, `ss -ltunp` and OpenRC. Verify the SSH port and ACL together, stable host key fingerprints, key mode 0600, timezone and delivery to UDP and TCP log collectors. Enable and disable NTP at the console and check each state after boot. On a clone, configure DHCP on an absent interface. Verify a logged failure, stopped `coyote-services` and `coyote-boot-success`, and a reachable WebAdmin for repair.
4. **WebAdmin and certificates.** Check public health and anonymous rejection of protected settings. Sign in over HTTPS, check both protected status endpoints and require 403 on a change without the session CSRF token. Upload a certificate and matching key separately and assign it. Compare the uploaded and served SHA-256 fingerprints across reboot and verify the stored PEM is root-only. The packaged certificate test also exercises a failed reload and manual renewal.
5. **VPN and HAProxy.** Allow only the test peers and required protocols. Exchange WireGuard keys, use separate OpenVPN identities and test IPsec with both a shared secret and distinct CA-issued peer certificates. Check traffic in both directions, saved instances after reboot, reconnection or explicit initiation as configured, then removal. Apply a settings-only HAProxy change, confirm the statistics socket is on loopback and compare status after reboot. Run the HAProxy script for multi-backend routing, failover, TLS and rollback.
6. **Recovery.** Select Rescue on the installer and check for a shell. On an installed disk select Rescue and check that the recovery menu opens directly. Exercise unavailable Upgrade, Cancel and Back without writing a disk.

## Image audit and qualification limits

On 2026-12-24 the bridge, remote logging and certificate changes were tested
on private images built from `423e4a3` plus the changes under test, with
Linux 7.4.0, Alpine 3.23.8 and .NET off. The firmware SHA-256 prefixes
distinguish these fixtures from earlier tests that reused the build numbers.

- Full 4.0.204 (`0103f7427d0a`) passed `make release-gate` with Chrome,
  95 PHPUnit tests, 578 assertions and all 21 standalone suites. The
  upgrade and rollback tests used a private 4.0.202 ISO. Separate reruns
  covered expired staging approval, an untrusted issuer and TCP logging
  across a cold boot.
- The full image and reduced 4.0.205 (`3b750b8fef77`, no VPN or HAProxy)
  both passed `make test-network`, including bridged traffic after reboot,
  removal, rollback and TCP log delivery before and after reboot. Both also
  passed isolated logging and [Pebble ACME](#acme-validation) tests. The
  ACME tests used a private CA and simulated configuration remounts.

On 2026-12-24 the service editors passed the full release gate with Chrome
on private build 4.0.209, upgrading from a private 4.0.205 fixture. The
network checks verified TCP 80 on HAProxy, OpenVPN access, DNS interface
changes and cancellation. Reduced build 4.0.210 passed `make test-network`
without the VPN and HAProxy packages. Both used Linux 7.4.0 and Alpine
3.23.8 with development mode and .NET off. The expanded IPv4 and IPv6 UDP
INPUT checks passed in a separate `make test-release` run on the same
4.0.209 firmware and update archive. The three-VM data path is IPv4 only.

On 2026-12-24, `make test-network` passed on private test-signed builds of
`2113bc4` with Linux 7.4.0 and Alpine 3.23.8. Development mode and .NET were
off. Build 4.0.204 included all three VPNs and HAProxy. Build 4.0.205 omitted
those packages and ran the shared network and WebAdmin certificate checks.
Both used KVM with BIOS, virtio interfaces and an IPv4 data path. The
listener tests on the full image kept filtering enabled throughout and
verified that cancelling the INPUT rules closed access again. These runs
do not qualify IPv6 forwarding, physical hardware or a public preview upgrade.

The same 4.0.204 artifacts passed `make release-gate` with a private 4.0.203
baseline. The standalone network rerun above added a forced DHCP renewal and
checked that IPsec counters increased during the test. The reduced image
received the network checks only.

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
separate qualification.

### ACME validation

The release gate exercises the temporary HTTP listener, a test issuer,
the renewal timer and WebAdmin certificate deployment with isolated Alpine
service accounts. It simulates configuration remounts. For a full protocol
test, supply a local static [Pebble](https://github.com/letsencrypt/pebble)
binary (tested with v2.10.3) and run from the repository root.

```sh
PEBBLE=/path/to/pebble tests/acme-test.sh
```

This mode uses the packaged ACME client. Only the test namespace redirects
the two CA URLs to Pebble and trusts its temporary CA. It requires HTTP-01
validation, checks a short-lived certificate and exercises a failed reload
before renewing successfully. Public Let's Encrypt staging and DNS reachability
must still be verified for each deployment.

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
