<?php
// the func-args channel's surplus vec, name-keyed walk views, hooked views and object ?? elements are freed.
function fa($a) { return count(func_get_args()); }
class H { public int $x = 1; public string $v { get => "v" . $this->x; } }
class Box { /** @var array<int, H> */ public array $hs = []; }
function round1(int $i): int
{
    $n = fa($i, "s" . $i, [$i]);
    $f = function ($a) { return func_num_args(); };
    $n += $f($i, "t" . $i);
    $o = (object)['1' => "a" . $i, 'x' => $i];
    foreach ($o as $k => $v) { $n += strlen($k); }
    $h = new H;
    $h->x = $i;
    foreach ($h as $k => $v) { $n += strlen((string)$v); }
    $n += count(get_object_vars($h)) + strlen(json_encode($h));
    $b = new Box;
    $b->hs[] = $h;
    $n += ($b->hs[0] ?? null) !== null ? 1 : 0;
    $z = $b->hs[3] ?? new H;
    return $n + $z->x;
}
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += round1($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += round1($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
