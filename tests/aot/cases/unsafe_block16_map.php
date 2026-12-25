<?php
// strrev, base64_encode and base64_decode over the 16-byte reverse / lookup ops: every length 0..80, every byte value,
// a byte that is no alphabet char at every position.
$bytes = '';
for ($i = 0; $i < 256; $i++) {
    $bytes .= chr($i * 37 & 255);
}
$all = '';
for ($n = 0; $n <= 80; $n++) {
    $s = substr($bytes, $n, $n);
    $e = base64_encode($s);
    $all .= bin2hex(strrev($s)) . ' ' . $e . ' ' . bin2hex(base64_decode($e)) . ' ' . bin2hex(base64_decode($e, true)) . "\n";
    if (base64_decode($e) !== $s || strrev(strrev($s)) !== $s) {
        echo "round trip $n\n";
    }
    if ($n % 20 === 0) {
        echo $n, ' ', md5($all), "\n";
    }
}
echo strrev('0123456789abcdefg'), ' ', base64_encode('0123456789abcdefg'), ' ', base64_decode('MDEyMzQ1Njc4OWFiY2RlZmc='), "\n";
$e = rtrim(base64_encode($bytes), '=');
echo md5(base64_decode($e)), ' ', md5(strrev($bytes)), ' ', md5(base64_encode($bytes . $bytes)), "\n";
$all = '';
foreach (['*', '=', "\n", "\0", "\x80", "\xc1", "\xff", '@', '[', '`', '{', '-', '_'] as $bad) {
    foreach ([40, 64, 79, 80, 130] as $len) {
        for ($at = 0; $at < $len; $at++) {
            $d = substr_replace(substr($e, 0, $len - 1), $bad, $at, 0);
            $r = base64_decode($d, true);
            $all .= bin2hex(base64_decode($d)) . ($r === false ? 'false' : bin2hex($r));
        }
    }
}
echo md5($all), "\n";
// strict length and pad rules
$all = '';
for ($len = 60; $len < 84; $len++) {
    foreach (['', '=', '==', '===', '====', "=\n", "\n=", '=A', '= =', ' '] as $end) {
        $r = base64_decode(substr($e, 0, $len) . $end, true);
        $all .= $r === false ? '-' : strlen($r) . ',';
    }
}
echo $all, "\n";
$long = base64_encode(str_repeat($bytes, 20));
$before = 0;
for ($i = 0; $i < 50000; $i++) {
    $d = base64_decode($long);
    $r = strrev($long);
    $b = base64_decode('*' . $e);
    $n = strlen($d) + strlen($r) + strlen($b);
    if ($i === 1000) { $before = memory_get_peak_usage(); }
}
echo $n, ' ', memory_get_peak_usage() - $before < 8 * 1024 * 1024 ? 'flat' : 'leak', "\n";
