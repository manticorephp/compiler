<?php

namespace Compile\Native\MachO;

use Compile\Native\Debug;
use Compile\Native\Dwarf;
use Compile\Native\Inst;
use Compile\Native\Reloc;
use Compile\Native\Target;
use Compile\Native\Text;
use Compile\Native\Unwind;

/**
 * Writes an arm64 or x86_64 ({@see Target}) MH_OBJECT: __TEXT,__text, __TEXT,__const (8-aligned read-only
 * blobs), __DATA,__const (pointer-bearing read-only data: class descriptors, dispatch
 * tables), __DATA,__data (initialised writable data) and __DATA,__bss (zero-filled,
 * 16-aligned, at the highest address). Data symbols are local `l_<name>`. A pointer word inside the two
 * __DATA sections is an ARM64_RELOC_UNSIGNED / X86_64_RELOC_UNSIGNED (8 bytes, extern; the word's bytes are the addend)
 * against a data or function symbol.
 *
 * With a {@see Debug} (docs/design/native/debuginfo.md): function symbols carry their readable PHP names, local except
 * `main`; `__LD,__compact_unwind` gets one entry per function and `__DWARF` the line tables and the compile unit. The
 * DWARF stays in the object: the linker records it in the binary's debug map, `dsymutil` (`-g`) copies it out.
 */
