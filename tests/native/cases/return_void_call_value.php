<?php
// `return $o->voidMethod();` from a `?string` function is null, from a `string` one php's TypeError
class V { public int $n = 0; public function v(): void { $this->n++; } }
function s1(V $o): string { return $o->v(); }
function s2(V $o): ?string { return $o->v(); }
$o = new V;
var_dump(s2($o));
try { s1($o); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($o->n);
