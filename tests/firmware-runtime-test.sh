#!/usr/bin/env bash
# Exercise production PHP with a disposable signing key, config and boot tree.
set -euo pipefail

cd "$(dirname "$0")/.."
root=$PWD
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work"/{stage,release,boot/boot,boot/firmware}
openssl genpkey -algorithm Ed25519 -out "$work/key"
openssl pkey -in "$work/key" -pubout -out "$work/public"
openssl genpkey -algorithm Ed25519 -out "$work/untrusted"

sign() {
    sha256sum "$1" > "$1.sha256"
    openssl pkeyutl -sign -rawin -in "$1" -inkey "${2:-$work/key}" -out "$1.sig"
}

printf 'test kernel' > "$work/release/vmlinuz"
printf 'test initramfs' > "$work/release/initramfs.img"
dd if=/dev/urandom of="$work/release/firmware.squashfs" bs=1M count=11 status=none
files=()
for name in vmlinuz initramfs.img firmware.squashfs; do
    sign "$work/release/$name"
    files+=("$name" "$name.sha256" "$name.sig")
done

pack() {
    local name=$1
    shift
    tar -C "$work/release" -czf "$work/$name.tar.gz" "$@"
    sign "$work/$name.tar.gz"
}

pack signed "${files[@]}"
pack duplicate "${files[@]}" vmlinuz
pack incomplete "${files[@]:0:8}"
ln -s vmlinuz "$work/release/link"
pack link "${files[@]}" link
sign "$work/release/vmlinuz" "$work/untrusted"
pack wrong-key "${files[@]}"
sign "$work/release/vmlinuz"
printf '%064d\n' 0 > "$work/release/vmlinuz.sha256"
pack bad-hash "${files[@]}"
sign "$work/release/vmlinuz"
cp "$work/signed.tar.gz" "$work/untrusted.tar.gz"
sign "$work/untrusted.tar.gz" "$work/untrusted"
truncate -s 129M "$work/large.tar.gz"
for ext in .sig .sha256; do
    cp "$work/signed.tar.gz$ext" "$work/large.tar.gz$ext"
done

export FIRMWARE_TEST_DIR=$work
php tests/firmware-runtime.php
cli=rootfs/opt/coyote/bin/firmware-update
if "$cli" rollback > "$work/rollback" 2>&1; then exit 1; fi
grep -q "Previous Version" "$work/rollback"
if "$cli" verify invalid 2>/dev/null || "$cli" apply 2>/dev/null ||
   "$cli" upload "$work/release/firmware.squashfs" 2>/dev/null; then
    echo "Unsafe CLI operation unexpectedly succeeded" >&2
    exit 1
fi

# Real multipart parsing, including the CSRF field. An optional larger signed
# release can be passed as the first argument (with adjacent sidecars).
cgi=${PHP_CGI:-php-cgi}
if ! command -v "$cgi" >/dev/null; then
    echo "SKIP multipart upload: php-cgi is unavailable"
    exit 0
fi
archive=${1:-$work/signed.tar.gz}
export FIRMWARE_TEST_KEY=${2:-$work/public}
boundary="firmware-test-$$"
multipart_file() {
    printf -- '--%s\r\nContent-Disposition: form-data; name="%s"; filename="%s"\r\n' "$boundary" "$1" "${2##*/}"
    printf 'Content-Type: application/octet-stream\r\n\r\n'
    cat "$2"
    printf '\r\n'
}
{
    printf -- '--%s\r\nContent-Disposition: form-data; name="_csrf_token"\r\n\r\ncsrf-test\r\n' "$boundary"
    multipart_file firmware_file "$archive"
    multipart_file firmware_checksum "$archive.sha256"
    multipart_file firmware_signature "$archive.sig"
    printf -- '--%s--\r\n' "$boundary"
} > "$work/body"
PHP_INI_SCAN_DIR="$root/rootfs/etc/php83/conf.d" \
    REDIRECT_STATUS=1 REQUEST_METHOD=POST SCRIPT_FILENAME="$root/tests/firmware-runtime.php" \
    CONTENT_TYPE="multipart/form-data; boundary=$boundary" CONTENT_LENGTH="$(wc -c < "$work/body")" \
    "$cgi" < "$work/body" | tee "$work/result"
grep -q '^PASS multipart upload' "$work/result"
