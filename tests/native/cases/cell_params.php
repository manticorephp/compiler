<?php
// mixed params / returns across functions; cells into int / float / bool / string params and returns (php's coercion).
function id(mixed $v): mixed { return $v; }
function g(int $k): mixed { if ($k === 1) return 2.0; if ($k === 2) return 2; if ($k === 3) return "7"; if ($k === 4) return 2.9; return "x"; }
function fi(int $x): int { return $x * 10; }
function ff(float $x): float { return $x / 4; }
function fb(bool $x): string { return $x ? "T" : "F"; }
function fs(string $x): string { return "<" . $x . ">"; }
function ri(int $k): int { return g($k); }
function rs(int $k): string { return g($k); }
echo fi(g(1)), " ", fi(g(2)), " ", fi(g(3)), " ", tryI(g(4)), "\n";
echo ff(g(1)), " ", ff(g(2)), " ", ff(g(3)), "\n";
echo fb(g(1)), fb(g(2)), fb(g(3)), fb(g(5)), fb(id(0)), fb(id("")), fb(id("0")), "\n";
echo fs(g(1)), fs(g(2)), fs(g(3)), fs(g(4)), fs(id(true)), fs(id(false)), "\n";
echo ri(1), " ", ri(2), " ", ri(3), " ", rs(1), " ", rs(2), " ", rs(5), "\n";
echo id(id(5)) + id(1.5), " ", id("ab") . id("cd"), "\n";
function tryI(mixed $v): string { try { return (string)fi($v); } catch (TypeError $e) { return "TE"; } }
echo tryI("x"), " ", tryI(null), " ", tryI(1e30), " ", tryI("5 apples"), " ", tryI(" 8 "), "\n";
function rbad(int $k): int { return g($k); }
try { echo rbad(5); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
