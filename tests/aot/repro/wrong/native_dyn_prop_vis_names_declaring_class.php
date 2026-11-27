<?php
// Native: a dynamic-name read of an inherited protected property names the declaring class, not the object's class, in its Error.
// @native
class Base { protected string $p = 'base'; }
final class A extends Base { }
function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
$o = new A();
$k = name('p', $argc);
try {
    echo $o->$k, "\n";
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
