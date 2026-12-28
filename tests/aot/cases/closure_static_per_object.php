<?php
// each closure object has its own static variables
class Sess { public static int $n = 0; public int $i; public function __construct() { $this->i = ++self::$n; } }
class Req { private $s = null; public string $u; public function __construct(string $u) { $this->u = $u; }
  public function setF(callable $f) { $this->s = $f; } public function setS(Sess $s) { $this->s = $s; }
  public function has() { return $this->s !== null; }
  public function get(): Sess { $s = $this->s; if (!$s instanceof Sess && null !== $s) { $this->setS($s = $s()); } return $s; } }
class Li { public function mk() { return new Sess; }
  public function on(Req $r) { if (!$r->has()) { $r->setF(function () use ($r) { static $sess; if (!$sess) { $sess = $this->mk(); $r->setS($sess); echo '[init ', $r->u, ']'; } return $sess; }); } } }
$l = new Li;
foreach (['a', 'b!', 'c', 'd!', 'e'] as $u) { $r = new Req($u); $l->on($r);
  if (str_ends_with($u, '!')) { $d = clone $r; $d->u .= 'sub'; echo $d->get()->i, ' '; } echo $r->get()->i, "\n"; }
function counter(int $from = 10) { return function (int $by = 1) use ($from) { static $n = 0; static $h = [], $o; $n += $by; $h[] = $n; $o ??= new stdClass; $o->k = $n; return $from + $n . ':' . count($h) . ':' . $o->k; }; }
$a = counter(); $b = counter(20); echo $a(), ' ', $a(2), ' ', $b(), ' ', $a(), ' ', $b(5), "\n";
$fs = []; for ($i = 0; $i < 3; $i++) { $fs[] = static function () use ($i) { static $c = null; $c = ($c ?? $i) + 1; return $c; }; }
foreach ([0, 1, 2, 0, 1, 2] as $i) { echo $fs[$i](), ' '; } echo "\n";
function init($x) { echo "init$x "; return [$x]; }
class K { const Z = 7; public $v = 3; function mk() { return function ($p) { if ($p > 0) { static $q = self::Z * 2, $w = init(5); $q += $this->v; return $q . count($w); } return __FUNCTION__; }; } }
$k = (new K)->mk(); $k2 = (new K)->mk(); echo $k(1), ' ', $k(1), ' ', $k2(1), ' ', $k(0), "\n";
$g = function () { static $t = 0; while ($t < 3) { yield $t++; } }; foreach ($g() as $v) { echo $v; } foreach ($g() as $v) { echo 'x'; } echo "\n";
$once = function (array $xs) { return array_map(function ($x) { static $seen = 0; return $x + $seen++; }, $xs); }; echo json_encode([$once([1, 1, 1]), $once([1, 1])]), "\n";
$ref = 1; $m = function () use (&$ref) { static $s = 0; $ref += ++$s; return $s; }; $m(); $m(); echo $ref, "\n";
$fib = function ($n) use (&$fib) { static $memo = []; return $memo[$n] ??= $n < 2 ? $n : $fib($n - 1) + $fib($n - 2); }; echo $fib(50), "\n";
for ($i = 0, $m0 = 0; $i < 20000; $i++) { $c = counter($i); $c(); $c(); if ($i === 5000) { $m0 = memory_get_peak_usage(); } } echo memory_get_peak_usage() - $m0 < 2000000 ? "flat\n" : "grew\n";
