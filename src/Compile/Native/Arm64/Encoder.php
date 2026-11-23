<?php

namespace Compile\Native\Arm64;

use Compile\Native\Inst;
use Compile\Native\Reloc;
use Compile\Native\CodeEncoder;

/** Inst[] of one function -> little-endian code bytes plus relocations. */
final class Encoder implements CodeEncoder
{
    /** @var Reloc[] */
    public array $relocs = [];

    /** @var array<int, array{int, Inst}> */
    public array $marks = [];

    /** @return Reloc[] */
    public function relocs(): array
    {
        return $this->relocs;
    }

    /** @return array<int, array{int, Inst}> */
    public function marks(): array
    {
        return $this->marks;
    }

    /**
     * Branch relaxation: a `bcond` / `cbz` / `cbnz` (±1 MB) whose label is farther becomes the inverted branch over a
     * `b` (±128 MB) to it, until every branch reaches. Only a function past 1 MB of code can need it.
     * @param Inst[] $insts
     * @return Inst[]
     */
    public static function relax(array $insts): array
    {
        if (\count($insts) < 1 << 18) {
            return $insts;
        }
        $n = 0;
        do {
            /** @var array<string, int> $labels */
            $labels = [];
            $off = 0;
            foreach ($insts as $in) {
                if ($in->op === 'label') {
                    $labels[$in->sym] = $off;
                } elseif ($in->op !== 'note' && !$in->isMark()) {
                    $off += 4;
                }
            }
            $changed = false;
            /** @var Inst[] $out */
            $out = [];
            $off = 0;
            foreach ($insts as $in) {
                $far = ($in->op === 'bcond' || $in->op === 'cbz' || $in->op === 'cbnz') && isset($labels[$in->sym])
                    && \abs($labels[$in->sym] - $off) >= (1 << 20) - (1 << 16);
                if ($far) {
                    $skip = '.Lrelax' . (string)$n++;
                    $out[] = match ($in->op) {
                        'bcond' => new Inst('bcond', $in->r, $in->imm ^ 1, $skip),
                        'cbz' => new Inst('cbnz', $in->r, 0, $skip),
                        default => new Inst('cbz', $in->r, 0, $skip),
                    };
                    $out[] = new Inst('b', [], 0, $in->sym);
                    $out[] = new Inst('label', [], 0, $skip);
                    $changed = true;
                } else {
                    $out[] = $in;
                }
                if ($in->op !== 'label' && $in->op !== 'note' && !$in->isMark()) {
                    $off += 4;
                }
            }
            $insts = $out;
        } while ($changed);
        return $insts;
    }

    /** @param Inst[] $insts */
    public function encode(array $insts): string
    {
        $this->relocs = [];
        $this->marks = [];
        /** @var array<string, int> $labels */
        $labels = [];
        $off = 0;
        foreach ($insts as $in) {
            if ($in->op === 'label') {
                $labels[$in->sym] = $off;
            } elseif ($in->op !== 'note' && !$in->isMark()) {
                $off += 4;
            }
        }
        $out = '';
        $off = 0;
        foreach ($insts as $in) {
            if ($in->op === 'label' || $in->op === 'note') {
                continue;
            }
            if ($in->isMark()) {
                $this->marks[] = [$off, $in];
                continue;
            }
            try {
                $word = $this->word($in, $off, $labels);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (arm64 op `' . $in->op . '`)');
            }
            $out .= \pack('V', $word);
            $off += 4;
        }
        return $out;
    }

