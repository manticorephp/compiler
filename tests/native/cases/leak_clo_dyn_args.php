<?php
// Dynamic calls with counted arguments through the argv thunks: > 8 arguments, a spread, named arguments,
// errors raised at the thunk boundary, Closure::fromCallable of a runtime callable.
final class Box
{
    public function __construct(public string $s) {}
    public function cat(string $a, string $b = "-"): string { return $this->s . $a . $b; }
}

function nine(string $a, string $b, string $c, string $d, string $e, string $f, string $g, string $h, string $i): int
{
    return strlen($a . $b . $c . $d . $e . $f . $g . $h . $i);
}

function eight(string $a, string $b, string $c, string $d, string $e, string $f, string $g, string $h): int { return strlen($a . $h); }

function pick(int $i, Box $b): mixed { return $i % 2 === 0 ? 'eight' : [$b, 'cat']; }

function work(int $i): int
{
    $b = new Box("b" . $i);
    $n = 'nine';
    $len = $n("a" . $i, "b", "c", "d", "e", "f", "g", "h", "i" . $i);
    $args = ["x" . $i, "y"];
    $m = [$b, 'cat'];
    $len += strlen($m(...$args));
    $len += strlen($m(b: "z" . $i, a: "w"));
    $len += strlen($m(...['a' => "k" . $i]));
    try {
        $m(c: "bad");
    } catch (Error $e) {
        $len += strlen($e->getMessage());
    }
    try {
        $n("short" . $i);
    } catch (ArgumentCountError $e) {
        $len += strlen($e->getMessage()) > 0 ? 1 : 0;
    }
    $fc = Closure::fromCallable(pick($i, $b));
    $len += $i % 2 === 0 ? $fc("1", "2", "3", "4", "5", "6", "7", "8" . $i) : strlen($fc("q" . $i));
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
