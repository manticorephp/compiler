<?php
function show(mixed $v): string {
    if ($v === null) return "null";
    if (is_bool($v)) return $v ? "true" : "false";
    if (is_string($v)) return "'" . $v . "'";
    if (is_int($v)) return "int(" . $v . ")";
    if (is_array($v)) return "array";
    return "float(" . $v . ")";
}
function dump(mixed $m): string {
    $s = "{";
    foreach ([0, 1, 2, 5] as $i) { $s .= show($m[$i] ?? "-") . " "; }
    foreach (["a", "k"] as $k) { $s .= $k . "=" . show($m[$k] ?? "-") . " "; }
    return $s . "} ";
}
function ri(mixed $m, int $i): mixed { return $m[$i]; }
function rs(mixed $m, string $k): mixed { return $m[$k]; }
function rc(mixed $m, mixed $k): mixed { return $m[$k]; }
function rd(mixed $m, int $i): mixed { return $m[$i] ?? "dflt"; }
function has(mixed $m, mixed $k): bool { return isset($m[$k]); }
$ints = [10, 20, 30]; $strs = ["a" => "x", "b" => "y"]; $floats = [1.5, 2.5]; $bools = [true, false]; $nested = [[1, 2], [3]];
echo show(ri($ints, 1)), show(ri($ints, 2)), show(rs($strs, "b")), show(ri($floats, 0)), show(ri($bools, 1)), show(ri($nested, 0)), "\n";
$mixed = [1, "two", 3.5, null, [5], true];
for ($i = 0; $i < 6; $i++) { echo show(ri($mixed, $i)), " "; }
echo "\n";
echo show(rd($ints, 1)), show(rd($ints, 9)), show(rd($mixed, 3)), show(rd(5, 0)), show(rd("abc", 1)), show(rd("abc", 7)), "\n";
echo show(has($ints, 1)), show(has($ints, 7)), show(has($mixed, 3)), show(has($mixed, 0)), show(has($strs, "a")), show(has(null, 0)), show(has("abc", 1)), "\n";
echo show(rc($strs, "a")), show(rc($ints, "1")), show(rc($ints, true)), "\n";
function w1(mixed $m): mixed { $m[0] = 5; return $m; }
function w2(mixed $m): mixed { $m["a"] = "x"; $m[] = 1; return $m; }
function w3(mixed $m): mixed { $m[1] = "s"; $m[1] = "t"; $m[5] = [1]; return $m; }
echo dump(w1([9, 9])), dump(w1(null)), dump(w1([])), dump(w1(false)), "\n";
echo dump(w2(["k" => 1])), dump(w2([1, 2])), dump(w2(null)), "\n";
echo dump(w3(["a", "b"])), dump(w3([1, 2, 3])), dump(w3([1.5])), "\n";
function cow(mixed $a): void { $b = $a; $b[0] = "changed"; echo dump($a), dump($b), "\n"; }
cow([1, 2]); cow(["x", "y"]); cow([[1], [2]]);
function wErr(mixed $m): string { try { $m[0] = 1; return dump($m); } catch (Throwable $e) { return get_class($e) . ": " . $e->getMessage(); } }
echo wErr(5), "|", wErr(true), "\n";
