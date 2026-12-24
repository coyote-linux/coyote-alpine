#!/usr/bin/env bash
# Alpine 3.23's lighttpd 1.4.85-r0 only recognizes OpenSSL 3.5.0 as LTS.
# Leave other package revisions to Alpine and check their startup in the gate.
set -euo pipefail

root=$1
cache=$2
apk="$cache/apk.static"
package=$("$apk" --root "$root" info -ve lighttpd)
[[ $package == lighttpd-1.4.85-r0 ]] || exit 0
ssl=$("$apk" --root "$root" info -ve libssl3)
[[ $ssl == libssl3-3.5.* ]] || exit 0

echo "Rebuilding mod_openssl for $package and $ssl"
dir=$(dirname "$0")
work=$(mktemp -d "$cache/lighttpd.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT

# SHA-512 from Alpine's main/lighttpd APKBUILD (aports 657f07f7206a).
archive=lighttpd-1.4.85.tar.xz
sha512=b5fb0039d0f3a54eda55229f762868db4a5941532448036a83a12de3065f6fcbe04f57f8be030a25ad6a82cabc014474449ebb01f0a23d08c23bb729737783a9
if [[ -f $cache/$archive ]]; then
    cp "$cache/$archive" "$work/$archive"
else
    curl --fail --silent --show-error --location --proto '=https' --retry 3 \
        -o "$work/$archive" "https://download.lighttpd.net/lighttpd/releases-1.4.x/$archive"
fi
printf '%s  %s\n' "$sha512" "$archive" | (cd "$work" && sha512sum -c -)
mkdir "$work/src"
tar -xJf "$work/$archive" -C "$work/src" --strip-components=1
mv "$work/$archive" "$cache/$archive"
patch --batch --fuzz=0 -d "$work/src" -p1 < "$dir/openssl-3.5.patch"

# Compile only the plugin with Alpine's musl toolchain and the same OpenSSL
# headers as the image. Keep all build dependencies outside the firmware.
tools="$work/tools"
mkdir -p "$tools"/{dev,proc,src,tmp,etc/apk}
cp "$root/etc/apk/repositories" "$tools/etc/apk/"
"$apk" --root "$tools" --keys-dir "$root/etc/apk/keys" \
    --usermode --initdb --no-cache --no-scripts add \
    busybox gcc musl-dev fortify-headers binutils meson pkgconf pcre2-dev zlib-dev \
    "openssl-dev=${ssl#libssl3-}"
ln -s busybox "$tools/bin/sh"

bwrap --unshare-all --die-with-parent --clearenv --setenv PATH /usr/bin:/bin \
    --setenv HOME /tmp --ro-bind "$tools" / --dev /dev --proc /proc --tmpfs /tmp \
    --bind "$work/src" /src --chdir /src -- /bin/sh -ec '
    export CFLAGS="-Os -fstack-protector-strong -fstack-clash-protection -D_FORTIFY_SOURCE=2 -Wformat -Werror=format-security"
    export LDFLAGS="-Wl,-z,relro,-z,now"
    meson setup --buildtype=minsize --prefix=/usr --wrap-mode=nodownload \
        -Db_lto=true -Dwith_openssl=true out
    ninja -C out src/mod_openssl.so
    strip --strip-unneeded out/src/mod_openssl.so
'
install -m 0755 "$work/src/out/src/mod_openssl.so" "$root/usr/lib/lighttpd/mod_openssl.so"
