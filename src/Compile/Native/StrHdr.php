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
        return self::masked($b, $b->ld($s, MemoryAbi::STRING_HASH_OFFSET));
    }

    /** The 62-bit hash in `$word`: a header word, or a freshly mixed hash. */
    public static function masked(LirBuilder $b, int $word): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('andi', $d, [$word], MemoryAbi::STRING_HASH_MASK));
        return $d;
    }

    /** Cache hash `$h` in the heap string `$s` (rc > 0: a literal is read-only) that has none; its content bits stay. */
    public static function setHash(LirBuilder $b, int $s, int $h): void
    {
        $b->st($b->op('orr', $h, $b->ld($s, MemoryAbi::STRING_HASH_OFFSET)), $s, MemoryAbi::STRING_HASH_OFFSET);
    }

    /** The whole word of `$s`: negative when the content is known to be valid UTF-8 ({@see MemoryAbi::STRING_UTF8_VALID}). */
    public static function word(LirBuilder $b, int $s): int
    {
        return $b->ld($s, MemoryAbi::STRING_HASH_OFFSET);
    }

    /** `$dst` := the word of `$s`, for `Lower*` ({@see MemoryAbi::STRING_UTF8_SHIFT} brings its content bits down). */
    public static function wordOp(int $dst, int $s): LirOp
    {
        return new LirOp('ld', $dst, [$s], MemoryAbi::STRING_HASH_OFFSET);
    }

    /** Add the content bits `$flags` (2 = valid UTF-8, 3 = and ASCII only) to the heap string `$s`. */
    public static function mark(LirBuilder $b, int $s, int $flags): void
    {
        $f = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $f, [$flags], MemoryAbi::STRING_UTF8_SHIFT));
        $b->st($b->op('orr', $f, $b->ld($s, MemoryAbi::STRING_HASH_OFFSET)), $s, MemoryAbi::STRING_HASH_OFFSET);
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
