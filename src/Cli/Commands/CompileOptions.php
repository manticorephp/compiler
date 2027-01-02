<?php

namespace Cli\Commands;

use Cli\ArgParse;
use Cli\Option;

/** The option set every front-end command shares. */
final class CompileOptions
{
    /** @return Option[] */
    public static function shared(): array
    {
        return \array_merge([
            new Option('o', ArgParse::VALUE, 'Output path (default a.out)', 'path'),
        ], self::withoutOutput());
    }

    /** @return Option[] */
    public static function withoutOutput(): array
    {
        return [
            new Option('memory', ArgParse::VALUE, 'Memory mode: rc|arena|hybrid (default: $MANTICORE_MEMORY)', 'mode'),
            new Option('backend', ArgParse::VALUE, 'Codegen backend: native (default; own arm64 / x86_64 backend, no LLVM) | llvm; build falls back to llvm for libraries native cannot hold yet (classes, closures) and the applications linking them; compile --emit-library alone is llvm', 'name'),
            new Option('emit-asm', ArgParse::FLAG, 'With --backend=native: emit text assembly and let cc assemble it (cross-checks the encoder); --keep-ir keeps the .s'),
            new Option('os', ArgParse::VALUE, 'With --backend=native: target OS, linux (ELF) | darwin (Mach-O); default the host. A foreign OS writes the object at -o and does not link', 'name'),
            new Option('arch', ArgParse::VALUE, 'With --backend=native: target architecture, arm64 | x86_64; default the host. Darwin links a foreign arch with cc -arch; a foreign arch on Linux writes the object and does not link', 'name'),
            new Option('O', ArgParse::VALUE, 'LLVM optimisation level: 0|1|2|3|s|z (default 2); the native backend ignores it', 'level'),
            new Option('prelude', ArgParse::FLAG, 'dump-*: include the prelude in the dump'),
            new Option('effects', ArgParse::FLAG, 'dump-mir: show inferred effects'),
            new Option('emit-library', ArgParse::FLAG, 'Emit a library object instead of an executable'),
            new Option('runtime', ArgParse::FLAG, 'With --emit-library: this library is the bundled stdlib'),
            new Option('allow-undefined-traps', ArgParse::FLAG, 'Cap reachable undeclared classes, functions and constants at a warning (they throw if run); allow undefined-function traps in a library'),
            new Option('strip', ArgParse::FLAG, 'With --backend=native: the linker drops local symbols and debug sections'),
            new Option('keep-ir', ArgParse::FLAG, 'Keep the intermediates: LLVM .ll files, or the native object (.s with --emit-asm)'),
            new Option('strict', ArgParse::VALUE, 'Comma-separated strict checks: shapes (closed array shapes), analyze', 'list'),
            new Option('j', ArgParse::VALUE, 'Parallel jobs (native workers, or clang jobs under LLVM); 0 = one per core', 'n'),
        ];
    }
}
