<?php
// A typed, readonly, hooked, private or undeclared property passed by reference under a dynamic name.
class O { public string $t = "s"; public array $a = []; public int $i = 1; public mixed $m = 'm'; private $p = 1; }
class R { public readonly mixed $r; public string $h = "x" { get => $this->h; set => $value; } function __construct() { $this->r = 1; } }
class K extends O { public $sub = 'sub'; }
function rep(string &$s) { $s = str_repeat("y", 8); }
function cat(string &$s) { $s .= str_repeat("z", 8); }
function rep2(array &$a) { $a[] = str_repeat("q", 8); }
function inc(mixed &$v) { $v .= "1"; }
function f(mixed $o, string $n) { inc($o->$n); echo $o->$n, "\n"; }
$o = new O; $n = 't'; rep($o->$n); $j = str_repeat("j", 8); echo $o->t, "\n"; cat($o->$n); cat($o->$n); $k = str_repeat("k", 8); echo $o->t, "\n";
$m = 'a'; rep2($o->$m); rep2($o->$m); $k = str_repeat("k", 8); echo count($o->a), " ", $o->a[0], "\n";
$m = 'i'; inc($o->$m); var_dump($o->i);
foreach (['r', 'h'] as $n) { $r = new R; try { inc($r->$n); echo "no\n"; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }
$n = 'p'; try { inc($o->$n); echo "no\n"; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$c = new K; $n = 'sub'; inc($c->$n); echo $c->sub, "\n";
f($o, 't'); f($c, 'sub'); $s = new stdClass; $s->z = 'z'; f($s, 'z');
for ($x = 0; $x < 3; $x++) { $n = 't'; cat($o->$n); } echo strlen($o->t), "\n";
class H2 { public array $r = []; function keep(mixed &$v) { $this->r[] = &$v; } }
$h = new H2; $keep = $h->keep(...); foreach (['t', 'a', 'm'] as $n) { $keep($o->$n); } echo count($h->r), " ", $h->r[2], "\n";
function loop(O $o, int $n): void { $t = 't'; $a = 'a'; for ($i = 0; $i < $n; $i++) { rep($o->$t); cat($o->$t); $o->a = []; rep2($o->$a); } }
loop($o, 1000); $m0 = memory_get_peak_usage(); loop($o, 200000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
