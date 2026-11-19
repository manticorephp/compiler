<?php
// Destroying an unfinished generator runs the finally bodies around its yield (no catch), drops its locals; one
// never started runs nothing; a return in such a finally ends it; a loop left by break frees its generator.
function g5() {
    try { echo "in\n"; yield 1; yield 2; }
    catch (Throwable $t) { echo "never\n"; }
    finally { echo "finally\n"; }
}
$g = g5(); $g->current(); unset($g); echo "after unset\n";
$g = g5(); unset($g); echo "unstarted unset\n";
function h() { try { yield 1; yield 2; } finally { echo "hfin\n"; return 7; } }
$x = h(); $x->current(); unset($x); echo "u\n";
class D { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
function locals(string $s) {
    $d = new D($s);
    try {
        foreach ([1, 2, 3] as $i) {
            $t = new D($s . $i);
            yield $i;
        }
    } finally {
        echo "fin $s\n";
    }
}
$l = locals("a");
$l->current();
$l->next();
$l = null;
echo "after null\n";
function deep() {
    try {
        try { yield 1; } finally { echo "f1\n"; }
    } finally { echo "f2\n"; }
}
$d = deep(); $d->current(); unset($d);
function arg(D $d) { yield 1; }
$a = arg(new D("param"));
unset($a);
echo "end\n";
function k(string $s, array $a) { $t = $s . "!"; try { foreach ($a as $w) { yield $t . $w; } } finally { echo "kfin $t\n"; } }
foreach (k("b", ["x", "y"]) as $kv) { echo $kv, "\n"; break; }
echo "after break\n";
