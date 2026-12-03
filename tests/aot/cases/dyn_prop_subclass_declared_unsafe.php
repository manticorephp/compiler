<?php
// A subclass-declared name is read as a slot only when every declaration of it is
// public and initialised. A sibling's private slot must not leak past __get.
abstract class Base { public int $w = 0; }
final class Visible extends Base { public $x = 5; }
final class Hidden extends Base {
    private $x = 'secret';
    public function __get(string $k): mixed { return 'masked'; }
}
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$objs = [new Visible(), new Hidden()];
$x = name('x', $argc);
var_dump($objs[1]->$x);
