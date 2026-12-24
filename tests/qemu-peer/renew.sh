#!/bin/sh
# A new discovery for the same MAC is insufficient evidence of renewal.
set -eu
mkdir -p /etc/udhcpc/post-renew
cat >/etc/udhcpc/post-renew/record <<'HOOK'
#!/bin/sh
echo "$ip $router $dns" >/tmp/renewed
HOOK
chmod +x /etc/udhcpc/post-renew/record
udhcpc -i eth0 -f -n -t 4 -T 1 >/tmp/dhcp.log 2>&1 &
client=$!
trap 'kill "$client" 2>/dev/null || true' EXIT
until grep -q 'lease of .* obtained' /tmp/dhcp.log; do
    kill -0 "$client" || { cat /tmp/dhcp.log; exit 1; }
    sleep 0.1
done
kill -USR1 "$client"
until test -s /tmp/renewed; do
    kill -0 "$client" || { cat /tmp/dhcp.log; exit 1; }
    sleep 0.1
done
cat /tmp/renewed
