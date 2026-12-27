<?php
$s = '';
for ($i = 0; $i < 3000; $i++) {
    $s .= chr(($i * 131 + 7) & 255);
}
foreach ([0, 1, 3, 4, 8, 9, 16, 17, 100, 128, 129, 240, 241, 1024, 1025, 3000] as $n) {
    echo $n, ' ', hash('xxh128', substr($s, 0, $n)), "\n";
}
echo bin2hex(hash('xxh128', 'abc', true)), "\n";
echo in_array('xxh128', hash_algos(), true) ? "listed\n" : "missing\n";
// every short and mid length, the block edges of the long path, and bytes with the high bit set
$all = '';
for ($n = 0; $n <= 600; $n++) $all .= hash('xxh128', substr($s, $n % 7, $n));
foreach ([1023, 1026, 2047, 2048, 2049, 2112, 2999] as $n) $all .= hash('xxh128', substr($s, 0, $n));
$all .= hash('xxh128', str_repeat("\xff", 500)) . hash('xxh128', str_repeat("\0", 500));
echo md5($all), "\n";
