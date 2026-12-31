<?php
// @native
// A nested write that throws half way leaves every level it separated owned once.
function t(int $n): string {
    $a = json_decode('{"m":{"k":5},"j":"sss"}', true);
    $b = $a;
    try { $a['m']['k']['x'] = 1; } catch (Error $e) { }
    $fill = [];
    for ($i = 0; $i < 8; $i++) { $fill[] = ['f' => $n, 'g' => $i]; }
    $a['z'] = $n;
    $c = $b;
    $c['w'] = 1;
    unset($b);
    for ($i = 0; $i < 8; $i++) { $fill[] = ['h' => $n, 'i' => $i]; }
    return json_encode($a) . json_encode($c);
}
$want = [];
for ($n = 0; $n < 2000; $n++) { $s = t($n); if ($n % 500 === 0) { echo $s, "\n"; } }
