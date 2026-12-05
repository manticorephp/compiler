<?php
// one-byte str_replace / substr_count / strpos / explode over lengths 0..149 (vector blocks, overlapping last block, byte tail) and 0xFF bytes
$out = [];
$seed = 7;
for ($len = 0; $len < 150; $len++) {
    $s = '';
    for ($i = 0; $i < $len; $i++) { $seed = ($seed * 1103515245 + 12345) % 2147483648; $s .= chr(($seed >> 8) % 7 === 0 ? 44 : 97 + ($seed >> 4) % 20); }
    $s2 = $s . "\xFF";
    $out[] = substr_count($s, ',') . ':' . str_replace(',', '|', $s) . ':' . implode('/', explode(',', $s)) . ':' . var_export(strpos($s, ','), true)
        . ':' . var_export(strpos($s2, "\xFF"), true) . ':' . str_replace("\xFF", "\x00", $s2) . ':' . substr_count($s2, "\xFF");
    $c = 0; $r = str_replace('a', 'b', $s, $c); $out[] = $c . $r;
}
echo crc32(implode("\n", $out)), "\n";
$big = str_repeat('x', 1000) . ',' . str_repeat('y', 300);
echo strpos($big, ','), ' ', strpos($big, 'z') === false ? 'F' : 'T', ' ', substr_count($big, 'y'), "\n";
