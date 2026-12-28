<?php

namespace Compile\Native\X64;

use Compile\Native\CodeEncoder;
use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\Reloc;

/**
 * One function's {@see InstList} → x86_64 machine code plus relocations. REX / ModRM / SIB by hand; every branch is
 * rel32 (no relaxation), resolved here; `call sym` and `lea r, [rip + sym]` leave a relocation with a zero
 * field (Mach-O: implicit addend 0; ELF: the writer's RELA addend -4). Op table: docs/design/native/amd64.md.
 */
final class Encoder implements CodeEncoder
{
    /** the op names the encoder's switch dispatches on, as small ints (a switch over strings compares loosely, case by case) */
    private const OPS = ['mov' => 1, 'movi' => 2, 'zero' => 3, 'imul' => 4, 'cqo' => 5, 'setcc' => 6, 'movzxb' => 7, 'cmov' => 8, 'btc' => 9, 'btr' => 10, 'calli' => 11, 'ret' => 12, 'ud2' => 13, 'push' => 14, 'pop' => 15, 'ld' => 16, 'st' => 17, 'lea' => 18, 'ldb' => 19, 'stb' => 20, 'ldsd' => 21, 'stsd' => 22, 'cvtsi2sd' => 23, 'cvttsd2si' => 24, 'movq_xr' => 25, 'movq_rx' => 26, 'roundsd' => 27, 'pmovmskb' => 28, 'pshufd' => 29, 'movdqu_ld' => 30, 'movdqu_st' => 31, 'bsf' => 32, 'pshuflw' => 33, 'pshufhw' => 34, 'psrlwi' => 35, 'psllwi' => 36, 'ldx' => 37, 'stx' => 38, 'leax' => 39, 'ldsdx' => 40, 'stsdx' => 41];
    /** @var list<int> relocations of the last {@see encode}: byte offset, target symbol, type (parallel lists) */
    private array $relocOff = [];
    /** @var list<string> */
    private array $relocSym = [];
    /** @var list<int> */
    private array $relocType = [];
    /** @var list<int> `loc` / `cfi` marks of the last {@see encode}: byte offset, mark */
    private array $markOff = [];
    /** @var list<Inst> */
    private array $markIn = [];

    /** @return list<int> */
    public function relocOff(): array
    {
        return $this->relocOff;
    }

    /** @return list<string> */
    public function relocSym(): array
    {
        return $this->relocSym;
    }

    /** @return list<int> */
    public function relocType(): array
    {
        return $this->relocType;
    }

    /** @return list<int> */
    public function markOff(): array
    {
        return $this->markOff;
    }

    /** @return list<Inst> */
    public function markIn(): array
    {
        return $this->markIn;
    }

    private function reloc(int $off, string $sym, int $type): void
    {
        $this->relocOff[] = $off;
        $this->relocSym[] = $sym;
        $this->relocType[] = $type;
    }

    /** two-address GPR ALU: opcode of `op r/m64, r64` */
    private const ALU = ['add' => "\x01", 'or' => "\x09", 'and' => "\x21", 'sub' => "\x29", 'xor' => "\x31",
        'cmp' => "\x39", 'test' => "\x85"];
    /** `op r/m64, imm`: ModRM.reg extension */
    private const ALUI = ['addi' => 0, 'ori' => 1, 'andi' => 4, 'subi' => 5, 'xori' => 6, 'cmpi' => 7];
    private const SHI = ['shli' => 4, 'shri' => 5, 'sari' => 7];
    private const SHCL = ['shl' => 4, 'shr' => 5, 'sar' => 7];
    private const F7 = ['not' => 2, 'neg' => 3, 'mul1' => 4, 'imul1' => 5, 'idiv' => 7];
    /** scalar double ops `op xmm, xmm/m64` with their prefix */
    private const SSE = ['addsd' => "\xF2\x0F\x58", 'mulsd' => "\xF2\x0F\x59", 'subsd' => "\xF2\x0F\x5C",
        'divsd' => "\xF2\x0F\x5E", 'sqrtsd' => "\xF2\x0F\x51", 'ucomisd' => "\x66\x0F\x2E", 'xorpd' => "\x66\x0F\x57",
        'movaps' => "\x0F\x28",
        // SSE2 packed integer (two-address: `op xmm, xmm`)
        'pcmpeqb' => "\x66\x0F\x74", 'pcmpgtb' => "\x66\x0F\x64", 'pcmpeqd' => "\x66\x0F\x76", 'pand' => "\x66\x0F\xDB", 'pandn' => "\x66\x0F\xDF",
        'por' => "\x66\x0F\xEB", 'pxor' => "\x66\x0F\xEF", 'punpcklbw' => "\x66\x0F\x60", 'punpcklwd' => "\x66\x0F\x61",
        'punpcklqdq' => "\x66\x0F\x6C", 'psubb' => "\x66\x0F\xF8", 'psadbw' => "\x66\x0F\xF6",
        'pmaxub' => "\x66\x0F\xDE", 'pminub' => "\x66\x0F\xDA"];

