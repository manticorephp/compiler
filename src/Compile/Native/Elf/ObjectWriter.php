<?php

namespace Compile\Native\Elf;

use Compile\Native\Debug;
use Compile\Native\Dwarf;
use Compile\Native\Inst;
use Compile\Native\Reloc;
use Compile\Native\Target;
use Compile\Native\Text;
use Compile\Native\Unwind;

/**
 * Writes an aarch64 or x86_64 ({@see Target}) ELF64 ET_REL: .text, .rodata (8-aligned blobs), .data.rel.ro (pointer-bearing
 * read-only data), .data, .bss (16-aligned), their .rela.*, .symtab, .strtab, .shstrtab, .note.GNU-stack. Data symbols
 * are local `l_<name>`, calls to libc undefined global. Relocations are RELA: the addend lives in the entry, the patched
 * word is zero. Same input contract as {@see \Compile\Native\MachO\ObjectWriter::writeObject}.
 *
 * With a {@see Debug} (docs/design/native/debuginfo.md): function symbols carry their readable PHP names, local except
 * `main`; `.eh_frame` describes every frame; `.debug_line`, `.debug_info`, `.debug_abbrev`, `.debug_str` and
 * `.debug_line_str` carry DWARF 5, each address or cross-section offset relocated against a section symbol.
 */
