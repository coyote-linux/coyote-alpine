<?php
// A fresh collector for each transport on the private WAN link.
$protocol = $argv[1];
$tcp = $protocol === 'tcp';
$server = stream_socket_server("$protocol://198.51.100.2:5514", $errno, $error,
    STREAM_SERVER_BIND | ($tcp ? STREAM_SERVER_LISTEN : 0));
if (!$server) {
    exit(1);
}
touch("/tmp/$protocol-ready");
while (true) {
    $stream = $tcp ? stream_socket_accept($server, -1) : $server;
    while (($line = $tcp ? fgets($stream) : stream_socket_recvfrom($stream, 8192)) !== false) {
        file_put_contents("/tmp/$protocol-log", $line, FILE_APPEND);
    }
}
