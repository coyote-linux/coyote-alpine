#!/bin/bash
# Exercise the actual PID 1 stages with test keys, ordinary files, and fake
# mount/reboot commands. Neither real devices nor privileged operations needed.
set -euo pipefail
project=$(cd "$(dirname "$0")/.." && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
boot=$work/mnt/boot
media=$work/mnt/media
stage=$work/mnt/config/firmware-staging
pending=$boot/firmware/.boot-pending
archive=$stage/test.tar.gz
mkdir -p "$work"/{bin,dev,proc,tmp,lib} "$media"/{boot,firmware} "$stage"
touch "$work"/dev/{vda2,sr0}
echo COYOTE_INSTALLER > "$media/coyote.marker"
echo first-boot > "$work/boot_id"

# Limit the test PATH to the tools available in the two initramfs images.
# Use the actual cached Alpine BusyBox when available.
busybox=${BUSYBOX:-$project/.cache/busybox}
for cmd in sh cat cp grep mkdir mv rm sha256sum tar touch wc gzip; do
    if [[ -x $busybox ]]; then
        ln -s "$busybox" "$work/bin/$cmd"
    else
        ln -s "$(command -v "$cmd")" "$work/bin/$cmd"
    fi
done
ln -s "$(command -v openssl)" "$work/bin/openssl"
openssl genpkey -algorithm Ed25519 -out "$work/key"
openssl pkey -in "$work/key" -pubout -out "$work/pub"
fixture() {
    sed -e "s|/etc/coyote/keys/firmware-signing.pub|$work/pub|g" \
        -e "s|/bin/verify-|$work/bin/verify-|g" \
        -e "s|/lib/firmware.sh|$work/lib/firmware.sh|g" \
        -e "s|/proc/sys/kernel/random/boot_id|$work/boot_id|g" \
        -e "s|/proc/cmdline|$work/cmdline|g" \
        -e "s|/dev/|$work/dev/|g" -e "s|/mnt/|$work/mnt/|g" \
        -e "s|/tmp/firmware-reboot-required|$work/tmp/firmware-reboot-required|g" \
        -e 's/\[ -b /[ -f /g' "$project/$1" > "$work/$2"
}
fixture initramfs/lib/firmware.sh lib/firmware.sh
fixture initramfs/bin/verify-artifact bin/verify-artifact
fixture initramfs/bin/verify-signature bin/verify-signature
chmod +x "$work"/bin/verify-*
fixture initramfs/init.d/03-check-firmware.sh boot
fixture initramfs/init.d/05-mount-firmware.sh mount-root
fixture initramfs-installer/init.d/03-find-installer.sh installer
fixture initramfs/recovery/rollback-firmware.sh rollback
cat > "$work/runner" <<'RUNNER'
log() { echo "$*"; }
error() { echo "$*" >&2; }
warn() { echo "$*" >&2; }
mount() { echo "mount $*"; }
umount() { echo "umount $*"; }
sync() { :; }
reboot() { echo REBOOT; return 1; }
cp() {
    if [ "$2" = "$FAIL_AT" ]; then return 1; fi
    command cp "$@"
}
mv() {
    if [ "$3" = "$BREAK_AT" ]; then exit 83; fi
    if [ "$3" = "$FAIL_AT" ]; then FAIL_AT=''; return 1; fi
    command mv "$@"
}
BOOT_MEDIA=$work/dev/vda1
NEWROOT=$work/newroot
# shellcheck source=/dev/null
. "$work/$1" || exit 1
echo "ROOT=$FIRMWARE_PATH"
RUNNER

fail() { echo "FAIL: $*" >&2; cat "$work/log" >&2; exit 1; }
run_stage() {
    local expected=$1 script=${2:-boot} result=0
    echo "${3:-}" > "$work/cmdline"
    env PATH="$work/bin" work="$work" FAIL_AT="${FAIL_AT:-}" BREAK_AT="${BREAK_AT:-}" \
        "$work/bin/sh" "$work/runner" "$script" > "$work/log" 2>&1 <<< y || result=$?
    [[ $result == "$expected" ]] || fail "$script returned $result, expected $expected"
}
logged() { grep -Fq "$1" "$work/log" || fail "expected $1"; }
absent() { if grep -Fq "$1" "$work/log"; then fail "unexpected $1"; fi; }
rebooted() { logged REBOOT; absent ROOT=; logged "mount -o remount,ro $boot"; }
sign() {
    sha256sum "$1" > "$1.sha256"
    openssl pkeyutl -sign -rawin -inkey "$work/key" -in "$1" -out "$1.sig"
}
for release in old current new; do
    mkdir "$work/$release"
    for part in vmlinuz initramfs.img firmware.squashfs; do
        echo "$release $part" > "$work/$release/$part"
        sign "$work/$release/$part"
    done
done

# Packaging must fail before publishing incompatible or incomplete images.
mkdir -p "$work/build" "$work"/{rootfs,initramfs}/etc/coyote/keys
cp "$project/build/check-signing.sh" "$work/build/"
for tree in rootfs initramfs; do
    cp "$work/pub" "$work/$tree/etc/coyote/keys/firmware-signing.pub"
done
check_build() {
    COYOTE_SIGNING_KEY="$work/key" "$work/build/check-signing.sh" "$work/new/vmlinuz"
}
check_build
mv "$work/new/vmlinuz.sig" "$work/signature"
if check_build 2>/dev/null; then fail "accepted unsigned build"; fi
mv "$work/signature" "$work/new/vmlinuz.sig"
openssl genpkey -algorithm Ed25519 -out "$work/wrong"
openssl pkey -in "$work/wrong" -pubout -out "$work/rootfs/etc/coyote/keys/firmware-signing.pub"
if check_build 2>/dev/null; then fail "accepted inconsistent trust keys"; fi

# Assert all three images and all six sidecars have the expected provenance.
slot() {
    local op=$1 release=$2 dir=$3 suffix=${4:-} name=${5:-current} ext
    for ext in '' .sha256 .sig; do
        "$op" "$work/$release/vmlinuz$ext" "$dir/boot/vmlinuz$suffix$ext"
        "$op" "$work/$release/initramfs.img$ext" "$dir/boot/initramfs.gz$suffix$ext"
        "$op" "$work/$release/firmware.squashfs$ext" "$dir/firmware/$name.squashfs$ext"
    done
}
reset_disk() {
    rm -rf "$boot" "$stage" "$work/tmp/firmware-reboot-required"
    mkdir -p "$boot"/{boot,firmware} "$stage"
    slot cp current "$boot"
}
stage_update() {
    tar -czf "$archive" -C "$work/${1:-new}" vmlinuz{,.sha256,.sig} \
        initramfs.img{,.sha256,.sig} firmware.squashfs{,.sha256,.sig}
    sign "$archive"
    touch "$stage/.apply"
}

# Installer must verify all four artifacts before even trying to mount root.
slot cp current "$media"
for ext in '' .sha256 .sig; do
    cp "$work/new/initramfs.img$ext" "$media/boot/initramfs-system.gz$ext"
done
run_stage 0 installer
logged 'mount -t squashfs'
for target in firmware/current.squashfs.sig boot/vmlinuz.sha256 boot/initramfs.gz.sig boot/initramfs-system.gz.sha256; do
    mv "$media/$target" "$work/missing"
    run_stage 1 installer
    absent 'mount -t squashfs'
    mv "$work/missing" "$media/$target"
done
cp "$work/new/vmlinuz.sig" "$media/firmware/current.squashfs.sig"
run_stage 1 installer
absent 'mount -t squashfs'

reset_disk
run_stage 0
logged "ROOT=$boot/firmware/current.squashfs"
for part in boot/vmlinuz.sig boot/initramfs.gz.sha256 firmware/current.squashfs.sig; do
    mv "$boot/$part" "$work/missing"
    run_stage 1 boot nosigcheck
    absent REBOOT
    mv "$work/missing" "$boot/$part"
done
# Detached .new files and partial or ambiguous archives must never activate.
cp "$work/new/firmware.squashfs" "$boot/firmware/new.squashfs"
run_stage 0
absent REBOOT
stage_update
for ext in .sha256 .sig; do
    mv "$archive$ext" "$work/missing"
    run_stage 0
    absent REBOOT
    mv "$work/missing" "$archive$ext"
done
cp "$work/new/vmlinuz.sig" "$archive.sig"
run_stage 0
absent REBOOT
sign "$archive"
cp "$work/current/vmlinuz.sha256" "$archive.sha256"
run_stage 0
absent REBOOT
sign "$archive"
cp "$archive" "$stage/extra.tar.gz"
run_stage 0
absent REBOOT
rm "$stage/extra.tar.gz"
tar -czf "$archive" -C "$work/new" vmlinuz{,.sha256,.sig} \
    initramfs.img{,.sha256,.sig} firmware.squashfs{,.sha256}
sign "$archive"
run_stage 0
absent REBOOT
cp -r "$work/new" "$work/bad"
cp "$work/current/vmlinuz.sig" "$work/bad/vmlinuz.sig"
stage_update bad
run_stage 0
absent REBOOT
cp "$work/new/vmlinuz.sig" "$work/bad/vmlinuz.sig"
cp "$work/current/initramfs.img.sha256" "$work/bad/initramfs.img.sha256"
stage_update bad
run_stage 0
absent REBOOT
slot cmp current "$boot"
[[ ! -e $pending ]]

# Activation must force a reboot. A previous entry cannot consume an update,
# select current on failure, or accidentally confirm the trial.
stage_update
slot cp old "$boot" .prev previous
run_stage 0 boot 'quiet firmware=previous console=tty0'
logged "ROOT=$boot/firmware/previous.squashfs"
absent 'mount -t ext4'
[[ -f $stage/.apply ]]
run_stage 1
rebooted
slot cmp new "$boot"
slot cmp current "$boot" .prev previous
[[ $(cat "$pending") == ready && ! -e $stage/.apply ]]
run_stage 0 boot firmware=previous
[[ $(cat "$pending") == ready ]]
run_stage 0
logged "ROOT=$boot/firmware/current.squashfs"
[[ $(cat "$pending") == first-boot ]]
rm "$pending" # successful runtime checkpoint
run_stage 0
absent REBOOT
rm "$boot/boot/vmlinuz.prev.sig"
run_stage 1 boot firmware=previous
run_stage 1 rollback
absent REBOOT
slot cmp new "$boot"

# An unconfirmed trial rolls back in full before any root mount.
reset_disk
stage_update
run_stage 1
rebooted
run_stage 0
echo second-boot > "$work/boot_id"
run_stage 1
rebooted
slot cmp current "$boot"
[[ ! -e $pending ]]
run_stage 0
absent REBOOT

# A failed snapshot (e.g. disk full) changes neither slot nor the request.
reset_disk
slot cp old "$boot" .prev previous
stage_update
FAIL_AT=$boot/firmware/.snapshot/vmlinuz run_stage 0
absent REBOOT
slot cmp current "$boot"
slot cmp old "$boot" .prev previous
[[ -e $stage/.apply && -e $archive && ! -e $pending ]]

# Fail a rename once, then simulate a power cut during each journal phase.
for destination in boot/vmlinuz.prev.sha256 firmware/current.squashfs.sig boot/vmlinuz; do
    reset_disk
    stage_update
    FAIL_AT="$boot/$destination" run_stage 1
    rebooted
    slot cmp current "$boot"
    slot cmp current "$boot" .prev previous
    [[ ! -e $pending ]]
done
reset_disk
stage_update
BREAK_AT=$boot/boot/initramfs.gz.prev run_stage 83
[[ $(cat "$pending") == saving ]]
run_stage 1 boot firmware=previous
run_stage 0
slot cmp current "$boot"
slot cmp current "$boot" .prev previous
[[ ! -e $pending ]]
stage_update
BREAK_AT=$boot/boot/vmlinuz run_stage 83
[[ $(cat "$pending") == activating ]]
run_stage 1
rebooted
slot cmp current "$boot"
slot cmp current "$boot" .prev previous

# Manual rollback swaps both verified sets. Even a failed reboot cannot
# continue into the mount stage with the wrong release.
reset_disk
slot cp old "$boot" .prev previous
run_stage 1 rollback
rebooted
slot cmp old "$boot"
slot cmp current "$boot" .prev previous
run_stage 1 mount-root
absent 'mount -t squashfs'
reset_disk
slot cp old "$boot" .prev backup
rm "$boot/firmware/current.squashfs.sha256"
BREAK_AT=$boot/boot/vmlinuz run_stage 83
[[ $(cat "$pending") == restoring-backup ]]
run_stage 1
rebooted
slot cmp old "$boot"
echo "Firmware boot and installer tests passed"
