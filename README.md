# Coyote Linux 4

Coyote Linux 4 is an x86_64 edge firewall and networking appliance built on Alpine Linux 3.23. It boots from read-only SquashFS firmware and keeps saved configuration on a separate partition.

Start with the [administrator guide](docs/administration.md) for first access, configuration changes, recovery and troubleshooting. The [release checklist](tests/release-blockers.md) records the tested profiles and qualification limits.

## Features

- **Firmware updates** use Ed25519 signatures and a trial boot. An unconfirmed trial is rolled back on the next normal boot that reaches recovery logic.
- **Management** includes a local console, command-line tools and HTTPS WebAdmin served by lighttpd and PHP. Connectivity changes have a timed confirmation step.
- **Firewall** uses nftables for ACLs, NAT, port forwarding and address lists.
- **Optional VPN components** include strongSwan IPsec, OpenVPN and WireGuard.
- **Optional load balancing** uses HAProxy frontends, backends and loopback statistics.
- **DHCPv4** uses dnsmasq and supports static reservations.
- **Services** include NTP, UDP and TCP remote syslog, MRTG monitoring and SSH (Dropbear).
- **Certificate management** supports manual upload and opt-in Let's Encrypt issuance and renewal for WebAdmin.

## Directory Structure

```
coyote-alpine/
├── build/                      # Build system
│   ├── Makefile                # Main build orchestration
│   ├── menuconfig.sh           # Interactive build configuration
│   ├── mkrootfs.sh             # Alpine rootfs builder
│   ├── mksquashfs.sh           # Squashfs firmware builder
│   ├── mkinitramfs.sh          # System initramfs builder
│   ├── mkinitramfs-installer.sh # Installer initramfs builder
│   ├── mkiso.sh                # ISO image builder
│   ├── mkinstaller.sh          # USB installer builder
│   ├── sign-firmware.sh        # Firmware signing script
│   ├── verify-firmware.sh      # Signature verification test
│   ├── apk-packages.txt        # Required Alpine packages
│   └── .local-config.example   # Local config template
├── output/                     # Build artifacts (gitignored)
│
├── initramfs/                  # System boot initramfs
│   ├── init                    # PID 1 init script
│   ├── init.d/                 # Ordered boot sequence scripts
│   │   ├── 01-mount-basics.sh
│   │   ├── 02-detect-boot-media.sh
│   │   ├── 03-check-firmware.sh   # Signature verification
│   │   ├── 04-recovery-prompt.sh
│   │   ├── 05-mount-firmware.sh
│   │   ├── 06-setup-tmpfs.sh
│   │   └── 07-pivot-root.sh
│   ├── bin/                    # Initramfs utilities
│   │   └── verify-signature    # Ed25519 signature verifier
│   └── recovery/               # Recovery menu scripts
│
├── initramfs-installer/        # Installer boot initramfs
│   ├── init                    # Installer-specific init
│   └── init.d/                 # Installer boot scripts
│
├── installer/                  # USB installer system
│   ├── install.sh              # Main installation script
│   ├── installer-init          # Minimal init (bypasses OpenRC)
│   └── tui/                    # Text UI components
│
├── kernel/                     # Custom Linux kernel build inputs
│   ├── build-kernel.sh         # Kernel build script
│   └── configs/                # Kernel defconfigs
│
├── rootfs/                     # Firmware root filesystem
│   ├── etc/
│   │   ├── init.d/             # OpenRC service scripts
│   │   └── lighttpd/           # Web server configuration
│   ├── sbin/
│   │   └── installer-init      # Installer init
│   └── opt/coyote/             # Main Coyote installation
│       ├── bin/                # CLI tools and helpers
│       ├── defaults/           # Default configuration (system.json)
│       ├── lib/                # PHP libraries (PSR-4)
│       │   └── Coyote/
│       │       ├── Certificate/    # Certificate store and TLS installation
│       │       ├── Config/         # Configuration management
│       │       ├── Firewall/       # Firewall rules and ACLs
│       │       ├── LoadBalancer/   # HAProxy management
│       │       ├── System/         # System operations and subsystems
│       │       ├── Util/           # Utility classes
│       │       └── Vpn/            # IPSec, OpenVPN, WireGuard
│       ├── tui/                # Console TUI menus
│       └── webadmin/           # Web administration interface
│           ├── public/         # Document root (CSS, JS, images)
│           ├── src/            # Controllers, services, routing
│           └── templates/      # PHP page templates
│
├── config/                     # Config partition layout docs
├── docs/                       # Administrator guide and design history
└── tests/                      # Unit and integration tests
```

