<?php
// A dynamic call by name of an FFI binding: its thunk hands cells to an `Ffi\Ptr` and a double parameter.
#[\Ffi\Symbol('malloc')]
function c_malloc(int $n): \Ffi\Ptr {}
#[\Ffi\Symbol('free')]
function c_free(\Ffi\Ptr $p): void {}
#[\Ffi\Symbol('fabs')]
function c_fabs(float $x): float {}
$names = ['c_fabs', 'c_free'];
$f = $names[0];
echo $f(-2.5), "\n";
$g = $names[1];
$g(c_malloc(16));
echo "ok\n";
