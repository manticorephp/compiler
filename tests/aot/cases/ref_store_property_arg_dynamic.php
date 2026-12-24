<?php
// A dynamically-named property passed by reference to a storing first-class callable binds the property slot.
class H { public array $r = []; function keep(mixed &$v) { $this->r[] = &$v; } }
class O { public $q = 1; public $z = 5; public mixed $m = "s"; }
class K extends O {}
function inc(mixed &$v) { $v++; }
function app(array &$a) { $a[] = 2; }
function tail(string &$s) { $s .= "!"; }
$o = new O;
$h3 = new H; $n = 'q'; $f = $h3->keep(...); $f($o->$n); $o->q = 4; echo $h3->r[0], "\n";
inc($o->$n); echo $o->q, " ", $h3->r[0], "\n";
$o->z = [1]; $m = 'z'; app($o->$m); app($o->$m); echo count($o->z), "\n";
foreach (['m', 'm'] as $p) { tail($o->$p); } echo $o->m, "\n";
$s = new stdClass; $s->k = 3; $k = 'k'; inc($s->$k); echo $s->k, "\n";
$k = 'fresh'; inc($s->$k); echo $s->fresh, "\n";
$c = new K; inc($c->$n); echo $c->q, "\n";
$x = 0; for ($i = 0; $i < 1000; $i++) { $f2 = str_repeat('m', 1) . ''; $o->m = 'a'; tail($o->$f2); $x += strlen($o->m); } echo "$x\n";
