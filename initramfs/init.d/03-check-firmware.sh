#!/bin/sh
# Sourced by PID 1. Only return success with a verified root matching the
# bootloader entry that loaded this kernel and initramfs.
[ -r /lib/firmware.sh ] || return 1
# shellcheck source=/dev/null
. /lib/firmware.sh

FW_STAGING=/mnt/config/firmware-staging

fw_reboot() {
    log "Boot files changed. Rebooting before mounting firmware..."
    reboot -f
    error "Reboot failed. Refusing to mount firmware under the running kernel."
    return 1
}

fw_recover_boot() {
    local previous
    previous=$(fw_previous)
    warn "Restoring the last verified firmware, kernel and initramfs"
    fw_writable fw_restore "$previous" || return 1
    fw_reboot
}

# Extract only the nine members produced by mkupdate.sh. Authenticate their
# original checksums and signatures, never a checksum derived after copying.
fw_stage_update() {
    local archive="$1"
    if ! rm -rf "$FW_CANDIDATE" || ! mkdir "$FW_CANDIDATE" ||
        ! tar -xkzomf "$archive" -C "$FW_CANDIDATE" \
            vmlinuz vmlinuz.sha256 vmlinuz.sig \
            initramfs.img initramfs.img.sha256 initramfs.img.sig \
            firmware.squashfs firmware.squashfs.sha256 firmware.squashfs.sig ||
        ! fw_verify candidate; then
        rm -rf "$FW_CANDIDATE"
        error "Invalid or incomplete firmware update. Keeping the current release."
        return 2
    fi

    # Reserve and verify the complete rollback copy before consuming the
    # request. Even the older previous slot survives insufficient free space.
    if ! fw_copy current snapshot; then
        rm -rf "$FW_CANDIDATE" "$FW_SNAPSHOT"
        error "Cannot preserve current release. Update deferred."
        return 2
    fi

    # Consume the request durably before any slot changes. Otherwise an
    # interrupted or unconfirmed upgrade could reapply itself after rollback.
    mount -o remount,rw /mnt/config || return 1
    if ! rm -f "$FW_STAGING/.apply" || ! sync; then
        mount -o remount,ro /mnt/config
        return 1
    fi
    rm -f "$archive" "$archive.sha256" "$archive.sig" ||
        warn "Cannot remove consumed firmware archive"
    mount -o remount,ro /mnt/config || return 1
    fw_activate_prepared ready
}

# Return 0 after a slot change (must reboot), 2 if nothing was applied, or
# 1 for a write error (fail closed and let the next boot recover the journal).
fw_apply_request() {
    [ ! -L "$FW_STAGING" ] && [ -f "$FW_STAGING/.apply" ] &&
        [ ! -L "$FW_STAGING/.apply" ] || return 2
    set -- "$FW_STAGING"/*.tar.gz
    if [ "$#" != 1 ] || ! /bin/verify-artifact "$1"; then
        error "Expected one verified firmware archive. Keeping the current release."
        return 2
    fi
    fw_writable fw_stage_update "$1"
}

fw_check_update() {
    local result=0 config_part
    # Use partition 2 of the same installed disk only, including NVMe p1/p2.
    case "$BOOT_MEDIA" in
        /dev/sd[a-z]1|/dev/vd[a-z]1|/dev/nvme*n*p1|/dev/mmcblk*p1)
            config_part=${BOOT_MEDIA%1}2 ;;
        *) return 0 ;;
    esac
    [ -b "$config_part" ] || return 0
    if ! mount -t ext4 -o ro,nosuid,nodev,noexec "$config_part" /mnt/config; then
        warn "Cannot check for firmware updates on $config_part"
        return 0
    fi
    fw_apply_request || result=$?
    umount /mnt/config || return 1
    case "$result" in
        0) fw_reboot ;;
        2) return 0 ;;
        *) error "Firmware update failed. Check boot media before retrying."
           return 1 ;;
    esac
}

fw_select_boot() {
    local state='' slot=current boot_id
    if [ -e "$FW_PENDING" ]; then
        state=$(cat "$FW_PENDING") || return 1
        [ -n "$state" ] || return 1
    fi

    if grep -Eq '(^|[[:space:]])firmware=previous([[:space:]]|$)' /proc/cmdline; then
        # Syslinux loaded vmlinuz.prev and initramfs.gz.prev. Do not apply
        # updates, confirm a trial or fall through to current in this mode.
        if [ "$state" = saving ]; then
            error "Previous release is incomplete. Boot the current entry to repair it."
            return 1
        fi
        slot=$(fw_previous)
        fw_verify "$slot" || return 1
    else
        # Only grep's "no match" means current. An unreadable command line
        # leaves us unable to identify the kernel that Syslinux loaded.
        [ "$?" = 1 ] || return 1
        case "$state" in
            saving)
                # Rotation was interrupted before any current file changed.
                fw_verify current && fw_writable fw_repair_previous || return 1 ;;
            ready)
                # Permit exactly one attempt. OpenRC may remove the checkpoint
                # only after a successful startup in this very same boot.
                if ! fw_verify current; then
                    fw_recover_boot
                    return 1
                fi
                fw_verify previous || return 1
                boot_id=$(cat /proc/sys/kernel/random/boot_id) || return 1
                [ -n "$boot_id" ] && fw_writable fw_state "$boot_id" || return 1
                log "Starting firmware trial boot" ;;
            '')
                if ! fw_verify current; then
                    fw_recover_boot
                    return 1
                fi
                fw_check_update || return 1 ;;
            *)
                # Interrupted activation/restoration, stale boot ID, or unknown state.
                warn "Interrupted activation or unconfirmed boot"
                fw_recover_boot
                return 1 ;;
        esac
    fi
    FIRMWARE_PATH=$(fw_path "$slot" firmware.squashfs) || return 1
    export FIRMWARE_PATH
    log "Firmware image: $FIRMWARE_PATH"
}

log "Checking firmware image..."
FIRMWARE_PATH=''
fw_select_boot || return 1
