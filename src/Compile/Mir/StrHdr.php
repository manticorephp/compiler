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

    /**
     * `__mir_str_utf8(s) -> i64`: the content bits of the word ({@see \Runtime\Unsafe\utf8_flags});
     * `__mir_str_utf8_mark(s, flags)`: add them to a heap string (a literal already knows);
     * `__mir_str_mutated(s)`: C had the address of `s` and may have written into it.
     * Each tests the header the way `__mir_strlen` does first, so a null or a literal is left alone. That test is a guess for
     * an address of C memory, whose words may pass it and whose previous page may not be mapped: it is never handed here
     * ({@see \Compile\Mir\Passes\EmitLlvmCalls::ffiCallee}).
     */
    public static function helpers(): string
    {
        $at = (string)MemoryAbi::STRING_HASH_OFFSET;
        $out = '';
        foreach (['i64 @__mir_str_utf8(ptr %s)' => ['-2', 'ret i64 0', "  %f = lshr i64 %w, " . (string)MemoryAbi::STRING_UTF8_SHIFT . "\n  ret i64 %f\n"],
            'void @__mir_str_utf8_mark(ptr %s, i64 %flags)' => ['0', 'ret void', '  %b = shl i64 %flags, ' . (string)MemoryAbi::STRING_UTF8_SHIFT . "\n  %n = or i64 %w, %b\n  store i64 %n, ptr %wp\n  ret void\n"],
            'void @__mir_str_mutated(ptr %s)' => ['0', 'ret void', "  store i64 0, ptr %wp\n  ret void\n"]] as $sig => $d) {
            $out .= "\ndefine " . $sig . " {\nentry:\n  %z = icmp eq ptr %s, null\n  br i1 %z, label %no, label %hdr\nno:\n  " . $d[1] . "\nhdr:\n"
                . '  %rcp = getelementptr inbounds i8, ptr %s, i64 ' . (string)MemoryAbi::STRING_RC_OFFSET . "\n  %rc = load i64, ptr %rcp\n"
                . '  %lp = getelementptr inbounds i8, ptr %s, i64 ' . (string)MemoryAbi::STRING_LEN_OFFSET . "\n  %l = load i64, ptr %lp\n"
                . '  %cp = getelementptr inbounds i8, ptr %s, i64 ' . (string)MemoryAbi::STRING_CAP_OFFSET . "\n  %cv = load i64, ptr %cp\n"
                . '  %rlo = icmp sgt i64 %rc, ' . $d[0] . "\n  %rhi = icmp sle i64 %rc, 268435456\n  %llo = icmp sge i64 %l, 0\n  %lhi = icmp sle i64 %l, %cv\n"
                . "  %b1 = and i1 %rlo, %rhi\n  %b2 = and i1 %llo, %lhi\n  %ok = and i1 %b1, %b2\n  br i1 %ok, label %yes, label %no\nyes:\n"
                . '  %wp = getelementptr inbounds i8, ptr %s, i64 ' . $at . "\n  %w = load i64, ptr %wp\n" . $d[2] . "}\n";
        }
        return $out;
    }

    /** The bytes or the length of `$s` changed in place: nothing cached about the old content survives. */
    public static function mutated(string $s, string $addr): string
    {
        return '  ' . $addr . ' = getelementptr inbounds i8, ptr ' . $s . ', i64 ' . (string)MemoryAbi::STRING_HASH_OFFSET . "\n"
            . '  store i64 0, ptr ' . $addr . "\n";
    }
}
