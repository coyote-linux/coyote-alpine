#!/bin/sh

set -eu

ROOT_DIR="$(cd "$(dirname "$0")" && pwd)"

# Kernel version: single source of truth, shared with the Makefile and the
# build/ scripts. Override with an argument or KERNEL_VERSION in the env.
# shellcheck source=/dev/null
. "${ROOT_DIR}/../build/kernel-version.conf"
KERNEL_VERSION="${1:-${KERNEL_VERSION:-$DEFAULT_KERNEL_VERSION}}"

ARCH="${ARCH:-x86_64}"
JOBS="${JOBS:-$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)}"

KERNEL_TARBALL="${ROOT_DIR}/linux-${KERNEL_VERSION}.tar.xz"
KERNEL_SRC_DIR="${ROOT_DIR}/linux-${KERNEL_VERSION}"
CONFIG_FILE="${ROOT_DIR}/configs/coyote-x86_64.defconfig"
OUTPUT_MODULES="${ROOT_DIR}/output/modules"
ARCHIVE_DIR="${ROOT_DIR}/output"
KERNEL_ARCHIVE="${ARCHIVE_DIR}/kernel-${KERNEL_VERSION}.tar.gz"
MODULES_ARCHIVE="${ARCHIVE_DIR}/modules-${KERNEL_VERSION}.tar.gz"
FORCE_REBUILD="${FORCE_REBUILD:-0}"

if [ ! -f "$CONFIG_FILE" ]; then
    echo "Error: config file not found: $CONFIG_FILE" >&2
    exit 1
fi

if [ "$FORCE_REBUILD" != "1" ] && [ -f "$KERNEL_ARCHIVE" ] && [ -f "$MODULES_ARCHIVE" ] &&
    [ "$KERNEL_ARCHIVE" -nt "$CONFIG_FILE" ] && [ "$MODULES_ARCHIVE" -nt "$CONFIG_FILE" ] &&
    [ "$KERNEL_ARCHIVE" -nt "$0" ] && [ "$MODULES_ARCHIVE" -nt "$0" ] &&
    [ "$KERNEL_ARCHIVE" -nt "${ROOT_DIR}/check-config.sh" ] &&
    [ "$MODULES_ARCHIVE" -nt "${ROOT_DIR}/check-config.sh" ]; then
    echo "Kernel archives already exist:"
    echo "  $KERNEL_ARCHIVE"
    echo "  $MODULES_ARCHIVE"
    exit 0
fi

if [ ! -d "$KERNEL_SRC_DIR" ]; then
    if [ ! -f "$KERNEL_TARBALL" ]; then
        major="${KERNEL_VERSION%%.*}"
        case "$major" in
            7) series="v7.x" ;;
            6) series="v6.x" ;;
            5) series="v5.x" ;;
            4) series="v4.x" ;;
            *)
                echo "Error: unsupported kernel major version: $KERNEL_VERSION" >&2
                exit 1
                ;;
        esac

        url="https://cdn.kernel.org/pub/linux/kernel/${series}/linux-${KERNEL_VERSION}.tar.xz"
        echo "Downloading $url"
        # Never cache an HTTP error page or an interrupted download as a tarball.
        curl --fail --location --retry 3 -o "${KERNEL_TARBALL}.part" "$url"
        mv "${KERNEL_TARBALL}.part" "$KERNEL_TARBALL"
    fi

    echo "Extracting ${KERNEL_TARBALL}"
    tar -xf "$KERNEL_TARBALL" -C "$ROOT_DIR"
fi

echo "Copying kernel config"
cp "$CONFIG_FILE" "${KERNEL_SRC_DIR}/.config"

echo "Adapting kernel config for ${KERNEL_VERSION}"
make -C "$KERNEL_SRC_DIR" ARCH="$ARCH" olddefconfig
sh "${ROOT_DIR}/check-config.sh" "${KERNEL_SRC_DIR}/.config"

echo "Building kernel ${KERNEL_VERSION}"
make -C "$KERNEL_SRC_DIR" ARCH="$ARCH" -j"$JOBS" bzImage modules

echo "Installing modules"
rm -rf "$OUTPUT_MODULES"
make -C "$KERNEL_SRC_DIR" ARCH="$ARCH" -j"$JOBS" modules_install INSTALL_MOD_PATH="$OUTPUT_MODULES"

mkdir -p "$ARCHIVE_DIR"
echo "Archiving kernel image"
tar -C "${KERNEL_SRC_DIR}/arch/x86/boot" -czf "$KERNEL_ARCHIVE" bzImage

echo "Archiving kernel modules"
tar -C "$OUTPUT_MODULES" -czf "$MODULES_ARCHIVE" lib/modules

echo "Done"
echo "Kernel image: ${KERNEL_SRC_DIR}/arch/x86/boot/bzImage"
echo "Modules: ${OUTPUT_MODULES}/lib/modules"
echo "Kernel archive: ${KERNEL_ARCHIVE}"
echo "Modules archive: ${MODULES_ARCHIVE}"
