<?php
/** typed readers of the retyped slots */
class P { /** @var array<string, string> */ public array $m = ['a' => 'x']; /** @var int[] */ public array $n = [1, 2, 3]; /** @var list<P> */ protected array $kids = [];
  function add(P $p): void { $this->kids[] = $p; } function sum(): int { $s = 0; foreach ($this->n as $i) { $s += $i; } return $s; }
  function kidSum(): int { $s = $this->sum(); foreach ($this->kids as $k) { $s += $k->kidSum(); } return $s; }
  function each(string $f, callable $cb): void { foreach ($this->$f as $k => &$v) { $v = $cb($v, $k); } }
  function first(): string { return $this->m['a']; } function set(string $k, string $v): void { $this->m[$k] = $v; } }
class Q extends P { public array $n = [10]; }
$p = new P; $p->add(new Q); $p->add(new P);
$p->each('n', fn($v, $k) => $v * 10 + $k); echo $p->sum(), ' ', $p->kidSum(), "\n";
$p->each('m', fn($v, $k) => $v . $k); $p->set('b', 'y'); echo $p->first(), strlen($p->first()), json_encode($p), "\n";
$p->each('kids', function ($v, $k) { $v->n[] = 5; return $v; }); echo $p->kidSum(), "\n";
usort($p->n, fn($a, $b) => $b <=> $a); print_r($p->n); print_r(array_map(null, $p->m)); $copy = $p->n; $copy[] = 1; echo count($p->n), "\n";
