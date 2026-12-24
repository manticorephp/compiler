<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * The native backend's only accesses to a string's header word at `hash@-32` ({@see MemoryAbi::STRING_HASH_OFFSET});
 * the LLVM path's are {@see \Compile\Mir\StrHdr}. tools/check_string_header.sh refuses the offset anywhere else.
 */
final class StrHdr
{
    /** The word of a fresh string over its malloc base `$base`: nothing cached (`$zero` holds 0). */
    public static function fresh(LirBuilder $b, int $zero, int $base): void
    {
        $b->st($zero, $base, MemoryAbi::STRING_HASH_AT);
    }

    /** The cached hash of `$s`, 0 when not computed. */
    public static function hash(LirBuilder $b, int $s): int
    {
        return $b->ld($s, MemoryAbi::STRING_HASH_OFFSET);
    }

    /** Cache hash `$h` in the heap string `$s` (rc > 0: a literal is read-only). */
    public static function setHash(LirBuilder $b, int $s, int $h): void
    {
        $b->st($h, $s, MemoryAbi::STRING_HASH_OFFSET);
    }

    /** The bytes or the length of `$s` changed in place: nothing cached about the old content survives. */
    public static function mutated(LirBuilder $b, int $s): void
    {
        $b->emit(self::mutatedOp($b->k(0), $s));
    }

    /** {@see mutated} for `Lower*`, which emits its ops itself (`$zero` holds 0). */
    public static function mutatedOp(int $zero, int $s): LirOp
    {
        return new LirOp('st', -1, [$zero, $s], MemoryAbi::STRING_HASH_OFFSET);
    }
}
