<?php

namespace Compile\Native;

/**
 * Unwind tables from the `cfi` marks Isel puts in every prologue and epilogue (docs/design/native/debuginfo.md).
 * Exceptions never unwind (error-return model, exceptions.md): the tables exist for debuggers, profilers, the system
 * crash reporter. ELF: `.eh_frame`, one CIE and an FDE per function. Mach-O: `__LD,__compact_unwind`, one 32-byte
 * entry per function carrying the encoding of its `compact` mark (the linker turns these into `__unwind_info`).
 */
final class Unwind
{
    /**
     * `.eh_frame` bytes plus the pc-relative relocations of each FDE's pc_begin: [field offset, text offset].
     * @return array{string, array<int, array{int, int}>}
     */
    public static function ehFrame(Text $t): array
    {
        $x64 = Target::$x64;
        $code = $x64 ? 1 : 4;
        // CIE: id 0, version 1, "zR", code / data alignment, return-address register, FDE pointers pcrel|sdata4
        $cie = "\0\0\0\0\x01zR\0" . Dwarf::uleb($code) . Dwarf::sleb(-8) . Dwarf::uleb($x64 ? 16 : 30) . "\x01\x1B";
        $cie .= $x64 ? "\x0C\x07\x08\x90\x01" : "\x0C\x1F\x00";
        $out = self::record($cie);
        /** @var array<int, array{int, int}> $rel */
        $rel = [];
        foreach ($t->off as $sym => $base) {
            if (!isset($t->markIn[$sym])) {
                continue;
            }
            $ins = '';
            $at = 0;
            foreach ($t->markIn[$sym] as $i => $in) {
                $off = $t->markOff[$sym][$i];
                if ($in->op !== 'cfi' || $in->sym === 'compact') {
                    continue;
                }
                $d = \intdiv($off - $at, $code);
                if ($d > 0) {
                    $ins .= $d < 64 ? \chr(0x40 | $d) : ($d < 256 ? "\x02" . \chr($d) : ($d < 65536 ? "\x03" . \pack('v', $d) : "\x04" . \pack('V', $d)));
                    $at = $off;
                }
                $ins .= self::op($in, $x64);
            }
            $start = \strlen($out);
            // length, CIE pointer (back to offset 0), pc_begin, pc_range, augmentation data length 0
            $fde = \pack('V', $start + 4) . "\0\0\0\0" . \pack('V', $t->size[$sym]) . "\0" . $ins;
            $rel[] = [$start + 8, $base];
            $out .= self::record($fde);
        }
        return [$out, $rel];
    }

    /** A CIE / FDE: length, body, DW_CFA_nop padding to 8 bytes. */
    private static function record(string $body): string
    {
        $body .= \str_repeat("\0", (-(\strlen($body) + 4)) & 7);
        return \pack('V', \strlen($body)) . $body;
    }

    private static function reg(int $r, bool $x64): int
    {
        return $x64 ? X64\Isel::DWARF[$r] : $r;
    }

    private static function op(Inst $in, bool $x64): string
    {
        switch ($in->sym) {
            case 'cfa':
                return "\x0C" . Dwarf::uleb(self::reg($in->r[0], $x64)) . Dwarf::uleb($in->imm);
            case 'off':
                $r = self::reg($in->r[0], $x64);
                $f = Dwarf::uleb(\intdiv(-$in->imm, 8));
                return $r < 64 ? \chr(0x80 | $r) . $f : "\x05" . Dwarf::uleb($r) . $f;
            case 'remember':
                return "\x0A";
            case 'undef':
                // DW_CFA_undefined of the return-address column: the end of the stack (a fiber stack's base frame)
                return "\x07" . Dwarf::uleb($x64 ? 16 : 30);
            case 'restore':
                return "\x0B";
            case 'same':
                $s = '';
                foreach ($in->r as $r0) {
                    $r = self::reg($r0, $x64);
                    $s .= $r < 64 ? \chr(0xC0 | $r) : "\x06" . Dwarf::uleb($r);
                }
                return $s;
        }
        throw new \LogicException('unwind: unknown cfi mark ' . $in->sym);
    }

    /**
     * `__LD,__compact_unwind` entries (address, length, encoding, personality 0, LSDA 0) of every function with a
     * `compact` mark, and the functions whose address word needs an UNSIGNED relocation: [entry offset, symbol].
     * @return array{string, array<int, array{int, string}>}
     */
    public static function compact(Text $t): array
    {
        $out = '';
        $rel = [];
        foreach ($t->off as $sym => $_) {
            foreach ($t->markIn[$sym] ?? [] as $in) {
                if ($in->op === 'cfi' && $in->sym === 'compact') {
                    $rel[] = [\strlen($out), $sym];
                    $out .= \pack('PVVPP', 0, $t->size[$sym], $in->imm, 0, 0);
                    break;
                }
            }
        }
        return [$out, $rel];
    }
}
