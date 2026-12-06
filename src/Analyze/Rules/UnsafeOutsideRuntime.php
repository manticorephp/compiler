<?php

namespace Analyze\Rules;

use Analyze\AstWalk;
use Analyze\Diagnostic;
use Analyze\ParsedFile;
use Parser\Ast\CallExpr;
use Parser\Ast\UseDeclStmt;

/**
 * `Runtime\Unsafe\` (raw addresses, unchecked loads and stores: docs/design/native/unsafe-stdlib.md §2) is the
 * stdlib's own surface: a call to it, or a `use` of it, from a file outside `src/Runtime/` and `prelude/` is an
 * error. A user program that wants raw memory has FFI (`Ffi\Ptr`, `#[Symbol]` bindings).
 * ponytail: the test is the file path's segments, so a project with its own `src/Runtime/` passes; tie it to the
 * compiler's root when user code may opt in (`#[Unsafe]`, §3).
 */
final class UnsafeOutsideRuntime
{
    /** @return Diagnostic[] */
    public function run(ParsedFile $pf): array
    {
        $path = '/' . \ltrim(\str_replace('\\', '/', $pf->path), '/');
        if (\str_contains($path, '/src/Runtime/') || \str_contains($path, '/prelude/')) {
            return [];
        }
        /** @var Diagnostic[] $out */
        $out = [];
        foreach ($pf->program->statements as $s) {
            if ($s instanceof UseDeclStmt) {
                foreach ($s->items as $it) {
                    if (self::isUnsafe($it->fqn)) {
                        $out[] = self::diag($pf, $s->span, $it->fqn);
                    }
                }
            }
        }
        $walk = new AstWalk(false);
        $walk->stmts($pf->program->statements);
        foreach ($walk->exprs as $e) {
            if ($e instanceof CallExpr && self::isUnsafe($e->function)) {
                $out[] = self::diag($pf, $e->span, $e->function);
            }
        }
        return $out;
    }

    private static function isUnsafe(string $name): bool
    {
        return \str_starts_with(\strtolower(\ltrim($name, '\\')), 'runtime\\unsafe\\');
    }

    private static function diag(ParsedFile $pf, \Parser\Ast\Span $span, string $name): Diagnostic
    {
        return Diagnostic::at($pf->path, $span, Diagnostic::SEV_ERROR, 'unsafe.outside-runtime',
            \ltrim($name, '\\') . ' is the stdlib\'s unsafe surface: callable from src/Runtime and prelude only (use FFI for raw memory)');
    }
}
