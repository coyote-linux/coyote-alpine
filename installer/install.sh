#!/bin/sh
#
# Coyote Linux Installer
#
# This script guides the user through installing Coyote Linux to a target disk.
# Uses the 'dialog' utility for a professional TUI experience.
#

# Dialog settings
DIALOG=${DIALOG:-dialog}
DIALOG_OK=0
DIALOG_CANCEL=1

# Installation paths
BOOT_MEDIA="${BOOT_MEDIA:-/mnt/boot}"
FIRMWARE_SRC="$BOOT_MEDIA/firmware/current.squashfs"
SYS=/sys
MOUNTINFO=/proc/self/mountinfo
SWAPS=/proc/swaps
VERIFY_ARTIFACT=/bin/verify-artifact

MIN_BOOT_PARTITION_SIZE_MIB=512
# Leave room for a journaled ext4 filesystem even on the smallest target.
MIN_CONFIG_SIZE_MIB=64
BOOT_PARTITION_SIZE_MIB=4096
BOOT_PARTITION_LABEL="4GB"

setup_installer() {
    local version
    version=$(cat "$BOOT_MEDIA/firmware/version" 2>/dev/null) || version=4.0
    BACKTITLE="Coyote Linux $version - Installation Wizard"
    WORK_DIR=$(mktemp -d /tmp/coyote-install.XXXXXX) || return 1
    DIALOG_TEMP="$WORK_DIR/selection"
    INSTALL_LOG="$WORK_DIR/installer.log"
    mkdir "$WORK_DIR/probe" "$WORK_DIR/boot" "$WORK_DIR/config" || return 1
    : > "$INSTALL_LOG"
}

load_build_config() {
    local config_file="/etc/coyote/build-config"

    if [ -f "$config_file" ]; then
        # shellcheck source=/dev/null
        . "$config_file"
    fi

    case "${BOOT_PARTITION_SIZE_MIB:-}" in
        ''|*[!0-9]*) BOOT_PARTITION_SIZE_MIB=4096 ;;
    esac

    if [ "$BOOT_PARTITION_SIZE_MIB" -lt "$MIN_BOOT_PARTITION_SIZE_MIB" ]; then
        BOOT_PARTITION_SIZE_MIB="$MIN_BOOT_PARTITION_SIZE_MIB"
    fi

    if [ $((BOOT_PARTITION_SIZE_MIB % 1024)) -eq 0 ]; then
        BOOT_PARTITION_LABEL="$((BOOT_PARTITION_SIZE_MIB / 1024))GB"
    else
        BOOT_PARTITION_LABEL="${BOOT_PARTITION_SIZE_MIB}MiB"
    fi
}

# Upgrade mode flag
UPGRADE_MODE=0

#
# Dialog helper functions
#

# Show an error message
msg_error() {
    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "Error" \
        --msgbox "$1" 10 65
}

# Show an info message
msg_info() {
    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "$1" \
        --msgbox "$2" 10 60
}

# Show a yes/no question, returns 0 for yes
ask_yesno() {
    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "$1" \
        --yesno "$2" 10 60
}

# The pipeline exit code only tells us whether dialog succeeded. Record the
# worker result separately. An interrupted worker leaves no success status.
run_worker() {
    local title="$1" result="$WORK_DIR/result"
    shift
    : > "$result" || return 1
    (
        trap 'exit 1' HUP INT TERM PIPE
        "$@"
        printf '%s\n' "$?" > "$result"
    ) 3>&1 >> "$INSTALL_LOG" 2>&1 | "$DIALOG" --backtitle "$BACKTITLE" \
        --title "$title" --gauge "Initializing..." 8 60 0 || return 1
    [ "$(cat "$result")" = 0 ]
}

progress() {
    printf '%s\n' "$2"
    printf 'XXX\n%s\n%s\nXXX\n' "$1" "$2" >&3 || exit 1
}

report_failure() {
    msg_error "$1\n\nDetails in $INSTALL_LOG"
}

#
# Installer media verification
#

select_modules() {
    local dir
    for dir in "$BOOT_MEDIA/boot/syslinux" "$BOOT_MEDIA/boot/isolinux"; do
        if [ -s "$dir/ldlinux.c32" ] && [ -s "$dir/menu.c32" ] && [ -s "$dir/libutil.c32" ]; then
            MODULE_DIR="$dir"
            return 0
        fi
    done
    echo "Missing required Syslinux modules on installation media" >&2
    return 1
}

find_mbr() {
    local file
    for file in /usr/share/syslinux/mbr.bin /usr/lib/syslinux/bios/mbr.bin /usr/lib/syslinux/mbr.bin; do
        if [ -f "$file" ] && [ "$(stat -c %s "$file")" = 440 ]; then
            MBR_BIN="$file"
            return 0
        fi
    done
    echo "Missing 440-byte Syslinux MBR" >&2
    return 1
}

