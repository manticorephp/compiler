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
            . '  ' . $hash . ' = load i64, ptr ' . $addr . "\n";
    }

    /** {@see hash} over the structured builder. */
    public static function hashValue(Block $b, Value $s): Value
    {
        return $b->load(LlvmType::i64(), $b->gep(LlvmType::i8(), $s, [Value::int(LlvmType::i64(), MemoryAbi::STRING_HASH_OFFSET)]));
    }

    /** Cache hash `$h` in the heap string `$s` (rc > 0: a literal is read-only). */
    public static function setHash(string $s, string $h, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  store i64 ' . $h . ', ptr ' . $addr . "\n";
    }

    /** The bytes or the length of `$s` changed in place: nothing cached about the old content survives. */
    public static function mutated(string $s, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  store i64 0, ptr ' . $addr . "\n";
    }
}
