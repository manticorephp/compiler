<?php
// unset($a[$k]) gives the removed element back: string / array values, string / int keys,
// packed lists, nested bases and unset inside foreach all keep peak memory flat.
function strKey(int $n): void { for ($i = 0; $i < $n; $i++) { $a = ['k' => str_repeat('x', 1000) . $i]; unset($a['k']); } }
function intKey(int $n): void { for ($i = 0; $i < $n; $i++) { $a = [5 => str_repeat('x', 1000) . $i, 9 => 'y']; unset($a[5]); } }
function packed(int $n): void { for ($i = 0; $i < $n; $i++) { $a = [str_repeat('x', 1000) . $i, 'b', 'c']; unset($a[0]); } }
function nested(int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $a = [[str_repeat('x', 1000) . $i, 'q'], ['z']];
        unset($a[0]);
        $b = ['o' => ['p' => str_repeat('y', 1000) . $i, 'r' => 'r']];
        unset($b['o']['p']);
    }
}
function inForeach(int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $a = ['a' => str_repeat('x', 500) . $i, 'b' => str_repeat('y', 500), 'c' => 'z'];
        foreach ($a as $k => $v) { unset($a[$k]); }
    }
}
function run(int $m, int $n): void
{
    if ($m === 0) { strKey($n); } elseif ($m === 1) { intKey($n); } elseif ($m === 2) { packed($n); }
    elseif ($m === 3) { nested($n); } else { inForeach($n); }
}
foreach (['strKey', 'intKey', 'packed', 'nested', 'foreach'] as $m => $name) {
    run($m, 5000); // past NBE_CHECK's 4096-string quarantine ring, so a check build measures flat too
    $m0 = memory_get_peak_usage();
    run($m, 200000);
    echo $name, ' ', (memory_get_peak_usage() - $m0) < 1000000 ? "flat" : "grows", "\n";
}
$a = ['k' => 'v', 'n' => 'w'];
unset($a['k'], $a['zz']);
echo count($a), isset($a["k"]) ? "k" : "-", "\n";