verify_media() {
    local file bytes
    if [ ! -r /lib/firmware.sh ]; then
        echo "Missing firmware verification library" >&2
        return 1
    fi
    # Allow for FAT metadata, Syslinux and the small sidecars.
    BOOT_BYTES=$((16 * 1024 * 1024))
    select_modules || return 1
    for file in "$BOOT_MEDIA/boot/vmlinuz" "$BOOT_MEDIA/boot/initramfs-system.gz" "$FIRMWARE_SRC"; do
        "$VERIFY_ARTIFACT" "$file" || return 1
        bytes=$(stat -c %s "$file") || return 1
        BOOT_BYTES=$((BOOT_BYTES + bytes))
    done
    "$VERIFY_ARTIFACT" "$BOOT_MEDIA/boot/initramfs.gz"
}

#
# Network detection
#

load_network_modules() {
    # Suppress kernel messages
    local saved_printk
    saved_printk=$(cat /proc/sys/kernel/printk 2>/dev/null)
    echo "1 1 1 1" > /proc/sys/kernel/printk 2>/dev/null

    # Load common NIC drivers
    modprobe -q virtio_net >/dev/null 2>&1 || true
    modprobe -q vmxnet3 >/dev/null 2>&1 || true
    modprobe -q e1000 >/dev/null 2>&1 || true
    modprobe -q e1000e >/dev/null 2>&1 || true
    modprobe -q xen-netfront >/dev/null 2>&1 || true
    modprobe -q igb >/dev/null 2>&1 || true
    modprobe -q igc >/dev/null 2>&1 || true
    modprobe -q ixgbe >/dev/null 2>&1 || true
    modprobe -q i40e >/dev/null 2>&1 || true
    modprobe -q ice >/dev/null 2>&1 || true
    modprobe -q r8169 >/dev/null 2>&1 || true
    modprobe -q r8152 >/dev/null 2>&1 || true
    modprobe -q tg3 >/dev/null 2>&1 || true
    modprobe -q bnx2 >/dev/null 2>&1 || true
    modprobe -q atlantic >/dev/null 2>&1 || true
    modprobe -q mlx4_en >/dev/null 2>&1 || true
    modprobe -q mlx5_core >/dev/null 2>&1 || true
    modprobe -q be2net >/dev/null 2>&1 || true
    modprobe -q ena >/dev/null 2>&1 || true

    # Restore printk level
    [ -n "$saved_printk" ] && echo "$saved_printk" > /proc/sys/kernel/printk 2>/dev/null

    sleep 1
}

# Select network interface using dialog menu
select_network_interface() {
    local name mac driver state iface
    set --

    for iface in /sys/class/net/*; do
        [ -d "$iface" ] || continue
        name=${iface##*/}
        case "$name" in
            lo|veth*|docker*|br-*|virbr*) continue ;;
        esac
        mac=$(cat "$iface/address" 2>/dev/null)
        driver=""
        if [ -L "$iface/device/driver" ]; then
            driver=$(readlink "$iface/device/driver")
            driver=${driver##*/}
        fi
        state=$(cat "$iface/operstate" 2>/dev/null)
        set -- "$@" "$name" "$mac ($driver) [$state]"
    done

    if [ "$#" -eq 0 ]; then
        msg_error "No network interfaces detected!\n\nCoyote Linux requires at least one network interface."
        return 1
    fi
    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "Select Network Interface" \
        --menu "Choose the interface for initial configuration:" 15 70 6 \
        "$@" 2>"$DIALOG_TEMP" || return 1
    NET_INTERFACE=$(cat "$DIALOG_TEMP") || return 1
    NET_MAC=$(cat "/sys/class/net/$NET_INTERFACE/address" 2>/dev/null)
}

#
# Input validation
#

