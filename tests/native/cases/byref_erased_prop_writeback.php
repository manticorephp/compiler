<?php
// A by-reference write-back into a property of an erased receiver never releases the old value.
class P { public $s; public $o; public $m; public $a; }
class V { public array $d; function __construct() { $this->d = [str_repeat("o", 64)]; } }
function reps(string &$s): void { $s = str_repeat("x", 64); }
function same(string &$s): void {}
function repo(V &$o): void { $o = new V(); }
function repm(mixed &$m): void { $m = str_repeat("m", 64); }
function repa(array &$a): void { $a = [str_repeat("a", 64)]; }
function run($o, int $n): void {
    for ($i = 0; $i < $n; $i++) {
        reps($o->s); same($o->s); repo($o->o); repm($o->m); repa($o->a);
        $x = str_repeat("r", 64); $o->m = &$x; reps($o->m); unset($x);
    }
}
$o = new P; $o->s = "a"; $o->o = new V(); $o->m = 1; $o->a = [];
run($o, 1000);
$m0 = memory_get_peak_usage();
run($o, 200000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
echo strlen($o->s), " ", count($o->o->d), " ", strlen($o->m), " ", strlen($o->a[0]), "\n";