## Build Prerequisites

### Fedora

```bash
sudo dnf install mtools syslinux parted squashfs-tools xorriso openssl kmod bubblewrap curl patch xz
```

### Debian/Ubuntu

```bash
sudo apt install mtools syslinux syslinux-common parted squashfs-tools xorriso openssl kmod bubblewrap curl patch xz-utils
```

### Required Tools

| Tool | Purpose |
|------|---------|
| `mtools` | FAT filesystem manipulation without root |
| `syslinux` | Bootloader and MBR installation |
| `parted` | Disk partitioning |
| `squashfs-tools` | Creating squashfs firmware images |
| `xorriso` | ISO image creation |
| `openssl` | Ed25519 signature verification |
| `kmod` | Rebuilding module indexes with `depmod` after trimming the firmware |
| `bubblewrap`, `curl`, `patch`, `xz` | Building the ACME client and the corrected lighttpd OpenSSL module |

### WebAdmin TLS module

Alpine's `lighttpd-1.4.85-r0` mistakes patched OpenSSL 3.5 releases for
end-of-life versions. With that package and OpenSSL 3.5, the rootfs builder
rebuilds only `mod_openssl.so` with a [version check correction](build/lighttpd/openssl-3.5.patch).
It uses a temporary Alpine toolchain from the configured mirror. The build
host needs working user namespaces for `bwrap`. Other lighttpd package
revisions use the module supplied by Alpine.

