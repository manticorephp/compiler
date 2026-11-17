<?php

namespace Compile\Native\Arm64;

use Compile\Native\LinearScan;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Lower;
use Compile\Native\Runtime;

/**
 * LIR + allocation → arm64 {@see Inst} list. Frame, sp-relative after the
 * prologue: [sp,#0] outgoing area (variadic args, Apple ABI), then spill slots,
 * then saved callee-saved X registers, then saved d8–d15; x29/x30 above them.
 * Calls follow AAPCS64: X-class args in x0–x7, float args in d0–d7, result in
 * x0 / d0. Scratch: x16/x17 and d0/d1 for spilled operands, x16 / d2 for a
 * spilled result, x8 for temporaries.
 */
final class Isel
{
    private const COND = ['eq' => 0, 'ne' => 1, 'hs' => 2, 'lo' => 3, 'mi' => 4, 'pl' => 5, 'vs' => 6, 'vc' => 7, 'hi' => 8, 'ls' => 9, 'ge' => 10, 'lt' => 11, 'gt' => 12, 'le' => 13];

    /** @var Inst[] */
    private array $out = [];
    private LinearScan $ra;
    private LirFunc $f;
    private int $outArea = 0;
    private int $frame = 0;
    private int $label = 0;
    private int $trap = -1;