validate_cidr() {
    local cidr="$1"
    echo "$cidr" | grep -qE '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+/[0-9]+$' || return 1
    local ip="${cidr%/*}"
    local prefix="${cidr#*/}"
    [ "$prefix" -ge 1 ] 2>/dev/null && [ "$prefix" -le 32 ] || return 1
    local IFS='.'
    # Split the validated address at dots.
    # shellcheck disable=SC2086
    set -- $ip
    [ $# -eq 4 ] || return 1
    for octet in "$@"; do
        [ "$octet" -ge 0 ] 2>/dev/null && [ "$octet" -le 255 ] || return 1
    done
    return 0
}

validate_ip() {
    local ip="$1"
    [ -z "$ip" ] && return 0  # Empty is OK (optional fields)
    echo "$ip" | grep -qE '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' || return 1
    local IFS='.'
    # Split the validated address at dots.
    # shellcheck disable=SC2086
    set -- $ip
    [ $# -eq 4 ] || return 1
    for octet in "$@"; do
        [ "$octet" -ge 0 ] 2>/dev/null && [ "$octet" -le 255 ] || return 1
    done
    return 0
}

validate_hostname() {
    local hostname="$1"
    echo "$hostname" | grep -qE '^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$' || return 1
    return 0
}

validate_domain() {
    local domain="$1"
    echo "$domain" | grep -qE '^[a-zA-Z0-9]([a-zA-Z0-9.-]*[a-zA-Z0-9])?$' || return 1
    return 0
}

#
# Network configuration
#

configure_network() {
    # Select interface first
    if ! select_network_interface; then
        return 1
    fi

    # Ask user to choose between DHCP and Static IP
    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "Network Configuration Method" \
        --menu "How should $NET_INTERFACE obtain its IP address?" 12 60 2 \
        "dhcp"   "Automatic (DHCP) - recommended for most setups" \
        "static" "Manual (Static IP) - for servers and fixed addresses" \
        2>"$DIALOG_TEMP"

    local ret=$?
    if [ $ret -ne $DIALOG_OK ]; then
        return 1
    fi

    NET_TYPE=$(cat "$DIALOG_TEMP")

    local default_hostname="coyote"
    local default_domain="local.lan"

    if [ "$NET_TYPE" = "dhcp" ]; then
        # DHCP configuration - just need hostname
        while true; do
            "$DIALOG" --backtitle "$BACKTITLE" \
                --title "DHCP Configuration for $NET_INTERFACE" \
                --form "Enter system identification:" 12 70 2 \
                "Hostname:"      1 1 "$default_hostname" 1 18 30 63 \
                "Search Domain:" 2 1 "$default_domain" 2 18 30 255 \
                2>"$DIALOG_TEMP"

            ret=$?
            if [ $ret -ne $DIALOG_OK ]; then
                return 1
            fi

            NET_HOSTNAME=$(sed -n '1p' "$DIALOG_TEMP")
            NET_DOMAIN=$(sed -n '2p' "$DIALOG_TEMP")

            [ -z "$NET_HOSTNAME" ] && NET_HOSTNAME="$default_hostname"
            [ -z "$NET_DOMAIN" ] && NET_DOMAIN="$default_domain"

            local errors=""
            if ! validate_hostname "$NET_HOSTNAME"; then
                errors="${errors}Invalid hostname\n"
            fi
            if ! validate_domain "$NET_DOMAIN"; then
                errors="${errors}Invalid domain name\n"
            fi

            if [ -n "$errors" ]; then
                "$DIALOG" --backtitle "$BACKTITLE" \
                    --title "Validation Error" \
                    --msgbox "$errors" 10 50
                continue
            fi
            break
        done

        # Clear static IP variables
        NET_IP_CIDR=""
        NET_GATEWAY=""
        NET_DNS1=""
        NET_DNS2=""

        # Confirm DHCP configuration
        "$DIALOG" --backtitle "$BACKTITLE" \
            --title "Confirm Network Configuration" \
            --yesno "Interface:      $NET_INTERFACE ($NET_MAC)
Configuration:  DHCP (automatic)
Hostname:       $NET_HOSTNAME
Search Domain:  $NET_DOMAIN

The system will obtain its IP address, gateway, and DNS
servers automatically from a DHCP server on the network.

Is this configuration correct?" 14 65

        return $?
    fi

    # Static IP configuration
    local default_ip="192.168.99.2/24"
    local default_dns="1.1.1.1"

    while true; do
        "$DIALOG" --backtitle "$BACKTITLE" \
            --title "Static IP Configuration for $NET_INTERFACE" \
            --form "Enter network settings (Tab to move between fields):" 18 70 6 \
            "IP Address (CIDR):" 1 1 "$default_ip" 1 22 20 20 \
            "Default Gateway:"   2 1 "" 2 22 20 20 \
            "Primary DNS:"       3 1 "$default_dns" 3 22 20 20 \
            "Secondary DNS:"     4 1 "" 4 22 20 20 \
            "Hostname:"          5 1 "$default_hostname" 5 22 20 63 \
            "Search Domain:"     6 1 "$default_domain" 6 22 30 255 \
            2>"$DIALOG_TEMP"

        ret=$?
        if [ $ret -ne $DIALOG_OK ]; then
            return 1
        fi

        # Parse form output (one field per line)
        NET_IP_CIDR=$(sed -n '1p' "$DIALOG_TEMP")
        NET_GATEWAY=$(sed -n '2p' "$DIALOG_TEMP")
        NET_DNS1=$(sed -n '3p' "$DIALOG_TEMP")
        NET_DNS2=$(sed -n '4p' "$DIALOG_TEMP")
        NET_HOSTNAME=$(sed -n '5p' "$DIALOG_TEMP")
        NET_DOMAIN=$(sed -n '6p' "$DIALOG_TEMP")

        # Apply defaults for empty required fields
        [ -z "$NET_IP_CIDR" ] && NET_IP_CIDR="$default_ip"
        [ -z "$NET_DNS1" ] && NET_DNS1="$default_dns"
        [ -z "$NET_HOSTNAME" ] && NET_HOSTNAME="$default_hostname"
        [ -z "$NET_DOMAIN" ] && NET_DOMAIN="$default_domain"

        # Validate inputs
        local errors=""

        if ! validate_cidr "$NET_IP_CIDR"; then
            errors="${errors}Invalid IP address. Use CIDR notation (e.g., 192.168.1.1/24)\n"
        fi

        if [ -n "$NET_GATEWAY" ] && ! validate_ip "$NET_GATEWAY"; then
            errors="${errors}Invalid gateway IP address\n"
        fi

        if ! validate_ip "$NET_DNS1"; then
            errors="${errors}Invalid primary DNS server\n"
        fi

        if [ -n "$NET_DNS2" ] && ! validate_ip "$NET_DNS2"; then
            errors="${errors}Invalid secondary DNS server\n"
        fi

        if ! validate_hostname "$NET_HOSTNAME"; then
            errors="${errors}Invalid hostname\n"
        fi

        if ! validate_domain "$NET_DOMAIN"; then
            errors="${errors}Invalid domain name\n"
        fi

        if [ -n "$errors" ]; then
            "$DIALOG" --backtitle "$BACKTITLE" \
                --title "Validation Error" \
                --msgbox "$errors" 12 60
            continue
        fi

        break
    done

    # Show summary and confirm
    local gateway_display="${NET_GATEWAY:-none}"
    local dns2_display=""
    [ -n "$NET_DNS2" ] && dns2_display=", $NET_DNS2"

    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "Confirm Network Configuration" \
        --yesno "Interface:      $NET_INTERFACE ($NET_MAC)
IP Address:     $NET_IP_CIDR
Gateway:        $gateway_display
DNS Servers:    $NET_DNS1$dns2_display
Hostname:       $NET_HOSTNAME
Search Domain:  $NET_DOMAIN

Is this configuration correct?" 14 60

    return $?
}

#
# Disk operations
#

# Compare the device node with sysfs, including after hotplug.
matches_node() {
    local number
    [ -b "$1" ] || return 1
    number=$(cat "$2/dev") || return 1
    [ "$(stat -c '%t:%T' "$1")" = "$(printf '%x:%x' "${number%:*}" "${number#*:}")" ]
}

# Resolve partitions via sysfs. Stripping digits would turn nvme0n1p1
# into nvme0n1p and would also damage whole-disk names ending in digits.
installer_disk() {
    local node path number
    [ -n "${INSTALLER_MEDIA:-}" ] || return 1
    node=$(readlink -f "$INSTALLER_MEDIA") || return 1
    path=$(readlink -f "$SYS/class/block/${node##*/}") || return 1
    matches_node "$node" "$path" || return 1
    number=$(cat "$path/dev") || return 1
    # The exported device must still back the actual installation mount.
    awk -v id="$number" -v mount="$BOOT_MEDIA" '
        $5 == mount { found = ($3 == id) }
        END { exit !found }
    ' "$MOUNTINFO" || return 1
    if [ -f "$path/partition" ]; then
        path=${path%/*}
    fi
    [ -d "$SYS/block/${path##*/}" ] || return 1
    printf '/dev/%s\n' "${path##*/}"
}

unused_device() {
    local path="$1" holder number node
    [ "$(cat "$path/ro")" = 0 ] || return 1
    for holder in "$path"/holders/*; do
        [ ! -e "$holder" ] || return 1
    done
    number=$(cat "$path/dev") || return 1
    node="/dev/${path##*/}"
    awk -v id="$number" -v dev="$node" '
        $3 == id || $(NF-1) == dev { exit 1 }
    ' "$MOUNTINFO" || return 1
    if [ -e "$SWAPS" ]; then
        awk -v dev="$node" '$1 == dev { exit 1 }' "$SWAPS" || return 1
    fi
}

# The disk sequence distinguishes replacement drives even when the kernel
# reuses the device name, major/minor numbers and capacity.
disk_identity() {
    local disk="$1" path part source seq size
    path="$SYS/block/${disk##*/}"
    [ "$disk" = "/dev/${disk##*/}" ] || return 1
    [ -d "$path" ] && matches_node "$disk" "$path" || return 1
    source=$(installer_disk) || return 1
    [ "$disk" != "$source" ] || return 1
    unused_device "$path" || return 1
    for part in "$path"/*/partition; do
        [ -f "$part" ] || continue
        unused_device "${part%/*}" || return 1
    done
    seq=$(cat "$path/diskseq") || return 1
    size=$(cat "$path/size") || return 1
    # Linux reports size in 512-byte sectors. Leave the first MiB for
    # alignment and reject disks beyond the addressable MBR layout.
    [ "$seq" -gt 0 ] && [ "$size" -ge "$(((1 + BOOT_PARTITION_SIZE_MIB + MIN_CONFIG_SIZE_MIB) * 2048))" ] &&
        [ "$size" -le 4294967296 ] || return 1
    printf '%s:%s:%s\n' "$disk" "$seq" "$size"
}

check_target() {
    local identity
    identity=$(disk_identity "$TARGET_DISK") && [ "$identity" = "$TARGET_ID" ] && return 0
    echo "Selected device $TARGET_DISK changed, is busy, or is no longer safe" >&2
    return 1
}

partition_prefix() {
    case "$1" in
        /dev/nvme*) printf '%sp' "$1" ;;
        *) printf '%s' "$1" ;;
    esac
}

has_partitions() {
    local prefix path
    prefix=$(partition_prefix "$1")
    path="$SYS/block/${1##*/}"
    matches_node "${prefix}1" "$path/${prefix##*/}1" &&
        matches_node "${prefix}2" "$path/${prefix##*/}2"
}

check_existing_installation() {
    local marker part
    has_partitions "$1" || return 1
    part="$(partition_prefix "$1")1"
    mount -t vfat -o ro "$part" "$WORK_DIR/probe" || return 1
    marker=$(cat "$WORK_DIR/probe/coyote.marker" 2>/dev/null) || marker=""
    umount "$WORK_DIR/probe" || return 1
    [ "$marker" = COYOTE_BOOT ]
}

candidate_disks() {
    local path
    for path in "$SYS"/block/sd* "$SYS"/block/vd* "$SYS"/block/nvme*n*; do
        [ -d "$path" ] && printf '/dev/%s\n' "${path##*/}"
    done
}

has_upgradeable_disks() {
    local disk
    for disk in $(candidate_disks); do
        disk_identity "$disk" >/dev/null || continue
        check_existing_installation "$disk" && return 0
    done
    return 1
}

select_disk() {
    local title prompt disk identity choices="" size prefix
    title="Select Target Disk"
    prompt="Choose a disk. All data on that disk will be erased!"
    if [ "$UPGRADE_MODE" = 1 ]; then
        title="Select Disk to Upgrade"
        prompt="Choose an existing Coyote installation to upgrade."
    fi

    # Pressing Enter on the default row never selects a disk.
    set -- back "Return to the main menu"
    for disk in $(candidate_disks); do
        identity=$(disk_identity "$disk") || continue
        if [ "$UPGRADE_MODE" = 1 ]; then
            check_existing_installation "$disk" >> "$INSTALL_LOG" 2>&1 || continue
        fi
        choices="$choices $identity"
        size=${identity##*:}
        set -- "$@" "$disk" "$((size / 2048)) MiB"
    done

    if [ -z "$choices" ]; then
        msg_error "No eligible disks. Use an idle, writable disk other than the installer, at least $((1 + BOOT_PARTITION_SIZE_MIB + MIN_CONFIG_SIZE_MIB)) MiB."
        return 1
    fi
    "$DIALOG" --backtitle "$BACKTITLE" --title "$title" \
        --menu "$prompt" 15 65 6 "$@" 2>"$DIALOG_TEMP" || return 1
    TARGET_DISK=$(cat "$DIALOG_TEMP") || return 1
    [ "$TARGET_DISK" != back ] || return 1
    TARGET_ID=$(disk_identity "$TARGET_DISK") || return 1
    case "$choices " in
        *" $TARGET_ID "*) ;;
        *) return 1 ;;
    esac
    size=${TARGET_ID##*:}
    TARGET_SIZE="$((size / 2048)) MiB"
    prefix=$(partition_prefix "$TARGET_DISK")
    BOOT_PART="${prefix}1"
    CONFIG_PART="${prefix}2"
}

confirm_install() {
    "$DIALOG" --backtitle "$BACKTITLE" \
        --defaultno --title "Confirm Installation" \
        --yesno "WARNING: All data on $TARGET_DISK will be destroyed!

Target Disk:  $TARGET_DISK ($TARGET_SIZE)
Firmware:     Signed and verified

The installer will:
  1. Create a new partition table
  2. Create a boot partition ($BOOT_PARTITION_LABEL, FAT32)
  3. Create a config partition (remaining space, ext4)
  4. Install the Coyote Linux bootloader and firmware

Do you want to proceed?" 18 65

    return $?
}

confirm_upgrade() {
    "$DIALOG" --backtitle "$BACKTITLE" \
        --defaultno --title "Confirm Upgrade" \
        --yesno "Target Disk:  $TARGET_DISK ($TARGET_SIZE)
Firmware:     Signed and verified

The upgrade will:
  1. Backup the existing firmware (as previous.squashfs)
  2. Install the new kernel, initramfs, and firmware
  3. Update the bootloader configuration

Your configuration will be preserved.

Do you want to proceed?" 16 65

    return $?
}

# The partition nodes may predate the new table. Check both extents before
# invoking either formatter, not just the appearance of the first node.
check_layout() {
    local boot="$SYS/class/block/${BOOT_PART##*/}" config="$SYS/class/block/${CONFIG_PART##*/}"
    has_partitions "$TARGET_DISK" &&
        [ "$(cat "$boot/start")" = 2048 ] &&
        [ "$(cat "$boot/size")" = "$((BOOT_PARTITION_SIZE_MIB * 2048))" ] &&
        [ "$(cat "$config/start")" = "$(((1 + BOOT_PARTITION_SIZE_MIB) * 2048))" ] &&
        [ "$(cat "$config/size")" -ge "$((MIN_CONFIG_SIZE_MIB * 2048))" ]
}

# parted reopens the device by name for each operation.
edit_partition_table() {
    check_target && parted -s "$TARGET_DISK" "$@"
}

partition_disk() {
    local boot_end_mib=$((BOOT_PARTITION_SIZE_MIB + 1)) tries=0 tool
    progress 5 "Checking installation media and disk..."
    verify_media && find_mbr || return 1
    for tool in parted mkfs.vfat mkfs.ext4 syslinux dd; do
        command -v "$tool" || return 1
    done
    if [ "$BOOT_BYTES" -gt "$((BOOT_PARTITION_SIZE_MIB * 1024 * 1024))" ]; then
        echo "Release is too large for the boot partition" >&2
        return 1
    fi

    progress 10 "Creating partition table..."
    edit_partition_table mklabel msdos || return 1
    progress 30 "Creating boot partition ($BOOT_PARTITION_LABEL)..."
    edit_partition_table mkpart primary fat32 1MiB "${boot_end_mib}MiB" || return 1
    edit_partition_table set 1 boot on || return 1
    progress 50 "Creating config partition..."
    edit_partition_table mkpart primary ext4 "${boot_end_mib}MiB" 100% || return 1

    progress 70 "Waiting for both partitions..."
    partprobe "$TARGET_DISK" || blockdev --rereadpt "$TARGET_DISK" || return 1
    while ! check_layout; do
        [ "$tries" -lt 10 ] || return 1
        if [ -x /sbin/mdev ]; then mdev -s; fi
        sleep 1
        tries=$((tries + 1))
    done
    progress 100 "Partition table ready"
}

format_partitions() {
    progress 20 "Formatting boot partition (FAT32)..."
    check_target && check_layout || return 1
    mkfs.vfat -F 32 -n COYOTE "$BOOT_PART" || return 1

    progress 70 "Formatting config partition (ext4)..."
    check_target && check_layout || return 1
    mkfs.ext4 -F -L COYOTE_CFG -q "$CONFIG_PART" || return 1
    progress 100 "Filesystems ready"
}

copy_artifact() {
    local suffix
    for suffix in '' .sha256 .sig; do
        cp "$1$suffix" "$2$suffix" || return 1
    done
}

install_boot_files() {
    local directory="$FW_BOOT/boot/syslinux" module
    select_modules && mkdir -p "$directory" || return 1
    for module in ldlinux.c32 menu.c32 libutil.c32 libcom32.c32 libmenu.c32 libgpl.c32 liblua.c32; do
        case "$module" in
            ldlinux.c32|menu.c32|libutil.c32) [ -s "$MODULE_DIR/$module" ] || return 1 ;;
            *) [ -e "$MODULE_DIR/$module" ] || continue ;;
        esac
        cp "$MODULE_DIR/$module" "$directory/$module.new" &&
            cmp "$MODULE_DIR/$module" "$directory/$module.new" &&
            mv -fT "$directory/$module.new" "$directory/$module" || return 1
    done

    cat > "$directory/syslinux.cfg.new" << 'SYSLINUX_CFG' || return 1
UI menu.c32
PROMPT 0
TIMEOUT 30

MENU TITLE Coyote Linux 4

LABEL coyote
    MENU LABEL Coyote Linux
    MENU DEFAULT
    LINUX /boot/vmlinuz
    INITRD /boot/initramfs.gz
    APPEND console=tty0 quiet

LABEL previous
    MENU LABEL Previous Version (after upgrade)
    LINUX /boot/vmlinuz.prev
    INITRD /boot/initramfs.gz.prev
    APPEND console=tty0 quiet firmware=previous

LABEL rescue
    MENU LABEL Rescue Mode
    LINUX /boot/vmlinuz
    INITRD /boot/initramfs.gz
    APPEND console=tty0 quiet rescue
SYSLINUX_CFG

    mv -fT "$directory/syslinux.cfg.new" "$directory/syslinux.cfg"
}

