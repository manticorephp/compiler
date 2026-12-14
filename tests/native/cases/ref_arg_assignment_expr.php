<?php
class T { public function __construct(public string $v) {} }
class S { public function nextIf(string $t): ?T { return new T($t); } }
class A { public function take(mixed &$x): void { $x = 1; } }
class B { public function take(T $t): void { echo $t->v, "\n"; } }
function go(object $o, S $s) {
    $o->take($t = $s->nextIf('a'));
}
go(new B, new S);
try { go(new A, new S); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
