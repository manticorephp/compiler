<?php
// Untyped functions that suspend: a body with no `return <value>` whose return type the front end leaves unknown
// (it calls Fiber::suspend) is a void function; called directly, from a closure, as a method and from a nested fiber.
function pause(string $tag) { $got = Fiber::suspend($tag); echo "pause $tag got $got\n"; }
class Step { public function run($n) { for ($i = 0; $i < $n; $i++) { pause("m$i"); } } }
$f = new Fiber(function () { pause("a"); (new Step())->run(2); });
$v = $f->start();
while (!$f->isTerminated()) { echo "main sees $v\n"; $v = $f->resume(strtoupper((string)$v)); }
$g = new Fiber(function () { $h = new Fiber(function () { pause("inner"); }); echo $h->start(), "\n"; pause("outer"); $h->resume("x"); });
echo $g->start(), "\n";
$g->resume("y");
var_dump($g->isTerminated());
