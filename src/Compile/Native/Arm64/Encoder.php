<?php

namespace Compile\Native\Arm64;

use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\Reloc;
use Compile\Native\CodeEncoder;

/** One function's {@see InstList} -> little-endian code bytes plus relocations. */
final class Encoder implements CodeEncoder
{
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

    /**
     * Branch relaxation: a `bcond` / `cbz` / `cbnz` (±1 MB) whose label is farther becomes the inverted branch over a
     * `b` (±128 MB) to it, until every branch reaches. Only a function past 1 MB of code can need it.
     */
    public static function relax(InstList $insts): InstList
    {
        if ($insts->count() < 1 << 18) {
            return $insts;
        }
        $n = 0;
        while (true) {
            $c = $insts->count();
            /** @var array<string, int> $labels */
            $labels = [];
            $off = 0;
            for ($i = 0; $i < $c; $i++) {
                if ($insts->op[$i] === 'label') {
                    $labels[$insts->sym[$i]] = $off;
                } elseif (!$insts->emitsNothing($i)) {
                    $off += 4;
                }
            }
            /** @var array<int, bool> $far index → a branch out of range */
            $far = [];
            $off = 0;
            for ($i = 0; $i < $c; $i++) {
                $op = $insts->op[$i];
                if (($op === 'bcond' || $op === 'cbz' || $op === 'cbnz') && isset($labels[$insts->sym[$i]])
                    && \abs($labels[$insts->sym[$i]] - $off) >= (1 << 20) - (1 << 16)) {
                    $far[$i] = true;
                }
                if (!$insts->emitsNothing($i)) {
                    $off += 4;
                }
            }
            if ($far === []) {
                // (no copy when every branch reaches: the list is the function's whole machine code)
                return $insts;
            }
            unset($labels);
            $out = new InstList();
            for ($i = 0; $i < $c; $i++) {
                $op = $insts->op[$i];
                $sym = $insts->sym[$i];
                if (isset($far[$i])) {
                    $skip = '.Lrelax' . (string)$n++;
                    $r = $insts->regs($i);
                    if ($op === 'bcond') {
                        $out->add('bcond', $r, $insts->imm[$i] ^ 1, $skip);
                    } else {
                        $out->add($op === 'cbz' ? 'cbnz' : 'cbz', $r, 0, $skip);
                    }
                    $out->add('b', [], 0, $sym);
                    $out->add('label', [], 0, $skip);
                } else {
                    $out->add($op, $insts->regs($i), $insts->imm[$i], $sym);
                }
            }
            $insts = $out;
        }
    }

    public function encode(InstList $insts): string
    {
        $this->relocOff = [];
        $this->relocSym = [];
        $this->relocType = [];
        $this->markOff = [];
        $this->markIn = [];
        $c = $insts->count();
        /** @var array<string, int> $labels */
        $labels = [];
        $off = 0;
        for ($i = 0; $i < $c; $i++) {
            if ($insts->op[$i] === 'label') {
                $labels[$insts->sym[$i]] = $off;
            } elseif (!$insts->emitsNothing($i)) {
                $off += 4;
            }
        }
        $out = '';
        $off = 0;
        for ($i = 0; $i < $c; $i++) {
            $op = $insts->op[$i];
            if ($op === 'label' || $op === 'note') {
                continue;
            }
            $in = $insts->at($i);
            if ($op === 'loc' || $op === 'cfi') {
                $this->markOff[] = $off;
                $this->markIn[] = $in;
                continue;
            }
            try {
                $word = $this->word($in, $off, $labels);
            } catch (\LogicException $e) {
                throw new \LogicException($e->getMessage() . ' (arm64 op `' . $op . '`)');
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
                $this->reloc($off, $in->sym, Reloc::BRANCH26);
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
                $this->reloc($off, $in->sym, Reloc::PAGE21);
                return 0x90000000 | $this->reg($r, 0);
            case 'addpo':
                $this->reloc($off, $in->sym, Reloc::PAGEOFF12);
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
