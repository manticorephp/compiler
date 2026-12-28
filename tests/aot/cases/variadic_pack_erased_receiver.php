<?php
interface Lg { public function info(string $m, array $c = []): void; }
class Real implements Lg { public function info(string $m, array $c = []): void { echo $m, json_encode($c), "\n"; } }
class Proxy { public function info(...$a) { return json_encode($a); } }
class Magic { public function __call($n, $a) { return $n . json_encode($a); } }
class Two { public function info($x, ...$r) { return $x . '|' . json_encode($r); } }
class Stat { public static function info(...$a) { return 'st' . json_encode($a); } }
class Box { public $l; public ?Lg $t = null; public function __construct($l) { $this->l = $l; }
  public function go() { return $this->l->info('hello', ['k' => 1]); }
  public function one() { return $this->l->info('solo'); }
  public function typed() { $this->t?->info("typed", ["z" => 2]); } }
function pick($i) { return [new Real, new Proxy, new Magic, new Two, new Stat][$i]; }
for ($i = 0; $i < 5; $i++) { $b = new Box(pick($i)); echo $b->go(), "\n", $b->one(), "\n"; }
$b->t = new Real; $b->typed();
function u(Real|Proxy|Two $x) { return $x->info('u', [3]); }
for ($i = 0; $i < 4; $i++) { if ($i !== 2) { echo u(pick($i)), "\n"; } }
function v(Proxy|Two $x) { return $x->info('v', [3], 4); }
echo v(new Proxy), v(new Two), "\n";
$q = pick(1); $q2 = pick(3);
if ($q instanceof Proxy) { echo $q->info(1, 2), "\n"; }
echo $q2->info('n', 1, 2), "\n";
$f = pick(0); foreach ([$f, $q, $q2] as $o) { echo $o->info('loop', [1]), "\n"; }
