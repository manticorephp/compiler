<?php

namespace Compile\Mir;

use Codegen\Llvm\Block;
use Codegen\Llvm\Type as LlvmType;
use Codegen\Llvm\Value;
use Compile\MemoryAbi;

/**
 * The LLVM path's only accesses to a string's header word at `hash@-32` ({@see MemoryAbi::STRING_HASH_OFFSET}), as IR
 * text over the caller's register names; the native backend's are {@see \Compile\Native\StrHdr}.
 * tools/check_string_header.sh refuses the offset anywhere else (a closure env keeps its magic at the same place).
 */
final class StrHdr
{
    /** The word of a fresh string over its malloc base `$base`: nothing cached. */
    public static function fresh(string $base, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $base . ', i64 ' . (string)MemoryAbi::STRING_HASH_AT . "\n"
            . '  store i64 0, ptr ' . $addr . "\n";
    }

    /** `$hash` := the cached hash of `$s`, 0 when not computed. */
    public static function hash(string $s, string $addr, string $hash): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  ' . $hash . '.w = load i64, ptr ' . $addr . "\n"
            . self::masked($hash . '.w', $hash);
    }

    /** {@see hash} over the structured builder. */
    public static function hashValue(Block $b, Value $s): Value
    {
        $w = $b->load(LlvmType::i64(), $b->gep(LlvmType::i8(), $s, [Value::int(LlvmType::i64(), MemoryAbi::STRING_HASH_OFFSET)]));
        return $b->and_($w, Value::int(LlvmType::i64(), MemoryAbi::STRING_HASH_MASK));
    }

    /** `$hash` := the 62-bit hash in `$word`: a header word, or a freshly mixed hash. */
    public static function masked(string $word, string $hash): string
    {
        return '  ' . $hash . ' = and i64 ' . $word . ', ' . (string)MemoryAbi::STRING_HASH_MASK . "\n";
    }

    /** Cache hash `$h` in the heap string `$s` (rc > 0: a literal is read-only) that has none; its content bits stay. */
    public static function setHash(string $s, string $h, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  ' . $addr . '.w = load i64, ptr ' . $addr . "\n"
            . '  ' . $addr . '.n = or i64 ' . $addr . '.w, ' . $h . "\n"
            . '  store i64 ' . $addr . '.n, ptr ' . $addr . "\n";
    }

    /** The bytes or the length of `$s` changed in place: nothing cached about the old content survives. */
    public static function mutated(string $s, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  store i64 0, ptr ' . $addr . "\n";
    }
}
