<?php
// strrev, addslashes, base64_encode, urlencode, rawurlencode written on Runtime\Unsafe
function inputs(): array
{
    $base = "aZ09 .\\+*?[^]\$()'\"\0\x80\xff\r\n\t&<>=%/-_~;#";
    $out = ['', str_repeat("'", 6000)];
    foreach ([1, 7, 8, 9, 15, 16, 17, 63, 64, 65, 6000] as $n) {
        $out[] = substr(str_repeat($base, intdiv($n, strlen($base)) + 1), 0, $n);
        $out[] = substr(str_repeat('abcdefgh', intdiv($n, 8) + 1), 0, $n);
    }
    $all = '';
    for ($i = 0; $i < 256; $i++) { $all .= chr($i); }
    $out[] = $all;
    return $out;
}
function p(string $s, string $copy, string $r): void
{
    echo strlen($r), ':', md5($r), "\n";
    if (md5($s) !== $copy) { echo "mutated\n"; }
    $k = [$r => 1];
    if (!isset($k[$r]) || ($r === '') !== (strlen($r) === 0)) { echo "bad string\n"; }
}
foreach (inputs() as $s) {
    $copy = md5($s);
    p($s, $copy, strrev($s));
    p($s, $copy, addslashes($s));
    p($s, $copy, base64_encode($s));
    p($s, $copy, urlencode($s));
    p($s, $copy, rawurlencode($s));
}

$s = str_repeat("a b'~", 20);
$before = 0;
for ($i = 0; $i < 100000; $i++) {
    $n = strlen(strrev($s)) + strlen(addslashes($s)) + strlen(base64_encode($s))
        + strlen(urlencode($s)) + strlen(rawurlencode($s));
    if ($i === 1000) { $before = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $before < 8 * 1024 * 1024 ? "flat" : "leak", "\n";
