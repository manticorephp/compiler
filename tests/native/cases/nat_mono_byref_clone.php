<?php
// A by-ref argument to a Monomorphize clone keeps the representation the clone was specialized for (a later
// inference run widened the caller's local to cell elements while the call stayed bound to the raw clone).
/** @param mixed[] $arr */
function myuasort(array &$arr, callable $cmp): bool
{
    $pairs = [];
    foreach ($arr as $k => $v) { $pairs[] = ["k" => $k, "v" => $v]; }
    usort($pairs, fn($a, $b) => $cmp($a["v"], $b["v"]));
    $new = [];
    foreach ($pairs as $p) { $new[$p["k"]] = $p["v"]; }
    $arr = $new;
    return true;
}
$s = ['b' => 'img12', 'a' => 'IMG10', 'c' => 'img1'];
myuasort($s, fn(string $x, string $y): int => strcmp($x, $y));
var_dump($s);
