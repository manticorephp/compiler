<?php
// A closure cycle through a by-reference captured array that also holds an object is never collected on the LLVM backend.
// issue: #1033
class D { public array $pad; public function __construct() { $this->pad = range(1, 50); } }
function once(): void
{
    $l = [new D];
    $f = function () use (&$f, &$l) { return count($l); };
    $l[] = $f;
    $f();
}
function spin(int $n): void { for ($i = 0; $i < $n; $i++) { once(); if ($i % 1000 === 0) { gc_collect_cycles(); } } }
spin(2000);
$m = memory_get_peak_usage();
spin(40000);
echo memory_get_peak_usage() - $m < 8000000 ? "flat" : "leak", "\n";