final class ObjectWriter
{
    private const TEXT = 1;
    private const RODATA = 2;
    private const DATARELRO = 3;
    private const DATA = 4;
    private const BSS = 5;

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data symbol → bytes
     * @param array<string, int> $bss symbol → size
     * @param array<string, string> $ptrData symbol → bytes (.data.rel.ro)
     * @param array<string, string> $rwData symbol → bytes (.data)
     * @param array<string, array<int, string>> $relocs data symbol → byte offset → target symbol
     * @param array<string, bool> $exports a library's object: functions other objects call, hidden globals under their own names
     * @param bool $split each function and each datum in a section of its own, for `--gc-sections` to drop (no DWARF then)
     */
    public static function writeObject(string $path, array $functions, array $data, array $bss = [],
                                       array $ptrData = [], array $rwData = [], array $relocs = [],
                                       ?Debug $dbg = null, ?Text $t = null, bool $shared = false, array $exports = [], bool $split = false): void
    {
        $t ??= Text::encode($functions);
        $text = $t->bytes;
        // `$shared` (docs/design/native/object-chunks.md): one of several objects of one program — every data and function
        // symbol is a hidden global under its own name, so the other objects reference it and the binary exports none

        $roOff = self::blobOffsets($data);
        $ro = self::blob($data);
        $pdOff = self::blobOffsets($ptrData);
        $pd = self::blob($ptrData);
        $rwOff = self::blobOffsets($rwData);
        $rw = self::blob($rwData);
        /** @var array<string, int> $bssOff */
        $bssOff = [];
        $bssLen = 0;
        foreach ($bss as $name => $size) {
            $bssOff[$name] = $bssLen;
            $bssLen += ($size + 15) & ~15;
        }

        // RELA carries the addend: the relocated word's own value moves into the entry, the word becomes zero.
        /** @var int[] $drSec */
        $drSec = [];
        /** @var string[] $drTarget */
        $drTarget = [];
        /** @var int[] $drOff */
        $drOff = [];
        /** @var int[] $drAdd */
        $drAdd = [];
        /** @var string[] $drIn the datum the word is in */
        $drIn = [];
        /** @var array<int, int> $zero offset → bytes */
        $zero = [];
        foreach ($pdOff as $name => $base) {
            foreach ($relocs[$name] ?? [] as $at => $target) {
                $drSec[] = self::DATARELRO;
                $drIn[] = $name;
                $drTarget[] = $target;
                $drOff[] = $base + $at;
                $drAdd[] = self::word($pd, $base + $at);
                $zero[$base + $at] = 8;
            }
        }
        $pd = self::zeroAt($pd, $zero);
        $zero = [];
        foreach ($rwOff as $name => $base) {
            foreach ($relocs[$name] ?? [] as $at => $target) {
                $drSec[] = self::DATA;
                $drIn[] = $name;
                $drTarget[] = $target;
                $drOff[] = $base + $at;
                $drAdd[] = self::word($rw, $base + $at);
                $zero[$base + $at] = 8;
            }
        }
        $rw = self::zeroAt($rw, $zero);

        // debug and unwind sections, after the fixed five: [name, type, flags, bytes, align, relocs]
        /** @var array<int, array{string, int, int, string, int}> $extra */
        $extra = [];
        /** @var array<string, int> $secIdx section name → index */
        $secIdx = ['text' => self::TEXT];
        /** @var array<int, array<int, array{int, int, string, int}>> $extraRel section index → [offset, kind, target, addend] */
        $extraRel = [];
        if ($dbg !== null) {
            [$eh, $ehRel] = Unwind::ehFrame($t);
            $i = 6;
            $extra[] = ['.eh_frame', Target::$x64 ? 0x70000001 : 1, 2, $eh, 8];
            foreach ($ehRel as [$at, $to]) {
                $extraRel[$i][] = [$at, -1, 'text', $to];
            }
            $dw = $split ? null : Dwarf::build($t, $dbg);
            foreach ($dw === null ? [] : ['line', 'info', 'abbrev', 'str', 'line_str'] as $k) {
                $secIdx[$k] = 6 + \count($extra);
                $extra[] = ['.debug_' . $k, 1, $k === 'str' || $k === 'line_str' ? 0x30 : 0, $dw->sections[$k], 1];
            }
            foreach ($dw === null ? [] : $dw->relocs as $k => $rows) {
                foreach ($rows as [$at, $size, $target, $add]) {
                    $extraRel[$secIdx[$k]][] = [$at, $size, $target, $add];
                }
            }
        }
        $nExtra = \count($extra);
        $fns = $t->symbols();
        /** @var array<string, int> $secOf `$split`: symbol → its section */
        $secOf = [];
        foreach ($split ? [$t->off, $roOff, $pdOff, $rwOff] : [] as $offs) {
            foreach ($offs as $name => $_) {
                $secOf[(string)$name] = 6 + $nExtra + \count($secOf);
            }
        }
        $nSplit = \count($secOf);
        $at = $split ? \array_flip($t->off) : [];
        foreach ($split ? $t->alias : [] as $name => $o) {
            // (one body under two names)
            $secOf[$name] = $secOf[(string)$at[$o]];
        }
        // section indexes: 1-5 fixed, 6.. extra, the split ones, then the rela sections, then symtab / strtab / shstrtab / GNU-stack
        $relaBase = 6 + $nExtra + $nSplit;

        // symtab: null, section symbols, local data, local functions (with a Debug), then globals
        $strtab = "\0";
        /** @var string[] $syms */
        $syms = [\str_repeat("\0", 24)];
        /** @var array<string, int> $symIdx */
        $symIdx = [];
        /** @var array<string, int> $secSym debug target → section symbol index */
        $secSym = [];
        $n = 1;
        foreach ($secIdx as $k => $sec) {
            $syms[] = \pack('VCCvPP', 0, 0x03, 0, $sec, 0, 0);
            $secSym[$k] = $n++;
        }
        /** @var array<string, bool> $isData */
        $isData = [];
        foreach ($roOff as $name => $_) {
            $isData[$name] = true;
        }
        foreach ($pdOff as $name => $_) {
            $isData[$name] = true;
        }
        foreach ($rwOff as $name => $_) {
            $isData[$name] = true;
        }
        foreach ($bssOff as $name => $_) {
            $isData[$name] = true;
        }
        if (!$shared) {
            $n = self::dataSyms($roOff, $data, $pdOff, $ptrData, $rwOff, $rwData, $bssOff, $bss, false, $strtab, $syms, $symIdx, $n, $secOf);
        }
        /** @var array<string, bool> $undef */
        $undef = [];
        foreach ($t->relocSym as $name) {
            if (!isset($fns[$name]) && !isset($isData[$name])) {
                $undef[$name] = true;
            }
        }
        foreach ($drTarget as $name) {
            if (!isset($fns[$name]) && !isset($isData[$name])) {
                $undef[$name] = true;
            }
        }
        $local = $dbg !== null && !$shared;
        $names = $local ? $dbg->symbolNames(\array_keys($fns), $undef + $exports + ['main' => true]) : [];
        foreach ($fns as $name => $o) {
            if ($local && $name !== 'main' && !isset($exports[$name])) {
                $syms[] = \pack('VCCvPP', \strlen($strtab), 0x02, 0, $secOf[$name] ?? self::TEXT, $split ? 0 : $o, $t->size[$name]);
                $strtab .= $names[$name] . "\0";
                $symIdx[$name] = $n++;
            }
        }
        $firstGlobal = $n;
        if ($shared) {
            $n = self::dataSyms($roOff, $data, $pdOff, $ptrData, $rwOff, $rwData, $bssOff, $bss, true, $strtab, $syms, $symIdx, $n);
        }
        foreach ($fns as $name => $o) {
            if (!$local || $name === 'main' || isset($exports[$name])) {
                $syms[] = \pack('VCCvPP', \strlen($strtab), 0x12, ($shared || $exports !== []) && $name !== 'main' ? 2 : 0, $secOf[$name] ?? self::TEXT, $split ? 0 : $o, $t->size[$name]);
                $strtab .= $name . "\0";
                $symIdx[$name] = $n++;
            }
        }
        foreach ($undef as $name => $_) {
            $plain = Target::plain($name);
            $syms[] = \pack('VCCvPP', \strlen($strtab), $plain === $name ? 0x10 : 0x20, 0, 0, 0, 0);
            $strtab .= $plain . "\0";
            $symIdx[$name] = $n++;
        }

        /** @var array<int, string> $relaSplit `$split`: section → RELA entries */
        $relaSplit = [];
        /** @var string[] $inOrder the functions by offset */
        $inOrder = $split ? \array_map(\strval(...), \array_keys($t->off)) : [];
        $starts = $split ? \array_values($t->off) : [];
        $cur = 0;
        $relaText = '';
        foreach ($t->relocAt as $i => $at) {
            if ($split) {
                while ($cur + 1 < \count($starts) && $starts[$cur + 1] <= ($at & Text::OFF_MASK)) {
                    $cur++;
                }
                $sec = $secOf[$inOrder[$cur]];
                $relaSplit[$sec] = ($relaSplit[$sec] ?? '') . Text::le64(($at & Text::OFF_MASK) - $starts[$cur]) . Text::le64(($symIdx[$t->relocSym[$i]] << 32) | Target::elfReloc(($at >> Text::TYPE_SHIFT) & Reloc::TYPE_MASK))
                    . Text::le64(Target::elfAddend() + ($at >> Text::TYPE_SHIFT >> Reloc::ADDEND_SHIFT));
                continue;
            }
            $relaText .= Text::le64($at & Text::OFF_MASK) . Text::le64(($symIdx[$t->relocSym[$i]] << 32) | Target::elfReloc(($at >> Text::TYPE_SHIFT) & Reloc::TYPE_MASK)) . Text::le64(Target::elfAddend() + ($at >> Text::TYPE_SHIFT >> Reloc::ADDEND_SHIFT));
        }
        $relaPd = '';
        $relaRw = '';
        foreach ($drTarget as $i => $target) {
            $sec = $secOf[$drIn[$i]] ?? 0;
            $e = Text::le64($drOff[$i] - ($sec === 0 ? 0 : ($drSec[$i] === self::DATARELRO ? $pdOff : $rwOff)[$drIn[$i]])) . Text::le64(($symIdx[$target] << 32) | Target::elfAbs64()) . Text::le64($drAdd[$i]);
            if ($sec !== 0) {
                $relaSplit[$sec] = ($relaSplit[$sec] ?? '') . $e;
            } elseif ($drSec[$i] === self::DATARELRO) {
                $relaPd .= $e;
            } else {
                $relaRw .= $e;
            }
        }
        /** @var array<int, string> $relaExtra section index → RELA entries */
        $relaExtra = [];
        foreach ($extraRel as $sec => $rows) {
            /** @var array<int, int> $zero */
            $zero = [];
            $e = '';
            foreach ($rows as [$at, $kind, $target, $add]) {
                $type = $kind === -1 ? (Target::$x64 ? 2 : 261) : ($kind === 8 ? Target::elfAbs64() : (Target::$x64 ? 10 : 258));
                $to = $secSym[$target];
                if ($split) {
                    // (an unwind entry's code address: from its function's symbol)
                    $lo = 0;
                    $hi = \count($starts) - 1;
                    while ($lo < $hi) {
                        $mid = ($lo + $hi + 1) >> 1;
                        if ($starts[$mid] <= $add) {
                            $lo = $mid;
                        } else {
                            $hi = $mid - 1;
                        }
                    }
                    $to = $symIdx[$inOrder[$lo]];
                    $add -= $starts[$lo];
                }
                $e .= Text::le64($at) . Text::le64(($to << 32) | $type) . Text::le64($add);
                $zero[$at] = $kind === 8 ? 8 : 4;
            }
            $extra[$sec - 6][3] = self::zeroAt($extra[$sec - 6][3], $zero);
            $relaExtra[$sec] = $e;
        }

        /** @var array<int, array{string, int, int, string, int, int, int, int}> $all [name, type, flags, bytes, align, link, info, entsize] */
        $all = [
            ['.text', 1, 6, $split ? '' : $text, Target::elfTextAlign(), 0, 0, 0],
            ['.rodata', 1, 2, $split ? '' : $ro, 8, 0, 0, 0],
            ['.data.rel.ro', 1, 3, $split ? '' : $pd, 8, 0, 0, 0],
            ['.data', 1, 3, $split ? '' : $rw, 8, 0, 0, 0],
            ['.bss', 8, 3, '', 16, 0, 0, 0],
        ];
        foreach ($extra as [$nm, $type, $flags, $bytes, $al]) {
            $all[] = [$nm, $type, $flags, $bytes, $al, 0, 0, $flags === 0x30 ? 1 : 0];
        }
        foreach ($split ? $t->off : [] as $name => $o) {
            $all[] = ['.text.f', 1, 6, \substr($text, $o, $t->size[$name]), Target::elfTextAlign(), 0, 0, 0];
        }
        foreach ($split ? [['.rodata.d', 2, $roOff, $ro, $data], ['.data.rel.ro.d', 3, $pdOff, $pd, $ptrData], ['.data.d', 3, $rwOff, $rw, $rwData]] : [] as [$nm, $flags, $offs, $bytes, $blobs]) {
            foreach ($offs as $name => $o) {
                $all[] = [$nm, 1, $flags, \substr($bytes, $o, \strlen($blobs[$name])), 8, 0, 0, 0];
            }
        }
        $symtabIdx = $relaBase + 3 + \count($relaExtra) + \count($relaSplit);
        $all[] = ['.rela.text', 4, 0x40, $relaText, 8, $symtabIdx, self::TEXT, 24];
        $all[] = ['.rela.data.rel.ro', 4, 0x40, $relaPd, 8, $symtabIdx, self::DATARELRO, 24];
        $all[] = ['.rela.data', 4, 0x40, $relaRw, 8, $symtabIdx, self::DATA, 24];
        foreach ($relaExtra as $sec => $e) {
            $all[] = ['.rela' . $extra[$sec - 6][0], 4, 0x40, $e, 8, $symtabIdx, $sec, 24];
        }
        foreach ($relaSplit as $sec => $e) {
            $all[] = ['.rela' . $all[$sec - 1][0], 4, 0x40, $e, 8, $symtabIdx, $sec, 24];
        }
        $all[] = ['.symtab', 2, 0, \implode('', $syms), 8, $symtabIdx + 1, $firstGlobal, 24];
        $all[] = ['.strtab', 3, 0, $strtab, 1, 0, 0, 0];
        $shstrIdx = \count($all) + 1;
        $all[] = ['.shstrtab', 3, 0, '', 1, 0, 0, 0];
        $all[] = ['.note.GNU-stack', 1, 0, '', 1, 0, 0, 0];
        $shstr = "\0";
        /** @var int[] $nameOff */
        $nameOff = [];
        /** @var array<string, int> $nameAt */
        $nameAt = [];
        foreach ($all as $i => $s) {
            if ($split && isset($nameAt[$s[0]])) {
                $nameOff[$i] = $nameAt[$s[0]];
                continue;
            }
            $nameAt[$s[0]] = \strlen($shstr);
            $nameOff[$i] = \strlen($shstr);
            $shstr .= $s[0] . "\0";
        }
        $all[$shstrIdx - 1][3] = $shstr;
        $body = '';
        $shdrs = \str_repeat("\0", 64);
        $pos = 64;
        foreach ($all as $i => [$nm, $type, $flags, $bytes, $al, $link, $info, $ent]) {
            self::section($body, $shdrs, $pos, $nameOff[$i], $type, $flags, $bytes, $type === 8 ? $bssLen : \strlen($bytes), $link, $info, $al, $ent);
        }
        $shoff = ($pos + 7) & ~7;
        $body .= \str_repeat("\0", $shoff - $pos);
        $hdr = "\x7fELF\x02\x01\x01\0" . \str_repeat("\0", 8)
            . \pack('vvVPPPVvvvvvv', 1, Target::elfMachine(), 1, 0, 0, $shoff, 0, 64, 0, 0, 64, \count($all) + 1, $shstrIdx);
        // (three writes, not one joined string: the body is the whole object)
        if (!\Manticore\write_file($path, $hdr) || !\Manticore\append_file_bytes($path, $body) || !\Manticore\append_file_bytes($path, $shdrs)) {
            throw new \RuntimeException("cannot write $path");
        }
    }