    /** @param array<string, int> $labels */
    private function word(Inst $in, int $off, array $labels): int
    {
        $r = $in->r;
        $imm = $in->imm;
        switch ($in->op) {
            case 'movz':
                return $this->wide(0xD2800000, $in);
            case 'movk':
                return $this->wide(0xF2800000, $in);
            case 'movn':
                return $this->wide(0x92800000, $in);
            case 'mov':
                return 0xAA0003E0 | ($this->reg($r, 1) << 16) | $this->reg($r, 0);
            case 'movsp':
                return 0x91000000 | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'add':
                return $this->alu(0x8B000000, $r);
            case 'sub':
                return $this->alu(0xCB000000, $r);
            case 'adds':
                return $this->alu(0xAB000000, $r);
            case 'subs':
                return $this->alu(0xEB000000, $r);
            case 'and':
                return $this->alu(0x8A000000, $r);
            case 'orr':
                return $this->alu(0xAA000000, $r);
            case 'eor':
                return $this->alu(0xCA000000, $r);
            case 'mul':
                return $this->alu(0x9B007C00, $r);
            case 'sdiv':
                return $this->alu(0x9AC00C00, $r);
            case 'lslv':
                return $this->alu(0x9AC02000, $r);
            case 'asrv':
                return $this->alu(0x9AC02800, $r);
            case 'lsrv':
                return $this->alu(0x9AC02400, $r);
            case 'umulh':
                return $this->alu(0x9BC07C00, $r);
            case 'msub':
                return 0x9B008000 | ($this->reg($r, 2) << 16) | ($this->reg($r, 3) << 10)
                    | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'addi':
                return 0x91000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'subi':
                return 0xD1000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'addi12':
                return 0x91400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'subi12':
                return 0xD1400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'addx':
                return 0x8B206000 | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'lsli':
                return 0xD3400000 | ((-$this->shift($imm) & 63) << 16) | ((63 - $imm) << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'lsri':
                return 0xD3400000 | ($this->shift($imm) << 16) | (63 << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'asri':
                return 0x93400000 | ($this->shift($imm) << 16) | (63 << 10) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'smulh':
                return $this->alu(0x9B407C00, $r);
            case 'cmni':
                return 0xB100001F | $this->imm12($imm) | ($this->reg($r, 0) << 5);
            case 'andi':
                return 0x92000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'orri':
                return 0xB2000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'eori':
                return 0xD2000000 | $this->logical($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'negs':
                return 0xEB0003E0 | ($this->reg($r, 1) << 16) | $this->reg($r, 0);
            case 'csneg':
                return 0xDA800400 | ($this->reg($r, 2) << 16) | ($this->cond($imm) << 12) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'cmp':
                return 0xEB00001F | ($this->reg($r, 1) << 16) | ($this->reg($r, 0) << 5);
            case 'cmpi':
                return 0xF100001F | $this->imm12($imm) | ($this->reg($r, 0) << 5);
            case 'cset':
                return 0x9A9F07E0 | (($this->cond($imm) ^ 1) << 12) | $this->reg($r, 0);
            case 'b':
                return 0x14000000 | $this->branch($in->sym, $off, $labels, 26);
            case 'bcond':
                return 0x54000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->cond($imm);
            case 'cbz':
                return 0xB4000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->reg($r, 0);
            case 'cbnz':
                return 0xB5000000 | ($this->branch($in->sym, $off, $labels, 19) << 5) | $this->reg($r, 0);
            case 'bl':
                $this->relocs[] = new Reloc($off, $in->sym, Reloc::BRANCH26);
                return 0x94000000;
            case 'ret':
                return 0xD65F03C0;
            case 'blr':
                return 0xD63F0000 | ($this->reg($r, 0) << 5);
            case 'ldr':
                return 0xF9400000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'str':
                return 0xF9000000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'ldur':
                return 0xF8400000 | $this->unscaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'stur':
                return 0xF8000000 | $this->unscaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'stp_pre':
                return $this->pair(0xA9800000, $r, $imm);
            case 'ldp_post':
                return $this->pair(0xA8C00000, $r, $imm);
            case 'stp':
                return $this->pair(0xA9000000, $r, $imm);
            case 'ldp':
                return $this->pair(0xA9400000, $r, $imm);
            case 'stpd':
                return $this->pair(0x6D000000, $r, $imm);
            case 'ldpd':
                return $this->pair(0x6D400000, $r, $imm);
            case 'adrp':
                $this->relocs[] = new Reloc($off, $in->sym, Reloc::PAGE21);
                return 0x90000000 | $this->reg($r, 0);
            case 'addpo':
                $this->relocs[] = new Reloc($off, $in->sym, Reloc::PAGEOFF12);
                return 0x91000000 | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'fadd':
                return $this->alu(0x1E602800, $r);
            case 'fsub':
                return $this->alu(0x1E603800, $r);
            case 'fmul':
                return $this->alu(0x1E600800, $r);
            case 'fdiv':
                return $this->alu(0x1E601800, $r);
            case 'fmovd':
                return $this->unary(0x1E604000, $r);
            case 'fabs':
                return $this->unary(0x1E60C000, $r);
            case 'fneg':
                return $this->unary(0x1E614000, $r);
            case 'fsqrt':
                return $this->unary(0x1E61C000, $r);
            case 'frintm':
                return $this->unary(0x1E654000, $r);
            case 'frintp':
                return $this->unary(0x1E64C000, $r);
            case 'fmov_dx':
                return $this->unary(0x9E670000, $r);
            case 'fmov_xd':
                return $this->unary(0x9E660000, $r);
            case 'scvtf':
                return $this->unary(0x9E620000, $r);
            case 'fcvtzs':
                return $this->unary(0x9E780000, $r);
            case 'fcmp':
                return 0x1E602000 | ($this->reg($r, 1) << 16) | ($this->reg($r, 0) << 5);
            case 'fcmpz':
                return 0x1E602008 | ($this->reg($r, 0) << 5);
            case 'ldrb':
                return 0x39400000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'strb':
                return 0x39000000 | $this->imm12($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'ldrd':
                return 0xFD400000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'strd':
                return 0xFD000000 | $this->scaled($imm) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
            case 'brk':
                if ($imm < 0 || $imm > 0xFFFF) {
                    throw new \LogicException("brk imm out of range: $imm");
                }
                return 0xD4200000 | ($imm << 5);
        }
        throw new \LogicException("unknown arm64 op: {$in->op}");
    }

    /** @param int[] $r */
    private function reg(array $r, int $i): int
    {
        if (!isset($r[$i]) || $r[$i] < 0 || $r[$i] > 31) {
            throw new \LogicException("bad register operand $i");
        }
        return $r[$i];
    }

    /** @param int[] $r */
    private function alu(int $base, array $r): int
    {
        return $base | ($this->reg($r, 2) << 16) | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
    }

    /** @param int[] $r */
    private function unary(int $base, array $r): int
    {
        return $base | ($this->reg($r, 1) << 5) | $this->reg($r, 0);
    }

    private function wide(int $base, Inst $in): int
    {
        $imm = $in->imm;
        if ($imm < 0 || $imm > 0x3FFFF) {
            throw new \LogicException("wide-move imm out of range: $imm");
        }
        return $base | (($imm >> 16) << 21) | (($imm & 0xFFFF) << 5) | $this->reg($in->r, 0);
    }

    private function imm12(int $imm): int
    {
        if ($imm < 0 || $imm > 4095) {
            throw new \LogicException("imm12 out of range: $imm");
        }
        return $imm << 10;
    }

    /**
     * 64-bit logical-immediate field (N=1, immr, imms) for a single rotated run of ones, or -1.
     * Element sizes below 64 are not generated.
     */
    public static function bitmask(int $v): int
    {
        if ($v === 0 || $v === -1) {
            return -1;
        }
        $n = 0;
        $s = -1;
        for ($i = 0; $i < 64; $i++) {
            $bit = ($v >> $i) & 1;
            $prev = ($v >> (($i + 63) & 63)) & 1;
            $n += $bit;
            if ($bit === 1 && $prev === 0) {
                if ($s >= 0) {
                    return -1;
                }
                $s = $i;
            }
        }
        return (1 << 22) | (((64 - $s) & 63) << 16) | (($n - 1) << 10);
    }

    private function logical(int $imm): int
    {
        $f = self::bitmask($imm);
        if ($f < 0) {
            throw new \LogicException('not a logical immediate: ' . $imm);
        }
        return $f;
    }

    private function shift(int $imm): int
    {
        if ($imm < 0 || $imm > 63) {
            throw new \LogicException("shift out of range: $imm");
        }
        return $imm;
    }

    private function cond(int $c): int
    {
        if ($c < 0 || $c > 13) {
            throw new \LogicException("bad condition: $c");
        }
        return $c;
    }

    private function scaled(int $imm): int
    {
        if ($imm < 0 || $imm > 32760 || ($imm & 7) !== 0) {
            throw new \LogicException("ldr/str offset out of range: $imm");
        }
        return ($imm >> 3) << 10;
    }

    private function unscaled(int $imm): int
    {
        if ($imm < -256 || $imm > 255) {
            throw new \LogicException("ldur/stur offset out of range: $imm");
        }
        return ($imm & 0x1FF) << 12;
    }

    /** @param int[] $r */
    private function pair(int $base, array $r, int $imm): int
    {
        if ($imm < -512 || $imm > 504 || ($imm & 7) !== 0) {
            throw new \LogicException("ldp/stp offset out of range: $imm");
        }
        return $base | ((($imm >> 3) & 0x7F) << 15) | ($this->reg($r, 1) << 10)
            | ($this->reg($r, 2) << 5) | $this->reg($r, 0);
    }

    /** @param array<string, int> $labels */
    private function branch(string $label, int $off, array $labels, int $bits): int
    {
        if (!isset($labels[$label])) {
            throw new \LogicException("undefined label: $label");
        }
        $delta = $labels[$label] - $off;
        $words = $delta >> 2;
        $lim = 1 << ($bits - 1);
        if ($words < -$lim || $words >= $lim) {
            throw new \LogicException("branch to $label out of range");
        }
        return $words & ((1 << $bits) - 1);
    }
}