final class ObjectWriter
{
    private const HEADER = 32;

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data symbol → bytes
     * @param array<string, int> $bss symbol → size
     * @param array<string, string> $ptrData symbol → bytes (__DATA,__const)
     * @param array<string, string> $rwData symbol → bytes (__DATA,__data)
     * @param array<string, array<int, string>> $relocs data symbol → byte offset → target symbol
     * @param array<string, bool> $exports a library's object: functions other objects call, private externals under their own names
     */
    public static function writeObject(string $path, array $functions, array $data, array $bss = [],
                                       array $ptrData = [], array $rwData = [], array $relocs = [],
                                       ?Debug $dbg = null, ?Text $t = null, bool $shared = false, array $exports = []): void
    {
        $t ??= Text::encode($functions);
        // `$shared` (docs/design/native/object-chunks.md): one of several objects of one program — every data and function
        // symbol is a private external (N_PEXT) under its own name, so the other objects reference it and the binary
        // exports none of them
        $dk = $shared ? 0x1F : 0x0E;
        $dp = $shared ? '_' : 'l_';
        // (the text is not copied to pad it: its padding is written with the next section's)
        $text = $t->bytes;
        $textPad = (-\strlen($text)) & 7;
        $csOff = self::blobOffsets($data);
        $cstr = self::blob($data);
        $pdOff = self::blobOffsets($ptrData);
        $pdat = self::blob($ptrData);
        $rwOff = self::blobOffsets($rwData);
        $rdat = self::blob($rwData);

        // [segment, name, bytes, align (log2), flags]; __bss (zero-fill) is added last, past every other address
        $secs = [
            ['__TEXT', '__text', $text, Target::machoTextAlign(), 0x80000400],
            ['__TEXT', '__const', $cstr, 3, 0],
            ['__DATA', '__const', $pdat, 3, 0],
            ['__DATA', '__data', $rdat, 3, 0],
        ];
        $cu = '';
        /** @var array<int, array{int, string}> $cuRel */
        $cuRel = [];
        $dw = null;
        if ($dbg !== null) {
            [$cu, $cuRel] = Unwind::compact($t);
            $dw = Debug::$machoDwarf ? Dwarf::build($t, $dbg) : null;
        }
        $bssLen = 0;
        foreach ($bss as $size) {
            $bssLen += ($size + 15) & ~15;
        }
        $nsect = 5 + ($cu !== '' ? 1 : 0) + ($dw !== null ? 5 : 0);
        $cmds = 72 + 80 * $nsect + 24 + 24 + 80;

        // addresses and file offsets, in section order; __bss after the rest
        $textOff = self::HEADER + $cmds;
        /** @var int[] $addr */
        $addr = [];
        $a = 0;
        foreach ($secs as $i => [$_s, $_n, $bytes, $al, $_f]) {
            $a = ($a + (1 << $al) - 1) & ~((1 << $al) - 1);
            $addr[$i] = $a;
            $a += \strlen($bytes) + ($i === 0 ? $textPad : 0);
        }
        $extra = [];
        if ($cu !== '') {
            $extra[] = ['__LD', '__compact_unwind', $cu, 3, 0x02000000];
        }
        /** @var array<string, int> $dwIdx DWARF section → section index */
        $dwIdx = [];
        if ($dw !== null) {
            foreach (['line', 'info', 'abbrev', 'str', 'line_str'] as $k) {
                $dwIdx[$k] = \count($secs) + \count($extra);
                $extra[] = ['__DWARF', '__debug_' . $k, $dw->sections[$k], 0, 0x02000000];
            }
        }
        foreach ($extra as $e) {
            $i = \count($secs);
            $a = ($a + (1 << $e[3]) - 1) & ~((1 << $e[3]) - 1);
            $addr[$i] = $a;
            $a += \strlen($e[2]);
            $secs[] = $e;
        }
        $fileLen = $a;
        $bssAddr = ($a + 15) & ~15;
        $pAddr = $addr[2];
        $rAddr = $addr[3];
        $tLen = $addr[1];

        $strtab = "\0";
        /** @var array<int, string> $nlist */
        $nlist = [];
        /** @var array<string, int> $symIdx */
        $symIdx = [];
        $n = 0;
        foreach ($csOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), $dk, 2, 0, $tLen + $o);
            $strtab .= $dp . $name . "\0";
            $symIdx[$name] = $n++;
        }
        foreach ($pdOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), $dk, 3, 0, $pAddr + $o);
            $strtab .= $dp . $name . "\0";
            $symIdx[$name] = $n++;
        }
        foreach ($rwOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), $dk, 4, 0, $rAddr + $o);
            $strtab .= $dp . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $bo = 0;
        foreach ($bss as $name => $size) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), $dk, 5, 0, $bssAddr + $bo);
            $strtab .= $dp . $name . "\0";
            $symIdx[$name] = $n++;
            $bo += ($size + 15) & ~15;
        }
        $fns = $t->symbols();
        /** @var array<string, bool> $undef */
        $undef = [];
        foreach ($t->relocSym as $name) {
            if (!isset($fns[$name]) && !isset($symIdx[$name])) {
                $undef[$name] = true;
            }
        }
        foreach ($relocs as $rows) {
            foreach ($rows as $name) {
                if (!isset($fns[$name]) && !isset($symIdx[$name])) {
                    $undef[$name] = true;
                }
            }
        }
        // functions: readable names, local (all but `main`) with a Debug; the mangled names, all external, without
        $local = $dbg !== null && !$shared;
        $names = $local ? $dbg->symbolNames(\array_keys($fns), $undef + $exports + ['main' => true]) : [];
        foreach ($fns as $name => $o) {
            if ($local && $name !== 'main' && !isset($exports[$name])) {
                $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 1, 0, $o);
                $strtab .= '_' . $names[$name] . "\0";
                $symIdx[$name] = $n++;
            }
        }
        // (shared: the data symbols above are external too, so no symbol is local)
        $nLocal = $shared ? 0 : $n;
        foreach ($fns as $name => $o) {
            if (!$local || $name === 'main' || isset($exports[$name])) {
                $nlist[] = \pack('VCCvP', \strlen($strtab), ($shared || $exports !== []) && $name !== 'main' ? 0x1F : 0x0F, 1, 0, $o);
                $strtab .= '_' . $name . "\0";
                $symIdx[$name] = $n++;
            }
        }
        $nExt = $n - $nLocal;
        foreach ($undef as $name => $_) {
            // (n_desc 0x40: N_WEAK_REF)
            $plain = Target::plain($name);
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x01, 0, $plain === $name ? 0 : 0x40, 0);
            $strtab .= '_' . $plain . "\0";
            $symIdx[$name] = $n++;
        }
        $nUndef = $n - $nLocal - $nExt;

        /** @var array<int, string> $rel section index → relocation entries */
        $rel = [];
        $r0 = '';
        foreach ($t->relocAt as $i => $at) {
            $ty = $at >> Text::TYPE_SHIFT;
            $add = $ty >> Reloc::ADDEND_SHIFT;
            if ($add !== 0) {
                // ARM64_RELOC_ADDEND (10) right before the PAGE21 / PAGEOFF12 it qualifies: the addend in r_symbolnum
                $r0 .= Text::le32($at & Text::OFF_MASK) . Text::le32($add | (2 << 25) | (10 << 28));
            }
            $r0 .= Text::le32($at & Text::OFF_MASK) . Text::le32($symIdx[$t->relocSym[$i]] | (1 << 27) | Target::machoReloc($ty & Reloc::TYPE_MASK));
        }
        $rel[0] = $r0;
        $rel[2] = self::dataRelocs($pdOff, $relocs, $symIdx);
        $rel[3] = self::dataRelocs($rwOff, $relocs, $symIdx);
        if ($cu !== '') {
            $rc = '';
            foreach ($cuRel as [$at, $sym]) {
                $rc .= Text::le32($at) . Text::le32($symIdx[$sym] | (3 << 25) | (1 << 27));
            }
            $rel[4] = $rc;
        }
        // a code address in DWARF: ARM64_RELOC_UNSIGNED / X86_64_RELOC_UNSIGNED against section 1 (__text), length 3,
        // not extern; the field already holds the address. dsymutil keeps only the DIEs and rows such a relocation names.
        if ($dw !== null) {
            foreach ($dw->relocs as $k => $rows) {
                $rd = '';
                foreach ($rows as [$at, $size, $target, $_a]) {
                    if ($target === 'text') {
                        $rd .= Text::le32($at) . Text::le32(1 | (3 << 25));
                    }
                }
                if ($rd !== '') {
                    $rel[$dwIdx[$k]] = $rd;
                }
            }
        }

        $relOff = ($textOff + $fileLen + 3) & ~3;
        /** @var array<int, int> $relAt */
        $relAt = [];
        $p = $relOff;
        foreach ($rel as $i => $bytes) {
            $relAt[$i] = $p;
            $p += \strlen($bytes);
        }
        $symOff = ($p + 7) & ~7;
        $strOff = $symOff + 16 * $n;
        $strtab .= \str_repeat("\0", (-\strlen($strtab)) & 7);

        $out = \pack('VVVVVVVV', 0xFEEDFACF, Target::machoCpuType(), Target::machoCpuSubtype(), 1, 4, $cmds, 0x2000, 0);
        $out .= \pack('VV', 0x19, 72 + 80 * $nsect) . \str_repeat("\0", 16)
            . \pack('PPPPVVVV', 0, $bssAddr + $bssLen, $textOff, $fileLen, 7, 7, $nsect, 0);
        foreach ($secs as $i => [$seg, $name, $bytes, $al, $flags]) {
            $nr = \intdiv(\strlen($rel[$i] ?? ''), 8);
            $out .= self::sect($name, $seg, $addr[$i], \strlen($bytes) + ($i === 0 ? $textPad : 0), $textOff + $addr[$i], $al, $nr > 0 ? $relAt[$i] : 0, $nr, $flags);
            if ($i === 3) {
                $out .= self::sect('__bss', '__DATA', $bssAddr, $bssLen, 0, 4, 0, 0, 0x1);
            }
        }
        $out .= \pack('VVVVVV', 0x32, 24, 1, 0x000B0000, 0x000B0000, 0);
        $out .= \pack('VVVVVV', 0x2, 24, $symOff, $n, $strOff, \strlen($strtab));
        $out .= \pack('VVVVVVVV', 0xB, 80, 0, $nLocal, $nLocal, $nExt, $nLocal + $nExt, $nUndef)
            . \str_repeat("\0", 48);
        // streamed to the file piece by piece: the whole object as one string (and each section's padded copy on the way
        // in) was a gigabyte of transient strings for the self-compile
        $ok = \Manticore\write_file($path, $out);
        $pos = \strlen($out);
        unset($out);
        foreach ($secs as $i => [$_s, $_n, $bytes, $_a, $_f]) {
            $ok = $ok && \Manticore\append_file_bytes($path, \str_repeat("\0", $textOff + $addr[$i] - $pos))
                && \Manticore\append_file_bytes($path, $bytes);
            $pos = $textOff + $addr[$i] + \strlen($bytes);
        }
        $ok = $ok && \Manticore\append_file_bytes($path, \str_repeat("\0", $relOff - $pos));
        $pos = $relOff;
        foreach ($rel as $bytes) {
            $ok = $ok && \Manticore\append_file_bytes($path, $bytes);
            $pos += \strlen($bytes);
        }
        $ok = $ok && \Manticore\append_file_bytes($path, \str_repeat("\0", $symOff - $pos) . \implode('', $nlist) . $strtab);
        if (!$ok) {
            throw new \RuntimeException("cannot write $path");
        }
    }

    /**
     * Concatenate 8-aligned blobs.
     * @param array<string, string> $blobs
     */
    private static function blob(array $blobs): string
    {
        $s = '';
        foreach ($blobs as $bytes) {
            $s .= \str_repeat("\0", (-\strlen($s)) & 7);
            $s .= $bytes;
        }
        return $s;
    }

    /**
     * Each symbol's offset in {@see blob}'s output. A result, not a by-reference array: the self-build types a
     * by-reference array parameter's writes by the whole program, and a boxed word once landed in these offsets.
     * @param array<string, string> $blobs
     * @return array<string, int>
     */
    private static function blobOffsets(array $blobs): array
    {
        $off = [];
        $n = 0;
        foreach ($blobs as $name => $bytes) {
            $n += (-$n) & 7;
            $off[$name] = $n;
            $n += \strlen($bytes);
        }
        return $off;
    }
    /**
     * ARM64_RELOC_UNSIGNED entries (length 3, extern) for the pointer words of one section.
     * @param array<string, int> $off
     * @param array<string, array<int, string>> $relocs
     * @param array<string, int> $symIdx
     */
    private static function dataRelocs(array $off, array $relocs, array $symIdx): string
    {
        $s = '';
        foreach ($off as $name => $base) {
            foreach ($relocs[$name] ?? [] as $at => $target) {
                $s .= Text::le32($base + $at) . Text::le32($symIdx[$target] | (3 << 25) | (1 << 27));
            }
        }
        return $s;
    }

    private static function sect(string $name, string $seg, int $addr, int $size, int $off, int $align, int $relOff, int $nrel, int $flags): string
    {
        return \str_pad($name, 16, "\0") . \str_pad($seg, 16, "\0")
            . \pack('PPVVVVVVVV', $addr, $size, $off, $align, $relOff, $nrel, $flags, 0, 0, 0);
    }
}