write_config() {
    local target_config="$1"
    # Build configuration JSON based on network type
    local dns_servers=""
    [ -n "$NET_DNS1" ] && dns_servers="\"$NET_DNS1\""
    [ -n "$NET_DNS2" ] && dns_servers="$dns_servers, \"$NET_DNS2\""

    if [ "$NET_TYPE" = "dhcp" ]; then
        # DHCP configuration
        cat > "$target_config/system.json" << EOF
{
    "system": {
        "hostname": "$NET_HOSTNAME",
        "domain": "$NET_DOMAIN",
        "nameservers": [$dns_servers],
        "timezone": "UTC"
    },
    "network": {
        "search": ["$NET_DOMAIN"],
        "interfaces": [
            {
                "name": "$NET_INTERFACE",
                "type": "dhcp",
                "enabled": true,
                "dhcp_hostname": "$NET_HOSTNAME"
            }
        ]
    }
}
EOF
    else
        # Static IP configuration
        if [ -n "$NET_GATEWAY" ]; then
            cat > "$target_config/system.json" << EOF
{
    "system": {
        "hostname": "$NET_HOSTNAME",
        "domain": "$NET_DOMAIN",
        "nameservers": [$dns_servers],
        "timezone": "UTC"
    },
    "network": {
        "dns": [$dns_servers],
        "search": ["$NET_DOMAIN"],
        "interfaces": [
            {
                "name": "$NET_INTERFACE",
                "type": "static",
                "enabled": true,
                "addresses": ["$NET_IP_CIDR"]
            }
        ],
        "routes": [
            {
                "destination": "default",
                "gateway": "$NET_GATEWAY",
                "interface": "$NET_INTERFACE"
            }
        ]
    }
}
EOF
        else
            cat > "$target_config/system.json" << EOF
{
    "system": {
        "hostname": "$NET_HOSTNAME",
        "domain": "$NET_DOMAIN",
        "nameservers": [$dns_servers],
        "timezone": "UTC"
    },
    "network": {
        "dns": [$dns_servers],
        "search": ["$NET_DOMAIN"],
        "interfaces": [
            {
                "name": "$NET_INTERFACE",
                "type": "static",
                "enabled": true,
                "addresses": ["$NET_IP_CIDR"]
            }
        ]
    }
}
EOF
        fi
    fi
}

