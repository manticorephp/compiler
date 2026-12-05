<?php
// preg_replace_callback / preg_match / preg_replace in a loop: match arrays, callback results, pattern cache.
function up(array $m): string { return strtoupper($m[1]); }
final class Rw
{
    public function cb(array $m): string { return $m[0] . $m[0]; }
}

function work(int $i, Rw $r): int
{
    $s = preg_replace_callback('/\d/', fn($m) => $m[0] . "x", "a1b2" . $i);
    $t = preg_replace_callback('/_(\w)/', 'up', "foo_bar_" . ($i % 10));
    $u = preg_replace_callback('/b+/', [$r, 'cb'], "abbc");
    preg_match('/(\d+)/', "n" . $i, $m);
    $v = preg_replace('/a/', 'A', "banana");
    return strlen($s) + strlen($t) + strlen($u) + strlen($m[1]) + strlen($v);
}

$r = new Rw();
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work($i, $r);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += work($i, $r);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
