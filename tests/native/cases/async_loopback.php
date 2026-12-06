<?php
// @nbe-openssl
// Async TCP loopback (superset: expected by hand): a server task accepts on 127.0.0.1:<ephemeral>, a client task
// connects, both park on the reactor (kqueue / epoll) until the line and the reply arrive.
use function Async\async;
use function Async\spawn;

$out = async(function (): string {
    $srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($srv === false) { return "server failed: $errstr"; }
    $name = stream_socket_get_name($srv, false);
    $server = spawn(function () use ($srv): string {
        $conn = stream_socket_accept($srv, 5);
        if ($conn === false) { return 'accept failed'; }
        $got = '';
        while (!str_contains($got, "\n")) {
            $chunk = fread($conn, 1024);
            if ($chunk === '' || $chunk === false) { break; }
            $got .= $chunk;
        }
        fwrite($conn, strtoupper($got));
        fclose($conn);
        return 'served ' . strlen($got);
    });
    $client = spawn(function () use ($name): string {
        $c = stream_socket_client('tcp://' . $name, $e, $es, 5);
        if ($c === false) { return "connect failed: $es"; }
        fwrite($c, "hello loopback\n");
        $reply = '';
        while (!feof($c)) {
            $chunk = fread($c, 1024);
            if ($chunk === '' || $chunk === false) { break; }
            $reply .= $chunk;
        }
        fclose($c);
        return trim($reply);
    });
    $r = $client->await() . ' / ' . $server->await();
    fclose($srv);
    return $r;
});
echo $out, "\n";
