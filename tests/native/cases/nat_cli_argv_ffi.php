<?php
// The compiler's own argc / argv bindings (`#[Symbol('manticore_cli_argc')]`, the LLVM preamble's symbols) read the
// process arguments natively too, as `$argc` / `$argv` do.
use Ffi\Library;
use Ffi\Symbol;

#[Library('c'), Symbol('manticore_cli_argc')]
function cli_argc(): int
{
    return 0;
}

#[Library('c'), Symbol('manticore_cli_argv')]
function cli_argv(int $i): \Ffi\Ptr
{
}

$n = cli_argc();
echo $n === $argc ? "argc ok\n" : "argc differs\n";
echo basename(\cstr_to_str(cli_argv(0))) === basename($argv[0]) ? "argv0 ok\n" : "argv0 differs\n";
