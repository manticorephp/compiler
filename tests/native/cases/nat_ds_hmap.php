<?php
// Manticore\Ds\Map / Set natively: the __mc_hmap_* tables compiled from their PHP twins.
use Manticore\Ds\Map;
use Manticore\Ds\Set;
$m = new Map();
$m[1] = 'int'; $m['1'] = 'str'; $m['x'] = 'ex';
$o = new stdClass;
$m[$o] = 'obj';
echo count($m), "\n";
foreach ($m as $k => $v) { echo gettype($k), ' ', $v, "\n"; }
unset($m['x']);
for ($i = 0; $i < 40; $i++) { $m["k$i"] = $i; unset($m["k$i"]); }
echo count($m), ' ', $m[$o], ' ', isset($m['x']) ? 'y' : 'n', "\n";
$s = new Set();
foreach ([3, 1, 3, 2, 1] as $v) { $s->add($v); }
echo count($s), ' ', implode(',', $s->toArray()), "\n";
