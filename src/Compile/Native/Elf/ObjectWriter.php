<?php

namespace Compile\Native\Elf;

use Compile\Native\Arm64\Encoder;
use Compile\Native\Arm64\Inst;
use Compile\Native\Arm64\Reloc;

/**
 * Writes an aarch64 ELF64 ET_REL: .text, .rodata (8-aligned blobs), .data.rel.ro (pointer-bearing
 * read-only data), .data, .bss (16-aligned), .rela.text / .rela.data.rel.ro / .rela.data, .symtab,
 * .strtab, .shstrtab, .note.GNU-stack. Data symbols are local `l_<name>`, functions global, calls to
 * libc undefined global. Relocations are RELA: the addend lives in the entry, the patched word is zero.
 * Same input contract as {@see \Compile\Native\MachO\ObjectWriter::writeObject}.
 */
final class ObjectWriter
{
    private const R_ABS64 = 257;
    private const R_ADR_PREL_PG_HI21 = 275;
    private const R_ADD_ABS_LO12_NC = 277;
    private const R_CALL26 = 283;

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
     */
    public static function writeObject(string $path, array $functions, array $data, array $bss = [],
                                       array $ptrData = [], array $rwData = [], array $relocs = []): void
    {
        $enc = new Encoder();
        $text = '';
        /** @var array<string, int> $fnOff */
        $fnOff = [];
        /** @var array<string, int> $fnSize */
        $fnSize = [];
        /** @var array<int, string> $relSym */
        $relSym = [];
        /** @var array<int, int> $relAddr */
        $relAddr = [];
        /** @var array<int, int> $relType */
        $relType = [];
        foreach ($functions as $name => $insts) {
            $fnOff[$name] = \strlen($text);
            $code = $enc->encode($insts);
            $fnSize[$name] = \strlen($code);
            foreach ($enc->relocs as $rl) {
                $relSym[] = $rl->sym;
                $relAddr[] = \strlen($text) + $rl->offset;
                $relType[] = $rl->type === Reloc::BRANCH26 ? self::R_CALL26
                    : ($rl->type === Reloc::PAGE21 ? self::R_ADR_PREL_PG_HI21 : self::R_ADD_ABS_LO12_NC);
            }
            $text .= $code;
        }

        /** @var array<string, int> $roOff */
        $roOff = [];
        $ro = self::blob($data, $roOff);
        /** @var array<string, int> $pdOff */
        $pdOff = [];
        $pd = self::blob($ptrData, $pdOff);
        /** @var array<string, int> $rwOff */
        $rwOff = [];
        $rw = self::blob($rwData, $rwOff);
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
        foreach ($pdOff as $name => $base) {
            foreach ($relocs[$name] ?? [] as $at => $target) {
                $drSec[] = self::DATARELRO;
                $drTarget[] = $target;
                $drOff[] = $base + $at;
                $drAdd[] = self::word($pd, $base + $at);
                $pd = \substr_replace($pd, "\0\0\0\0\0\0\0\0", $base + $at, 8);
            }
        }
        foreach ($rwOff as $name => $base) {
            foreach ($relocs[$name] ?? [] as $at => $target) {
                $drSec[] = self::DATA;
                $drTarget[] = $target;
                $drOff[] = $base + $at;
                $drAdd[] = self::word($rw, $base + $at);
                $rw = \substr_replace($rw, "\0\0\0\0\0\0\0\0", $base + $at, 8);
            }
        }

        // symtab: null, locals (data), then globals (functions, undefined)
        $strtab = "\0";
        /** @var string[] $syms */
        $syms = [\str_repeat("\0", 24)];
        /** @var array<string, int> $symIdx */
        $symIdx = [];
        $n = 1;
        $n = self::localSyms($roOff, $data, self::RODATA, $strtab, $syms, $symIdx, $n);
        $n = self::localSyms($pdOff, $ptrData, self::DATARELRO, $strtab, $syms, $symIdx, $n);
        $n = self::localSyms($rwOff, $rwData, self::DATA, $strtab, $syms, $symIdx, $n);
        foreach ($bssOff as $name => $o) {
            $syms[] = \pack('VCCvPP', \strlen($strtab), 0x01, 0, self::BSS, $o, $bss[$name]);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $firstGlobal = $n;
        foreach ($fnOff as $name => $o) {
            $syms[] = \pack('VCCvPP', \strlen($strtab), 0x12, 0, self::TEXT, $o, $fnSize[$name]);
            $strtab .= $name . "\0";
            $symIdx[$name] = $n++;
        }
        /** @var string[] $targets */
        $targets = $relSym;
        foreach ($drTarget as $t) {
            $targets[] = $t;
        }
        foreach ($targets as $name) {
            if (isset($symIdx[$name])) {
                continue;
            }
            $syms[] = \pack('VCCvPP', \strlen($strtab), 0x10, 0, 0, 0, 0);
            $strtab .= $name . "\0";
            $symIdx[$name] = $n++;
        }

        $relaText = '';
        foreach ($relSym as $i => $name) {
            $relaText .= \pack('PPP', $relAddr[$i], ($symIdx[$name] << 32) | $relType[$i], 0);
        }
        $relaPd = '';
        $relaRw = '';
        foreach ($drTarget as $i => $target) {
            $e = \pack('PPP', $drOff[$i], ($symIdx[$target] << 32) | self::R_ABS64, $drAdd[$i]);
            if ($drSec[$i] === self::DATARELRO) {
                $relaPd .= $e;
            } else {
                $relaRw .= $e;
            }
        }
        // section table
        $shstr = "\0";
        $names = ['.text', '.rodata', '.data.rel.ro', '.data', '.bss', '.rela.text', '.rela.data.rel.ro', '.rela.data',
            '.symtab', '.strtab', '.shstrtab', '.note.GNU-stack'];
        /** @var array<string, int> $nameOff */
        $nameOff = [];
        foreach ($names as $nm) {
            $nameOff[$nm] = \strlen($shstr);
            $shstr .= $nm . "\0";
        }
        $symtab = \implode('', $syms);
        $body = '';
        $shdrs = \str_repeat("\0", 64);
        $pos = 64;
        self::section($body, $shdrs, $pos, $nameOff['.text'], 1, 6, $text, \strlen($text), 0, 0, 4, 0);
        self::section($body, $shdrs, $pos, $nameOff['.rodata'], 1, 2, $ro, \strlen($ro), 0, 0, 8, 0);
        self::section($body, $shdrs, $pos, $nameOff['.data.rel.ro'], 1, 3, $pd, \strlen($pd), 0, 0, 8, 0);
        self::section($body, $shdrs, $pos, $nameOff['.data'], 1, 3, $rw, \strlen($rw), 0, 0, 8, 0);
        self::section($body, $shdrs, $pos, $nameOff['.bss'], 8, 3, '', $bssLen, 0, 0, 16, 0);
        self::section($body, $shdrs, $pos, $nameOff['.rela.text'], 4, 0x40, $relaText, \strlen($relaText), 9, self::TEXT, 8, 24);
        self::section($body, $shdrs, $pos, $nameOff['.rela.data.rel.ro'], 4, 0x40, $relaPd, \strlen($relaPd), 9, self::DATARELRO, 8, 24);
        self::section($body, $shdrs, $pos, $nameOff['.rela.data'], 4, 0x40, $relaRw, \strlen($relaRw), 9, self::DATA, 8, 24);
        self::section($body, $shdrs, $pos, $nameOff['.symtab'], 2, 0, $symtab, \strlen($symtab), 10, $firstGlobal, 8, 24);
        self::section($body, $shdrs, $pos, $nameOff['.strtab'], 3, 0, $strtab, \strlen($strtab), 0, 0, 1, 0);
        self::section($body, $shdrs, $pos, $nameOff['.shstrtab'], 3, 0, $shstr, \strlen($shstr), 0, 0, 1, 0);
        self::section($body, $shdrs, $pos, $nameOff['.note.GNU-stack'], 1, 0, '', 0, 0, 0, 1, 0);
        $shoff = ($pos + 7) & ~7;
        $body .= \str_repeat("\0", $shoff - $pos);
        $hdr = "\x7fELF\x02\x01\x01\0" . \str_repeat("\0", 8)
            . \pack('vvVPPPVvvvvvv', 1, 183, 1, 0, 0, $shoff, 0, 64, 0, 0, 64, 13, 11);
        if (\file_put_contents($path, $hdr . $body . $shdrs) === false) {
            throw new \RuntimeException("cannot write $path");
        }
    }

    /**
     * Local object symbols `l_<name>` of one section, appended to the symbol table.
     * @param array<string, int> $offs
     * @param array<string, string> $blobs
     * @param string[] $syms
     * @param array<string, int> $symIdx
     */
    private static function localSyms(array $offs, array $blobs, int $sec, string &$strtab, array &$syms, array &$symIdx, int $n): int
    {
        foreach ($offs as $name => $o) {
            $syms[] = \pack('VCCvPP', \strlen($strtab), 0x01, 0, $sec, $o, \strlen($blobs[$name]));
            $strtab .= 'l_' . $name . "\0";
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

    private static function word(string $s, int $at): int
    {
        $w = 0;
        for ($k = 7; $k >= 0; $k--) {
            $w = ($w << 8) | \ord($s[$at + $k]);
        }
        return $w;
    }

    /**
     * Concatenate 8-aligned blobs, recording each symbol's offset.
     * @param array<string, string> $blobs
     * @param array<string, int> $off
     */
    private static function blob(array $blobs, array &$off): string
    {
        $s = '';
        foreach ($blobs as $name => $bytes) {
            $s .= \str_repeat("\0", (-\strlen($s)) & 7);
            $off[$name] = \strlen($s);
            $s .= $bytes;
        }
        return $s;
    }
}
