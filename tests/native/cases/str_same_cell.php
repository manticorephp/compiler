<?php
// `===` / `!==` of strings: two strings, a nullable string against a literal, a cell (mixed) against a string, a reference
function pick(int $i): ?string { return $i % 3 === 0 ? null : ($i % 3 === 1 ? "ab" : "cd"); }
function mixedOf(int $i): mixed { return [1, "ab", 1.5, null, "abc", true][$i % 6]; }
$hits = 0;
for ($i = 0; $i < 12; $i++) {
    $s = pick($i);
    if ($s === "ab") { $hits++; }
    if ($s !== "cd") { $hits += 10; }
    $m = mixedOf($i);
    if ($m === "ab") { $hits += 100; }
    if ("abc" !== $m) { $hits += 1000; }
    $t = str_repeat("a", $i % 2) . "b";
    if ($t === "ab") { $hits += 10000; }
}
$x = "ab";
$r = &$x;
$y = $r;
var_dump($hits, $y === "ab", $r === "ab", $r === str_repeat("a", 1) . "b", $x !== "ab");
$arr = ["k" => "v", "n" => null, "i" => 1];
foreach ($arr as $k => $v) { var_dump($v === "v", $v !== "1"); }
final class Boom { public static ?string $on = null; }
function onIs(string $s): bool { return Boom::$on === $s || Boom::$on === 'lit'; }
var_dump(Boom::$on === 'DA0', Boom::$on !== '', onIs(''));
Boom::$on = 'lit';
var_dump(Boom::$on === 'lit', onIs('x'));
