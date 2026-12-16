<?php
// Deserialization does not run the constructor or apply promotion defaults.
class R {
    public int $declared = 42;

    public function __construct(public readonly int $x = 1, public array $a = [], public ?int $n = null) {}
}

$o = unserialize('O:1:"R":0:{}');
try { var_dump($o->x); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { var_dump($o->a); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { var_dump($o->n); } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }

$o = unserialize('O:1:"R":3:{s:1:"x";i:0;s:1:"a";a:0:{}s:1:"n";N;}');
var_dump($o->x, $o->a, $o->n, $o->declared);

$o = new R();
var_dump($o->x, $o->a, $o->n, $o->declared);
