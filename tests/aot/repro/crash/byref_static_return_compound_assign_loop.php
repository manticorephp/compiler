<?php
// `$r = &f(); $r += $k` on a by-ref function returning a static crashes (SIGSEGV) after ~30k calls.
// issue: #746
function &cell(): int { static $c = 0; return $c; }
function add(int $k): void { $r = &cell(); $r += $k; }
function run(int $n): int { for ($i = 0; $i < $n; $i++) { add($i & 7); } return cell(); }
echo run(40000), "\n";
