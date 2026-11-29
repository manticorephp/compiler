<?php
// Native: an element write through a reference to a typed array property leaks a buffer per call.
// issue: #844
// @native
final class X { /** @var array<int|string,mixed> */ public array $arr = [1, 2, 'a' => 'x']; }
function g(int $i): int { $o = new X(); $r = &$o->arr; $r[] = $i; return count($r); }
for ($i = 0; $i < 300; $i++) { g($i); }
$m = memory_get_peak_usage();
for ($i = 0; $i < 50000; $i++) { g($i); }
echo (memory_get_peak_usage() - $m) < 2 * 1024 * 1024 ? "flat\n" : "grows\n";
