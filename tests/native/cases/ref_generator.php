<?php
// By-ref generators: `function &gen()` + `foreach (… as &$v)`, by-ref params of a generator (write-through,
// the caller's variable kept alive), destruction of an unfinished by-ref generator, flat memory.

function &counter(int $n) {
    $i = 0;
    while ($i < $n) {
        yield $i;
    }
    echo "counter done at $i\n";
}
foreach (counter(10) as &$i) {
    echo $i, " ";
    $i += 3;
}
unset($i);
echo "\n";

foreach (counter(3) as $k => $v) {
    echo "$k:$v ";
    if ($k > 5) {
        break;
    }
}
echo "\n";

function &pair() {
    $a = 1;
    $b = 2.5;
    yield "a" => $a;
    yield "b" => $b;
    echo "pair $a $b\n";
}
foreach (pair() as $k => &$v) {
    $v *= 10;
}
unset($v);

function plain() { yield 1; yield 2; }
try {
    foreach (plain() as &$p) {
        echo $p;
    }
} catch (Exception $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
unset($p);

function inc(int &$n, int $times) {
    for ($i = 0; $i < $times; $i++) {
        $n++;
        yield $i;
    }
}
function run(): void {
    $c = 0;
    foreach (inc($c, 3) as $i) {
        echo "$i:$c ";
    }
    echo "end $c\n";
}
run();

function dflt(int &$n = 5, string &$s = "d") {
    $n++;
    $s .= "!";
    yield $n;
    yield $s;
}
foreach (dflt() as $d) {
    echo "default $d\n";
}

function fill(?int &$out = null) {
    $out = 7;
    yield 1;
    $out += 10;
    yield 2;
}
function maker() {
    $g = fill($dst);
    return [$g, function () use (&$dst) { return $dst; }];
}
[$g, $peek] = maker();
foreach ($g as $x) {
    echo "outlive $x ", $peek(), "\n";
}

class Res {
    public function __construct(public string $n) {}
    public function __destruct() { echo "free {$this->n}\n"; }
}
function &hold(Res &$r) {
    $local = "held";
    try {
        yield $local;
        yield $local;
    } finally {
        echo "finally {$r->n}\n";
    }
}
function early(): void {
    $r = new Res("one");
    $g = hold($r);
    foreach ($g as &$h) {
        $h = "changed";
        break;
    }
    unset($h);
    $r = new Res("two");
    echo "unset gen\n";
    unset($g);
    echo "after\n";
}
early();

$total = 0;
for ($i = 0; $i < 200000; $i++) {
    foreach (counter2($total) as &$x) {
        $x++;
    }
    unset($x);
}
function &counter2(int &$t) {
    $k = 0;
    yield $k;
    $t += $k;
}
echo "loop $total\n";
$base = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $acc = $i;
    $c = "s" . $i;
    foreach (fill($acc) as $_) {
        $c .= "!";
    }
}
echo memory_get_peak_usage() - $base < 1000000 ? "flat\n" : "grows\n";