    public function encode(InstList $insts): string
    {
        $this->relocOff = [];
        $this->relocSym = [];
        $this->relocType = [];
        $this->markOff = [];
        $this->markIn = [];
        /** @var array<string, int> $labels */
        $labels = [];
        /** @var array<int, string> $fix byte offset of a rel32 field → label */
        $fix = [];
        $out = '';
        $c = $insts->count();
        for ($i = 0; $i < $c; $i++) {
            $op = $insts->op[$i];
            if ($op === 'label') {
                $labels[$insts->sym[$i]] = \strlen($out);
                continue;
            }
            if ($op === 'note') {
                continue;
            }
            if ($op === 'jmp' || $op === 'jcc') {
                $out .= $op === 'jmp' ? "\xE9" : "\x0F" . \chr(0x80 | $insts->imm[$i]);
                $fix[\strlen($out)] = $insts->sym[$i];
                $out .= "\0\0\0\0";
                continue;
            }
            if ($op === 'call') {
                $out .= "\xE8";
                $this->reloc(\strlen($out), $insts->sym[$i], Reloc::X64_BRANCH);
                $out .= "\0\0\0\0";
                continue;
            }
            $in = $insts->at($i);
            if ($op === 'loc' || $op === 'cfi') {
                $this->markOff[] = \strlen($out);
                $this->markIn[] = $in;
                continue;
            }
            if ($op === 'learip') {
                $d = $in->r[0];
                $out .= \chr(0x48 | (($d >> 3) << 2)) . "\x8D" . \chr((($d & 7) << 3) | 5);
                $this->reloc(\strlen($out), $in->sym, Reloc::X64_PCREL);
                $out .= "\0\0\0\0";
                continue;
            }
            try {
                $out .= self::inst($in);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (x64 op `' . $op . '`)');
            }
        }
        foreach ($fix as $at => $l) {
            if (!isset($labels[$l])) {
                throw new \LogicException('x64 encoder: unbound label ' . $l);
            }
            $out = \substr_replace($out, \pack('V', ($labels[$l] - $at - 4) & 0xFFFFFFFF), $at, 4);
        }
        return $out;
    }

    /**
     * prefix + REX + opcode + ModRM for `reg` and a register `rm` (`$mem` false) or `[rm + disp]`.
     * `$byte`: an 8-bit register operand in 4–7 (spl bpl sil dil) needs a REX even without other bits;
     * bit 0 = the rm operand is a byte register, bit 1 = reg is.
     */
    private static function e(string $pre, bool $w, string $opc, int $reg, int $rm, bool $mem = false, int $disp = 0, int $byte = 0): string
    {
        $rex = 0x40 | ($w ? 8 : 0) | (($reg >> 3) << 2) | ($rm >> 3);
        $force = (($byte & 1) !== 0 && !$mem && $rm >= 4 && $rm <= 7) || (($byte & 2) !== 0 && $reg >= 4 && $reg <= 7);
        $s = $pre . ($rex !== 0x40 || $force ? \chr($rex) : '') . $opc;
        if (!$mem) {
            return $s . \chr(0xC0 | (($reg & 7) << 3) | ($rm & 7));
        }
        if ($disp < -2147483648 || $disp > 2147483647) {
            throw new \LogicException("displacement out of range: $disp");
        }
        $r = ($reg & 7) << 3;
        $sib = ($rm & 7) === 4 ? "\x24" : '';
        if ($disp === 0 && ($rm & 7) !== 5) {
            return $s . \chr($r | ($rm & 7)) . $sib;
        }
        if ($disp >= -128 && $disp <= 127) {
            return $s . \chr(0x40 | $r | ($rm & 7)) . $sib . \chr($disp & 0xFF);
        }
        return $s . \chr(0x80 | $r | ($rm & 7)) . $sib . \pack('V', $disp & 0xFFFFFFFF);
    }

