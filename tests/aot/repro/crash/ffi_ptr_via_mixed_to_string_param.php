<?php
// LLVM: a \Ffi\Ptr that reaches an FFI `string` parameter through a mixed value or a dynamic function name crashes
// issue: #1093
#[\Ffi\Library('c'), \Ffi\Symbol('strlen')]
function c_strlen(string $s): int { return 0; }
#[\Ffi\Library('c'), \Ffi\Symbol('strdup')]
function c_strdup(string $s): \Ffi\Ptr { return \Ffi\Ptr::null(); }

function viaMixed(mixed $p): int { return c_strlen($p); }

$p = c_strdup("hello");
echo viaMixed($p), "\n";
$name = 'c_strlen';
echo $name($p), "\n";
