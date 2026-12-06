<?php
// Member access on mixed receivers in a loop: boxed method results (strings, arrays, objects, big ints), slot reads
// held per site, coerced stores, __get / __call, fresh receivers, and Errors caught on every iteration.
class R
{
    public string $s = "r";
    public int $big = 0;
    public array $a = [];
    public $any = null;
    public function str(int $i): string { return "s" . $i; }
    public function arr(int $i): array { return [$i, "x" . $i]; }
    public function obj(): R { return new R(); }
    public function big(int $i): int { return $i + 9007199254740993; }
}

class M
{
    public function __get(string $k): mixed { return "g-" . $k; }
    public function __call(string $m, array $a): mixed { return [$m, $a]; }
}

function pick(int $i): mixed { return $i % 3 === 0 ? new M() : new R(); }

function work(mixed $o, int $i): int
{
    $n = 0;
    if ($o instanceof M) {
        $n += \strlen($o->some) + \count($o->call($i, "a" . $i));
        return $n;
    }
    $n += \strlen($o->str($i)) + \count($o->arr($i)) + ($o->obj()->big === 0 ? 1 : 0);
    $o->s = $i;
    $o->big = $o->big($i);
    $o->a = $o->arr($i);
    $o->any = "v" . $i;
    $n += \strlen($o->s) + ($o->big > 0 ? 1 : 0) + \count($o->a) + \strlen($o->any) + (isset($o->any) ? 1 : 0);
    $n += \strlen(pick(1)->str($i));
    try {
        $o->missing();
    } catch (\Error $e) {
        $n += 1;
    }
    try {
        $o->s = [$i];
    } catch (\TypeError $e) {
        $n += 1;
    }
    $x = $i;
    try {
        $x->m();
    } catch (\Error $e) {
        $n += 1;
    }
    return $n;
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work(pick($i), $i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += work(pick($i), $i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
