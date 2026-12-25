#!/usr/bin/env bash
# Check an existing candidate. Never bump the version, build or sign during qualification.
set -euo pipefail

fail() { printf 'Release gate failed: %s\n' "$*" >&2; exit 1; }

mode=$1
version=$2
case "$mode" in
    test-release|test-qemu|test-network|release-gate) ;;
    *) fail 'Use make test-release, test-qemu, test-network or release-gate from build/' ;;
esac
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail 'Invalid release version'
# Resolve paths before moving from build/ to the repository root.
out=$(realpath "${GATE_OUTPUT:-../output}")
key=$(realpath "${GATE_PUBLIC_KEY:-../rootfs/etc/coyote/keys/firmware-signing.pub}")
if [[ $mode == test-qemu || $mode == release-gate ]]; then
    [[ -f ${BASELINE_ISO:-} ]] || fail 'Set BASELINE_ISO to an older trusted installer ISO'
    baseline=$(realpath "$BASELINE_ISO")
fi
if [[ $mode != test-release ]]; then
    for cmd in qemu-system-x86_64 mtype mdir xorriso python3 cpio; do
        command -v "$cmd" >/dev/null || fail "Missing $cmd"
    done
    python3 -c 'import requests, urllib3'
fi
if [[ $mode == test-release || $mode == release-gate ]]; then
    phpunit=$(command -v "${PHPUNIT:-phpunit}") || fail 'Install PHPUnit 11 or set PHPUNIT to its executable'
    phpunit=$(realpath "$phpunit")
fi
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
archive=$out/coyote-update-$version.tar.gz
firmware=$out/firmware-$version.squashfs
iso=$out/coyote-installer-$version.iso
usb=$out/coyote-installer-$version.img

checksum() {
    local expected actual
    [[ -s $1 && -s $1.sha256 ]] || fail "Missing artifact or checksum for $1"
    read -r expected _ < "$1.sha256"
    actual=$(sha256sum < "$1")
    [[ $expected == "${actual%% *}" ]] || fail "Checksum mismatch for $1"
}

echo "Checking signed Coyote $version in $out"
files=()
for file in "$out/vmlinuz" "$out/initramfs.cpio.gz" "$out/initramfs-installer.cpio.gz" "$firmware" "$archive"; do
    checksum "$file"
    build/verify-firmware.sh "$file" "$key" || fail "Invalid signature for $file"
    files+=("$file" "$file.sha256" "$file.sig")
done
if [[ $mode != test-release ]]; then
    checksum "$iso"
    files+=("$iso" "$iso.sha256")
fi
if [[ $mode == test-qemu || $mode == release-gate ]]; then
    checksum "$baseline"
    [[ -s $usb && ! $iso -ef $baseline ]] || fail 'Need candidate USB image and a distinct baseline ISO'
    files+=("$usb" "$baseline" "$baseline.sha256")
fi
# Reject a concurrent rebuild, and give the operator exact artifact hashes.
sha256sum "${files[@]}" > "$work/manifest"
export ROOTFS_DIR="$work/rootfs"
unsquashfs -no-progress -d "$ROOTFS_DIR" "$firmware" > "$work/extract.log"
[[ $(<"$ROOTFS_DIR/etc/coyote/version") == "$version" ]] || fail 'Wrong packaged version'
[[ $(<"$ROOTFS_DIR/etc/coyote/build-mode") == release ]] || fail 'Development firmware'
cmp "$key" "$ROOTFS_DIR/etc/coyote/keys/firmware-signing.pub" || fail 'Different packaged trust key'
# The isolated fixtures bind source PHP into the guest. They must test the
# same code as the immutable candidate, including the actual default schema.
diff -qr --no-dereference --exclude=addons rootfs/opt/coyote "$ROOTFS_DIR/opt/coyote" ||
    fail 'Packaged application differs from source'

required() {
    local label=$1
    shift
    echo "Running $label"
    if ! "$@" >"$work/result" 2>&1; then
        cat "$work/result" >&2
        fail "$label"
    fi
    cat "$work/result"
    if grep -Ei '^[[:space:]]*(SKIP(PED)?|FAIL(ED)?)(:|[[:space:]]|$)' "$work/result" >/dev/null; then
        fail "Required check failed or skipped in $label"
    fi
}

if [[ $mode == test-release || $mode == release-gate ]]; then
    # Keep discovery for new suites, but don't silently lose coverage if a
    # required script is missing from a checkout or source distribution.
    for test in tests/{acme,api,boot-services,certificate,config-backup,config-recovery,console-status,dhcp}-test.sh \
        tests/{feature-flags,firmware-boot,firmware-runtime,haproxy,installer-safety,kernel-build}-test.sh \
        tests/{network-forwarding,network-routes,privilege-helper,syslog,vpn-activation}-test.sh \
        tests/{auth,network-console}-test.php; do
        [[ -s $test ]] || fail "Missing required test $test"
    done
    required PHPUnit "$phpunit" -c tests/phpunit.xml --colors=never --do-not-cache-result --fail-on-empty-test-suite \
        --fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-warning --display-skipped --display-warnings
    grep -Eq '^OK \([1-9][0-9]* tests?, [1-9][0-9]* assertions?\)' "$work/result" ||
        fail 'Missing successful PHPUnit summary'
    for test in tests/*-test.sh tests/*-test.php; do
        case "$test" in
            tests/firmware-runtime-test.sh) required "$test" "$test" "$archive" "$key" ;;
            tests/kernel-build-test.sh) required "$test" sh "$test" ;;
            *.php) required "$test" php "$test" ;;
            *) required "$test" "$test" ;;
        esac
    done
fi
if [[ $mode == test-network ]]; then
    python3 -Bu tests/qemu-regression.py "$out" "$version" --network-only
elif [[ $mode != test-release ]]; then
    python3 -Bu tests/qemu-regression.py "$out" "$version" "$baseline" --jobs "${QEMU_JOBS:-1}"
fi
sha256sum --check --quiet "$work/manifest" || fail 'Candidate changed while under test'
sha256sum "$firmware" "$archive"
if [[ $mode != test-release ]]; then sha256sum "$iso"; fi
if [[ $mode == test-qemu || $mode == release-gate ]]; then sha256sum "$usb"; fi
echo "PASS $mode for Coyote $version"
