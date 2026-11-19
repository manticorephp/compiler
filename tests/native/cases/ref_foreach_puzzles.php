<?php
// Non-scoped by-ref foreach (M6.7): each element is bound by reference as the loop reaches it and stays a reference
// after the loop (the classic puzzles), the loop sees elements appended in the body, an unset of the current element
// or an array_shift does not skip the next one.
function puzzle1(): string {
    $a = [1, 2, 3];
    foreach ($a as &$v) {}
    foreach ($a as $v) {}
    return implode(",", $a);
}
function puzzle2(): string {
    $a = [1, 2, 3];
    foreach ($a as &$v) { $v *= 2; }
    $v = 99;
    return implode(",", $a);
}
function append(): string {
    $a = [1, 2];
    foreach ($a as $k => &$v) {
        if ($v < 3) { $a[] = $v + 2; }
        $v = $v * 10;
    }
    unset($v);
    return implode(",", $a);
}
function unsetCur(): string {
    $a = ["a" => 1, "b" => 2, "c" => 3];
    $seen = "";
    foreach ($a as $k => &$v) {
        $seen .= $k;
        if ($k === "a") { unset($a["a"]); }
        $v += 100;
    }
    unset($v);
    return $seen . " " . implode(",", $a);
}
function copyInBody(): string {
    $a = [1, 2, 3];
    $snap = [];
    foreach ($a as &$v) { $v++; $snap = $a; }
    $v = 0;
    return implode(",", $a) . " " . implode(",", $snap);
}
function strings(): string {
    $a = ["x", "y"];
    foreach ($a as &$s) { $s .= "!"; }
    $s = "last";
    return implode(",", $a);
}
echo puzzle1(), "\n", puzzle2(), "\n", append(), "\n", unsetCur(), "\n", copyInBody(), "\n", strings(), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = puzzle1() . puzzle2() . append() . unsetCur() . copyInBody() . strings();
}
echo strlen($t), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
