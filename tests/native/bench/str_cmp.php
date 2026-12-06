<?php
mt_srand(7);
$a = [];
for ($i = 0; $i < 200000; $i++) { $a[] = md5((string)mt_rand()); }
$t = hrtime(true); $b = $a; sort($b, SORT_STRING); printf("sort %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $b = $a; usort($b, 'strcmp'); printf("usort %d ms\n", (hrtime(true) - $t) / 1e6);
$t = hrtime(true); $s = 0; for ($i = 0; $i < 5000000; $i++) { $s += strcmp($a[$i % 1000], $a[($i + 1) % 1000]); } printf("strcmp5M %d ms %d\n", (hrtime(true) - $t) / 1e6, $s);
