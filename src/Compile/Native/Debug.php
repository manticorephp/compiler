<?php

namespace Compile\Native;

/**
 * What the object writers need beyond the code to describe a program to debuggers, profilers and the crash trace
 * (docs/design/native/debuginfo.md): each function's readable name and source file, the inline scopes {@see Inline}
 * recorded, and the policy switches. Filled by {@see Program::link}; the writers take it as optional (the encoder
 * tools write bare objects).
 */
final class Debug
{
    /** `-g`: `.debug_info` gets one subprogram per function and the inlined ranges (line tables and unwind are always on). */
    public static bool $full = false;
    /**
     * Write DWARF into a Mach-O object. The linker leaves it there and records the object's path in the binary (the
     * debug map), so the driver turns it off when the object is deleted after the link (no `-g`, no `--keep-ir`): a
     * debug map to a missing file is only bytes. ELF always carries it.
     */
    public static bool $machoDwarf = true;

    /** @var array<string, string> symbol → the name the symbol table, DWARF and the crash trace show */
    public array $names = [];
    /** @var array<string, string> symbol → source file ('' = generated code) */
    public array $files = [];
    /** @var array<string, array<int, array{string, int, int}>> symbol → inline scope → [callee symbol, parent scope, call line] */
    public array $scopes = [];
    /** The main source file: the compile unit's name */
    public string $unit = '';

    /** The file of inline scope `$scope` of function `$sym`: the inlined callee's, or the function's own for scope 0. */
    public function fileOf(string $sym, int $scope): string
    {
        $own = $this->files[$sym] ?? '';
        if ($scope === 0) {
            return $own;
        }
        $f = $this->files[$this->scopes[$sym][$scope][0] ?? ''] ?? '';
        return $f !== '' ? $f : $own;
    }

    /**
     * The symbol-table name of every function: its readable name, made unique against each other and against
     * `$taken` (undefined externals, `main`) by a `#2`, `#3`, … suffix.
     * @param string[] $syms
     * @param array<string, bool> $taken
     * @return array<string, string>
     */
    public function symbolNames(array $syms, array $taken): array
    {
        $out = [];
        foreach ($syms as $s) {
            $base = $s === 'main' ? 'main' : ($this->names[$s] ?? $s);
            $n = $base;
            $k = 2;
            while (isset($taken[$n]) && $s !== 'main') {
                $n = $base . '#' . (string)$k++;
            }
            $taken[$n] = true;
            $out[$s] = $n;
        }
        return $out;
    }
}