# Mount flags belong to the worker subshell. On any error or interruption
# retry only the mounts made by this invocation, never a wildcard device.
cleanup_mounts() {
    if [ "$config_mounted" = 1 ]; then umount "$WORK_DIR/config"; fi
    if [ "$boot_mounted" = 1 ]; then umount "$WORK_DIR/boot"; fi
}

check_upgrade_space() {
    local file bytes available required="$BOOT_BYTES"
    # Both the verified candidate and a snapshot of current must fit
    # without discarding any earlier rollback files.
    for file in "$FW_BOOT/boot/vmlinuz" "$FW_BOOT/boot/initramfs.gz" "$FW_DIR/current.squashfs"; do
        bytes=$(stat -c %s "$file") || return 1
        required=$((required + bytes))
    done
    available=$(df -Pk "$FW_BOOT" | awk 'NR == 2 { print $4 }')
    if ! [ "$available" -ge "$(((required + 1023) / 1024))" ]; then
        echo "Insufficient space on boot partition for upgrade and rollback" >&2
        return 1
    fi
}

install_system() {
    local slot=current
    # Use the same slot layout, verification and recovery journal as PID 1.
    # shellcheck source=/dev/null
    . /lib/firmware.sh || return 1
    FW_BOOT="$WORK_DIR/boot"
    FW_DIR="$FW_BOOT/firmware"
    FW_PENDING="$FW_DIR/.boot-pending"
    FW_CANDIDATE="$FW_DIR/.candidate"
    # Referenced by fw_copy in the sourced library.
    # shellcheck disable=SC2034
    FW_SNAPSHOT="$FW_DIR/.snapshot"

    boot_mounted=0
    config_mounted=0
    trap cleanup_mounts EXIT
    if [ "$UPGRADE_MODE" = 1 ]; then
        progress 5 "Verifying installation media..."
        verify_media || return 1
        slot=candidate
    else
        check_layout || return 1
    fi

    progress 10 "Mounting target..."
    check_target && has_partitions "$TARGET_DISK" || return 1
    mount -t vfat "$BOOT_PART" "$FW_BOOT" || return 1
    boot_mounted=1
    if [ "$UPGRADE_MODE" = 1 ]; then
        progress 15 "Verifying installed release and available space..."
        [ "$(cat "$FW_BOOT/coyote.marker")" = COYOTE_BOOT ] || return 1
        if [ -e "$FW_PENDING" ]; then
            echo "The last upgrade is unconfirmed. Boot the installed system first." >&2
            return 1
        fi
        fw_verify current && check_upgrade_space || return 1
        rm -rf "$FW_CANDIDATE" && mkdir "$FW_CANDIDATE" || return 1
    else
        mount -t ext4 "$CONFIG_PART" "$WORK_DIR/config" || return 1
        config_mounted=1
        mkdir -p "$FW_BOOT/boot" "$FW_DIR" || return 1
    fi

    progress 25 "Copying signed kernel, initramfs and firmware..."
    copy_artifact "$BOOT_MEDIA/boot/vmlinuz" "$(fw_path "$slot" vmlinuz)" &&
        copy_artifact "$BOOT_MEDIA/boot/initramfs-system.gz" "$(fw_path "$slot" initramfs.img)" &&
        copy_artifact "$FIRMWARE_SRC" "$(fw_path "$slot" firmware.squashfs)" || return 1
    progress 55 "Verifying copied files..."
    fw_verify "$slot" || return 1
    progress 65 "Installing bootloader files..."
    install_boot_files || return 1

    if [ "$UPGRADE_MODE" = 1 ]; then
        progress 75 "Saving previous release and activating upgrade..."
        # fw_activate can also return after successfully restoring previous.
        fw_activate ready && [ "$(cat "$FW_PENDING")" = ready ] || return 1
    else
        progress 75 "Creating system configuration..."
        write_config "$WORK_DIR/config" || return 1
        echo COYOTE_BOOT > "$FW_BOOT/coyote.marker" || return 1
    fi

    progress 85 "Syncing and unmounting target..."
    sync || return 1
    if [ "$config_mounted" = 1 ]; then
        umount "$WORK_DIR/config" || return 1
        config_mounted=0
    fi
    umount "$FW_BOOT" || return 1
    boot_mounted=0

    if [ "$UPGRADE_MODE" = 0 ]; then
        progress 90 "Installing Syslinux..."
        check_target && check_layout || return 1
        syslinux --install "$BOOT_PART" || return 1
        progress 95 "Installing MBR..."
        check_target && find_mbr || return 1
        dd if="$MBR_BIN" of="$TARGET_DISK" bs=440 count=1 conv=notrunc,fsync || return 1
        sync || return 1
    fi
    progress 100 "Finished"
}

