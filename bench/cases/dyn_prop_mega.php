<?php
// dyn_prop_mega — `$o->$name` reads over a cell receiver cycling through eight classes (each declares the
// name at another slot), a quiet read under `??` and an isset; docs/design/native/name-tables.md (properties).
class P1 { public int $a = 1; public int $b = 2; }
class P2 { public int $z = 0; public int $a = 3; public int $b = 4; }
class P3 { public string $q = ''; public int $b = 5; public int $a = 6; }
class P4 { public int $a = 7; protected int $h = 0; public int $b = 8; }
class P5 { public array $x = []; public int $a = 9; public int $b = 10; }
class P6 { public int $b = 11; public int $a = 12; }
class P7 { public ?int $a = 13; public int $b = 14; }
class P8 { public int $a = 15; public int $b = 16; public int $c = 0; }

function opaque(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
/** @param array<int, mixed> $os */
function rd(array $os, string $p, int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $o = $os[$i & 7]; $s += $o->$p; } return $s; }
/** @param array<int, mixed> $os */
function quiet(array $os, string $p, int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $o = $os[$i & 7]; $s += $o->$p ?? 1; } return $s; }
/** @param array<int, mixed> $os */
function has(array $os, string $p, int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $o = $os[$i & 7]; $s += isset($o->$p) ? 1 : 0; } return $s; }

$os = [new P1(), new P2(), new P3(), new P4(), new P5(), new P6(), new P7(), new P8()];
$n = 3000000 * max(1, $argc);
$a = opaque('a', $argc);
$b = opaque('b', $argc);
echo rd($os, $a, $n), "\n", quiet($os, $b, $n), "\n", has($os, opaque('c', $argc), $n), "\n";
