<?php
// A closure that captures itself by reference (`$f = function () use (&$f) {}`) is never freed, not even by gc_collect_cycles().
function walk(array $extra): int
{
    array_walk_recursive($extra, $caster = static function (&$v) use (&$caster) {
        if (\is_object($v)) { $v = (string) $v; }
    });
    return \count($extra);
}
$m0 = memory_get_peak_usage();
$n = 0;
for ($i = 0; $i < 200000; $i++) { $n += walk(['a' => $i]); if ($i % 1000 === 0) { gc_collect_cycles(); } }
$mb = (memory_get_peak_usage() - $m0) >> 20;
fwrite(STDERR, "grew {$mb} MB\n");
echo $n === 200000 && $mb < 4 ? "flat\n" : "LEAK\n";
