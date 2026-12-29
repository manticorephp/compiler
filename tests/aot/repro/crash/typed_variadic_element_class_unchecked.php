<?php
// A typed variadic (`Tag ...$tags`) accepts an object of another class: php throws a TypeError, the body reads it as the declared class
// issue: #1134
class Tag { public function __construct(public string $n) {} }
class Oth { public int $z = 3; }
function f(Tag ...$tags): void { foreach ($tags as $t) { echo $t->n, "\n"; } }
function m($i) { return ['str', new Tag('t'), new Oth][$i]; }
f(m(1));
try { f(m(2)); echo "no\n"; } catch (TypeError $e) { echo "TE\n"; }
try { f(m(0)); echo "no\n"; } catch (TypeError $e) { echo "TE\n"; }
