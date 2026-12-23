<?php
// PHP 8.6: `??` and empty() ask __isset before __get; isset() on an erased scalar is false, not a crash
class M { public function __isset($n) { echo "isset "; return true; } public function __get($n) { echo "get "; return "g"; } }
class H { public ?M $x = null; public function r() { var_dump($this->x->a ?? "d", empty($this->x->a)); } }
$h = new H; $h->r(); $h->x = new M; $h->r();
var_dump($h->x->a ?? "d", empty($h->x->a));
class N { public function __isset($n) { echo "isset $n\n"; return true; } public function __get($n) { echo "get $n\n"; return "g"; } }
$m = new N; var_dump($m->a ?? "d"); var_dump(empty($m->b)); var_dump(isset($m->c));
function f2(N $m) { var_dump($m->a ?? "d", empty($m->b)); } f2($m);
function g2(mixed $m) { var_dump($m->a ?? "d", empty($m->b)); } g2($m);
class Q { public array $d = ['a' => 1, 'n' => null, 'z' => 0, 's' => 'str', 'arr' => [1]];
  public function __isset($n) { echo "isset $n "; return array_key_exists($n, $this->d); }
  public function __get($n) { echo "get $n "; return $this->d[$n] ?? null; } }
foreach (['a', 'n', 'z', 'q'] as $_) {}
$q = new Q;
var_dump($q->a ?? "d", $q->n ?? "d", $q->z ?? "d", $q->q ?? "d", $q->s ?? "d", $q->arr ?? []);
var_dump(empty($q->a), empty($q->n), empty($q->z), empty($q->q));
function g3(mixed $x) { var_dump($x->a ?? "d", empty($x->a), isset($x->a)); }
g3($q); g3(null); g3(5); g3("s"); g3(new stdClass); g3([1]);
class W { public function __isset($n) { return true; } }
function w(mixed $x) { var_dump(isset($x->a)); }
w(new W); w(5); w(null); w("s");
