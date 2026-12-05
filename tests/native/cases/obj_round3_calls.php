<?php
// @nbe-openssl
// A mixed null into a `?C` parameter / return / property (the prelude constructor trampoline's default factory:
// DateTimeImmutable through ReflectionClass); dispatch over targets that differ in trailing optional parameters.
class Z {}
class C { public ?Z $p = null; public function __construct(string $s = 'x', ?Z $z = null) { var_dump($z); } }
function f(string $s = 'x', ?Z $z = null): void { var_dump($z); }
function pd(): mixed { return null; }
function r(): ?Z { return pd(); }
f('a', pd());
new C('a', pd());
var_dump(r());
$c = new C('b', new Z);
$c->p = pd();
var_dump($c->p);
$r = new ReflectionClass('DateTimeImmutable');
echo $r->newInstanceArgs(['2020-01-02'])->format('Y-m-d'), "\n";
echo $r->newInstance('2021-03-04')->format('Y-m-d'), "\n";

interface Node { public function kids(): int; }
class Leaf implements Node { public function kids(): int { return 0; } }
class Branch implements Node { public function kids(int $extra = 5): int { return 2 + $extra; } }
class Wide implements Node { public function kids(int $extra = 5, string $tag = 'w'): int { echo $tag, "\n"; return 3 + $extra; } }
/** @param Node[] $ns */
function total(array $ns): int { $t = 0; foreach ($ns as $n) { $t += $n->kids(); } return $t; }
echo total([new Leaf, new Branch, new Wide]), "\n";
$it = new RecursiveIteratorIterator(new RecursiveArrayIterator([1, [2, [3]], 4]));
foreach ($it as $v) { echo $v, " "; }
echo "\n";
