#!/bin/sh
# This script is sourced by PID 1. Returning from recovery resumes normal boot.
if grep -qw rescue /proc/cmdline; then
    log "Entering requested recovery menu..."
    /recovery/recovery-menu.sh || return 1
else
    log "Press 'r' within 3 seconds for recovery menu..."
    read_key=""
    if read -t 3 -n 1 read_key 2>/dev/null; then
        case "$read_key" in
            r|R) /recovery/recovery-menu.sh || return 1 ;;
        esac
    fi
fi

log "Continuing normal boot..."
