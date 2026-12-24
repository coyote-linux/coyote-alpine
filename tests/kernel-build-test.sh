#!/bin/sh
# Host-only regression tests; no download, kernel compilation, or root required.
set -eu

project="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/coyote-kernel-test.XXXXXX")"
trap 'rm -rf "$work"' EXIT HUP INT TERM
config="${project}/kernel/configs/coyote-x86_64.defconfig"
checker="${project}/kernel/check-config.sh"

sh "$checker" "$config"
for symbol in SQUASHFS OVERLAY_FS FW_LOADER_COMPRESS_ZSTD VIRTIO_NET MLX5_CORE_EN \
    NF_TABLES NF_TABLES_IPV4 WIREGUARD VLAN_8021Q NET_SCH_SFQ NET_CLS_FW; do
    sed "s/^CONFIG_${symbol}=.*/# CONFIG_${symbol} is not set/" "$config" > "$work/invalid.config"
    if sh "$checker" "$work/invalid.config" > "$work/check.log" 2>&1; then
        echo "FAIL: accepted missing CONFIG_${symbol}" >&2
        exit 1
    fi
    grep -q "CONFIG_${symbol}" "$work/check.log"
done

# Early storage and filesystems must be built in, while nftables may be modular.
for symbol in SQUASHFS USB_UAS HYPERV_STORAGE VIRTIO_BLK NLS_CODEPAGE_437; do
    sed "s/^CONFIG_${symbol}=y/CONFIG_${symbol}=m/" "$config" > "$work/invalid.config"
    if sh "$checker" "$work/invalid.config" > "$work/check.log" 2>&1; then
        echo "FAIL: accepted modular CONFIG_${symbol}" >&2
        exit 1
    fi
    grep -q "CONFIG_${symbol}" "$work/check.log"
done
sed 's/^CONFIG_NF_TABLES=m/CONFIG_NF_TABLES=y/' "$config" > "$work/builtin.config"
sh "$checker" "$work/builtin.config"

mkdir -p "$work/kernel/configs" "$work/build" "$work/bin"
cp "${project}/build/kernel-version.conf" "$work/build/"

# Exercise the real rootfs and update checks without fetching packages or
# creating a SquashFS. The mock lists only the module tree in the fixture.
export CONFIG_KERNEL_TYPE=custom
cp "${project}/build/Makefile" "$work/build/"
mkdir -p "$work/output/rootfs/lib/modules"
touch "$work/output/vmlinuz" "$work/output/initramfs.cpio.gz"
printf '#!/bin/sh\nexit 0\n' > "$work/build/mkupdate.sh"
cat > "$work/bin/unsquashfs" <<'MOCK'
#!/bin/sh
cat "$2"
MOCK
chmod +x "$work/build/mkupdate.sh" "$work/bin/unsquashfs"
firmware="$work/output/firmware-test.squashfs"
for pair in 9.1:9.1.0 9.1.2:9.1.2; do
    source_version="${pair%:*}"
    release="${pair#*:}"
    echo "custom:$source_version" > "$work/output/.kernel-version"
    cp "$work/output/.kernel-version" "$work/output/rootfs/.stamp"
    mkdir "$work/output/rootfs/lib/modules/$release"
    echo "squashfs-root/lib/modules/$release" > "$firmware"
    PATH="$work/bin:$PATH" make -s -C "$work/build" -o kernel KERNEL_VERSION="$source_version" \
        rootfs-ready update-archive
    echo "squashfs-root/lib/modules/$release.old" > "$firmware"
    if PATH="$work/bin:$PATH" make -s -C "$work/build" KERNEL_VERSION="$source_version" \
        update-archive > "$work/update.log" 2>&1; then
        echo 'FAIL: accepted stale firmware modules' >&2
        exit 1
    fi
    grep -Fq "lacks current modules for $release" "$work/update.log"
done

cp "${project}/kernel/build-kernel.sh" "$work/kernel/"
cp "$checker" "$work/kernel/"
cp "$config" "$work/kernel/configs/"
# shellcheck source=/dev/null
. "$work/build/kernel-version.conf"
version="$DEFAULT_KERNEL_VERSION"
mkdir -p "$work/kernel/linux-${version}/arch/x86/boot"
export TEST_MAKE_LOG="$work/make.log"
export TEST_CURL_LOG="$work/curl.log"

