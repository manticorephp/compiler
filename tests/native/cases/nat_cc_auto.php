<?php
// @nbe-check
// Cycle collector: the automatic run keeps memory flat, gc_disable() stops only it, roots are counted.
class Link { public $peer; public $pad = 'x'; }
final class Tag { public string $name = 't'; }
final class Point { public int $x = 0; public ?Tag $t = null; }
function churn(int $n): void { for ($i = 0; $i < $n; $i++) { $a = new Link; $b = new Link; $a->peer = $b; $b->peer = $a; } }
churn(2000);
$m0 = memory_get_peak_usage();
churn(300000);
echo memory_get_peak_usage() - $m0 < 8 << 20 ? "flat\n" : "grew\n";
var_dump(gc_enabled());
gc_disable();
var_dump(gc_enabled());
churn(20000);
var_dump(gc_collect_cycles() >= 40000);
gc_enable();
var_dump(gc_enabled());
