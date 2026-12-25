#!/usr/bin/env bash
# Alpine 3.23 ships uacme 1.7.6. It aborts HTTP-01 when an authorization
# also offers a tokenless dns-persist-01 challenge before it.
set -euo pipefail
root=$1
cache=$2
apk="$cache/apk.static"
work=$(mktemp -d "$cache/uacme.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT

# SHA-512 from Alpine community/uacme 1.8.1-r0.
version=1.8.1
archive="uacme-upstream-$version.tar.gz"
sha512=811771a613ff502439c8227a22d099108c131430c768205db4d7edc9b266822058896830033f3a56206395eb6958904988a8aeef4e6bb9c4452783d3e002666b
if [[ -f $cache/$archive ]]; then
    cp "$cache/$archive" "$work/$archive"
else
    curl --fail --silent --show-error --location --proto '=https' --retry 3 \
        -o "$work/$archive" "https://github.com/ndilieto/uacme/archive/upstream/$version.tar.gz"
fi
printf '%s  %s\n' "$sha512" "$archive" | (cd "$work" && sha512sum -c -)
mkdir "$work/src"
tar -xzf "$work/$archive" -C "$work/src" --strip-components=1
mv "$work/$archive" "$cache/$archive"

# Use this image's Alpine repositories for headers and musl. The compiler
# and the optional ALPN proxy never go into the firmware.
tools="$work/tools"
mkdir -p "$tools"/{dev,proc,src,tmp,etc/apk}
cp "$root/etc/apk/repositories" "$tools/etc/apk/"
"$apk" --root "$tools" --keys-dir "$root/etc/apk/keys" \
    --usermode --initdb --no-cache --no-scripts add \
    busybox gcc musl-dev fortify-headers binutils make pkgconf curl-dev openssl-dev
ln -s busybox "$tools/bin/sh"
bwrap --unshare-all --die-with-parent --clearenv --setenv PATH /usr/bin:/bin \
    --setenv HOME /tmp --ro-bind "$tools" / --dev /dev --proc /proc --tmpfs /tmp \
    --bind "$work/src" /src --chdir /src -- /bin/sh -ec '
    /bin/busybox --install -s /tmp
    export PATH=/usr/bin:/bin:/tmp
    export CFLAGS="-Os -fstack-protector-strong -fstack-clash-protection -D_FORTIFY_SOURCE=2 -Wformat -Werror=format-security"
    export LDFLAGS="-Wl,-z,relro,-z,now"
    ./configure --quiet --disable-docs --disable-maintainer-mode --without-ualpn --with-openssl --prefix=/usr
    make uacme
    strip --strip-unneeded uacme
'
install -m 0755 "$work/src/uacme" "$root/usr/bin/uacme"
