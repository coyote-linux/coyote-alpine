#!/bin/sh
set -eu
umask 077
cd /etc/swanctl
auth=$1
cert=
if [ "$auth" = psk ]; then
    # Distinct identities issued by a disposable CA, confined to this lab.
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 1 \
        -subj /CN=Lab-CA -addext basicConstraints=critical,CA:TRUE -keyout /tmp/ca.key -out /tmp/lab.pem
    for suffix in 1 2; do
        addr=198.51.100.$suffix
        openssl req -CA /tmp/lab.pem -CAkey /tmp/ca.key -newkey ec -pkeyopt ec_paramgen_curve:P-256 \
            -nodes -days 1 -subj "/CN=$addr" -addext "subjectAltName=IP:$addr" \
            -addext basicConstraints=critical,CA:FALSE -keyout "/tmp/$suffix.key" -out "/tmp/$suffix.pem"
    done
else
    swanctl --terminate --ike lab --timeout 5
    mv /tmp/lab.pem x509ca/lab.pem
    mv /tmp/2.key private/remote.pem
    mv /tmp/2.pem x509/remote.pem
    cert='certs = remote.pem'
fi
cat >/etc/swanctl/swanctl.conf <<CONF
connections {
    lab {
        version = 2
        encap = yes
        local_addrs = 198.51.100.2
        remote_addrs = 198.51.100.1
        local {
            auth = $auth
            id = 198.51.100.2
            $cert
        }
        remote {
            auth = $auth
            id = 198.51.100.1
        }
        children {
            lab {
                local_ts = 198.51.100.3/32
                remote_ts = 192.0.2.1/32
            }
        }
    }
}
CONF
if [ "$auth" = psk ]; then
    cat >>/etc/swanctl/swanctl.conf <<CONF
secrets {
    ike-lab {
        secret = $(cat /tmp/secret)
    }
}
CONF
fi
swanctl --load-all --clear --noprompt
