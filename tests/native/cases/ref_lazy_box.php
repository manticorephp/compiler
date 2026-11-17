<?php
// Frame boxes allocated lazily: bound before any access (no box), accessed before binding, rebound, unset,
// aliased, and released on an exception path.
function &cell(): int { static $c = 0; return $c; }
function &other(): int { static $o = 100; return $o; }
function bindFirst(int $k): int { $r = &cell(); $r += $k; return $r; }
function useFirst(int $k): int { $r = 5; $r += $k; $r = &cell(); $r += 1; return $r; }
function rebind(int $k): int { $r = &cell(); $r += $k; $r = &other(); $r += $k; unset($r); $r = 7; return $r; }
function maybe(bool $b): int { if ($b) { $r = &cell(); } else { $r = 3; } return $r; }
function thrower(int $k): int { $r = &other(); $r += $k; if ($k > 2) { throw new RuntimeException('t' . $k); } return $r; }
$t = 0;
for ($i = 0; $i < 100000; $i++) { $t += bindFirst($i & 3); }
echo $t, " ", useFirst(2), " ", rebind(10), " ", maybe(true), " ", maybe(false), "\n";
for ($i = 0; $i < 5; $i++) { try { echo thrower($i), "\n"; } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; } }
echo cell(), " ", other(), "\n";
$m1 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $t += useFirst($i & 1) + rebind(1); }
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
