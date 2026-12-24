#!/bin/sh
#
# 01-mount-basics.sh - Mount basic filesystems
#

log "Mounting basic filesystems..."

# Mount proc
mount -t proc none /proc

# Mount sysfs
mount -t sysfs none /sys

# Mount devtmpfs
mount -t devtmpfs none /dev

# Create device directories
mkdir -p /dev/pts /dev/shm
# Bash process substitution in wg-quick opens /dev/fd/N after switch_root.
ln -snf /proc/self/fd /dev/fd || return 1

# Mount devpts
mount -t devpts none /dev/pts

# Mount tmpfs for /tmp
mount -t tmpfs -o mode=1777 none /tmp

log "Basic filesystems mounted"