    /** @return Inst[] */
    public function select(LirFunc $f, LinearScan $ra): array
    {
        $this->out = [];
        $this->ra = $ra;
        $this->f = $f;
        $this->label = $f->nextBlock;
        $this->trap = -1;
        $this->outArea = 0;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'call' && $op->hasImm) {
                    $this->outArea = \max($this->outArea, (8 * (\count($op->srcs) - $op->imm) + 15) & ~15);
                }
            }
        }
        $saved = \count($ra->usedCallee) + \count($ra->usedCalleeF);
        $this->frame = ($this->outArea + 8 * ($ra->nSlots + $saved) + 15) & ~15;
        if ($this->frame > 4095) {
            throw new \RuntimeException('native: ' . $f->name . ': frame ' . $this->frame . ' > 4095 bytes');
        }
        $this->i('stp_pre', [29, 30, 31], -16);
        $this->i('movsp', [29, 31]);
        if ($this->frame > 0) {
            $this->i('subi', [31, 31], $this->frame);
        }
        foreach ($ra->usedCallee as $j => $r) {
            $this->i('str', [$r, 31], $this->calleeOff($j));
        }
        foreach ($ra->usedCalleeF as $j => $r) {
            $this->i('strd', [$r, 31], $this->calleeOff(\count($ra->usedCallee) + $j));
        }
        $nb = \count($f->blocks);
        foreach ($f->blocks as $bi => $b) {
            $next = $bi + 1 < $nb ? $f->blocks[$bi + 1]->id : -1;
            $this->i('label', [], 0, self::l($b->id));
            foreach ($b->ops as $op) {
                $this->op($op, $next);
            }
        }
        if ($this->trap >= 0) {
            $this->i('label', [], 0, self::l($this->trap));
            $this->i('brk', [], 1);
        }
        return $this->out;
    }

    /** `main`: the PHP entry, then the stdout buffer's flush; exit 0. */
    public static function mainStub(): array
    {
        return [
            new Inst('stp_pre', [29, 30, 31], -16),
            new Inst('movsp', [29, 31]),
            new Inst('bl', [], 0, Lower::symbol('__main')),
            new Inst('bl', [], 0, Runtime::FLUSH),
            new Inst('mov', [0, 31]),
            new Inst('ldp_post', [29, 30, 31], 16),
            new Inst('ret'),
        ];
    }

    private static function l(int $n): string
    {
        return '.L' . $n;
    }

    /** @param int[] $r */
    private function i(string $op, array $r = [], int $imm = 0, string $sym = ''): void
    {
        $this->out[] = new Inst($op, $r, $imm, $sym);
    }

    private function calleeOff(int $j): int
    {
        return $this->outArea + 8 * ($this->ra->nSlots + $j);
    }

    private function slotOff(int $v): int
    {
        return $this->outArea + 8 * $this->ra->slot[$v];
    }

    private function trapLabel(): string
    {
        if ($this->trap < 0) {
            $this->trap = $this->label++;
        }
        return self::l($this->trap);
    }

    private function isF(int $v): bool
    {
        return isset($this->f->fpr[$v]);
    }

    /** Register holding `$v` (its class); a spilled value is loaded into `$scratch`. */
    private function src(int $v, int $scratch): int
    {
        if (isset($this->ra->reg[$v])) {
            return $this->ra->reg[$v];
        }
        $this->i($this->isF($v) ? 'ldrd' : 'ldr', [$scratch, 31], $this->slotOff($v));
        return $scratch;
    }

    private function dstReg(int $v): int
    {
        return $this->ra->reg[$v] ?? ($this->isF($v) ? 2 : 16);
    }

    private function writeBack(int $v, int $r): void
    {
        if (!isset($this->ra->reg[$v])) {
            $this->i($this->isF($v) ? 'strd' : 'str', [$r, 31], $this->slotOff($v));
        }
    }

    /** `$v` := register `$r` of `$v`'s class. */
    private function setFrom(int $v, int $r): void
    {
        if (!isset($this->ra->reg[$v])) {
            $this->writeBack($v, $r);
        } elseif ($this->ra->reg[$v] !== $r) {
            $this->i($this->isF($v) ? 'fmovd' : 'mov', [$this->ra->reg[$v], $r]);
        }
    }

    private function movImm(int $d, int $v): void
    {
        if ($v === 0) {
            $this->i('mov', [$d, 31]);
            return;
        }
        $zeros = 0;
        $ones = 0;
        for ($hw = 0; $hw < 4; $hw++) {
            $c = ($v >> (16 * $hw)) & 0xFFFF;
            if ($c === 0) {
                $zeros++;
            } elseif ($c === 0xFFFF) {
                $ones++;
            }
        }
        $inv = $ones > $zeros;
        $skip = $inv ? 0xFFFF : 0;
        $first = true;
        for ($hw = 0; $hw < 4; $hw++) {
            $c = ($v >> (16 * $hw)) & 0xFFFF;
            if ($c === $skip) {
                continue;
            }
            if ($first) {
                $this->i($inv ? 'movn' : 'movz', [$d], ($inv ? (~$c & 0xFFFF) : $c) | ($hw << 16));
                $first = false;
            } else {
                $this->i('movk', [$d], $c | ($hw << 16));
            }
        }
        if ($first) {
            $this->i('movn', [$d], 0);
        }
    }

    /** ldr/str (or ldur/stur) of an X register at `[base, #off]`. */
    private function mem(string $op, int $t, int $base, int $off): void
    {
        if ($off >= 0 && $off <= 32760 && ($off & 7) === 0) {
            $this->i($op, [$t, $base], $off);
        } elseif ($off >= -256 && $off <= 255) {
            $this->i($op === 'ldr' ? 'ldur' : 'stur', [$t, $base], $off);
        } else {
            throw new \LogicException('isel: memory offset ' . $off . ' out of range');
        }
    }

    private function op(LirOp $op, int $next): void
    {
        $o = $op->op;
        if ($o === 'param') {
            $this->setFrom($op->dst, $op->imm);
            return;
        }
        if ($o === 'const') {
            $d = $this->dstReg($op->dst);
            $this->movImm($d, $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fconst') {
            $d = $this->dstReg($op->dst);
            if ($op->imm === 0) {
                $this->i('fmov_dx', [$d, 31]);
            } else {
                $this->movImm(16, $op->imm);
                $this->i('fmov_dx', [$d, 16]);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'mov') {
            $this->setFrom($op->dst, $this->src($op->srcs[0], $this->isF($op->dst) ? 0 : 16));
            return;
        }
        if ($o === 'add' || $o === 'sub' || $o === 'mul' || $o === 'and' || $o === 'orr' || $o === 'eor'
            || $o === 'fadd' || $o === 'fsub' || $o === 'fmul') {
            $f = $o[0] === 'f';
            $a = $this->src($op->srcs[0], $f ? 0 : 16);
            $b = $this->src($op->srcs[1], $f ? 1 : 17);
            $d = $this->dstReg($op->dst);
            $this->i($o, [$d, $a, $b]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fdiv') {
            $a = $this->src($op->srcs[0], 0);
            $b = $this->src($op->srcs[1], 1);
            $d = $this->dstReg($op->dst);
            if ($op->imm !== 1) {
                $this->i('fcmpz', [$b]);
                $this->i('bcond', [], self::COND['eq'], $this->trapLabel());
            }
            $this->i('fdiv', [$d, $a, $b]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fneg' || $o === 'fabs' || $o === 'fsqrt' || $o === 'frintm' || $o === 'frintp'
            || $o === 'i2f' || $o === 'f2i') {
            $a = $this->src($op->srcs[0], $o === 'i2f' ? 16 : 0);
            $d = $this->dstReg($op->dst);
            $this->i($o === 'i2f' ? 'scvtf' : ($o === 'f2i' ? 'fcvtzs' : $o), [$d, $a]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'addi' || $o === 'subi') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->i($o, [$d, $a], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'ld') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->mem('ldr', $d, $a, $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'st') {
            $this->mem('str', $this->src($op->srcs[0], 16), $this->src($op->srcs[1], 17), $op->imm);
            return;
        }
        if ($o === 'ldb') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->i('ldrb', [$d, $a], 0);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'stb') {
            $this->i('strb', [$this->src($op->srcs[0], 16), $this->src($op->srcs[1], 17)], 0);
            return;
        }
        if ($o === 'adr') {
            $d = $this->dstReg($op->dst);
            $this->i('adrp', [$d], 0, $op->sym);
            $this->i('addpo', [$d, $d], 0, $op->sym);
            if ($op->imm > 0) {
                $this->i('addi', [$d, $d], $op->imm);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'div' || $o === 'mod') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            if ($op->imm !== 1) {
                $this->i('cbz', [$b], 0, $this->trapLabel());
            }
            if ($o === 'mod') {
                $this->i('sdiv', [8, $a, $b]);
                $this->i('msub', [$d, 8, $b, $a]);
            } elseif ($op->imm === 1) {
                $this->i('sdiv', [$d, $a, $b]);
            } else {
                $ok = self::l($this->label++);
                $this->i('addi', [8, $b], 1);
                $this->i('cbnz', [8], 0, $ok);
                $this->i('movz', [8], 0x8000 | (3 << 16));
                $this->i('cmp', [$a, 8]);
                $this->i('bcond', [], self::COND['eq'], $this->trapLabel());
                $this->i('label', [], 0, $ok);
                $this->i('sdiv', [$d, $a, $b]);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'shl' || $o === 'sar') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            $alu = $o === 'shl' ? 'lslv' : 'asrv';
            if ($op->imm === 1) {
                $this->i($alu, [$d, $a, $b]);
            } else {
                $big = self::l($this->label++);
                $done = self::l($this->label++);
                $this->i('cmp', [$b, 31]);
                $this->i('bcond', [], self::COND['lt'], $this->trapLabel());
                $this->i('cmpi', [$b], 63);
                $this->i('bcond', [], self::COND['hi'], $big);
                $this->i($alu, [$d, $a, $b]);
                $this->i('b', [], 0, $done);
                $this->i('label', [], 0, $big);
                if ($o === 'shl') {
                    $this->i('mov', [$d, 31]);
                } else {
                    $this->i('movz', [8], 63);
                    $this->i('asrv', [$d, $a, 8]);
                }
                $this->i('label', [], 0, $done);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'neg' || $o === 'bnot') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            if ($o === 'neg') {
                $this->i('sub', [$d, 31, $a]);
            } else {
                $this->i('movn', [8], 0);
                $this->i('eor', [$d, $a, 8]);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'cset') {
            $this->compare($op);
            $d = $this->dstReg($op->dst);
            $this->i('cset', [$d], self::COND[$op->cond]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'call') {
            $this->call($op);
            return;
        }
        if ($o === 'trap') {
            $this->i('b', [], 0, $this->trapLabel());
            return;
        }
        if ($o === 'br') {
            if ($op->t1 !== $next) {
                $this->i('b', [], 0, self::l($op->t1));
            }
            return;
        }
        if ($o === 'cbr') {
            if ($op->hasImm && $op->imm === 0 && ($op->cond === 'eq' || $op->cond === 'ne') && !$this->isF($op->srcs[0])) {
                $a = $this->src($op->srcs[0], 16);
                $z = $op->cond === 'eq';
                if ($op->t1 === $next) {
                    $this->i($z ? 'cbnz' : 'cbz', [$a], 0, self::l($op->t2));
                    return;
                }
                $this->i($z ? 'cbz' : 'cbnz', [$a], 0, self::l($op->t1));
            } else {
                $this->compare($op);
                $c = self::COND[$op->cond];
                if ($op->t1 === $next) {
                    $this->i('bcond', [], $c ^ 1, self::l($op->t2));
                    return;
                }
                $this->i('bcond', [], $c, self::l($op->t1));
            }
            if ($op->t2 !== $next) {
                $this->i('b', [], 0, self::l($op->t2));
            }
            return;
        }
        if ($o === 'ret') {
            if (\count($op->srcs) === 0) {
                $this->i('mov', [0, 31]);
            } else {
                $v = $op->srcs[0];
                $s = $this->src($v, 0);
                if ($s !== 0) {
                    $this->i($this->isF($v) ? 'fmovd' : 'mov', [0, $s]);
                }
            }
            foreach ($this->ra->usedCallee as $j => $r) {
                $this->i('ldr', [$r, 31], $this->calleeOff($j));
            }
            foreach ($this->ra->usedCalleeF as $j => $r) {
                $this->i('ldrd', [$r, 31], $this->calleeOff(\count($this->ra->usedCallee) + $j));
            }
            $this->i('movsp', [31, 29]);
            $this->i('ldp_post', [29, 30, 31], 16);
            $this->i('ret');
            return;
        }
        throw new \LogicException('isel: unknown LIR op ' . $o);
    }

    /**
     * AAPCS64 call: variadic args (`hasImm`: from index `imm` on) go to the
     * outgoing area first, then X-class args to x0.., float args to d0...
     * Allocatable registers never overlap x0–x7 / d0–d7, so no move clobbers a source.
     */
    private function call(LirOp $op): void
    {
        $fixed = $op->hasImm ? $op->imm : \count($op->srcs);
        foreach ($op->srcs as $k => $v) {
            if ($k >= $fixed) {
                $f = $this->isF($v);
                $this->i($f ? 'strd' : 'str', [$this->src($v, $f ? 2 : 16), 31], 8 * ($k - $fixed));
            }
        }
        $ng = 0;
        $nf = 0;
        foreach ($op->srcs as $k => $v) {
            if ($k >= $fixed) {
                break;
            }
            $f = $this->isF($v);
            $t = $f ? $nf++ : $ng++;
            if ($t > 7) {
                throw new \RuntimeException('native: call ' . $op->sym . ': more than 8 register args of one class');
            }
            $s = $this->src($v, $t);
            if ($s !== $t) {
                $this->i($f ? 'fmovd' : 'mov', [$t, $s]);
            }
        }
        $this->i('bl', [], 0, $op->sym);
        if ($op->dst >= 0) {
            $this->setFrom($op->dst, 0);
        }
    }

    private function compare(LirOp $op): void
    {
        $v = $op->srcs[0];
        if ($this->isF($v)) {
            $a = $this->src($v, 0);
            if ($op->hasImm) {
                $this->i('fcmpz', [$a]);
            } else {
                $this->i('fcmp', [$a, $this->src($op->srcs[1], 1)]);
            }
            return;
        }
        $a = $this->src($v, 16);
        if ($op->hasImm) {
            $this->i('cmpi', [$a], $op->imm);
        } else {
            $this->i('cmp', [$a, $this->src($op->srcs[1], 17)]);
        }
    }
}
