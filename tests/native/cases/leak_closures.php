<?php
// Closures with counted captures, known and dynamic calls, callables, closures in containers and exceptions.
final class Node
{
    public ?Closure $cb = null;
    public function __construct(public string $s) {}
    public function tag(string $x): string { return $this->s . $x; }
}

function mk(string $p, array $a, Node $n, mixed $m): Closure
{
    return function (string $x) use ($p, $a, $n, $m): string {
        return $p . $x . \count($a) . $n->s . (\is_string($m) ? $m : "-");
    };
}

function apply(mixed $f, string $v): mixed { return $f($v); }

function work(int $i): int
{
    $n = new Node("n" . $i);
    $f = mk("p" . $i, [$i, "x" . $i], $n, $i % 2 === 0 ? "m" . $i : $i);
    $len = \strlen($f("a"));
    $len += \strlen(apply($f, "b"));
    $len += \strlen(apply([$n, 'tag'], "c"));
    $len += \strlen(apply('strrev', "d" . $i));
    $arr = [$f, fn(string $s): string => $s . $i];
    foreach ($arr as $g) {
        $len += \strlen($g("e"));
    }
    $n->cb = fn(string $s): string => $n->s . $s;
    $len += \strlen(($n->cb)("f"));
    $n->cb = null;
    try {
        $t = function () use ($n): void { throw new RuntimeException("boom" . $n->s); };
        $t();
    } catch (RuntimeException $e) {
        $len += \strlen($e->getMessage());
    }
    return $len;
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += work($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
