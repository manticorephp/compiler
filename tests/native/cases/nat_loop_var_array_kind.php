<?php
/**
 * @param int[] $ints
 * @param array<int, string[]> $rows
 */
function f(array $ints, array $rows): string {
    $s = '';
    foreach ($ints as $k => $x) { $s .= $x; }
    foreach ($rows as $x => $unused) { $s .= '|' . \count($unused) . $x; }
    foreach ($rows as $unused => $x) { $s .= ':' . \implode(',', $x) . $unused; }
    return $s;
}
echo f([1, 2], [['a', 'b'], ['c']]), "\n";
$m0 = 0;
for ($i = 0; $i < 30000; $i++) {
    $r = f([1, 2], [['a', 'b' . $i], ['c']]);
    if ($i === 100) { $m0 = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grows\n";
