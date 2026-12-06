<?php
// Element references (M6.6): `$r = &$a[k]` promotes the element to a REF cell; reads deref, stores store through,
// a copy shares a REF held elsewhere (rc > 1) and unwraps one only the array holds (rc 1), unset of the element
// drops the REF, not the value.
function r14(): string {
    $a = [1, 2, 3];
    $r = &$a[1];
    $b = $a;
    $b[1] = 9;
    $o = $a[1] . " " . $b[1];
    $r = 5;
    return $o . " | " . $a[1] . " " . $b[1];
}
function r34(): int {
    $a = [1, 2];
    $r = &$a[0];
    unset($r);
    $b = $a;
    $b[0] = 9;
    return $a[0];
}
function rebind(): string {
    $a = ["x" => "one", "y" => "two"];
    $r = &$a["x"];
    $r .= "!";
    $r = &$a["y"];
    $r = "TWO";
    unset($a["x"]);
    $a["z"] = "new";
    return implode(",", $a) . " " . $r;
}
function vivify(): string {
    $a = [];
    $r = &$a["k"];
    $s = $r === null ? "null" : "set";
    $r = 7;
    return $s . " " . $a["k"] . " " . count($a);
}
function loopWrite(): string {
    $a = [10, 20, 30];
    $r = &$a[2];
    foreach ($a as $k => $v) { $a[$k] = $v + 1; }
    $r += 100;
    return implode(",", $a);
}
function nested(): string {
    $m = [[1, "a"], [2, "b"]];
    $r = &$m[1][0];
    $r = 22;
    $n = $m;
    $r = 99;
    return $m[1][0] . " " . $n[1][0];
}
function cmpSearch(): string {
    $a = [1, "two", 3];
    $r = &$a[1];
    $b = [1, "two", 3];
    return ($a == $b ? "eq" : "ne") . " " . ($a === $b ? "same" : "diff")
        . " " . implode("|", $a) . " " . find($a, "two");
}
function retyped(array $a): string {
    $x = 10;
    $o = "";
    foreach ([0, 1] as $k) {
        $o .= $x . ",";
        $x = &$a[$k];
    }
    $x = 99;
    return $o . implode(",", $a);
}
function find(array $a, string $s): string { foreach ($a as $k => $v) { if ($v === $s) { return "at" . $k; } } return "none"; }
function setv(&$x, $v): void { $x = $v; }
function viaArg(): string {
    $a = [1, 2];
    $r = &$a[0];
    setv($a[0], "through");
    return $r;
}
echo r14(), "\n", r34(), "\n", rebind(), "\n", vivify(), "\n", loopWrite(), "\n", nested(), "\n", cmpSearch(), "\n", viaArg(), "\n", retyped([1, 2]), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = r14() . r34() . rebind() . vivify() . loopWrite() . nested() . cmpSearch() . viaArg() . retyped([$i, 2]);
}
echo strlen($t), "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
