#!/bin/bash
# Refuse release media which the installed verifier would reject.
set -eo pipefail
build=$(cd "$(dirname "$0")" && pwd)
if [ -f "$build/.local-config" ]; then
    # shellcheck source=/dev/null
    . "$build/.local-config"
fi
if [ -z "$COYOTE_SIGNING_KEY" ] || [ ! -r "$COYOTE_SIGNING_KEY" ]; then
    echo "Set COYOTE_SIGNING_KEY to a readable Ed25519 private key in build/.local-config." >&2
    exit 1
fi
public=$(openssl pkey -in "$COYOTE_SIGNING_KEY" -pubout)
for tree in initramfs rootfs; do
    key="$build/../$tree/etc/coyote/keys/firmware-signing.pub"
    if [ "$(openssl pkey -pubin -in "$key" -pubout)" != "$public" ]; then
        echo "Signing key does not match $key" >&2
        exit 1
    fi
done
if ! openssl pkey -pubin -in "$key" -text_pub -noout | grep -qi ED25519; then
    echo "Firmware signing requires an Ed25519 key" >&2
    exit 1
fi
for artifact in "$@"; do
    if [ ! -s "$artifact.sha256" ] || [ "$(cut -d ' ' -f1 < "$artifact.sha256")" != "$(sha256sum "$artifact" | cut -d ' ' -f1)" ]; then
        echo "Missing or invalid checksum for $artifact" >&2
        exit 1
    fi
    openssl pkeyutl -verify -pubin -inkey "$key" -rawin -in "$artifact" -sigfile "$artifact.sig" >/dev/null || {
        echo "Missing or invalid signature for $artifact" >&2
        exit 1
    }
done