cat > "$work/bin/make" <<'MOCK'
#!/bin/sh
set -eu
echo "$*" >> "$TEST_MAKE_LOG"
src=""
install=""
previous=""
for arg do
    if [ "$previous" = '-C' ]; then src="$arg"; fi
    case "$arg" in INSTALL_MOD_PATH=*) install="${arg#*=}" ;; esac
    previous="$arg"
done
case " $* " in
    *' bzImage '*) echo kernel > "$src/arch/x86/boot/bzImage" ;;
    *' modules_install '*) mkdir -p "$install/lib/modules/test" ;;
esac
MOCK
cat > "$work/bin/curl" <<'MOCK'
#!/bin/sh
echo "$*" >> "$TEST_CURL_LOG"
exit 22
MOCK
chmod +x "$work/bin/make" "$work/bin/curl"
PATH="$work/bin:$PATH"
export PATH

# Do not inherit a developer's one-off version or forced rebuild override.
unset KERNEL_VERSION
export FORCE_REBUILD=0 JOBS=2
sh "$work/kernel/build-kernel.sh" > "$work/build.log" 2>&1
grep -q -- '-j2 bzImage modules' "$TEST_MAKE_LOG"
tar -tzf "$work/kernel/output/kernel-${version}.tar.gz" | grep -qx bzImage
tar -tzf "$work/kernel/output/modules-${version}.tar.gz" | grep -qx lib/modules/test/

calls="$(wc -l < "$TEST_MAKE_LOG")"
sh "$work/kernel/build-kernel.sh" > "$work/build.log" 2>&1
test "$(wc -l < "$TEST_MAKE_LOG")" -eq "$calls"

# Config changes must not reuse same-version archives.
touch -t 200001010000 "$work/kernel/output/kernel-${version}.tar.gz" \
    "$work/kernel/output/modules-${version}.tar.gz"
sh "$work/kernel/build-kernel.sh" > "$work/build.log" 2>&1
test "$(wc -l < "$TEST_MAKE_LOG")" -gt "$calls"

# Validation happens after olddefconfig and before compilation/packaging.
calls="$(wc -l < "$TEST_MAKE_LOG")"
sed 's/^CONFIG_NF_TABLES=.*/# CONFIG_NF_TABLES is not set/' "$config" \
    > "$work/kernel/configs/coyote-x86_64.defconfig"
if FORCE_REBUILD=1 sh "$work/kernel/build-kernel.sh" > "$work/build.log" 2>&1; then
    echo 'FAIL: compiled a config without nftables' >&2
    exit 1
fi
test "$(wc -l < "$TEST_MAKE_LOG")" -eq "$((calls + 1))"
grep -q 'requires CONFIG_NF_TABLES=' "$work/build.log"
cp "$config" "$work/kernel/configs/"

# Explicit arguments take precedence over the environment, then the default.
for suffix in env arg; do
    mkdir -p "$work/kernel/linux-${version}-${suffix}/arch/x86/boot"
done
KERNEL_VERSION="${version}-env" sh "$work/kernel/build-kernel.sh" > "$work/build.log" 2>&1
test -f "$work/kernel/output/kernel-${version}-env.tar.gz"
KERNEL_VERSION="${version}-env" sh "$work/kernel/build-kernel.sh" "${version}-arg" \
    > "$work/build.log" 2>&1
test -f "$work/kernel/output/kernel-${version}-arg.tar.gz"

# An HTTP failure must fail the build without creating a cached tarball.
if sh "$work/kernel/build-kernel.sh" "${version}-missing" > "$work/build.log" 2>&1; then
    echo 'FAIL: accepted failed kernel download' >&2
    exit 1
fi
test ! -f "$work/kernel/linux-${version}-missing.tar.xz"
grep -q -- '--fail --location --retry 3' "$TEST_CURL_LOG"

echo 'Kernel build regression tests passed'
