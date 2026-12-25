<?php
// CURLOPT_SEEKFUNCTION rewinds an upload on a 307; a bad READFUNCTION / SEEKFUNCTION return throws
var_dump(CURL_SEEKFUNC_OK, CURL_SEEKFUNC_FAIL, CURL_SEEKFUNC_CANTSEEK, CURL_READFUNC_ABORT, CURLOPT_SEEKFUNCTION, CURLINFO_SIZE_DELIVERED);
$server = false;
for ($port = 49600; $port < 49680; $port++) { $server = @stream_socket_server("tcp://127.0.0.1:$port"); if ($server !== false) break; }
$pid = pcntl_fork();
if ($pid === 0) {
    while (($c = @stream_socket_accept($server, 3)) !== false) {
        $first = fgets($c); $len = 0;
        while (($l = fgets($c)) !== false && $l !== "\r\n") { if (stripos($l, 'content-length:') === 0) $len = (int) substr($l, 15); }
        for ($got = 0; $got < $len; $got += strlen($chunk)) { $chunk = fread($c, $len - $got); if ($chunk === '' || $chunk === false) break; }
        if (str_starts_with($first, 'PUT /a ')) fwrite($c, "HTTP/1.1 307 Temporary Redirect\r\nLocation: /b\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        else fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
        fclose($c);
    }
    exit(0);
}
fclose($server);
function upload(int $port, callable $read, ?callable $seek): void {
    $h = curl_init("http://127.0.0.1:$port/a");
    curl_setopt_array($h, [CURLOPT_UPLOAD => true, CURLOPT_INFILESIZE => 5, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => ['Expect:'], CURLOPT_READFUNCTION => $read, CURLOPT_TIMEOUT => 5]);
    if ($seek !== null) curl_setopt($h, CURLOPT_SEEKFUNCTION, $seek);
    try { $r = curl_exec($h); echo var_export($r, true), ' ', curl_errno($h), "\n"; }
    catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
$pos = 0;
$read = function ($h, $fh, int $n) use (&$pos): string { $s = substr('hello', $pos, $n); $pos += strlen($s); return $s; };
upload($port, $read, function ($h, int $off, int $origin) use (&$pos): int { echo "seek $off $origin\n"; $pos = $off; return CURL_SEEKFUNC_OK; });
$pos = 0; upload($port, $read, fn($h, $off, $origin) => 7);
$pos = 0; upload($port, $read, fn($h, $off, $origin) => 'x');
upload($port, fn($h, $fh, $n) => 42, null);
upload($port, fn($h, $fh, $n) => CURL_READFUNC_ABORT, null);
posix_kill($pid, 9);
pcntl_waitpid($pid, $st);
