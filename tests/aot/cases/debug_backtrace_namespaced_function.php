<?php
// LLVM backend: debug_backtrace names a namespaced function without its namespace ('f' for 'App\f').
namespace App;
function f(): string { return debug_backtrace()[0]['function']; }
echo f(), "\n";
