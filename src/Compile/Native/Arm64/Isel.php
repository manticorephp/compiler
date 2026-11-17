<?php

namespace Compile\Native\Arm64;

use Compile\Native\LinearScan;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Lower;

/**
 * LIR + allocation → arm64 {@see Inst} list. Frame, sp-relative after the
 * prologue: [sp,#0] 16-byte outgoing area (printf's variadic slot, Apple ABI),
 * then spill slots, then saved callee-saved registers; x29/x30 above them.
 * Scratch: x16/x17 for spilled operands, x8 for temporaries.
 */
final class Isel
{
    private const COND = ['eq' => 0, 'ne' => 1, 'hs' => 2, 'lo' => 3, 'hi' => 8, 'ls' => 9, 'ge' => 10, 'lt' => 11, 'gt' => 12, 'le' => 13];

    /** @var Inst[] */
    private array $out = [];
    private LinearScan $ra;
    private int $outArea = 0;
    private int $frame = 0;
    private bool $hasCall = false;
    /** Measurement switch (NBE_OFF=leaf): give every function the full call frame. */
    public static bool $noLeaf = false;
    private int $label = 0;
    private int $trap = -1;

    /** @return Inst[] */
    public function select(LirFunc $f, LinearScan $ra): array
    {
        $this->out = [];
        $this->ra = $ra;
        $this->label = $f->nextBlock;
        $this->trap = -1;
        $this->outArea = 0;
        $this->hasCall = false;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'echo_i' || $op->op === 'echo_b' || $op->op === 'echo_s') {
                    $this->outArea = 16;
                }
                if ($op->isCall() || self::$noLeaf) {
                    $this->hasCall = true;
                }
            }
        }
        $this->frame = ($this->outArea + 8 * ($ra->nSlots + \count($ra->usedCallee)) + 15) & ~15;
        if ($this->frame > 4095) {
            throw new \RuntimeException('native: ' . $f->name . ': frame ' . $this->frame . ' > 4095 bytes');
        }
        if ($this->hasCall) {
            $this->i('stp_pre', [29, 30, 31], -16);
            $this->i('movsp', [29, 31]);
        }
        if ($this->frame > 0) {
            $this->i('subi', [31, 31], $this->frame);
        }
        $this->saveRestore('stp', 'str');
        $nb = \count($f->blocks);
        foreach ($f->blocks as $bi => $b) {
            $next = $bi + 1 < $nb ? $f->blocks[$bi + 1]->id : -1;
            $this->i('label', [], 0, self::l($b->id));
            $ops = $b->ops;
            $nops = \count($ops);
            for ($k = 0; $k < $nops; $k++) {
                if ($ops[$k]->op === 'param') {
                    $run = [];
                    while ($k < $nops && $ops[$k]->op === 'param') {
                        $run[] = $ops[$k++];
                    }
                    $k--;
                    $this->params($run);
                    continue;
                }
                $this->op($ops[$k], $next);
            }
        }
        if ($this->trap >= 0) {
            $this->i('label', [], 0, self::l($this->trap));
            $this->i('brk', [], 1);
        }
        return $this->out;
    }

    /** `main`: call the PHP entry, exit 0. */
    public static function mainStub(): array
    {
        return [
            new Inst('stp_pre', [29, 30, 31], -16),
            new Inst('movsp', [29, 31]),
            new Inst('bl', [], 0, Lower::symbol('__main')),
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

    /** Callee-saved registers as stp/ldp pairs (str/ldr for an odd last one). */
    private function saveRestore(string $pair, string $single): void
    {
        $cs = $this->ra->usedCallee;
        $n = \count($cs);
        for ($j = 0; $j < $n; $j += 2) {
            $off = $this->calleeOff($j);
            if ($j + 1 < $n && $off <= 504) {
                $this->i($pair, [$cs[$j], $cs[$j + 1], 31], $off);
            } else {
                $this->i($single, [$cs[$j], 31], $off);
                if ($j + 1 < $n) {
                    $this->i($single, [$cs[$j + 1], 31], $this->calleeOff($j + 1));
                }
            }
        }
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

    /** Register holding `$v`; a spilled value is loaded into `$scratch`. */
    private function src(int $v, int $scratch): int
    {
        if (isset($this->ra->reg[$v])) {
            return $this->ra->reg[$v];
        }
        $this->i('ldr', [$scratch, 31], $this->slotOff($v));
        return $scratch;
    }

    private function dstReg(int $v): int
    {
        return $this->ra->reg[$v] ?? 16;
    }

    private function writeBack(int $v, int $r): void
    {
        if (!isset($this->ra->reg[$v])) {
            $this->i('str', [$r, 31], $this->slotOff($v));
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

    private function adr(int $d, string $sym): void
    {
        $this->i('adrp', [$d], 0, $sym);
        $this->i('addpo', [$d, $d], 0, $sym);
    }

    private function printf(): void
    {
        $this->adr(0, Lower::FMT_INT);
        $this->i('bl', [], 0, 'printf');
    }

    private function op(LirOp $op, int $next): void
    {
        $o = $op->op;
        if ($o === 'const') {
            $d = $this->dstReg($op->dst);
            $this->movImm($d, $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'mov') {
            $s = $this->src($op->srcs[0], 16);
            if (!isset($this->ra->reg[$op->dst])) {
                $this->writeBack($op->dst, $s);
            } elseif ($this->ra->reg[$op->dst] !== $s) {
                $this->i('mov', [$this->ra->reg[$op->dst], $s]);
            }
            return;
        }
        if ($o === 'add' || $o === 'sub' || $o === 'mul' || $o === 'and' || $o === 'orr' || $o === 'eor') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            $this->i($o, [$d, $a, $b]);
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
        if ($o === 'lsli' || $o === 'lsri' || $o === 'asri') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->i($o, [$d, $a], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'andi' || $o === 'orri' || $o === 'eori') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->i($o, [$d, $a], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'smod2') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $mask = (1 << $op->imm) - 1;
            $this->i('andi', [8, $a], $mask);
            $this->i('negs', [17, $a]);
            $this->i('andi', [17, 17], $mask);
            $this->i('csneg', [$d, 8, 17], 4);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'msub') {
            $n = $this->src($op->srcs[0], 16);
            $m = $this->src($op->srcs[1], 17);
            $a = $this->src($op->srcs[2], 8);
            $d = $this->dstReg($op->dst);
            $this->i('msub', [$d, $n, $m, $a]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'smulh') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            $this->i('smulh', [$d, $a, $b]);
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
            /** @var array<int, int> $moves */
            $moves = [];
            foreach ($op->srcs as $k => $v) {
                if (isset($this->ra->reg[$v])) {
                    $moves[$k] = $this->ra->reg[$v];
                }
            }
            $this->parallelMove($moves);
            foreach ($op->srcs as $k => $v) {
                if (!isset($this->ra->reg[$v])) {
                    $this->i('ldr', [$k, 31], $this->slotOff($v));
                }
            }
            $this->i('bl', [], 0, $op->sym);
            if (isset($this->ra->reg[$op->dst])) {
                if ($this->ra->reg[$op->dst] !== 0) {
                    $this->i('mov', [$this->ra->reg[$op->dst], 0]);
                }
            } else {
                $this->writeBack($op->dst, 0);
            }
            return;
        }
        if ($o === 'echo_i' || $o === 'echo_b') {
            $s = $this->src($op->srcs[0], 16);
            $skip = '';
            if ($o === 'echo_b') {
                $skip = self::l($this->label++);
                $this->i('cbz', [$s], 0, $skip);
            }
            $this->i('str', [$s, 31], 0);
            $this->printf();
            if ($skip !== '') {
                $this->i('label', [], 0, $skip);
            }
            return;
        }
        if ($o === 'echo_s') {
            $this->adr(1, $op->sym);
            $this->i('str', [1, 31], 0);
            $this->adr(0, Lower::FMT_STR);
            $this->i('bl', [], 0, 'printf');
            return;
        }
        if ($o === 'br') {
            if ($op->t1 !== $next) {
                $this->i('b', [], 0, self::l($op->t1));
            }
            return;
        }
        if ($o === 'cbr') {
            if ($op->hasImm && $op->imm === 0 && ($op->cond === 'eq' || $op->cond === 'ne')) {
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
                $s = $this->src($op->srcs[0], 0);
                if ($s !== 0) {
                    $this->i('mov', [0, $s]);
                }
            }
            $this->saveRestore('ldp', 'ldr');
            if ($this->hasCall) {
                $this->i('movsp', [31, 29]);
                $this->i('ldp_post', [29, 30, 31], 16);
            } elseif ($this->frame > 0) {
                $this->i('addi', [31, 31], $this->frame);
            }
            $this->i('ret');
            return;
        }
        throw new \LogicException('isel: unknown LIR op ' . $o);
    }

    /** Entry `param` ops as one parallel move x_i → home of each parameter. @param LirOp[] $run */
    private function params(array $run): void
    {
        /** @var array<int, int> $moves */
        $moves = [];
        foreach ($run as $p) {
            if (isset($this->ra->reg[$p->dst])) {
                $moves[$this->ra->reg[$p->dst]] = $p->imm;
            } elseif (isset($this->ra->slot[$p->dst])) {
                $this->i('str', [$p->imm, 31], $this->slotOff($p->dst));
            }
        }
        $this->parallelMove($moves);
    }

    /** dst reg → src reg, all at once; a cycle is broken through x8. @param array<int, int> $moves */
    private function parallelMove(array $moves): void
    {
        foreach ($moves as $d => $s) {
            if ($d === $s) {
                unset($moves[$d]);
            }
        }
        while (\count($moves) > 0) {
            $progress = false;
            foreach ($moves as $d => $s) {
                if (!\in_array($d, $moves, true)) {
                    $this->i('mov', [$d, $s]);
                    unset($moves[$d]);
                    $progress = true;
                }
            }
            if (!$progress) {
                $d = \array_key_first($moves);
                $this->i('mov', [8, $d]);
                foreach ($moves as $d2 => $s2) {
                    if ($s2 === $d) {
                        $moves[$d2] = 8;
                    }
                }
            }
        }
    }

    private function compare(LirOp $op): void
    {
        $a = $this->src($op->srcs[0], 16);
        if ($op->hasImm) {
            $this->i($op->imm < 0 ? 'cmni' : 'cmpi', [$a], $op->imm < 0 ? -$op->imm : $op->imm);
        } else {
            $this->i('cmp', [$a, $this->src($op->srcs[1], 17)]);
        }
    }
}
