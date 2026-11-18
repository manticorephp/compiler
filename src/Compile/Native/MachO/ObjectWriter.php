<?php

namespace Compile\Native\MachO;

use Compile\Native\Inst;
use Compile\Native\Target;

/**
 * Writes an arm64 or x86_64 ({@see Target}) MH_OBJECT: __TEXT,__text, __TEXT,__const (8-aligned read-only
 * blobs), __DATA,__const (pointer-bearing read-only data: class descriptors, dispatch
 * tables), __DATA,__data (initialised writable data) and __DATA,__bss (zero-filled,
 * 16-aligned). Data symbols are local `l_<name>`. A pointer word inside the two
 * __DATA sections is an ARM64_RELOC_UNSIGNED / X86_64_RELOC_UNSIGNED (8 bytes, extern; the word's bytes are the addend)
 * against a data or function symbol.
 */
final class ObjectWriter
{
    private const HEADER = 32;
    private const CMDS = 600;

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data symbol → bytes
     * @param array<string, int> $bss symbol → size
     * @param array<string, string> $ptrData symbol → bytes (__DATA,__const)
     * @param array<string, string> $rwData symbol → bytes (__DATA,__data)
     * @param array<string, array<int, string>> $relocs data symbol → byte offset → target symbol
     */
    public static function writeObject(string $path, array $functions, array $data, array $bss = [],
                                       array $ptrData = [], array $rwData = [], array $relocs = []): void
    {
        $enc = Target::encoder();
        $text = '';
        /** @var array<string, int> $fnOff */
        $fnOff = [];
        /** @var array<int, string> $relSym */
        $relSym = [];
        /** @var array<int, int> $relAddr */
        $relAddr = [];
        /** @var array<int, int> $relType */
        $relType = [];
        foreach ($functions as $name => $insts) {
            $fnOff[$name] = \strlen($text);
            try {
                $code = $enc->encode($insts);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (in function `' . $name . '`)');
            }
            foreach ($enc->relocs() as $rl) {
                $relSym[] = $rl->sym;
                $relAddr[] = \strlen($text) + $rl->offset;
                $relType[] = $rl->type;
            }
            $text .= $code;
        }

        $textPad = (-\strlen($text)) & 7;
        $text .= \str_repeat("\0", $textPad);
        /** @var array<string, int> $csOff */
        $csOff = [];
        $cstr = self::blob($data, $csOff);
        /** @var array<string, int> $pdOff */
        $pdOff = [];
        $pdat = self::blob($ptrData, $pdOff);
        /** @var array<string, int> $rwOff */
        $rwOff = [];
        $rdat = self::blob($rwData, $rwOff);

        $tLen = \strlen($text);
        $cLen = \strlen($cstr);
        $pAddr = ($tLen + $cLen + 7) & ~7;
        $pLen = \strlen($pdat);
        $rAddr = ($pAddr + $pLen + 7) & ~7;
        $rLen = \strlen($rdat);
        $bssAddr = ($rAddr + $rLen + 15) & ~15;

        $strtab = "\0";
        /** @var array<int, string> $nlist */
        $nlist = [];
        /** @var array<string, int> $symIdx */
        $symIdx = [];
        $n = 0;
        foreach ($csOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 2, 0, $tLen + $o);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        foreach ($pdOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 3, 0, $pAddr + $o);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        foreach ($rwOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 4, 0, $rAddr + $o);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $bssLen = 0;
        foreach ($bss as $name => $size) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 5, 0, $bssAddr + $bssLen);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
            $bssLen += ($size + 15) & ~15;
        }
        $nLocal = $n;
        foreach ($fnOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0F, 1, 0, $o);
            $strtab .= '_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $nExt = $n - $nLocal;
        /** @var string[] $targets */
        $targets = $relSym;
        foreach ($relocs as $rows) {
            foreach ($rows as $t) {
                $targets[] = $t;
            }
        }
        foreach ($targets as $name) {
            if (isset($symIdx[$name])) {
                continue;
            }
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x01, 0, 0, 0);
            $strtab .= '_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $nUndef = $n - $nLocal - $nExt;

        $relocs0 = '';
        foreach ($relSym as $i => $name) {
            $word = $symIdx[$name] | (1 << 27) | Target::machoReloc($relType[$i]);
            $relocs0 .= \pack('VV', $relAddr[$i], $word);
        }
        $relocsP = self::dataRelocs($pdOff, $relocs, $symIdx);
        $relocsR = self::dataRelocs($rwOff, $relocs, $symIdx);
        $nP = \intdiv(\strlen($relocsP), 8);
        $nR = \intdiv(\strlen($relocsR), 8);

        $textOff = self::HEADER + self::CMDS;
        $relOff = ($textOff + $rAddr + $rLen + 3) & ~3;
        $relOffP = $relOff + \strlen($relocs0);
        $relOffR = $relOffP + \strlen($relocsP);
        $symOff = ($relOffR + \strlen($relocsR) + 7) & ~7;
        $strOff = $symOff + 16 * $n;
        $strPad = (-\strlen($strtab)) & 7;
        $strtab .= \str_repeat("\0", $strPad);

        $out = \pack('VVVVVVVV', 0xFEEDFACF, Target::machoCpuType(), Target::machoCpuSubtype(), 1, 4, self::CMDS, 0x2000, 0);
        $out .= \pack('VV', 0x19, 72 + 400) . \str_repeat("\0", 16)
            . \pack('PPPPVVVV', 0, $bssAddr + $bssLen, $textOff, $rAddr + $rLen, 7, 7, 5, 0);
        $out .= self::sect('__text', '__TEXT', 0, $tLen, $textOff, Target::machoTextAlign(), $relOff, \count($relSym), 0x80000400);
        $out .= self::sect('__const', '__TEXT', $tLen, $cLen, $textOff + $tLen, 3, 0, 0, 0);
        $out .= self::sect('__const', '__DATA', $pAddr, $pLen, $textOff + $pAddr, 3, $nP > 0 ? $relOffP : 0, $nP, 0);
        $out .= self::sect('__data', '__DATA', $rAddr, $rLen, $textOff + $rAddr, 3, $nR > 0 ? $relOffR : 0, $nR, 0);
        $out .= self::sect('__bss', '__DATA', $bssAddr, $bssLen, 0, 4, 0, 0, 0x1);
        $out .= \pack('VVVVVV', 0x32, 24, 1, 0x000B0000, 0x000B0000, 0);
        $out .= \pack('VVVVVV', 0x2, 24, $symOff, $n, $strOff, \strlen($strtab));
        $out .= \pack('VVVVVVVV', 0xB, 80, 0, $nLocal, $nLocal, $nExt, $nLocal + $nExt, $nUndef)
            . \str_repeat("\0", 48);
        $out .= $text . $cstr;
        $out .= \str_repeat("\0", $textOff + $pAddr - \strlen($out)) . $pdat;
        $out .= \str_repeat("\0", $textOff + $rAddr - \strlen($out)) . $rdat;
        $out .= \str_repeat("\0", $relOff - \strlen($out)) . $relocs0 . $relocsP . $relocsR;
        $out .= \str_repeat("\0", $symOff - \strlen($out)) . \implode('', $nlist);
        $out .= $strtab;
        if (\file_put_contents($path, $out) === false) {
            throw new \RuntimeException("cannot write $path");
        }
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
                $s .= \pack('VV', $base + $at, $symIdx[$target] | (3 << 25) | (1 << 27));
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
