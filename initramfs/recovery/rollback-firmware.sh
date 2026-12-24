#!/bin/sh
# Invoked as a separate process from the recovery menu.
[ -r /lib/firmware.sh ] || exit 1
# shellcheck source=/dev/null
. /lib/firmware.sh

echo "Firmware rollback"
previous=$(fw_previous)
if [ "$(cat "$FW_PENDING" 2>/dev/null)" = saving ] || ! fw_verify "$previous"; then
    echo "No complete, verified previous release is available." >&2
    exit 1
fi

printf 'Restore the previous kernel, initramfs and firmware and reboot? [y/N] '
read -r confirm
case "$confirm" in
    y|Y) ;;
    *) echo "Rollback cancelled."; exit 0 ;;
esac

# Invoked by fw_writable.
# shellcheck disable=SC2329
fw_rollback() {
    # Never replace the fallback with damaged or unconfirmed files.
    if [ -e "$FW_PENDING" ] || ! fw_verify current; then
        fw_restore "$previous"
    else
        fw_copy "$previous" candidate && fw_activate ''
    fi
}

# The menu may return to PID 1 if the reboot syscall fails. Do not let it
# mount the old selection after we have changed either slot.
touch /tmp/firmware-reboot-required || exit 1
if ! fw_writable fw_rollback; then
    echo "Rollback failed. Reboot to recover the last verified release." >&2
    exit 1
fi
echo "Rebooting with the restored release..."
reboot -f
exit 1
