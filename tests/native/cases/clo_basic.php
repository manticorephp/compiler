<?php
final class Tok
{
    public function __construct(public string $n) {}
    public function __destruct() { echo "~Tok ", $this->n, "\n"; }
}

final class Box
{
    public int $v = 5;
    public ?Closure $h = null;
    public function adder(): Closure { return function (int $x): int { return $x + $this->v; }; }
    public function arrow(): Closure { return fn(int $x): int => $x * $this->v; }
}

function make(string $p, int $k): Closure
{
    return function (string $s) use ($p, $k): string { return $p . str_repeat($s, $k); };
}

function twice(Closure $f, int $x): int { return $f($f($x)); }

$k = 3;
$f = 1.5;
$s = "ab";
$a = [1, 2, 3];
$add = function (int $x) use ($k, $f, $s, $a): string {
    return ($x + $k) . "|" . ($x * $f) . "|" . $s . "|" . count($a);
};
echo $add(2), "\n";
$s = "changed";
$a[] = 4;
echo $add(3), "\n";

$arrow = fn($x) => $x + $k;
echo $arrow(10), "\n";
$st = static fn(int $a, int $b = 7): int => $a - $b;
echo $st(9, 2), " ", $st(9), "\n";

$b = new Box();
$ad = $b->adder();
echo $ad(1), "\n";
$b->v = 10;
echo $ad(1), " ", ($b->arrow())(3), "\n";

$m = make("<", 2);
echo $m("x"), "\n";
echo twice(fn(int $x): int => $x * 3, 2), "\n";
echo twice($b->adder(), 1), "\n";

// closures as values: arrays, properties, mixed
$list = [fn($x) => $x + 1, fn($x) => $x * 2, $arrow];
foreach ($list as $i => $g) {
    echo $i, ":", $g(5), " ";
}
echo "\n";
$b->h = fn(int $x): int => $x - 1;
echo ($b->h)(100), "\n";
$mixed = [1, "s", fn() => "called"];
echo $mixed[2](), "\n";
$byName = ['inc' => fn(int $x): int => $x + 1, 'neg' => fn(int $x): int => -$x];
echo $byName['inc'](1), " ", $byName['neg'](1), "\n";

// identity and introspection
var_dump($add instanceof Closure, get_class($add), $mixed[2] instanceof Closure, is_object($add), is_callable($add));

// closure returning a closure, closure capturing a closure
$outer = fn(int $a) => fn(int $b) => $a * 100 + $b;
echo $outer(3)(4), "\n";
$wrap = function (int $x) use ($add): string { return "[" . $add($x) . "]"; };
echo $wrap(1), "\n";

// destruction releases captures
$t = new Tok("captured");
$c = function () use ($t): string { return $t->n; };
unset($t);
echo "still alive: ", $c(), "\n";
unset($c);
echo "after unset\n";
$c2 = fn() => new Tok("made");
$c2();
echo "end\n";
