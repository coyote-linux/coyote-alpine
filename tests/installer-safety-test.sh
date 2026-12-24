#!/bin/sh
# Rootless installer regression test. Every device path, mount and disk tool
# below is confined to a disposable fixture. No real disk is opened.
set -eu

project=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d /tmp/coyote-installer-test.XXXXXX)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/dev" "$work/sys/block" "$work/sys/class/block"
export work
export BOOT_MEDIA="$work/media"
export CALLS="$work/calls"
export FAIL_MATCH=""
export REAL_CP REAL_MV
REAL_CP=$(command -v cp)
REAL_MV=$(command -v mv)

fail() {
    echo "FAIL: $*" >&2
    tail -n 20 "$CALLS" "$INSTALL_LOG" >&2
    exit 1
}

reject() {
    if "$@"; then fail "unexpected success: $*"; fi
}

# Run the real verifier and slot logic, using an ephemeral trust key.
openssl genpkey -algorithm ED25519 -out "$work/key"
openssl pkey -in "$work/key" -pubout -out "$work/key.pub"
sed "s|/etc/coyote/keys/firmware-signing.pub|$work/key.pub|g" \
    "$project/initramfs/bin/verify-signature" > "$work/bin/verify-signature"
sed "s|/bin/verify-signature|$work/bin/verify-signature|g" \
    "$project/initramfs/bin/verify-artifact" > "$work/bin/verify-artifact"
chmod +x "$work/bin/verify-signature" "$work/bin/verify-artifact"
sed "s|/bin/verify-artifact|$work/bin/verify-artifact|g" \
    "$project/initramfs/lib/firmware.sh" > "$work/firmware.sh"

# Strip the entry point, relocate absolute paths, and use regular files for
# test device nodes. Production has no environment switch to bypass checks.
sed -e '/^main()/,$d' \
    -e "s|/tmp/coyote-install\\.|$work/run.|g" \
    -e "s|/dev/|$work/dev/|g" -e "s|$work/dev/null|/dev/null|g" \
    -e "s|/lib/firmware.sh|$work/firmware.sh|g" \
    -e "s|/bin/verify-artifact|$work/bin/verify-artifact|g" \
    -e "s|/usr/share/syslinux|$work/share/syslinux|g" \
    -e "s|/usr/lib/syslinux|$work/lib/syslinux|g" \
    "$project/installer/install.sh" > "$work/install.sh"
# shellcheck source=/dev/null
. "$work/install.sh"
SYS="$work/sys"
MOUNTINFO="$work/mountinfo"
SWAPS="$work/swaps"
: > "$SWAPS"
: > "$CALLS"
setup_installer
matches_node() {
    [ -f "$1" ] && [ -e "$2/dev" ] && [ "$(cat "$1")" = "$(cat "$2/dev")" ]
}

cat > "$work/bin/mock" <<'MOCK'
#!/bin/sh
cmd=${0##*/}
echo "$cmd $*" >> "$CALLS"
if [ -n "$FAIL_MATCH" ]; then
    case "$cmd $*" in
        *"$FAIL_MATCH"*)
            if [ ! -e "$work/failed" ]; then
                touch "$work/failed"
                echo "simulated $cmd failure" >&2
                exit 42
            fi
            ;;
    esac
fi
case "$cmd" in
    parted)
        if [ "${SWAP_AFTER_LABEL:-0}" = 1 ] && [ "$3" = mklabel ]; then
            echo 253 > "$work/sys/block/vda/diskseq"
        fi
        ;;
    cp) exec "$REAL_CP" "$@" ;;
    mv) exec "$REAL_MV" "$@" ;;
    df) printf 'Filesystem 1024-blocks Used Available\nfixture 4194304 1200 %s\n' "${FREE_KIB:-4193104}" ;;
esac
exit 0
MOCK
chmod +x "$work/bin/mock"
for cmd in parted partprobe blockdev mdev mkfs.vfat mkfs.ext4 mount umount syslinux dd \
           modprobe reboot sync sleep cp mv df; do
    ln -s mock "$work/bin/$cmd"
done
PATH="$work/bin:$PATH"
export PATH

export DIALOG=fake_dialog
menu_choice=back
gauge_rc=0
answer=0
fake_dialog() {
    echo "dialog $*" >> "$CALLS"
    case "$*" in
        *--gauge*) cat >/dev/null; return "$gauge_rc" ;;
        *--menu*) printf '%s' "$menu_choice" >&2 ;;
        *--yesno*) return "$answer" ;;
    esac
    return 0
}

make_node() {
    mkdir -p "$1/holders"
    printf '%s\n' "$2" > "$1/dev"
    printf '%s\n' "$2" > "$work/dev/${1##*/}"
    echo 0 > "$1/ro"
    ln -s "$1" "$SYS/class/block/${1##*/}"
}

