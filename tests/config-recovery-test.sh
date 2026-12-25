#!/usr/bin/env bash
# Run the recovery menu in a private fixture. Mount, vi and reboot are simulated.
set -euo pipefail
root=$(cd "$(dirname "$0")"/.. && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp"/{config,bin,recovery,boot}
cp "$root/rootfs/opt/coyote/defaults/system.json" "$tmp/recovery/defaults.json"
printf 'COYOTE_BOOT\n' > "$tmp/boot/coyote.marker"
printf '{"system":{"hostname":"old"}}\n' > "$tmp/config/system.json"
cp "$tmp/config/system.json" "$tmp/original"
export PATH="$tmp/bin:$PATH" BOOT_MEDIA=/dev/nvme0n1p1 BOOT_MEDIA_TYPE=disk
export LOG="$tmp/operations"
if [ -x "$root/.cache/busybox" ]; then
    ln -s "$root/.cache/busybox" "$tmp/bin/busybox"
else
    command -v busybox >/dev/null || { echo "Build initramfs or install BusyBox to run this test"; exit 1; }
fi
for script in edit-config recovery-menu; do
    # shellcheck disable=SC2016  # Replace the literal block device test in the fixture.
    sed -e "s|/mnt/config|$tmp/config|g" -e "s|/mnt/boot|$tmp/boot|g" \
        -e "s|/recovery/|$tmp/recovery/|g" -e 's/\[ -b "$partition" \]/[ "$partition" = \/dev\/nvme0n1p2 ]/' \
        "$root/initramfs/recovery/$script.sh" > "$tmp/recovery/$script.sh"
    chmod 700 "$tmp/recovery/$script.sh"
done

cat > "$tmp/bin/mock" <<'MOCK'
#!/bin/sh
command_name=$(basename "$0")
echo "$command_name $*" >> "$LOG"
case "$command_name" in
    mountpoint) exit 1 ;;
    mount) if [ "$2" = "remount,$FAIL,nosuid,nodev,noexec" ]; then exit 1; fi ;;
    blkid) echo "$1: LABEL=\"${LABEL:-COYOTE_CFG}\" TYPE=\"ext4\"" ;;
    vi) echo '{"system":{"hostname":"new"}}' > "$1" ;;
    sync|reboot|umount|chown) ;;
    *) exit 1 ;;
esac
MOCK
chmod 700 "$tmp/bin/mock"
for cmd in mountpoint mount blkid vi sync reboot umount chown; do ln -s mock "$tmp/bin/$cmd"; done

editor=$tmp/recovery/edit-config.sh
menu=$tmp/recovery/recovery-menu.sh
candidate=$tmp/config/.recovery-candidate.json
if LABEL=unrelated "$editor" --reset >/dev/null 2>&1; then exit 1; fi
if grep -q '^mount ' "$LOG"; then exit 1; fi
if BOOT_MEDIA_TYPE=cdrom "$editor" --reset >/dev/null 2>&1; then exit 1; fi

printf 'n\n' | "$editor" >/dev/null
test ! -e "$candidate"
cmp "$tmp/original" "$tmp/config/system.json"
printf 'y\n' | "$editor" >/dev/null
cmp "$tmp/original" "$tmp/config/system.json"
grep -q '"new"' "$candidate"
test "$(stat -c %a "$candidate")" = 600
grep -q 'mount -t ext4 -o ro,nosuid,nodev,noexec /dev/nvme0n1p2' "$LOG"
grep -q 'mount -o remount,ro' "$LOG"
grep -q '^umount ' "$LOG"

mkdir "$tmp/config/ssl"
touch "$tmp/config/ssl/acme.json" "$tmp/config/ssl/server.pem"
printf '3\ny\n5\n' | FAIL=rw "$menu" > "$tmp/failed" 2>&1
cmp "$tmp/original" "$tmp/config/system.json"
grep -q 'Cannot verify reset' "$tmp/failed"
if grep -q '^reboot ' "$LOG"; then exit 1; fi
printf '3\ny\n5\n' | "$menu" > "$tmp/reset"
cmp "$tmp/recovery/defaults.json" "$tmp/config/system.json"
test "$(stat -c %a "$tmp/config/system.json")" = 640
test ! -e "$candidate"
grep -q '^reboot -f' "$LOG"
test ! -e "$tmp/config/ssl/acme.json"
test -f "$tmp/config/ssl/server.pem"
grep -q 'Factory configuration verified' "$tmp/reset"
echo 'PASS: recovery disk selection, private staging, verified reset and reboot guards'
