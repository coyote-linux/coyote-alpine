#!/bin/sh
# Check the resolved Kconfig, not just the input: renamed symbols or changed
# dependencies can silently remove appliance features during olddefconfig.
set -eu

config="${1:?Usage: check-config.sh path/to/.config}"
failed=0

require_config() {
    symbol="$1"
    values="$2"
    if ! grep -Eq "^CONFIG_${symbol}=(${values})$" "$config"; then
        echo "Error: kernel config requires CONFIG_${symbol}=${values}" >&2
        failed=1
    fi
}

# These must be usable before the firmware's module tree is mounted.
for symbol in BLK_DEV_INITRD RD_GZIP DEVTMPFS PROC_FS SYSFS TMPFS \
    MSDOS_PARTITION EFI_PARTITION BLK_DEV_SD BLK_DEV_SR SATA_AHCI BLK_DEV_NVME \
    VIRTIO_PCI VIRTIO_BLK SCSI_VIRTIO HYPERV_VMBUS HYPERV_STORAGE \
    USB_XHCI_PCI USB_STORAGE USB_UAS NLS_CODEPAGE_437 NLS_ISO8859_1 \
    BLK_DEV_LOOP EXT4_FS VFAT_FS ISO9660_FS SQUASHFS SQUASHFS_XZ OVERLAY_FS; do
    require_config "$symbol" y
done

# Alpine packages the wired NIC firmware as .zst files.
require_config FW_LOADER_COMPRESS_ZSTD y

# The same kernel must support all selectable networking/VPN features.
for symbol in VIRTIO_NET VMXNET3 HYPERV_NET E1000 E1000E IGB IGC IXGBE I40E ICE \
    R8169 USB_RTL8152 TIGON3 BNX2 AQTION MLX4_EN MLX5_CORE_EN BE2NET ENA_ETHERNET \
    INET IPV6 IP_ADVANCED_ROUTER IP_MULTIPLE_TABLES IP_ROUTE_MULTIPATH IPV6_MULTIPLE_TABLES \
    NETFILTER NETFILTER_ADVANCED NF_CONNTRACK NF_NAT \
    NF_TABLES NF_TABLES_INET NF_TABLES_IPV4 NF_TABLES_IPV6 \
    NFT_CT NFT_LOG NFT_LIMIT NFT_MASQ NFT_REDIR NFT_NAT NFT_REJECT_INET \
    BRIDGE VLAN_8021Q TUN WIREGUARD XFRM_USER INET_ESP INET6_ESP \
    PPP PPPOE NET_SCH_HTB NET_SCH_SFQ NET_SCH_FQ_CODEL NET_CLS_FW NET_CLS_U32 NET_ACT_MIRRED; do
    require_config "$symbol" 'y|m'
done

exit "$failed"
