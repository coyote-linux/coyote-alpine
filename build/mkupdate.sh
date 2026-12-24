#!/bin/bash

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

VERSION="${1:-}"
FIRMWARE_FILE="${2:-}"
KERNEL_FILE="${3:-}"
INITRAMFS_FILE="${4:-}"
OUTPUT_DIR="${5:-${SCRIPT_DIR}/../output}"

if [ -z "$VERSION" ] || [ -z "$FIRMWARE_FILE" ] || [ -z "$KERNEL_FILE" ] || [ -z "$INITRAMFS_FILE" ]; then
    echo "Usage: $0 <version> <firmware.squashfs> <vmlinuz> <initramfs.cpio.gz> [output-dir]"
    exit 1
fi

if [ ! -f "$FIRMWARE_FILE" ]; then
    echo "Error: Firmware file not found: $FIRMWARE_FILE"
    exit 1
fi

if [ ! -f "$KERNEL_FILE" ]; then
    echo "Error: Kernel file not found: $KERNEL_FILE"
    exit 1
fi

if [ ! -f "$INITRAMFS_FILE" ]; then
    echo "Error: Initramfs file not found: $INITRAMFS_FILE"
    exit 1
fi

"$SCRIPT_DIR/check-signing.sh" "$KERNEL_FILE" "$INITRAMFS_FILE" "$FIRMWARE_FILE"
mkdir -p "$OUTPUT_DIR"

ARCHIVE_FILE="${OUTPUT_DIR}/coyote-update-${VERSION}.tar.gz"
STAGE_DIR="$(mktemp -d "${OUTPUT_DIR}/update-${VERSION}.XXXXXX")"

cleanup() {
    rm -rf "$STAGE_DIR"
}
trap cleanup EXIT

cp "$KERNEL_FILE" "${STAGE_DIR}/vmlinuz"
cp "$INITRAMFS_FILE" "${STAGE_DIR}/initramfs.img"
cp "$FIRMWARE_FILE" "${STAGE_DIR}/firmware.squashfs"

sha256sum "${STAGE_DIR}/vmlinuz" > "${STAGE_DIR}/vmlinuz.sha256"
sha256sum "${STAGE_DIR}/initramfs.img" > "${STAGE_DIR}/initramfs.img.sha256"
sha256sum "${STAGE_DIR}/firmware.squashfs" > "${STAGE_DIR}/firmware.squashfs.sha256"

for artifact in vmlinuz initramfs.img firmware.squashfs; do
    case "$artifact" in
        vmlinuz) source_file="$KERNEL_FILE" ;;
        initramfs.img) source_file="$INITRAMFS_FILE" ;;
        firmware.squashfs) source_file="$FIRMWARE_FILE" ;;
    esac
    cp "$source_file.sig" "$STAGE_DIR/$artifact.sig"
done

tar -czf "$ARCHIVE_FILE" -C "$STAGE_DIR" \
    vmlinuz initramfs.img firmware.squashfs \
    vmlinuz.sha256 initramfs.img.sha256 firmware.squashfs.sha256 \
    vmlinuz.sig initramfs.img.sig firmware.squashfs.sig
sha256sum "$ARCHIVE_FILE" > "$ARCHIVE_FILE.sha256"
"$SCRIPT_DIR/sign-firmware.sh" "$ARCHIVE_FILE" >/dev/null

echo "Signed update archive created: $ARCHIVE_FILE"
