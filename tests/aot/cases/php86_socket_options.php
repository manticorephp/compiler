<?php
$options = ['so_keepalive' => true, 'tcp_keepidle' => 33, 'tcp_keepintvl' => 7, 'tcp_keepcnt' => 3, 'so_linger' => 5];
$idle = PHP_OS_FAMILY === 'Darwin' ? 16 : 4;
$intvl = PHP_OS_FAMILY === 'Darwin' ? 257 : 5;
$cnt = PHP_OS_FAMILY === 'Darwin' ? 258 : 6;

function show(string $name, $stream, int $idle, int $intvl, int $cnt): void
{
    $s = socket_import_stream($stream);
    echo $name,
        " reuse=", var_export(socket_get_option($s, SOL_SOCKET, SO_REUSEADDR) !== 0, true),
        " keepalive=", var_export(socket_get_option($s, SOL_SOCKET, SO_KEEPALIVE) !== 0, true),
        " linger=", socket_get_option($s, SOL_SOCKET, SO_LINGER)['l_onoff'] !== 0 ? 'on' : 'off',
        " idle=", socket_get_option($s, 6, $idle),
        " intvl=", socket_get_option($s, 6, $intvl),
        " cnt=", socket_get_option($s, 6, $cnt), "\n";
}

$ctx = stream_context_create(['socket' => $options + ['so_reuseaddr' => false, 'so_rcvbuf' => 30000, 'so_sndbuf' => 40000]]);
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
$cli = stream_socket_client('tcp://' . stream_socket_get_name($srv, false), $errno, $errstr, 1, STREAM_CLIENT_CONNECT, $ctx);
$acc = stream_socket_accept($srv);
show('server', $srv, $idle, $intvl, $cnt);
show('client', $cli, $idle, $intvl, $cnt);
$s = socket_import_stream($srv);
// Linux doubles the buffer sizes it is given.
var_dump(socket_get_option($s, SOL_SOCKET, SO_RCVBUF) >= 30000 && socket_get_option($s, SOL_SOCKET, SO_RCVBUF) <= 60000);
var_dump(socket_get_option($s, SOL_SOCKET, SO_SNDBUF) >= 40000 && socket_get_option($s, SOL_SOCKET, SO_SNDBUF) <= 80000);
var_dump(stream_context_get_options($ctx));

$plain = stream_socket_server('tcp://127.0.0.1:0');
var_dump(socket_get_option(socket_import_stream($plain), SOL_SOCKET, SO_REUSEADDR) !== 0);
var_dump(stream_socket_get_crypto_status($plain), stream_socket_get_crypto_status($cli));
var_dump(STREAM_CRYPTO_STATUS_NONE, STREAM_CRYPTO_STATUS_WANT_READ, STREAM_CRYPTO_STATUS_WANT_WRITE);
