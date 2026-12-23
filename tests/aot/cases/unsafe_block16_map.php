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
    for ($at = 0; $at < 40; $at++) {
        $d = substr_replace(substr($e, 0, 39), $bad, $at, 0);
        $all .= bin2hex(base64_decode($d)) . json_encode(base64_decode($d, true) === false);
    }
}
echo md5($all), "\n";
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
