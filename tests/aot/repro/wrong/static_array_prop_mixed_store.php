<?php
// A mixed value stored into a typed array static: a non-array is not a TypeError (LLVM); natively a ?array null reads back as [] and the message is garbled.
// issue: #846
final class R { public static array $acc = []; public static ?array $maybe = null; }
function setit(mixed $v): void { R::$acc = $v; }
function setmaybe(mixed $v): void { R::$maybe = $v; }
setit(['a' => 1, 'b' => [2]]);
var_dump(R::$acc);
setmaybe(null);
var_dump(R::$maybe);
setmaybe([3]);
var_dump(R::$maybe);
try { setit('nope'); } catch (\TypeError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
