<?php
// A dispatched call whose surplus argument throws from its destructor gives each held count back once
class T { function __destruct() { echo "t "; throw new Exception("dt"); } }
class O { public $s = "x"; public ?O $n = null; function __destruct() { echo "o "; } }
class A { function f(mixed &$x): void { $x = 1; } }
class B extends A { function f(mixed &$x): void { $x = 2; func_get_args(); } }
function pick(int $i): A { return $i ? new B : new A; }
function one(int $i): void { $o = new O; $o->n = new O; try { pick($i)->f($o->n->s, new T); } catch (Exception $e) { echo "c "; } $o = null; $k = [new O, new O]; echo "after\n"; }
one(0); one(1);
