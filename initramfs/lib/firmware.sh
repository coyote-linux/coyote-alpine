#!/bin/sh
# Shared by early boot and the standalone recovery menu. The bootloader reads
# fixed FAT filenames. Never move a live kernel or initramfs out of the way:
# prepare complete sets on that same filesystem and rename over each file.
FW_BOOT=/mnt/boot
FW_DIR=$FW_BOOT/firmware
FW_PENDING=$FW_DIR/.boot-pending
FW_CANDIDATE=$FW_DIR/.candidate
FW_SNAPSHOT=$FW_DIR/.snapshot

fw_path() {
    case "$1/$2" in
        current/firmware.squashfs)  echo "$FW_DIR/current.squashfs" ;;
        previous/firmware.squashfs) echo "$FW_DIR/previous.squashfs" ;;
        backup/firmware.squashfs)   echo "$FW_DIR/backup.squashfs" ;;
        current/vmlinuz)            echo "$FW_BOOT/boot/vmlinuz" ;;
        current/initramfs.img)      echo "$FW_BOOT/boot/initramfs.gz" ;;
        previous/vmlinuz|backup/vmlinuz) echo "$FW_BOOT/boot/vmlinuz.prev" ;;
        previous/initramfs.img|backup/initramfs.img) echo "$FW_BOOT/boot/initramfs.gz.prev" ;;
        candidate/*) echo "$FW_CANDIDATE/$2" ;;
        snapshot/*)  echo "$FW_SNAPSHOT/$2" ;;
        *) return 1 ;;
    esac
}

fw_verify() {
    local image file
    for image in vmlinuz initramfs.img firmware.squashfs; do
        file=$(fw_path "$1" "$image") || return 1
        /bin/verify-artifact "$file" || return 1
    done
}

fw_previous() {
    # Legacy archive updates used backup.squashfs alongside the .prev pair.
    # A lone backup root can never substitute for a complete signed set.
    if [ ! -e "$FW_DIR/previous.squashfs" ] && [ -f "$FW_DIR/backup.squashfs" ] &&
        { [ ! -e "$FW_PENDING" ] || [ "$(cat "$FW_PENDING")" = restoring-backup ]; }; then
        echo backup
    else
        echo previous
    fi
}

fw_writable() {
    local result=0
    mount -o remount,rw "$FW_BOOT" || return 1
    "$@" || result=$?
    sync || result=1
    mount -o remount,ro "$FW_BOOT" || return 1
    return "$result"
}

# A durable marker distinguishes a partial previous set (saving, current still
# intact) from a partial current set (activating, previous already verified).
# Sync the data *before* publishing each transition, including confirmation.
fw_state() {
    if [ -n "$1" ]; then
        printf '%s\n' "$1" > "$FW_PENDING.tmp" && sync &&
            mv -fT "$FW_PENDING.tmp" "$FW_PENDING" && sync
    else
        sync && rm -f "$FW_PENDING" && sync
    fi
}

fw_transfer() {
    local action="$1" source="$2" target="$3" image suffix from to
    # Write metadata first and replace the bootloader's two inputs last.
    for suffix in .sha256 .sig ''; do
        for image in firmware.squashfs initramfs.img vmlinuz; do
            from=$(fw_path "$source" "$image") || return 1
            to=$(fw_path "$target" "$image") || return 1
            case "$action" in
                copy) cp "$from$suffix" "$to$suffix" || return 1 ;;
                move) mv -fT "$from$suffix" "$to$suffix" || return 1 ;;
                *) return 1 ;;
            esac
        done
    done
    fw_verify "$target"
}

fw_copy() {
    local dir
    case "$2" in
        candidate) dir=$FW_CANDIDATE ;;
        snapshot) dir=$FW_SNAPSHOT ;;
        *) return 1 ;;
    esac
    rm -rf "$dir" && mkdir "$dir" && fw_transfer copy "$1" "$2"
}

# After a power cut while publishing the snapshot, current is still intact.
fw_repair_previous() {
    rm -rf "$FW_CANDIDATE" && fw_copy current snapshot &&
        fw_transfer move snapshot previous && fw_state ''
}

# Keep the known-good previous set until the entire restoration is verified.
# A second interruption while restoring simply repeats this operation.
fw_restore() {
    local source="$1"
    fw_verify "$source" && fw_copy "$source" candidate &&
        fw_state "restoring-$source" && fw_transfer move candidate current &&
        fw_state ''
}

# The installer and recovery menu supply a verified current and candidate.
fw_activate() {
    fw_copy current snapshot && fw_activate_prepared "$1"
}

# Caller has verified both snapshot and candidate. Never proceed to squashfs
# after this point, even on a partial write or if reboot unexpectedly returns.
fw_activate_prepared() {
    fw_state saving || return 1
    if ! fw_transfer move snapshot previous; then
        echo "Could not save previous release, repairing from current" >&2
        fw_repair_previous
        return $?
    fi
    fw_state activating || return 1
    if ! fw_transfer move candidate current; then
        echo "Firmware activation failed, restoring previous release" >&2
        fw_restore previous
        return $?
    fi
    fw_state "$1"
}
