<?php
// Exceptions thrown from inlined callees release the callee's temps and the caller's owned locals.
final class Big { public string $s; public function __construct(int $i) { $this->s = str_repeat('t', 256) . $i; } }
function thr(int $i): int { $x = new Big($i); if ($i >= 0) { throw new RuntimeException('x' . $i); } return strlen($x->s); }
function wrap(int $i): int { $z = 'k' . $i . str_repeat('u', 64); return thr($i) + strlen($z); }
function run(int $n): int { $c = 0; for ($i = 0; $i < $n; $i++) { try { wrap($i); } catch (RuntimeException $e) { $c++; } } return $c; }
echo run(2000), "\n";
$m1 = memory_get_peak_usage();
echo run(40000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