    /**
     * Local object symbols `l_<name>` of one section, appended to the symbol table.
     * @param array<string, int> $offs
     * @param array<string, string> $blobs
     * @param string[] $syms
     * @param array<string, int> $symIdx
     * @param array<string, int> $secOf
     */
    private static function localSyms(array $offs, array $blobs, int $sec, string &$strtab, array &$syms, array &$symIdx, int $n, bool $shared, array $secOf): int
    {
        foreach ($offs as $name => $o) {
            // (shared: a hidden global object symbol under its own name)
            $syms[] = \pack('VCCvPP', \strlen($strtab), $shared ? 0x11 : 0x01, $shared ? 2 : 0, $secOf[$name] ?? $sec, isset($secOf[$name]) ? 0 : $o, \strlen($blobs[$name]));
            $strtab .= ($shared ? '' : 'l_') . $name . "\0";
            $symIdx[$name] = $n++;
        }
        return $n;
    }

    /**
     * The data symbols of the four data sections: local `l_<name>`, or (`$shared`) hidden globals `<name>`.
     * @param array<string, int> $roOff
     * @param array<string, string> $data
     * @param array<string, int> $pdOff
     * @param array<string, string> $ptrData
     * @param array<string, int> $rwOff
     * @param array<string, string> $rwData
     * @param array<string, int> $bssOff
     * @param array<string, int> $bss
     * @param string[] $syms
     * @param array<string, int> $symIdx
     * @param array<string, int> $secOf symbol → the section it has for itself
     */
    private static function dataSyms(array $roOff, array $data, array $pdOff, array $ptrData, array $rwOff, array $rwData, array $bssOff, array $bss,
                                     bool $shared, string &$strtab, array &$syms, array &$symIdx, int $n, array $secOf = []): int
    {
        $n = self::localSyms($roOff, $data, self::RODATA, $strtab, $syms, $symIdx, $n, $shared, $secOf);
        $n = self::localSyms($pdOff, $ptrData, self::DATARELRO, $strtab, $syms, $symIdx, $n, $shared, $secOf);
        $n = self::localSyms($rwOff, $rwData, self::DATA, $strtab, $syms, $symIdx, $n, $shared, $secOf);
        foreach ($bssOff as $name => $o) {
            $syms[] = \pack('VCCvPP', \strlen($strtab), $shared ? 0x11 : 0x01, $shared ? 2 : 0, self::BSS, $o, $bss[$name]);
            $strtab .= ($shared ? '' : 'l_') . $name . "\0";
            $symIdx[$name] = $n++;
        }
        return $n;
    }

