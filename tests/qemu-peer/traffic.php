<?php
// Report the source *seen by the receiver*, so a return route alone cannot
// make a missing masquerade pass. The listener is on an isolated VM link.
if ($argv[1] === 'serve') {
    $tcp = stream_socket_server('tcp://0.0.0.0:9080');
    $udp = stream_socket_server('udp://0.0.0.0:9080', $errno, $error, STREAM_SERVER_BIND);
    if (!$tcp || !$udp) {
        exit(1);
    }
    touch('/tmp/ready');
    while (true) {
        $read = [$tcp, $udp];
        $write = $except = null;
        if (!stream_select($read, $write, $except, null)) {
            exit(1);
        }
        foreach ($read as $server) {
            if ($server === $tcp) {
                $client = stream_socket_accept($tcp, 1, $remote);
                stream_set_timeout($client, 2);
                $data = fgets($client, 64);
                fwrite($client, explode(':', $remote)[0] . " $data");
                fclose($client);
            } else {
                $data = stream_socket_recvfrom($udp, 64, 0, $remote);
                stream_socket_sendto($udp, explode(':', $remote)[0] . " $data", 0, $remote);
            }
            file_put_contents('/tmp/received', $data, FILE_APPEND);
        }
    }
}

[, $protocol, $source, $host, $port, $nonce, $expected] = $argv;
$context = stream_context_create(['socket' => ['bindto' => "$source:0"]]);
$client = @stream_socket_client("$protocol://$host:$port", $errno, $error, 1, STREAM_CLIENT_CONNECT, $context);
if (!$client) {
    if ($expected === 'blocked' && $protocol === 'tcp' && in_array($errno, [110, 111], true)) {
        exit("blocked\n");
    }
    fwrite(STDERR, "connect error $errno $error\n");
    exit(1);
}
if ($expected === 'open' || ($expected === 'blocked' && $protocol === 'tcp')) {
    echo "open\n";
    return;
}
stream_set_timeout($client, 1);
if (fwrite($client, "$nonce\n") !== strlen($nonce) + 1) {
    fwrite(STDERR, "send failed\n");
    exit(1);
}
$result = fgets($client, 128);
if ($result === false && $expected === 'blocked' && stream_get_meta_data($client)['timed_out']) {
    exit("blocked\n");
}
if ($result !== "$expected $nonce\n") {
    fwrite(STDERR, "Unexpected response " . json_encode($result) . "\n");
    exit(1);
}
echo "ok\n";
