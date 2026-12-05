<?php
// `yield` as an expression: send() (into an unstarted generator: it runs to the first yield first), the value of a
// plain next() (null), getReturn() after return / fall-off, generators returning strings and arrays.
function acc() {
    $total = 0;
    while (true) {
        $x = yield $total;
        if ($x === null) {
            return $total;
        }
        $total += $x;
    }
}
$g = acc();
var_dump($g->current());
var_dump($g->send(5));
var_dump($g->send(10));
$g->next();
var_dump($g->valid(), $g->getReturn());
function echoer() {
    echo "start\n";
    while (true) {
        $v = yield;
        echo "got ", var_export($v, true), "\n";
        if ($v === 'stop') { break; }
    }
    return "done";
}
$e = echoer();
var_dump($e->send('a'));
$e->send(['x' => 1]);
$e->send(3.5);
$e->send('stop');
var_dump($e->valid(), $e->getReturn());
function noret() { yield 1; }
$n = noret();
foreach ($n as $v) {}
var_dump($n->getReturn());
function arr_ret(string $s) { yield 1; return [$s, $s . $s]; }
$a = arr_ret("q");
foreach ($a as $v) {}
var_dump($a->getReturn());
function mid() { $a = yield 1; $b = yield 2; return "$a-$b"; }
$m = mid();
$m->current();
$m->send("A");
$m->send("B");
echo $m->getReturn(), "\n";
