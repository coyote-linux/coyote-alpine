#!/bin/sh
# Recovery menu for boot issues. This script runs as a child of PID 1.

while true; do
    echo ""
    echo "========================================"
    echo "   Coyote Linux 4 - Recovery Menu"
    echo "========================================"
    echo ""
    echo "  1) Rollback to previous firmware"
    echo "  2) Edit configuration"
    echo "  3) Reset configuration to defaults"
    echo "  4) Drop to shell"
    echo "  5) Continue normal boot"
    echo ""
    printf 'Select option [1-5]: '

    read -r choice || exit 1

    case "$choice" in
        1)
            /recovery/rollback-firmware.sh
            ;;
        2)
            /recovery/edit-config.sh || echo "Configuration edit failed. Check the configuration partition."
            ;;
        3)
            echo "This resets system settings and login credentials. Backups and stored keys remain."
            printf 'Reset to factory defaults and reboot? [y/N] '
            read -r confirm || exit 1
            if [ "$confirm" = "y" ] || [ "$confirm" = "Y" ]; then
                if /recovery/edit-config.sh --reset; then
                    echo "Factory configuration verified. Rebooting..."
                    reboot -f || echo "Reboot failed. Reboot manually."
                else
                    echo "Cannot verify reset. Check the configuration partition before rebooting."
                fi
            fi
            ;;
        4)
            echo "Entering shell. Type 'exit' to return to menu."
            /bin/sh
            ;;
        5)
            echo "Continuing boot..."
            exit 0
            ;;
        *)
            echo "Invalid option"
            ;;
    esac
done
