<?php
// A dynamic call passing an element of a borrowed by-value parameter, while some callable target takes it by
// reference, must not release the caller's array (ArrayObject::uasort after a by-name mention of uasort).
function byref(&$x): void { $x[] = 'z'; }
function pick(mixed $cmp, mixed $a): mixed { return $cmp($a["v"]); }
$rows = [['k' => 'b', 'v' => 'img12'], ['k' => 'a', 'v' => 'IMG10']];
foreach ($rows as $r) { echo pick('strlen', $r), "\n"; }
var_dump($rows);
function show(string $label, iterable $x): void
{
    $parts = [];
    foreach ($x as $k => $v) { $parts[] = $k . '=' . $v; }
    echo $label, ': ', implode(' ', $parts), "\n";
}
$o = new ArrayObject(['b' => 'img12', 'a' => 'IMG10', 'c' => 'img1']);
var_dump($o->uasort(fn(string $x, string $y): int => strlen($x) <=> strlen($y) ?: strcmp($x, $y)));
show('uasort', $o);
echo strlen('byref'), "\n";