For offline builds, put the [upstream source archive](https://download.lighttpd.net/lighttpd/releases-1.4.x/lighttpd-1.4.85.tar.xz)
in `.cache/lighttpd-1.4.85.tar.xz` and mirror the build dependencies listed
in [build-module.sh](build/lighttpd/build-module.sh). The builder verifies
the SHA-512 checksum on both downloaded and cached sources.

### ACME client

The builder compiles [uacme 1.8.1](build/uacme/build-client.sh) with Alpine's
toolchain. The 3.23 package can fail HTTP-01 authorization when a CA offers
a tokenless DNS challenge first. For offline builds cache
[the source archive](https://github.com/ndilieto/uacme/archive/upstream/1.8.1.tar.gz)
as `.cache/uacme-upstream-1.8.1.tar.gz` and mirror the APK dependencies in
the build script. The builder verifies the archive against Alpine's SHA-512
checksum before compiling the client.

## Building

Run build commands in `build/`. Before building firmware, configure the [signing key and trusted public keys](#build-time-signing). For a matching pair of images, run `make iso installer` in one invocation.

```bash
cd build
make help              # Show all available targets

# Configure build options
make menuconfig        # Interactive build configuration

# Typical build sequence
make kernel            # Build configured custom kernel artifacts
make rootfs            # Download Alpine and build rootfs (first time)
make firmware          # Build firmware squashfs image
make initramfs         # Build system initramfs
make initramfs-installer  # Build installer initramfs
make iso               # Build bootable ISO image
make installer         # Build USB installer image

# Optional
make sign              # Sign firmware (requires signing key)
make clean             # Remove build outputs
make distclean         # Remove outputs and cached downloads
```

Image creation uses `mtools` for FAT manipulation and `apk --usermode` for package installation. Writing a USB image to a physical device requires access to that device.

### Build Configuration

Use `make menuconfig` to select the build options.

- Kernel type (custom Linux kernel or Alpine LTS)
- Development mode, firmware size limit and boot partition size
- Optional .NET runtime, IPsec, OpenVPN, WireGuard and HAProxy

The menu saves `build/.config`. The image records the build settings in `/etc/coyote/build-config` and the four VPN and load balancer switches in `/etc/coyote/features.json`. WebAdmin and the console require both an enabled switch and the component's executables. Without them, management menus omit that component and its WebAdmin pages and actions return HTTP 404 to signed-in administrators. To add a missing component, install firmware built with it enabled.

### Custom Kernel

The default build uses a project custom Linux kernel. Build it with:

```bash
cd build
make kernel
```

The kernel version is defined by `DEFAULT_KERNEL_VERSION` in exactly one place,
`build/kernel-version.conf`.

That file is both make-includable and shell-sourceable, so the Makefile and every
kernel-aware build script (`mkrootfs.sh`, `mkinitramfs.sh`, `mkinitramfs-installer.sh`,
`kernel/build-kernel.sh`) read the same value. Change it there and rebuild with
`make kernel`; do not hardcode a version anywhere else. A `KERNEL_VERSION` environment
variable overrides it for one-off builds (`make iso KERNEL_VERSION=7.1.5`), and
`build-kernel.sh` also accepts the version as its first argument.

Run `make show-config` to print the version currently in effect.

The maintained configuration is `kernel/configs/coyote-x86_64.defconfig`. When
upgrading, regenerate it with the new kernel's `olddefconfig` and review the
changes with `scripts/diffconfig`; do not replace it with an upstream default
configuration. The build checks the resolved configuration for required boot,
firewall, routing, and VPN features before compiling. Configuration or build-script
changes invalidate cached kernel/module archives; `FORCE_REBUILD=1 make kernel`
also forces a rebuild.

Run the host-only kernel build regression tests with `sh tests/kernel-build-test.sh`
from the repository root (no kernel compilation or network access required).

Custom kernel packaging is intentionally exact-versioned to prevent stale boot media:

- Kernel archive: `kernel/output/kernel-<version>.tar.gz`
- Modules archive: `kernel/output/modules-<version>.tar.gz`
- Runtime marker: `output/.kernel-version` records the kernel type and version used for generated boot artifacts

Use kernel.org's source version for the pin and archive names. For an initial
`X.Y` release, the kernel reports `X.Y.0` and installs modules under
`/lib/modules/X.Y.0`. Patch releases use `X.Y.Z` for both.

The rootfs, system initramfs, installer initramfs, ISO, and USB installer all consume the configured kernel artifacts. Installer media generation fails closed if the configured kernel, installer initramfs, or system initramfs is missing. Alpine `linux-lts` remains available through `make menuconfig` for alternate builds.

### Build Outputs

| File | Size | Description |
|------|------|-------------|
| `firmware-4.0.<build>.squashfs` | varies | Compressed root filesystem |
| `firmware-4.0.<build>.squashfs.sig` | 64B | Ed25519 signature |
| `coyote-update-4.0.<build>.tar.gz` | varies | Signed update archive containing firmware and boot artifacts |
| `coyote-installer-4.0.<build>.iso` | varies | Bootable ISO for VMs/CD |
| `coyote-installer-4.0.<build>.img` | 600 MiB | USB flash drive image |

### Release gate

Build both installers together, then qualify that exact build in a separate
invocation from `build/`. Keep a trusted older ISO and its `.sha256` file for
the upgrade and rollback tests.

```bash
make iso installer
make release-gate BASELINE_ISO=/path/to/older-installer.iso
```

The gate checks the signed artifacts, runs the required suites and installs
both media in disposable BIOS guests. It also routes traffic between separate
LAN and WAN guests through an installed Coyote firewall. It exits with an
error if any required check fails or skips.

Run `make test-network` from `build/` to repeat just the [three-VM network
checks](tests/release-blockers.md#three-vm-network-checks) on the current ISO
and signed build artifacts. This target needs no baseline ISO or USB image.
See the [release checklist](tests/release-blockers.md) for prerequisites and
remaining manual checks.

## First boot and management access

1. Select the target disk explicitly. With the default 4096 MiB boot partition, the installer requires at least 4161 MiB. Use a larger target for update staging and backups.
2. Remove the installer and boot from the installed disk. At the local console, choose distinct WebAdmin `admin` and local `root` passwords of 12–72 bytes. There is no shared initial password. Configured appliances can boot unattended with an existing login. A factory reset requires local enrollment even if an SSH key remains.
3. Sign in locally as `root` and run `coyote-config`. Under **Firewall Settings → Web Admin Hosts**, add the management client's IP address or trusted subnet. Confirm the change within 60 seconds. SSH has a separate allowlist. Empty lists block access under the default policy.
4. Connect to WebAdmin over HTTPS. [Verify the device certificate](docs/administration.md#establish-management-access) before entering credentials. Use **System Settings** in the console to reset either account independently.

If you lose access, follow the [management recovery steps](docs/administration.md#recover-management-access). For offline edits, firmware rollback or a last-resort reset, use the [installed boot menu](docs/administration.md#recover-from-the-installed-boot-menu).

## Web Administration

The web admin is a PHP application served by lighttpd at `https://<device-ip>/`.

### Managed Features

| Section | Capabilities |
|---------|-------------|
| **Dashboard** | System and service status, MRTG graphs when samples are available |
| **Network** | Interface configuration, Ethernet bridges, VLANs, IPv4 and IPv6 static routes including `default` |
| **Firewall** | Forwarding ACLs, address lists, management allowlists and router service permissions |
| **NAT** | IPv4 port forwarding for TCP, UDP or both, masquerade rules |
| **VPN** (optional) | IPsec tunnels, OpenVPN instances and PKI, WireGuard interfaces and peers |
| **Load Balancer** (optional) | HAProxy frontends, backends, failover and statistics |
| **DHCP** | IPv4 ranges, client DNS servers and static reservations |
| **DNS Forwarding** | Trusted interfaces and upstream resolvers for client queries |
| **Services** | View runtime and startup status, start, stop or restart supported services |
| **Certificates** | Manual upload, WebAdmin TLS assignment, ACME staging and renewal |
| **System** | Hostname, domain, timezone, appliance DNS, SSH port, UDP and TCP syslog, NTP, backups, restore, WebAdmin password, reboot and shutdown |
| **Firmware** | Upload, verify, stage and apply signed updates. Online checks and downloads still need testing against the public service. |
| **Tools** | IP subnet calculator and password generator |
| **Apply Configuration** | Check, discard or apply the shared draft and resolve a pending trial |

### Configuration Management

Settings forms and staged restores share one draft across WebAdmin and API sessions. **Apply Configuration** applies the whole draft. Changes affecting connectivity require confirmation within 60 seconds. Test access from a new connection before confirming. The local watchdog restores the prior configuration on timeout or interruption and retries failed restoration. Other changes save on successful Apply.

Passwords, certificate operations, backup creation and runtime service controls take effect separately. Backup downloads contain secrets. Restoring one preserves current login credentials. See [when settings take effect](docs/administration.md#when-settings-take-effect) for console operations, CLI save and load, and what survives a reboot.

### Operating notes

- **Network and DNS.** Use **System → DNS Servers** for the appliance's own lookups. Clear the field to use DNS from a DHCP interface. [DNS Forwarding](docs/administration.md#forward-dns-queries-from-trusted-networks) or `coyote-cli dns` controls trusted client interfaces and upstream resolvers. **DHCP** controls the addresses advertised to clients. With both DNS fields blank, clients receive the router as a resolver only when forwarding trusts their interface. The DHCPv4 client now identifies itself by its interface MAC across boots. An upstream server may issue a different lease once after upgrade. Use [Ethernet bridges](docs/administration.md#bridge-ethernet-ports) to join trusted ports on the same network.
- **SSH and logging.** The SSH port under **System** moves the Dropbear listener and its firewall rule together. Port 443 is reserved for HTTPS. Manage trusted hosts under **Firewall**. Use [remote syslog](docs/administration.md#forward-system-logs) over a trusted network. Both UDP and TCP are unencrypted.
- **Services.** Start, stop and restart affect the running service only. Apply changes in the feature settings or use **Enable now and at boot** or **Disable now and at boot** where offered in `coyote-config`. The console can edit static routes and shows status for NAT and available VPN and load balancing components. Use WebAdmin to edit these three features. Check live state with `coyote-cli firewall status`, `coyote-cli vpn status` and `coyote-cli lb status`.
- **VPN and load balancing.** Enable the components when building the image. Use [Firewall → Router Service Access](docs/administration.md#allow-connections-to-a-router-service) or `coyote-cli firewall services` to permit specific clients to reach a listener on the router. The WebAdmin allowlist now covers only HTTPS by default. Give HTTP listeners on port 80 their own permissions. For certificate-based IPsec, select a certificate with its matching private key and issuing CA. HAProxy's statistics listener is restricted to loopback.
- **Certificates.** Upload a matching certificate and private key, assign it to WebAdmin and verify the served fingerprint. For a public DNS name with TCP 80 available, [test and enable automatic renewal](docs/administration.md#automate-webadmin-certificate-renewal) from **Certificates**.

### WebAdmin API

`GET /api/status` is a public health check that returns only `{"status":"ok"}`. Other API requests require a current WebAdmin `admin` session with any required password change completed. Send JSON for POST requests and copy the signed-in form's `_csrf_token` into the `X-CSRF-Token` header.

| Request | Scope |
|---------|-------|
| `GET /api/status/system` | Hostname, firmware version and uptime |
| `GET /api/config/status` | Draft and trial status |
| `GET /api/config` | Editable system settings and status |
| `POST /api/config` | Stage a `system` object containing only `hostname`, `domain`, `timezone` or `nameservers` |
| `POST /api/config/apply` | Submit `{}` to apply the draft. Unrelated edits require review in WebAdmin. |
| `POST /api/config/confirm` or `POST /api/config/rollback` | Submit `{"transaction":"<id>"}` for the current API-supported trial. |

The disabled network status, firewall and load-balancer API routes return HTTP 410 to authorized requests. See the [release checks](tests/release-blockers.md) for verification steps.

## Firmware Signature Verification

Coyote Linux uses Ed25519 signatures to verify firmware integrity.

### Key Generation

```bash
openssl genpkey -algorithm ED25519 -out firmware-signing.key
openssl pkey -in firmware-signing.key -pubout -out firmware-signing.pub
```

### Build-Time Signing

Set `COYOTE_SIGNING_KEY` in `build/.local-config`:

```bash
COYOTE_SIGNING_KEY="/path/to/firmware-signing.key"
```

Keep the private key outside the repository. Provision the matching public key in both `initramfs/etc/coyote/keys/firmware-signing.pub` and `rootfs/etc/coyote/keys/firmware-signing.pub` before building. Existing devices must already trust that key. Firmware packaging and media creation reject missing signatures or mismatched keys.

### Activation and rollback

- Upload the signed `coyote-update-<version>.tar.gz` archive and its matching `.sha256` and `.sig` sidecars together. The archive must be 10–128 MiB. Alternatively, place all three files together and run `firmware-update upload <archive.tar.gz>`. Check with `firmware-update verify staged`.
- Applying the update reboots the appliance. Early startup verifies the archive and the complete kernel, initramfs and filesystem set, preserves the prior release, and reboots again before starting the new release. Do not interrupt these reboots.
- Startup confirms a trial after configuration, firewall, configured services (`coyote-services`), watchdog, WebAdmin and SSH start successfully. A failed optional service can leave WebAdmin reachable for diagnosis while blocking confirmation. A trial that fails to reach this checkpoint is restored on the next normal boot. If the kernel or initramfs cannot start, use **Previous Version** in Syslinux or boot trusted installer media. The bootloader itself is outside the initramfs verification boundary.
- **Previous Version** selects the older release for one boot. Choose **Rollback to previous firmware** in the installed recovery menu to restore the full previous release persistently. `firmware-update rollback` prints the recovery instructions. Unsigned boot payloads and signature bypasses are unsupported.

## Boot Sequence

### Normal Boot

1. BIOS starts Syslinux, which loads the kernel and `initramfs.gz`.
2. Early startup finds the boot disk, processes pending updates or rollback and verifies the selected release.
3. Press **r** during the three-second prompt for recovery. **Rescue Mode** opens the menu directly.
4. Startup mounts SquashFS, prepares writable overlays and switches to the firmware root.
5. OpenRC loads the configuration and starts services. A trial release must pass the startup checks before it becomes permanent.

### Installer Boot

1. Boot the USB image or ISO. The installer initramfs finds and mounts its media.
2. It verifies the firmware, kernel and both initramfs files before mounting the firmware.
3. `installer-init` launches the installer on tty1. The installer's **Rescue Mode** opens a shell.

## Partition Layout (Installed System)

| Partition | Size | Filesystem | Contents |
|-----------|------|------------|----------|
| Boot | Configurable (default 4096 MiB) | FAT32 | Kernel, initramfs, firmware SquashFS and previous release when available |
| Config | Remaining | ext4 | Persistent configuration |

## PHP Namespaces

| Namespace | Purpose |
|-----------|---------|
| `Coyote\Config\` | Configuration management and loading |
| `Coyote\System\` | System operations, subsystems, privileged execution |
| `Coyote\Firewall\` | Firewall rules, ACLs, NAT |
| `Coyote\Vpn\` | IPSec, OpenVPN, WireGuard |
| `Coyote\LoadBalancer\` | HAProxy frontend/backend management |
| `Coyote\Certificate\` | Certificate store, validation and TLS installation |
| `Coyote\Util\` | Utility classes |
| `Coyote\WebAdmin\` | Web admin controllers, routing, services |

## Local Development

For local settings that shouldn't be committed:

```bash
cp build/.local-config.example build/.local-config
```

Edit with your local Alpine mirror and signing key paths. This file is gitignored.
