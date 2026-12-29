# Native libraries

`src/Compile/Native/NativeLib.php`, `LowerImports.php`; gate `tools/libfn_smoke.sh`.

A library is `<out>.o` + `<out>.sig`. The object holds the library's own functions, their literals and static
variables, nothing else. Everything other than that is an undefined symbol the program linking it defines:

| the library needs | symbol | the program |
|---|---|---|
| a runtime helper | `__nrt_*` | generates it (`rt` in the `.sig` adds it to the roots) |
| a raise helper | `nrt_raise…` / `nrt_new_…` | generates it (`raises`) |
| a per-program function (class name of an object, string conversion, …) | `nrt_*` | generates it (`needs`) |
| the null string, the exit marker (told by address) | `nrt_nullstr`, `nrt_exit_obj` | holds the one copy |
| a stdlib / prelude function, `new`, a method, `instanceof`, a catch's class test | `php___mcimp_<hash>` | compiles an adapter (`imports`) |

## Adapters

The two sides compile the stdlib from source apart, and inference may give one function two signatures. So a library
never calls a stdlib function by its symbol. It calls an adapter, named by a hash of what it does and of the exact types
passed: `function __mcimp_…(?string $a0): ?string { return \trim($a0); }`. The program gets these as one more PHP
source unit, and after the front end `NativeLib::check` compares each adapter's types, and each exported function's
(`signatures`), with what the library was compiled for. A difference is a refusal, never a wrong call.

An adapter also answers what only the whole program knows: `instanceof` and `catch` over the program's classes.

## General configuration

What a program otherwise chooses for itself takes its general form in a library and in a program linking one
(`NativeLib::general`): reference cells on, 32-byte typed reference boxes, wide trace entries, the exit marker present,
`__toString` and throwing destructors assumed, closure and marker class ids at `MemoryAbi::CLASS_ID_LIMIT`. A program
without libraries is unchanged, byte for byte.

The library inlines small runtime helpers, so `.sig` carries a hash of the runtime's generated code (`native[1]`): a
library of a compiler with another runtime is refused.

## Symbols

Exported functions are hidden / private-extern globals, the rest is local, so two libraries may both have a
`helper$mono$…` or a literal of the same name.

## Refused in a library

Classes and enums; closures, callables and calls by a run-time name; generators; property access; `clone`; `foreach` over
an object or a value of unknown type; globals; a static variable that starts as a string in a mixed slot. `libraryGate`
is an allow-list over the MIR: a new node kind is refused until it is listed. The library's frames are missing from
exception traces and crash traces.
