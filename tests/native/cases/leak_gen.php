<?php
// Generators in hot loops keep memory flat: abandoned unfinished generators (params, locals, current / key / sent
// values, finally bodies), finished ones (return values), yield from chains, exceptions thrown into and out of
// generators, generator methods and closures.
final class Box { public function __construct(public string $s) {} }
function words(string $p, array $a) {
    $t = new Box($p);
    try {
        foreach ($a as $i => $w) {
            $got = yield $p . $i => $t->s . $w;
            if ($got !== null) { $t = new Box($got . "!"); }
        }
    } finally {
        $t = null;
    }
    return [$p, "r"];
}
function inner(int $n) { for ($i = 0; $i < $n; $i++) { yield "k$i" => str_repeat("x", $i + 1); } return "in" . $n; }
function outer(int $n) { $r = yield from inner($n); yield from ["a" . $n, "b"]; return $r; }
function thrower(int $n) {
    try { yield new Box("t" . $n); yield 2; }
    catch (RuntimeException $e) { yield $e->getMessage() . "caught"; }
}
class Src { private array $d; public function __construct(int $n) { $this->d = ["v" . $n, "w" . $n]; }
    public function each() { foreach ($this->d as $x) { yield $x; } } }
function work(int $i): int
{
    $len = 0;
    $g = words("p" . $i, ["a", "b", "c"]);
    $len += strlen($g->current());
    $g->send("s" . $i);
    $len += strlen($g->key());
    unset($g);
    $h = words("q", ["z"]);
    foreach ($h as $k => $v) { $len += strlen($k . $v); }
    $len += count($h->getReturn());
    foreach (outer(3) as $k2 => $v2) { $len += strlen($v2); }
    $o = outer(2);
    $o->current();
    $o = null;
    $t = thrower($i);
    $t->current();
    $len += strlen($t->throw(new RuntimeException("m" . $i)));
    $t2 = thrower($i);
    $t2->current();
    try { $t2->throw(new LogicException("x")); } catch (LogicException $e) { $len++; }
    foreach ((new Src($i))->each() as $x) { $len += strlen($x); }
    $c = function (string $s) use ($i) { yield $s . $i; yield $s; };
    foreach ($c("cl") as $x) { $len += strlen($x); }
    $u = words("never", ["started"]);
    return $len;
}
function run(int $n): int { $t = 0; for ($i = 0; $i < $n; $i++) { $t += work($i); } return $t; }
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK $mb\n";