make_disk() {
    local path="$SYS/block/$1"
    make_node "$path" "$2:0"
    echo "$3" > "$path/size"
    echo "$2" > "$path/diskseq"
}

make_partitions() {
    local path="$SYS/block/$1" prefix
    prefix=$(partition_prefix "$work/dev/$1")
    prefix=${prefix##*/}
    make_node "$path/${prefix}1" "$2:1"
    make_node "$path/${prefix}2" "$2:2"
    echo 1 > "$path/${prefix}1/partition"
    echo 2 > "$path/${prefix}2/partition"
    echo 2048 > "$path/${prefix}1/start"
    echo 8388608 > "$path/${prefix}1/size"
    echo 8390656 > "$path/${prefix}2/start"
    echo 8386560 > "$path/${prefix}2/size"
}

media() {
    INSTALLER_MEDIA="$work/dev/$1"
    echo "7 1 $(cat "$INSTALLER_MEDIA") / $BOOT_MEDIA ro - vfat $INSTALLER_MEDIA ro" > "$MOUNTINFO"
}

sign_media() {
    local item
    for item in "$BOOT_MEDIA/boot/vmlinuz" "$BOOT_MEDIA/boot/initramfs.gz" \
            "$BOOT_MEDIA/boot/initramfs-system.gz" "$FIRMWARE_SRC"; do
        echo "$1 ${item##*/}" > "$item"
        sha256sum "$item" > "$item.sha256"
        openssl pkeyutl -sign -inkey "$work/key" -rawin -in "$item" -out "$item.sig"
    done
}

mkdir -p "$BOOT_MEDIA/boot/syslinux" "$BOOT_MEDIA/firmware" "$work/share/syslinux"
truncate -s 440 "$work/share/syslinux/mbr.bin"
for module in ldlinux.c32 menu.c32 libutil.c32 libcom32.c32; do
    echo "$module" > "$BOOT_MEDIA/boot/syslinux/$module"
done
sign_media old
verify_media || fail "valid signed media rejected"
for item in "$BOOT_MEDIA/boot/vmlinuz" "$BOOT_MEDIA/boot/initramfs.gz" \
        "$BOOT_MEDIA/boot/initramfs-system.gz" "$FIRMWARE_SRC"; do
    for suffix in .sig .sha256; do
        mv "$item$suffix" "$item$suffix.good"
        reject verify_media 2>>"$INSTALL_LOG"
        echo invalid > "$item$suffix"
        reject verify_media 2>>"$INSTALL_LOG"
        mv "$item$suffix.good" "$item$suffix"
    done
done

make_disk sda 8 1228800
make_partitions sda 8
make_disk sdb 9 8388608
make_disk vda 252 16777216
make_partitions vda 252
make_disk nvme12n10 259 16777216
make_partitions nvme12n10 259
make_disk sr0 11 175000

for pair in sda1:sda vda1:vda nvme12n10p1:nvme12n10 nvme12n10:nvme12n10 sr0:sr0; do
    media "${pair%:*}"
    [ "$(installer_disk)" = "$work/dev/${pair#*:}" ] || fail "wrong parent for $pair"
    reject disk_identity "$work/dev/${pair#*:}"
done
media sda1
# Protect the source even when the installer is on a large USB device.
echo 16777216 > "$SYS/block/sda/size"
reject disk_identity "$work/dev/sda"
reject disk_identity "$work/dev/sdb"
reject disk_identity "$work/dev/vda1"
: > "$CALLS"
reject select_disk
grep -q 'back Return to the main menu' "$CALLS" || fail "first row selected a disk"
reject grep -qE '/(sda|sdb)( |$)' "$CALLS"
menu_choice="$work/dev/sda"
reject select_disk
# The exact minimum with a 4096 MiB boot partition is 4161 MiB.
menu_choice="$work/dev/sdb"
echo 8521727 > "$SYS/block/sdb/size"
reject select_disk
echo 8521728 > "$SYS/block/sdb/size"
select_disk || fail "SATA minimum capacity"
[ "$BOOT_PART" = "${menu_choice}1" ] && [ "$CONFIG_PART" = "${menu_choice}2" ] || fail "SATA names"
echo 8388608 > "$SYS/block/sdb/size"
menu_choice="$work/dev/nvme12n10"
select_disk || fail "eligible NVMe disk rejected"
[ "$BOOT_PART" = "${menu_choice}p1" ] && [ "$CONFIG_PART" = "${menu_choice}p2" ] || fail "NVMe partition names"
check_layout || fail "NVMe layout"
menu_choice="$work/dev/vda"
select_disk || fail "eligible virtio disk rejected"
check_layout || fail "virtio layout"

# Vary the device between confirmation and the destructive worker.
: > "$CALLS"
echo 253 > "$SYS/block/vda/diskseq"
reject run_worker disk partition_disk
echo 252 > "$SYS/block/vda/diskseq"
echo 8388608 > "$SYS/block/vda/size"
reject run_worker disk partition_disk
echo 16777216 > "$SYS/block/vda/size"
echo 1 > "$SYS/block/vda/ro"
reject run_worker disk partition_disk
echo 0 > "$SYS/block/vda/ro"
touch "$SYS/block/vda/vda1/holders/dm-1"
reject run_worker disk partition_disk
rm "$SYS/block/vda/vda1/holders/dm-1"
echo "$work/dev/vda2 partition 0 0 -2" > "$SWAPS"
reject run_worker disk partition_disk
: > "$SWAPS"
echo "8 1 252:2 / /mnt/data rw - ext4 /dev/other rw" >> "$MOUNTINFO"
reject run_worker disk partition_disk
media vda1
reject run_worker disk partition_disk
INSTALLER_MEDIA=""
reject run_worker disk partition_disk
media sda1
INSTALLER_MEDIA="$work/dev/sr0"
reject run_worker disk partition_disk
media sda1
mv "$MODULE_DIR/menu.c32" "$work/menu.c32"
reject run_worker disk partition_disk
mv "$work/menu.c32" "$MODULE_DIR/menu.c32"
mv "$FIRMWARE_SRC.sig" "$work/signature"
reject run_worker disk partition_disk
mv "$work/signature" "$FIRMWARE_SRC.sig"
echo 0 > "$SYS/block/vda/vda2/start"
reject run_worker format format_partitions
echo 8390656 > "$SYS/block/vda/vda2/start"
reject grep -qE '^(parted |mkfs|mount |umount |dd |syslinux )' "$CALLS"

# A successful gauge cannot hide a failed or interrupted worker. A canceled
# gauge must also block subsequent stages, even if its worker succeeded.
interrupted() { exit 19; }
run_worker basic true || fail "working gauge"
reject run_worker basic false
reject run_worker basic interrupted
gauge_rc=255
reject run_worker basic true
gauge_rc=0
network_attempts=0
configure_network() {
    network_attempts=$((network_attempts + 1))
    [ "$network_attempts" -gt 1 ]
}
reject configure_or_cancel
[ "$network_attempts" -eq 1 ] || fail "Yes should cancel"
answer=1
network_attempts=0
configure_or_cancel || fail "No should retry"
[ "$network_attempts" -eq 2 ] || fail "No should retry once"
answer=255
network_attempts=0
reject configure_or_cancel
reject perform_installation
reject grep -q '^parted ' "$CALLS"
grep -q -- '--defaultno --title Confirm Installation' "$CALLS" || fail "destructive confirmation default"
answer=0
menu_choice=upgrade
menu_rc=0
show_main_menu || menu_rc=$?
[ "$menu_rc" -eq 2 ] || fail "unavailable upgrade should return to main menu"

export NET_DNS1 NET_DNS2 NET_TYPE NET_HOSTNAME NET_DOMAIN NET_INTERFACE
NET_DNS1=""
NET_DNS2=""
NET_TYPE=dhcp
NET_HOSTNAME=coyote
NET_DOMAIN=local.lan
NET_INTERFACE=eth0
write_config "$work" || fail "write DHCP config"
grep -Fq '"nameservers": []' "$work/system.json" || fail "invalid DHCP nameserver list"
verify_media || fail "media verification"
export SWAP_AFTER_LABEL=1
: > "$CALLS"
reject run_worker disk partition_disk
grep -q 'mklabel msdos' "$CALLS" || fail "mock table write"
reject grep -q 'mkpart ' "$CALLS"
unset SWAP_AFTER_LABEL
echo 252 > "$SYS/block/vda/diskseq"
run_worker disk partition_disk || fail "partition"
run_worker format format_partitions || fail "format"

inject_failure() {
    rm -f "$work/failed"
    : > "$CALLS"
    FAIL_MATCH="$1"
    shift
    reject "$@"
    [ -f "$work/failed" ] || fail "never reached $FAIL_MATCH"
    reject grep -qE 'Installation Complete|Upgrade Complete|^reboot ' "$CALLS"
    FAIL_MATCH=""
}
inject_failure 'set 1 boot on' run_worker disk partition_disk
inject_failure 'mkfs.vfat ' perform_installation
reject grep -qE '^mkfs.ext4 |^mount ' "$CALLS"
grep -q 'simulated mkfs.vfat failure' "$INSTALL_LOG" || fail "worker diagnostic lost"
inject_failure 'mkfs.ext4 ' run_worker format format_partitions
inject_failure 'mount -t vfat ' run_worker install install_system
reject grep -q '^umount ' "$CALLS"
inject_failure 'mount -t ext4 ' run_worker install install_system
grep -q "^umount $WORK_DIR/boot" "$CALLS" || fail "boot mount leaked"
for failure in '/boot/vmlinuz ' '/boot/initramfs-system.gz.sha256 ' '/firmware/current.squashfs.sig ' \
        '/menu.c32 ' '/syslinux.cfg.new ' 'sync ' "umount $WORK_DIR/config" "umount $WORK_DIR/boot" \
        'syslinux --install' 'dd if='; do
    inject_failure "$failure" run_worker install install_system
done
reject grep -q '^reboot ' "$CALLS"

boot="$WORK_DIR/boot"
for layout in syslinux isolinux; do
    if [ "$layout" = isolinux ]; then
        mv "$BOOT_MEDIA/boot/syslinux" "$BOOT_MEDIA/boot/isolinux"
        media sr0
    fi
    rm -rf "${boot:?}/boot" "${boot:?}/firmware"
    perform_installation || fail "fresh install from $layout"
    for module in ldlinux.c32 menu.c32 libutil.c32 libcom32.c32; do
        cmp "$BOOT_MEDIA/boot/$layout/$module" "$boot/boot/syslinux/$module"
    done
    grep -q '^UI menu.c32' "$boot/boot/syslinux/syslinux.cfg"
    grep -q 'firmware=previous' "$boot/boot/syslinux/syslinux.cfg"
    grep -q '^COYOTE_BOOT$' "$boot/coyote.marker"
    grep -q 'dhcp_hostname' "$WORK_DIR/config/system.json"
    cmp "$BOOT_MEDIA/boot/initramfs-system.gz" "$boot/boot/initramfs.gz"
    for artifact in "$boot/boot/vmlinuz" "$boot/boot/initramfs.gz" "$boot/firmware/current.squashfs"; do
        "$VERIFY_ARTIFACT" "$artifact" || fail "missing signed $artifact"
    done
    grep -q '^dd if=' "$CALLS" || fail "MBR was not installed"
done

echo "preserve config" > "$WORK_DIR/config/system.json"
cp "$boot/coyote.marker" "$WORK_DIR/probe/"
media sda1
export UPGRADE_MODE=1
menu_choice="$work/dev/vda"
: > "$CALLS"
select_disk || fail "upgrade target"
reject grep -q '/dev/sda' "$CALLS"
sign_media new
export FREE_KIB=1
reject run_worker upgrade install_system
unset FREE_KIB
echo ready > "$boot/firmware/.boot-pending"
reject run_worker upgrade install_system
rm "$boot/firmware/.boot-pending"
mv "$boot/boot/vmlinuz.sig" "$work/kernel.sig"
reject run_worker upgrade install_system
mv "$work/kernel.sig" "$boot/boot/vmlinuz.sig"
inject_failure '/boot/initramfs-system.gz.sig ' perform_installation
# Force a single activation failure. A successful restoration still must
# be reported as a failed upgrade.
inject_failure ".candidate/firmware.squashfs $boot/firmware/current.squashfs" perform_installation
for item in "$boot/boot/vmlinuz" "$boot/boot/initramfs.gz" "$boot/firmware/current.squashfs"; do
    grep -q '^old ' "$item"
    "$VERIFY_ARTIFACT" "$item"
done
[ ! -e "$boot/firmware/.boot-pending" ] || fail "rollback checkpoint"

: > "$CALLS"
perform_installation || fail "upgrade"
grep -q 'Upgrade Complete' "$CALLS"
reject grep -qE '^mount -t ext4|^parted |^mkfs|^dd ' "$CALLS"
[ "$(cat "$WORK_DIR/config/system.json")" = "preserve config" ] || fail "config changed during upgrade"
[ "$(cat "$boot/firmware/.boot-pending")" = ready ] || fail "missing trial checkpoint"
for item in "$boot/boot/vmlinuz" "$boot/boot/initramfs.gz" "$boot/firmware/current.squashfs"; do
    case "$item" in
        *.squashfs) previous="$boot/firmware/previous.squashfs" ;;
        *) previous="$item.prev" ;;
    esac
    grep -q '^new ' "$item"
    grep -q '^old ' "$previous"
    "$VERIFY_ARTIFACT" "$item"
    "$VERIFY_ARTIFACT" "$previous"
done
echo "Installer safety, signed media, worker failures, USB/ISO installs and upgrade rollback passed."
