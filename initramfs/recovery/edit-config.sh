#!/bin/sh
# Only touch partition 2 of the installed boot disk. Never scan other disks.
umask 077
config_dir=/mnt/config
config_file=$config_dir/system.json
pending=$config_dir/.recovery-candidate.json
mounted=no
writable=no
temporary=
edit=

fail() {
    echo "Recovery failed: $1" >&2
    exit 1
}

cleanup() {
    result=$?
    trap - EXIT HUP INT TERM
    if [ -n "$edit" ]; then rm -f "$edit" || result=1; fi
    if [ -n "$temporary" ]; then rm -f "$temporary" || result=1; fi
    if [ "$writable" = yes ]; then
        sync || result=1
        mount -o remount,ro,nosuid,nodev,noexec none "$config_dir" || result=1
    fi
    if [ "$mounted" = yes ]; then
        umount "$config_dir" || result=1
    fi
    exit "$result"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

[ "$BOOT_MEDIA_TYPE" = disk ] && [ "$(cat /mnt/boot/coyote.marker)" = COYOTE_BOOT ] ||
    fail 'Select an installed Coyote boot disk.'
case "$BOOT_MEDIA" in
    /dev/sd[a-z]1|/dev/vd[a-z]1|/dev/nvme*n*p1|/dev/mmcblk*p1)
        partition=${BOOT_MEDIA%1}2 ;;
    *) fail 'Cannot identify the configuration partition.' ;;
esac
[ -b "$partition" ] || fail 'Missing configuration partition.'
blkid "$partition" | grep -q 'LABEL="COYOTE_CFG"' ||
    fail 'Expected a COYOTE_CFG partition on this boot disk.'
mkdir -p "$config_dir" || fail 'Cannot create mount point.'
if mountpoint -q "$config_dir"; then
    fail 'Configuration mount point is already in use.'
fi
mount -t ext4 -o ro,nosuid,nodev,noexec "$partition" "$config_dir" ||
    fail 'Cannot mount the configuration partition.'
mounted=yes
[ ! -L "$config_file" ] || fail 'Invalid configuration path.'

case "${1:-}" in
    --reset)
        # Use the canonical defaults embedded in this initramfs. Keep a
        # discoverable system.json even if the reset is interrupted.
        source_file=/recovery/defaults.json
        [ -s "$source_file" ] || fail 'Factory defaults are missing.'
        destination=$config_file
        ;;
    '')
        [ -f "$config_file" ] || fail 'No saved configuration to edit.'
        edit=$(busybox mktemp /tmp/coyote-edit.XXXXXX) || fail 'Cannot create editing copy.'
        cat "$config_file" > "$edit" || fail 'Cannot read saved configuration.'
        echo 'Editing a private copy. Use :wq to save or :q! to cancel.'
        vi "$edit" || fail 'Editor exited with an error.'
        [ -s "$edit" ] || fail 'The edited configuration is empty.'
        if busybox cmp -s "$edit" "$config_file"; then
            echo 'No changes.'
            exit 0
        fi
        printf 'Stage changes for validation on boot? Login credentials will be kept. [y/N] '
        read -r confirm
        case "$confirm" in y|Y) ;; *) exit 0 ;; esac
        source_file=$edit
        destination=$pending
        ;;
    *) fail 'Invalid recovery operation.' ;;
esac

mount -o remount,rw,nosuid,nodev,noexec none "$config_dir" || fail 'Cannot make the configuration partition writable.'
writable=yes
temporary=$(busybox mktemp "$config_dir/.recovery.XXXXXX") || fail 'Cannot create staging file.'
if ! cat "$source_file" > "$temporary" || ! chmod 600 "$temporary" ||
    ! busybox cmp -s "$source_file" "$temporary" || ! sync; then
    fail 'Cannot verify staging file.'
fi
if [ "$destination" = "$config_file" ]; then
    # initramfs has no lighttpd account database. Preserve the installed
    # configuration's group. OpenRC also repairs pre-enrollment ownership.
    if [ -f "$config_file" ]; then
        group=$(busybox stat -c %g "$config_file") || fail 'Cannot read configuration group.'
        chown "0:$group" "$temporary" || fail 'Cannot set factory configuration ownership.'
        chmod 640 "$temporary" || fail 'Cannot set factory configuration permissions.'
    fi
    rm -f "$pending" || fail 'Cannot clear pending configuration edit.'
    if [ -L "$config_dir/ssl" ] || ! rm -f "$config_dir/ssl/acme.json"; then
        fail 'Cannot disable automatic certificate renewal.'
    fi
fi
mv -fT "$temporary" "$destination" || fail 'Cannot install configuration file.'
temporary=
sync || fail 'Cannot sync configuration.'
mount -o remount,ro,nosuid,nodev,noexec none "$config_dir" || fail 'Cannot restore read-only mount.'
writable=no
busybox cmp -s "$source_file" "$destination" || fail 'Configuration verification failed.'
if [ "$destination" = "$pending" ]; then
    echo 'Edit staged. Boot will validate the edit before replacing the saved configuration.'
fi
