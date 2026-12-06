<?php
/** @return string[] */
function words(int $n): array { $o = []; for ($i = 0; $i < $n; $i++) { $o[] = 'w' . $i; } return $o; }
function find(int $n, string $want): string {
    $hit = '';
    foreach ([1, 2, 3] as $round) {
        foreach (words($n + $round) as $w) {
            if ($w === $want) { $hit = $round . ':' . $w; break 2; }
            if ($w === 'w7') { continue 2; }
        }
    }
    return $hit;
}
$m0 = 0;
for ($k = 0; $k < 20000; $k++) {
    $r = find(5, 'w6');
    if ($k === 100) { $m0 = memory_get_peak_usage(); }
}
echo $r, ' ', find(2, 'none') === '' ? 'none' : 'hit', "\n";
echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grows\n";