show_main_menu() {
    local upgrade="Upgrade (no installations found)" choice has_upgrade=0
    if has_upgradeable_disks >> "$INSTALL_LOG" 2>&1; then
        has_upgrade=1
        upgrade="Upgrade Existing Installation"
    fi

    "$DIALOG" --backtitle "$BACKTITLE" \
        --title "Welcome to Coyote Linux" \
        --menu "Please select an option:" 14 60 4 \
        install "New Installation" upgrade "$upgrade" shell "Exit to Shell" \
        2>"$DIALOG_TEMP" || return 1
    choice=$(cat "$DIALOG_TEMP") || return 1

    case "$choice" in
        install) UPGRADE_MODE=0 ;;
        upgrade)
            if [ "$has_upgrade" = 0 ]; then
                msg_error "No existing Coyote Linux installations found."
                return 2
            fi
            UPGRADE_MODE=1
            ;;
        *) return 1 ;;
    esac
}

configure_or_cancel() {
    while ! configure_network; do
        ask_yesno "Cancel Installation?" "Do you want to cancel the installation?"
        # Only an explicit No retries setup. Yes and Esc return to the menu.
        [ "$?" -eq "$DIALOG_CANCEL" ] || return 1
    done
}

perform_installation() {
    if [ "$UPGRADE_MODE" = 1 ]; then
        confirm_upgrade || return 1
        if ! run_worker "Upgrading Coyote Linux" install_system; then
            report_failure "Upgrade failed."
            return 1
        fi
        msg_info "Upgrade Complete" "Coyote Linux on $TARGET_DISK has been upgraded. Configuration and the previous release were preserved.\n\nRemove the installation media and reboot."
    else
        configure_or_cancel && confirm_install || return 1
        if ! run_worker "Partitioning Disk" partition_disk; then
            report_failure "Media or disk checks failed, or partitioning failed."
            return 1
        fi
        if ! run_worker "Formatting Partitions" format_partitions; then
            report_failure "Formatting failed."
            return 1
        fi
        if ! run_worker "Installing Coyote Linux" install_system; then
            report_failure "Installation failed."
            return 1
        fi
        msg_info "Installation Complete" "Coyote Linux has been installed to $TARGET_DISK.\n\nPlease remove the installation media and reboot."
    fi
}

main() {
    if ! command -v "$DIALOG" >/dev/null 2>&1 || ! setup_installer; then
        echo "Unable to initialize installer. Dropping to shell."
        exec /bin/sh
    fi
    load_build_config

    "$DIALOG" --backtitle "$BACKTITLE" --infobox "Verifying installation media..." 3 45
    if ! installer_disk >> "$INSTALL_LOG" 2>&1 || ! verify_media >> "$INSTALL_LOG" 2>&1; then
        report_failure "Cannot identify installer media or verify its boot files, checksums and signatures. Installation blocked."
        exec /bin/sh
    fi

    "$DIALOG" --backtitle "$BACKTITLE" --infobox "Detecting hardware..." 3 30
    load_network_modules

    while true; do
        show_main_menu
        case $? in
            0) ;;
            2) continue ;;
            *)
                clear
                echo "Exiting to shell..."
                exec /bin/sh
                ;;
        esac
        select_disk || continue
        perform_installation || continue
        clear
        reboot -f
    done
}

main "$@"
