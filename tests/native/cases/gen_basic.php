<?php
// Generators: foreach with auto and explicit keys (php's largest-integer-key rule), the Iterator protocol by hand,
// a generator yielding strings / floats / arrays / objects, and keys of every kind.
function counter(int $n) {
    for ($i = 0; $i < $n; $i++) {
        yield $i * 10;
    }
}
foreach (counter(3) as $k => $v) {
    echo "$k => $v\n";
}
function keys() { yield 5 => 'a'; yield 'b'; yield 'k' => 'c'; yield 'd'; yield 2 => 'e'; yield 'f'; yield -7 => 'g'; yield 'h'; }
foreach (keys() as $k2 => $v2) {
    echo var_export($k2, true), " => $v2\n";
}
$g = counter(2);
var_dump($g->valid(), $g->key(), $g->current());
$g->next();
var_dump($g->key(), $g->current());
$g->next();
var_dump($g->valid(), $g->key(), $g->current());
class P { public function __construct(public string $name) {} }
function mixed_vals() {
    yield 1.5;
    yield "str";
    yield [1, 2, "x" => 3];
    yield new P("obj");
    yield null;
    yield true;
}
foreach (mixed_vals() as $k3 => $v3) {
    echo $k3, ": ";
    var_dump($v3);
}
function floats() { $x = 0.25; for ($i = 0; $i < 3; $i++) { yield $x; $x *= 2.0; } }
$sum = 0.0;
foreach (floats() as $f) { $sum += $f; }
echo $sum, "\n";
function words(string $prefix, array $ws) { foreach ($ws as $i => $w) { yield $prefix . $i => strtoupper($w); } }
foreach (words("w", ["ab", "cd"]) as $k4 => $v4) { echo "$k4=$v4\n"; }
var_dump(counter(1) instanceof Generator, counter(1) instanceof Iterator, counter(1) instanceof Traversable);
echo get_class(counter(1)), "\n";