    /** Append one section's bytes (aligned) to `$body` and its header to `$shdrs`; a NOBITS section (type 8) has no bytes. */
    private static function section(string &$body, string &$shdrs, int &$pos, int $name, int $type, int $flags,
                                    string $bytes, int $size, int $link, int $info, int $align, int $ent): void
    {
        $off = $type === 8 ? 0 : $pos;
        if ($type !== 8 && $size > 0) {
            $pad = (-$pos) & ($align - 1);
            $body .= \str_repeat("\0", $pad) . $bytes;
            $pos += $pad;
            $off = $pos;
            $pos += $size;
        }
        $shdrs .= \pack('VVPPPPVVPP', $name, $type, $flags, 0, $off, $size, $link, $info, $align, $ent);
    }

    /**
     * `$s` with `$zero[offset]` bytes zeroed at each offset, in one pass (a copy of the section per relocation took minutes on src/).
     * @param array<int, int> $zero
     */
    private static function zeroAt(string $s, array $zero): string
    {
        \ksort($zero);
        $out = '';
        $p = 0;
        foreach ($zero as $at => $n) {
            $out .= \substr($s, $p, $at - $p) . \str_repeat("\0", $n);
            $p = $at + $n;
        }
        return $out . \substr($s, $p);
    }

    private static function word(string $s, int $at): int
    {
        $w = 0;
        for ($k = 7; $k >= 0; $k--) {
            $w = ($w << 8) | \ord($s[$at + $k]);
        }
        return $w;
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
     * Each symbol's offset in {@see blob}'s output (a result, not a by-reference array: see the Mach-O writer).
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
}
