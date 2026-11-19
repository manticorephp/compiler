<?php

// Native-backend runtime in PHP: getenv / putenv (routed here, Routes::ROUTES), straight to libc's environ like the
// LLVM builtins (EmitLlvmBuiltins::biGetenv / biPutenv): no shadow table, so getenv sees a putenv and so does a child.

#[\Ffi\Library('c'), \Ffi\Symbol('getenv')]
function __nat_c_getenv(string $name): \Ffi\Ptr {}

#[\Ffi\Library('c'), \Ffi\Symbol('setenv'), \Ffi\CType('int')]
function __nat_c_setenv(string $name, string $value, #[\Ffi\CType('int')] int $overwrite): int {}

#[\Ffi\Library('c'), \Ffi\Symbol('unsetenv'), \Ffi\CType('int')]
function __nat_c_unsetenv(string $name): int {}

/** One variable; the no-argument form never gets here (the front end reads $_ENV for it). */
function __nat_getenv(string $name, bool $local_only = false): string|false
{
    $p = __nat_c_getenv($name);
    if (ptr_to_int($p) === 0) {
        return false;
    }
    return cstr_to_str($p);
}

/** php splits on the first `=`: "NAME=value" sets, "NAME" unsets. setenv copies, so the argument stays ours. */
function __nat_putenv(string $assignment): bool
{
    $eq = strpos($assignment, '=');
    if ($eq === false) {
        return __nat_c_unsetenv($assignment) === 0;
    }
    if ($eq === 0) {
        throw new ValueError('putenv(): Argument #1 ($assignment) must have a valid syntax');
    }
    return __nat_c_setenv(substr($assignment, 0, $eq), substr($assignment, $eq + 1), 1) === 0;
}