    /** `reg` and `[r1 + r2 * 2^s + disp]` (`$imm` = s | disp << 4); r2 is never rsp. @param int[] $r */
    private static function sib(string $pre, bool $w, string $opc, array $r, int $imm): string
    {
        $disp = $imm >> 4;
        if ($disp < -2147483648 || $disp > 2147483647) {
            throw new \LogicException("displacement out of range: $disp");
        }
        $rex = 0x40 | ($w ? 8 : 0) | (($r[0] >> 3) << 2) | (($r[2] >> 3) << 1) | ($r[1] >> 3);
        $s = $pre . ($rex !== 0x40 ? \chr($rex) : '') . $opc;
        $reg = ($r[0] & 7) << 3;
        $sib = \chr((($imm & 3) << 6) | (($r[2] & 7) << 3) | ($r[1] & 7));
        if ($disp === 0 && ($r[1] & 7) !== 5) {
            return $s . \chr($reg | 4) . $sib;
        }
        if ($disp >= -128 && $disp <= 127) {
            return $s . \chr(0x44 | $reg) . $sib . \chr($disp & 0xFF);
        }
        return $s . \chr(0x84 | $reg) . $sib . \pack('V', $disp & 0xFFFFFFFF);
    }

    private static function inst(Inst $in): string
    {
        $r = $in->r;
        $imm = $in->imm;
        $op = $in->op;
        if (isset(self::ALU[$op])) {
            return self::e('', true, self::ALU[$op], $r[1], $r[0]);
        }
        if (isset(self::ALUI[$op])) {
            if ($imm >= -128 && $imm <= 127) {
                return self::e('', true, "\x83", self::ALUI[$op], $r[0]) . \chr($imm & 0xFF);
            }
            if ($r[0] === 0) {
                return "\x48" . \chr((self::ALUI[$op] << 3) | 5) . \pack('V', $imm & 0xFFFFFFFF);
            }
            return self::e('', true, "\x81", self::ALUI[$op], $r[0]) . \pack('V', $imm & 0xFFFFFFFF);
        }
        if (isset(self::SHI[$op])) {
            if ($imm < 0 || $imm > 63) {
                throw new \LogicException("shift out of range: $imm");
            }
            return self::e('', true, "\xC1", self::SHI[$op], $r[0]) . \chr($imm & 63);
        }
        if (isset(self::SHCL[$op])) {
            return self::e('', true, "\xD3", self::SHCL[$op], $r[0]);
        }
        if (isset(self::F7[$op])) {
            return self::e('', true, "\xF7", self::F7[$op], $r[0]);
        }
        if (isset(self::SSE[$op])) {
            $o = self::SSE[$op];
            $n = $op === 'movaps' ? 0 : 1;
            return self::e(\substr($o, 0, $n), false, \substr($o, $n), $r[0], $r[1]);
        }
        switch (self::OPS[$op] ?? 0) {
            case 1:
                return self::e('', true, "\x89", $r[1], $r[0]);
            case 2:
                $d = $r[0];
                if ($imm >= 0 && $imm <= 0xFFFFFFFF) {
                    return ($d >= 8 ? "\x41" : '') . \chr(0xB8 | ($d & 7)) . \pack('V', $imm);
                }
                if ($imm >= -2147483648 && $imm <= 2147483647) {
                    return self::e('', true, "\xC7", 0, $d) . \pack('V', $imm & 0xFFFFFFFF);
                }
                return \chr(0x48 | ($d >> 3)) . \chr(0xB8 | ($d & 7)) . \pack('P', $imm);
            case 3:
                return self::e('', false, "\x31", $r[0], $r[0]);
            case 4:
                return self::e('', true, "\x0F\xAF", $r[0], $r[1]);
            case 5:
                return "\x48\x99";
            case 6:
                return self::e('', false, "\x0F" . \chr(0x90 | $imm), 0, $r[0], false, 0, 1);
            case 7:
                return self::e('', false, "\x0F\xB6", $r[0], $r[1], false, 0, 1);
            case 8:
                return self::e('', true, "\x0F" . \chr(0x40 | $imm), $r[0], $r[1]);
            case 9:
            case 10:
                if ($imm < 0 || $imm > 63) {
                    throw new \LogicException("bit index out of range: $imm");
                }
                return self::e('', true, "\x0F\xBA", $op === 'btc' ? 7 : 6, $r[0]) . \chr($imm & 63);
            case 11:
                return self::e('', false, "\xFF", 2, $r[0]);
            case 12:
                return "\xC3";
            case 13:
                return "\x0F\x0B";
            case 14:
                return ($r[0] >= 8 ? "\x41" : '') . \chr(0x50 | ($r[0] & 7));
            case 15:
                return ($r[0] >= 8 ? "\x41" : '') . \chr(0x58 | ($r[0] & 7));
            case 16:
                return self::e('', true, "\x8B", $r[0], $r[1], true, $imm);
            case 17:
                return self::e('', true, "\x89", $r[0], $r[1], true, $imm);
            case 18:
                return self::e('', true, "\x8D", $r[0], $r[1], true, $imm);
            case 19:
                return self::e('', false, "\x0F\xB6", $r[0], $r[1], true, $imm);
            case 20:
                return self::e('', false, "\x88", $r[0], $r[1], true, $imm, 2);
            case 21:
                return self::e("\xF2", false, "\x0F\x10", $r[0], $r[1], true, $imm);
            case 22:
                return self::e("\xF2", false, "\x0F\x11", $r[0], $r[1], true, $imm);
            case 23:
                return self::e("\xF2", true, "\x0F\x2A", $r[0], $r[1]);
            case 24:
                return self::e("\xF2", true, "\x0F\x2C", $r[0], $r[1]);
            case 25:
                return self::e("\x66", true, "\x0F\x6E", $r[0], $r[1]);
            case 26:
                return self::e("\x66", true, "\x0F\x7E", $r[1], $r[0]);
            case 27:
                return self::e("\x66", false, "\x0F\x3A\x0B", $r[0], $r[1]) . \chr($imm);
            case 28:
                // pmovmskb r32, xmm (the 32-bit write zero-extends)
                return self::e("\x66", false, "\x0F\xD7", $r[0], $r[1]);
            case 29:
                return self::e("\x66", false, "\x0F\x70", $r[0], $r[1]) . \chr($imm & 0xFF);
            case 30:
                return self::e("\xF3", false, "\x0F\x6F", $r[0], $r[1], true, $imm);
            case 31:
                return self::e("\xF3", false, "\x0F\x7F", $r[0], $r[1], true, $imm);
            case 32:
                return self::e('', true, "\x0F\xBC", $r[0], $r[1]);
            case 33:
                return self::e("\xF2", false, "\x0F\x70", $r[0], $r[1]) . \chr($imm & 0xFF);
            case 34:
                return self::e("\xF3", false, "\x0F\x70", $r[0], $r[1]) . \chr($imm & 0xFF);
            case 37:
                return self::sib('', true, "\x8B", $r, $imm);
            case 38:
                return self::sib('', true, "\x89", $r, $imm);
            case 39:
                return self::sib('', true, "\x8D", $r, $imm);
            case 40:
                return self::sib("\xF2", false, "\x0F\x10", $r, $imm);
            case 41:
                return self::sib("\xF2", false, "\x0F\x11", $r, $imm);
            case 35:
            case 36:
                // psrlw / psllw xmm, imm8 (66 0F 71 /2, /6)
                return self::e("\x66", false, "\x0F\x71", $op === 'psrlwi' ? 2 : 6, $r[0]) . \chr($imm);
        }
        throw new \LogicException('x64 encoder: unknown op ' . $op);
    }
}
