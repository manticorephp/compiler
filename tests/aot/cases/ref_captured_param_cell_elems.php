<?php
// A typed array param whose elements become cells and which a closure or an array literal references: the docblock
// claim is checked on the argument, the arriving copy is released once, the caller keeps its own array.
class O { public function __construct(public string $s) {} }
enum E { case A; case B; }
/** @param int[] $a */
function cap(array $a) { $a[] = "s"; $c = function () use (&$a) { $a[] = 6; }; $c(); return implode(",", $a); }
/** @param int[] $a */
function lit(array $a) { $a[] = "s"; $r = [&$a]; $r[0][] = 6; return implode(",", $a); }
/** @param O[] $a */
function objs(array $a) { $a[] = 5; $c = function () use (&$a) { $a[] = 6; }; $c(); return count($a); }
/** @param O[] $a */
function objlit(array $a) { $a[] = 5; $r = [&$a]; return count($r[0]); }
/** @param int[] $a */
function ints(array $a) { $c = function () use (&$a) { $a[] = 6; }; $c(); return count($a); }
function self(array $a) { $c = function () use (&$a) { $a[] = 6; }; $a = $a; $c(); $a = $a; return count($a); }
function nself(?string $a) { $c = function () use (&$a) { $a = null; }; $a = $a; $c(); return gettype($a); }
function en(E $a, bool $b) { $z = [4]; $r = [&$a]; if ($b) { $a = &$z[0]; } return gettype($a) . $r[0]->name; }
$l = [1, 2];
$k = [new O("caller")];
for ($i = 0; $i < 3; $i++) { echo cap($l), " ", lit($l), " ", objs($k), objlit($k), ints($l), self($l), nself("x" . $i), en(E::B, $i === 1), "\n"; }
echo count($l), " ", count($k), " ", $k[0]->s, "\n";
function spin(int $c) {
    for ($i = 0; $i < $c; $i++) {
        objs([new O(str_repeat("z", 4000))]); objlit([new O(str_repeat("z", 4000))]); cap(range(1, 300)); lit(range(1, 300));
        ints(range(1, 300)); self([str_repeat("z", 4000)]); nself(str_repeat("z", 4000));
    }
}
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
