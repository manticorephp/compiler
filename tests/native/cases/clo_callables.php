<?php
final class Plain {}
final class Calc
{
    public function __construct(private int $base) {}
    public function add(int $x): int { return $this->base + $x; }
    public static function triple(int $x): int { return $x * 3; }
    public function __invoke(string $s): string { return "<" . $s . ">"; }
}

function dbl(int $x): int { return $x * 2; }
function greet(string $who, string $how = "hi"): string { return $how . " " . $who; }
function pick(int $i): mixed
{
    $c = new Calc(10);
    return match ($i) {
        0 => 'dbl',
        1 => [$c, 'add'],
        2 => [Calc::class, 'triple'],
        3 => 'Calc::triple',
        4 => fn(int $x): int => $x - 1,
        5 => $c,
        6 => 'greet',
        default => 'nope',
    };
}


for ($i = 0; $i < 5; $i++) {
    $f = pick($i);
    echo $i, ": ", $f(7), " ", call_user_func($f, 8), " ", call_user_func_array($f, [9]), "\n";
}
$inv = pick(5);
echo $inv("x"), " ", call_user_func($inv, "y"), "\n";
$g = pick(6);
echo $g("bob"), " | ", $g("ann", "hello"), "\n";

// first-class callable syntax and fromCallable
$c = new Calc(100);
$f1 = dbl(...);
$f2 = $c->add(...);
$f3 = Calc::triple(...);
$f4 = strlen(...);
$f5 = Closure::fromCallable('dbl');
$f6 = Closure::fromCallable("Calc::triple");
echo $f1(1), " ", $f2(1), " ", $f3(1), " ", $f4("four"), " ", $f5(2), " ", $f6(2), "\n";
var_dump($f1 instanceof Closure, $f5 instanceof Closure);

// is_callable
foreach ([pick(0), pick(1), pick(2), pick(3), pick(4), pick(5), pick(7), 'Calc::nope', [$c, 'nope'], 42, null] as $x) {
    echo is_callable($x) ? "y" : "n";
}
echo "\n";

// errors
foreach (['nope', 'Calc::nope', 'Nope::f', 'Calc::add'] as $name) {
    try {
        $name(1);
    } catch (Error $e) {
        echo get_class($e), ": ", $e->getMessage(), "\n";
    }
}
$bad = [[$c, 'nope'], [$c], [1, 'f'], ['Calc', 5], 42, new Plain()];
foreach ($bad as $x) {
    try {
        $x(1);
    } catch (Error $e) {
        echo get_class($e), ": ", $e->getMessage(), "\n";
    }
}
try {
    $h = pick(0);
    call_user_func($h);
} catch (ArgumentCountError $e) {
    echo get_class($e), ": ", explode(",", $e->getMessage())[0], "\n";
}
try {
    $h = pick(0);
    call_user_func($h, "abc");
} catch (TypeError $e) {
    echo get_class($e), ": ", explode(",", $e->getMessage())[0], "\n";
}
