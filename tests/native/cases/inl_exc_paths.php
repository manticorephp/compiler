<?php
// Inlined callees that throw into the caller's try / catch / finally, through two inlined levels, and a
// by-ref copy-back that must happen before the handler runs.
function chk(int $i): int { if ($i % 7 === 3) { throw new RuntimeException('bad ' . $i); } return $i * 2; }
function mid(int $i): int { return chk($i) + 1; }
function setThrow(int &$r, int $i): void { $r = $i + 100; if ($i % 5 === 1) { throw new LogicException('L' . $i); } $r++; }
function div(int $a, int $b): int { return intdiv($a, $b); }
$s = 0; $caught = 0; $fin = 0;
for ($i = 0; $i < 50; $i++) {
    try { $s += mid($i); } catch (RuntimeException $e) { $caught++; if ($i < 20) { echo $e->getMessage(), "\n"; } }
    $r = 0;
    try { setThrow($r, $i); } catch (LogicException $e) { $s += $r; } finally { $fin++; }
    try { $s += div(100, $i % 4); } catch (DivisionByZeroError $e) { $s -= 1; }
}
echo $s, " ", $caught, " ", $fin, "\n";
function outer(int $i): int { try { return mid($i); } finally { echo "fin ", $i, "\n"; } }
try { echo outer(2), "\n"; echo outer(3), "\n"; } catch (RuntimeException $e) { echo "caught ", $e->getMessage(), "\n"; }
