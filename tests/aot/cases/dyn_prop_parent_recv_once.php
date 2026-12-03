<?php
// A dynamic-name read on a parent-typed receiver with >= 4 declared names probes
// the shared name table first. A miss must reuse that receiver, not call the
// receiver expression again.
abstract class Base { public int $a = 1; public int $b = 2; public int $c = 3; public int $d = 4; }
final class M extends Base { public function __get(string $k): mixed { return 'magic:' . $k; } }
final class A extends Base {}
$calls = 0;
function recv(int $argc): Base { global $calls; $calls++; return $argc > 0 ? new M() : new A(); }
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$k = name('zz', $argc);
var_dump(recv($argc)->$k);
echo $calls, "\n";
$h = name('c', $argc);
var_dump(recv($argc)->$h);
echo $calls, "\n";
