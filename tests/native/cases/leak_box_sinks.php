<?php
// Typed values boxed into cell sinks (return, property, static property, element, literal entry, ternary /
// match arm) take the planned co-owner retain: borrowed strings / arrays / objects survive their source, fresh
// ones do not leak.
class Node2 { public int $id; public function __construct(int $id) { $this->id = $id; } }
class Holder { public mixed $v = null; public static mixed $s = null; }
function ret(string $x): mixed { return $x; }
function retArr(array $a): mixed { return $a; }
function retObj(Node2 $o): mixed { return $o; }
function retFresh(int $i): mixed { return "f" . $i; }
function run(int $n): int
{
    $t = 0;
    $h = new Holder();
    for ($i = 0; $i < $n; $i++) {
        $s = str_repeat("s", 3) . $i;
        $a = [$i, $i + 1];
        $o = new Node2($i);
        $r1 = ret($s);
        $r2 = retArr($a);
        $r3 = retObj($o);
        $r4 = retFresh($i);
        $h->v = $s;
        $h->v = $a;
        $h->v = $o;
        Holder::$s = $s;
        Holder::$s = [$i, 9];
        $m = [$s, $a, $o, "x" . $i, [$i]];
        $m[] = $s;
        $m[1] = $o;
        $m[5] = [$i, $i];
        $z = $i % 2 === 1 ? $s : $i;
        $w = match ($i % 3) { 0 => $s, 1 => $a, default => $o };
        $t = $t + (is_string($z) ? 1 : 0) + (is_array($w) ? 2 : 0);
        unset($s, $a, $o);
        $t = $t + strlen($r1) + count($r2) + $r3->id % 2 + strlen($r4) + count($m) + count(Holder::$s);
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
$h = new Holder();
$q = str_repeat("q", 2);
$h->v = $q;
Holder::$s = $q;
$l = [$q, [$q]];
unset($q);
echo $h->v, Holder::$s, $l[0], $l[1][0], ret(str_repeat("r", 2)), "\n";
