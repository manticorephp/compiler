<?php
// A get hook anywhere on a property name must not make a `return` of that name retain twice on other classes.
class Bag { public static int $n = 0; public function __destruct() { Bag::$n++; } }
class Hooked { public mixed $headers { get => new Bag(); } public Bag $typed { get => new Bag(); } public string $text { get => str_repeat('x', 3); } }
class Plain { public mixed $headers; public Bag $typed; public string $text; public function __construct() { $this->headers = new Bag(); $this->typed = new Bag(); $this->text = str_repeat('y', 3); } }
function erase(mixed $v): mixed { return $v; }
function headers(mixed $o): mixed { return $o->headers; }
function typed(mixed $o): mixed { return $o->typed; }
function union(Plain|Hooked $o): mixed { return $o->headers; }
function own(Plain $o): mixed { return $o->headers; }
function run(string $name, Closure $body): void { Bag::$n = 0; for ($i = 0; $i < 50; $i++) { $body(); } echo "$name ", Bag::$n, "\n"; }
run('erased-cell', function () { headers(erase(new Plain())); });
run('erased-typed', function () { typed(erase(new Plain())); });
run('union', function () { union(new Plain()); });
run('own-class', function () { own(new Plain()); });
run('hooked', function () { headers(erase(new Hooked())); });
