<?php

namespace Compile\Native\MachO;

use Compile\Native\Arm64\Encoder;
use Compile\Native\Arm64\Inst;

/**
 * Writes an arm64 MH_OBJECT: __TEXT,__text, __TEXT,__const (8-aligned read-only
 * blobs) and __DATA,__bss (zero-filled, 16-aligned); data symbols are local `l_<name>`.
 */
final class ObjectWriter
{
    private const HEADER = 32;
    private const CMDS = 440;

    /**
     * @param array<string, Inst[]> $functions
     * @param array<string, string> $data symbol → bytes
     * @param array<string, int> $bss symbol → size
     */
    public static function writeObject(string $path, array $functions, array $data, array $bss = []): void
    {
        $enc = new Encoder();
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
            $code = $enc->encode($insts);
            foreach ($enc->relocs as $rl) {
                $relSym[] = $rl->sym;
                $relAddr[] = \strlen($text) + $rl->offset;
                $relType[] = $rl->type;
            }
            $text .= $code;
        }

        $textPad = (-\strlen($text)) & 7;
        $text .= \str_repeat("\0", $textPad);
        $cstr = '';
        /** @var array<string, int> $csOff */
        $csOff = [];
        foreach ($data as $name => $bytes) {
            $cstr .= \str_repeat("\0", (-\strlen($cstr)) & 7);
            $csOff[$name] = \strlen($cstr);
            $cstr .= $bytes;
        }

        $strtab = "\0";
        /** @var array<int, string> $nlist */
        $nlist = [];
        /** @var array<string, int> $symIdx */
        $symIdx = [];
        $n = 0;
        foreach ($csOff as $name => $o) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 2, 0, \strlen($text) + $o);
            $strtab .= 'l_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $bssAddr = (\strlen($text) + \strlen($cstr) + 15) & ~15;
        $bssLen = 0;
        foreach ($bss as $name => $size) {
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x0E, 3, 0, $bssAddr + $bssLen);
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
        foreach ($relSym as $name) {
            if (isset($symIdx[$name])) {
                continue;
            }
            $nlist[] = \pack('VCCvP', \strlen($strtab), 0x01, 0, 0, 0);
            $strtab .= '_' . $name . "\0";
            $symIdx[$name] = $n++;
        }
        $nUndef = $n - $nLocal - $nExt;

        $relocs = '';
        foreach ($relSym as $i => $name) {
            $type = $relType[$i];
            $pcrel = $type === 4 ? 0 : 1;
            $word = $symIdx[$name] | ($pcrel << 24) | (2 << 25) | (1 << 27) | ($type << 28);
            $relocs .= \pack('VV', $relAddr[$i], $word);
        }

        $tLen = \strlen($text);
        $cLen = \strlen($cstr);
        $textOff = self::HEADER + self::CMDS;
        $cstrOff = $textOff + $tLen;
        $relOff = ($cstrOff + $cLen + 3) & ~3;
        $symOff = ($relOff + \strlen($relocs) + 7) & ~7;
        $strOff = $symOff + 16 * $n;
        $strPad = (-\strlen($strtab)) & 7;
        $strtab .= \str_repeat("\0", $strPad);

        $out = \pack('VVVVVVVV', 0xFEEDFACF, 0x0100000C, 0, 1, 4, self::CMDS, 0x2000, 0);
        $out .= \pack('VV', 0x19, 72 + 240) . \str_repeat("\0", 16)
            . \pack('PPPPVVVV', 0, $bssAddr + $bssLen, $textOff, $tLen + $cLen, 7, 7, 3, 0);
        $out .= self::sect('__text', '__TEXT', 0, $tLen, $textOff, 2, $relOff, \count($relSym), 0x80000400);
        $out .= self::sect('__const', '__TEXT', $tLen, $cLen, $cstrOff, 3, 0, 0, 0);
        $out .= self::sect('__bss', '__DATA', $bssAddr, $bssLen, 0, 4, 0, 0, 0x1);
        $out .= \pack('VVVVVV', 0x32, 24, 1, 0x000B0000, 0x000B0000, 0);
        $out .= \pack('VVVVVV', 0x2, 24, $symOff, $n, $strOff, \strlen($strtab));
        $out .= \pack('VVVVVVVV', 0xB, 80, 0, $nLocal, $nLocal, $nExt, $nLocal + $nExt, $nUndef)
            . \str_repeat("\0", 48);
        $out .= $text . $cstr;
        $out .= \str_repeat("\0", $relOff - \strlen($out)) . $relocs;
        $out .= \str_repeat("\0", $symOff - \strlen($out)) . \implode('', $nlist);
        $out .= $strtab;
        if (\file_put_contents($path, $out) === false) {
            throw new \RuntimeException("cannot write $path");
        }
    }

    private static function sect(string $name, string $seg, int $addr, int $size, int $off, int $align, int $relOff, int $nrel, int $flags): string
    {
        return \str_pad($name, 16, "\0") . \str_pad($seg, 16, "\0")
            . \pack('PPVVVVVVVV', $addr, $size, $off, $align, $relOff, $nrel, $flags, 0, 0, 0);
    }
}
