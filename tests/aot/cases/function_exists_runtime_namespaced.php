<?php
// function_exists() of a name known at run time finds a function declared in a namespace
namespace App;
function foo() { return 1; }
function bar() { return 1; }
function q(string $n) { return \function_exists($n); }
var_dump(q('App\\foo'), q('app\\' . 'bar'), q('\\App\\foo'), q('App\\nope'), q('strlen'));
