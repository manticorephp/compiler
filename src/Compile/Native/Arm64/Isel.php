<?php

namespace Compile\Native\Arm64;

use Compile\Native\Inst;
use Compile\Native\Alloc;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Lower;
use Compile\Native\Runtime;
use Compile\Native\Target;

/**
 * LIR + allocation → arm64 {@see Inst} list. Frame, sp-relative after the
 * prologue: [sp,#0] outgoing area (stack-passed args: past x7 / d7, and variadic args on Apple), then spill slots,
 * then saved callee-saved X registers, then saved d8–d15; x29/x30 above them
 * unless the function makes no call (a leaf: no frame record, sp moves only for slots).
 * Calls follow AAPCS64: X-class args in x0–x7, float args in d0–d7, the rest on the stack in argument order
 * (8-byte slots: every value is 64-bit, so Apple's packing is the same), result in
 * x0 / d0. Scratch: x16/x17 and d0/d1 for spilled operands, x16 / d2 for a
 * spilled result, x8 for temporaries.
 */
final class Isel
{
    private const COND = ['eq' => 0, 'ne' => 1, 'hs' => 2, 'lo' => 3, 'mi' => 4, 'pl' => 5, 'vs' => 6, 'vc' => 7, 'hi' => 8, 'ls' => 9, 'ge' => 10, 'lt' => 11, 'gt' => 12, 'le' => 13];

    /** @var Inst[] */
    private array $out = [];
    private Alloc $ra;
    private LirFunc $f;
    private int $outArea = 0;
    private int $frame = 0;
    private bool $hasCall = false;
    /** Measurement switch (NBE_OFF=leaf): give every function the full call frame. */
    public static bool $noLeaf = false;
    private int $label = 0;
    private int $trap = -1;

    /** @return Inst[] */
    public function select(LirFunc $f, Alloc $ra): array
    {
        $this->out = [];
        $this->ra = $ra;
        $this->f = $f;
        $this->label = $f->nextBlock;
        $this->trap = -1;
        $this->outArea = 0;
        $this->hasCall = false;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->isCall()) {
                    $this->outArea = \max($this->outArea, (8 * \count($this->stackArgs($op)) + 15) & ~15);
                }
                if ($op->isCall() || self::$noLeaf) {
                    $this->hasCall = true;
                }
            }
        }
        $saved = \count($ra->usedCallee) + \count($ra->usedCalleeF);
        $this->frame = ($this->outArea + 8 * ($ra->nSlots + $f->frameSlots + $saved) + 15) & ~15;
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
        $this->saveRestore(true);
        $nb = \count($f->blocks);
        foreach ($f->blocks as $bi => $b) {
            $next = $bi + 1 < $nb ? $f->blocks[$bi + 1]->id : -1;
            if (isset($f->inlined[$b->id])) {
                $this->i('note', [], 0, 'inlined ' . $f->inlined[$b->id]);
            }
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

    /** The pending-exception register (docs/design/native/exceptions.md): callee-saved, never allocated, never scratch. */
    public const XEXC = 28;

    /**
     * `main`: the PHP entry, then the stdout buffer's flush; exit 0. `$exc`: the program can raise —
     * save the C caller's x28, run with it zeroed, and an exception left pending is uncaught.
     * @return Inst[]
     */
    public static function mainStub(bool $exc = false): array
    {
        if ($exc) {
            return [
                new Inst('stp_pre', [29, 30, 31], -16),
                new Inst('movsp', [29, 31]),
                new Inst('stp_pre', [self::XEXC, 31, 31], -16),
                new Inst('mov', [self::XEXC, 31]),
                new Inst('bl', [], 0, Lower::symbol('__main')),
                new Inst('cbnz', [self::XEXC], 0, '.Lunc'),
                new Inst('bl', [], 0, Runtime::FLUSH),
                new Inst('mov', [0, 31]),
                new Inst('ldp_post', [self::XEXC, 31, 31], 16),
                new Inst('ldp_post', [29, 30, 31], 16),
                new Inst('ret'),
                new Inst('label', [], 0, '.Lunc'),
                new Inst('mov', [0, self::XEXC]),
                new Inst('bl', [], 0, Runtime::UNCAUGHT),
            ];
        }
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
        return $this->outArea + 8 * ($this->ra->nSlots + $this->f->frameSlots + $j);
    }

    /** Callee-saved X registers as stp/ldp pairs (str/ldr for an odd last one), then d8–d15 one by one. */
    private function saveRestore(bool $save): void
    {
        $pair = $save ? 'stp' : 'ldp';
        $single = $save ? 'str' : 'ldr';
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
        foreach ($this->ra->usedCalleeF as $j => $r) {
            $this->i($save ? 'strd' : 'ldrd', [$r, 31], $this->calleeOff($n + $j));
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
            // out of both forms: the address goes through the x8 temporary
            $this->addImm('addi', 8, $base, $off);
            $this->i($op, [$t, 8], 0);
        }
    }

    /** ldr/str of a d register at `[base, #off]`; an offset `ldrd` cannot encode goes through x8. */
    private function fmem(string $op, int $t, int $base, int $off): void
    {
        if ($off >= 0 && $off <= 32760 && ($off & 7) === 0) {
            $this->i($op, [$t, $base], $off);
            return;
        }
        $this->addImm('addi', 8, $base, $off);
        $this->i($op, [$t, 8], 0);
    }

    /** `d = a + k` (`addi`) / `a - k` (`subi`) for any 64-bit k: imm12 forms, else the constant in x8 first. `a` is not sp. */
    private function addImm(string $op, int $d, int $a, int $k): void
    {
        if ($op === 'subi') {
            $k = -$k;
        }
        $neg = $k < 0;
        $m = $neg ? -$k : $k;
        if ($m >= 0 && $m <= 4095) {
            $this->i($neg ? 'subi' : 'addi', [$d, $a], $m);
            return;
        }
        $this->movImm(8, $k);
        $this->i('add', [$d, $a, 8]);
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
        if ($o === 'bitsf' || $o === 'fbits') {
            $toF = $o === 'bitsf';
            $a = $this->src($op->srcs[0], $toF ? 16 : 0);
            $d = $this->dstReg($op->dst);
            $this->i($toF ? 'fmov_dx' : 'fmov_xd', [$d, $a]);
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
            $this->addImm($o, $d, $a, $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'ld' || $o === 'ldh') {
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
        if ($o === 'ldf') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            $this->fmem('ldrd', $d, $a, $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'stf') {
            $this->fmem('strd', $this->src($op->srcs[0], 0), $this->src($op->srcs[1], 17), $op->imm);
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
        if ($o === 'fslot') {
            $d = $this->dstReg($op->dst);
            $this->i('addi', [$d, 31], $this->outArea + 8 * ($this->ra->nSlots + $op->imm));
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'adr') {
            $d = $this->dstReg($op->dst);
            $this->i('adrp', [$d], 0, $op->sym);
            $this->i('addpo', [$d, $d], 0, $op->sym);
            if ($op->imm !== 0) {
                $this->addImm('addi', $d, $d, $op->imm);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'lsli' || $o === 'lsri' || $o === 'asri' || $o === 'andi' || $o === 'orri' || $o === 'eori') {
            $a = $this->src($op->srcs[0], 16);
            $d = $this->dstReg($op->dst);
            // a mask that is not an arm64 logical immediate goes through x8 and the register form
            if (($o === 'andi' || $o === 'orri' || $o === 'eori') && Encoder::bitmask($op->imm) < 0) {
                $this->movImm(8, $op->imm);
                $this->i(['andi' => 'and', 'orri' => 'orr', 'eori' => 'eor'][$o], [$d, $a, 8]);
            } else {
                $this->i($o, [$d, $a], $op->imm);
            }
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
        if ($o === 'smulh' || $o === 'umulh' || $o === 'shr') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            $this->i($o === 'shr' ? 'lsrv' : $o, [$d, $a, $b]);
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
                if ($op->imm !== 2) {
                    $this->i('cmp', [$b, 31]);
                    $this->i('bcond', [], self::COND['lt'], $this->trapLabel());
                }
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
        if ($o === 'call' || $o === 'calli') {
            $this->call($op);
            return;
        }
        if ($o === 'ovf') {
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            if ($op->sym === 'mul') {
                // overflow iff the high word is not the sign of the low word (x8 = hi, x17 = sign)
                $this->i('smulh', [8, $a, $b]);
                $this->i('mul', [$d, $a, $b]);
                $this->i('asri', [17, $d], 63);
                $this->i('cmp', [8, 17]);
                $c = self::COND['ne'];
            } else {
                $this->i($op->sym === 'add' ? 'adds' : 'subs', [$d, $a, $b]);
                $c = self::COND['vs'];
            }
            $this->writeBack($op->dst, $d);
            if ($op->t1 === $next) {
                $this->i('bcond', [], $c ^ 1, self::l($op->t2));
                return;
            }
            $this->i('bcond', [], $c, self::l($op->t1));
            if ($op->t2 !== $next) {
                $this->i('b', [], 0, self::l($op->t2));
            }
            return;
        }
        if ($o === 'chkexc') {
            if ($op->t1 === $next) {
                $this->i('cbz', [self::XEXC], 0, self::l($op->t2));
                return;
            }
            $this->i('cbnz', [self::XEXC], 0, self::l($op->t1));
            if ($op->t2 !== $next) {
                $this->i('b', [], 0, self::l($op->t2));
            }
            return;
        }
        if ($o === 'setexc') {
            $this->i('mov', [self::XEXC, $this->src($op->srcs[0], 16)]);
            return;
        }
        if ($o === 'takeexc') {
            $d = $this->dstReg($op->dst);
            $this->i('mov', [$d, self::XEXC]);
            $this->i('mov', [self::XEXC, 31]);
            $this->writeBack($op->dst, $d);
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
            $this->saveRestore(false);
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

    /**
     * The args of call `$op` passed on the stack, in argument order (index into the call's own args, without a
     * `calli` target): X-class past the eighth, floats past the eighth, and on Apple the variadic ones (`hasImm`:
     * from index `imm` on), which follow the named ones.
     * @return int[]
     */
    private function stackArgs(LirOp $op): array
    {
        $srcs = $op->srcs;
        if ($op->op === 'calli') {
            \array_shift($srcs);
        }
        $fixed = $op->hasImm && Target::variadicOnStack() ? $op->imm : \count($srcs);
        /** @var int[] $out */
        $out = [];
        $ng = 0;
        $nf = 0;
        foreach ($srcs as $k => $v) {
            if ($k >= $fixed) {
                break;
            }
            if ($this->isF($v) ? $nf++ >= 8 : $ng++ >= 8) {
                $out[] = $k;
            }
        }
        for ($k = $fixed; $k < \count($srcs); $k++) {
            $out[] = $k;
        }
        return $out;
    }

    /**
     * AAPCS64 call: the stack-passed args ({@see stackArgs}) go to the outgoing
     * area first; then X-class args reach x0.. as one parallel move
     * (allocated values may live in x0–x7), float args reach d0.. (allocated
     * d registers never overlap d0–d7, so plain moves); spilled args load last.
     */
    private function call(LirOp $op): void
    {
        $onStack = $this->stackArgs($op);
        $srcs = $op->srcs;
        if ($op->op === 'calli') {
            $fp = \array_shift($srcs);
            $r = $this->src($fp, 17);
            if ($r !== 17) {
                $this->i('mov', [17, $r]);
            }
        }
        $fixed = $op->hasImm && Target::variadicOnStack() ? $op->imm : \count($srcs);
        foreach ($onStack as $j => $k) {
            $v = $srcs[$k];
            $f = $this->isF($v);
            $this->i($f ? 'strd' : 'str', [$this->src($v, $f ? 2 : 16), 31], 8 * $j);
        }
        /** @var array<int, int> $moves */
        $moves = [];
        /** @var array<int, int> $loads X target register → spilled vreg */
        $loads = [];
        /** @var array<int, int> $floads d target register → spilled vreg */
        $floads = [];
        $ng = 0;
        $nf = 0;
        foreach ($srcs as $k => $v) {
            if ($k >= $fixed) {
                break;
            }
            $f = $this->isF($v);
            $t = $f ? $nf++ : $ng++;
            if ($t > 7) {
                continue;
            }
            if (!isset($this->ra->reg[$v])) {
                if ($f) {
                    $floads[$t] = $v;
                } else {
                    $loads[$t] = $v;
                }
            } elseif ($f) {
                $this->i('fmovd', [$t, $this->ra->reg[$v]]);
            } else {
                $moves[$t] = $this->ra->reg[$v];
            }
        }
        $this->parallelMove($moves);
        foreach ($loads as $t => $v) {
            $this->i('ldr', [$t, 31], $this->slotOff($v));
        }
        foreach ($floads as $t => $v) {
            $this->i('ldrd', [$t, 31], $this->slotOff($v));
        }
        if ($op->op === 'calli') {
            $this->i('blr', [17]);
        } else {
            $this->i('bl', [], 0, $op->sym);
        }
        if ($op->dst >= 0) {
            $this->setFrom($op->dst, 0);
        }
    }

    /**
     * Entry `param` ops ({@see RangeScan} puts them first, in declaration order) as one parallel move
     * from x_i / d_i to each parameter's home; a param past x7 / d7 loads from the caller's outgoing area
     * (above the frame record, or above the frame in a leaf), after the moves. @param LirOp[] $run
     */
    private function params(array $run): void
    {
        /** @var array<int, int> $moves */
        $moves = [];
        /** @var array<int, LirOp> $stack position in the caller's area → param */
        $stack = [];
        foreach ($run as $p) {
            $f = $this->isF($p->dst);
            if ($p->imm > 7) {
                $stack[] = $p;
                continue;
            }
            if (isset($this->ra->reg[$p->dst])) {
                if ($f) {
                    $this->i('fmovd', [$this->ra->reg[$p->dst], $p->imm]);
                } else {
                    $moves[$this->ra->reg[$p->dst]] = $p->imm;
                }
            } elseif (isset($this->ra->slot[$p->dst])) {
                $this->i($f ? 'strd' : 'str', [$p->imm, 31], $this->slotOff($p->dst));
            }
        }
        $this->parallelMove($moves);
        foreach ($stack as $j => $p) {
            if (!isset($this->ra->reg[$p->dst]) && !isset($this->ra->slot[$p->dst])) {
                continue;
            }
            $f = $this->isF($p->dst);
            $d = $this->dstReg($p->dst);
            $this->i($f ? 'ldrd' : 'ldr', [$d, 31], $this->frame + ($this->hasCall ? 16 : 0) + 8 * $j);
            $this->writeBack($p->dst, $d);
        }
    }

    /** X moves dst reg → src reg, all at once; a cycle is broken through x8. @param array<int, int> $moves */
    private function parallelMove(array $moves): void
    {
        /** @var array<int, int> $todo */
        $todo = [];
        foreach ($moves as $d => $s) {
            if ($d !== $s) {
                $todo[$d] = $s;
            }
        }
        while (\count($todo) > 0) {
            $ready = -1;
            foreach ($todo as $d => $s) {
                if (!\in_array($d, $todo, true)) {
                    $ready = $d;
                    break;
                }
            }
            if ($ready >= 0) {
                $this->i('mov', [$ready, $todo[$ready]]);
                unset($todo[$ready]);
                continue;
            }
            $d = \array_key_first($todo);
            $this->i('mov', [8, $d]);
            /** @var array<int, int> $next */
            $next = [];
            foreach ($todo as $d2 => $s2) {
                $next[$d2] = $s2 === $d ? 8 : $s2;
            }
            $todo = $next;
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
        if ($op->hasImm && $op->imm >= -4095 && $op->imm <= 4095) {
            $this->i($op->imm < 0 ? 'cmni' : 'cmpi', [$a], $op->imm < 0 ? -$op->imm : $op->imm);
        } elseif ($op->hasImm) {
            $this->movImm(17, $op->imm);
            $this->i('cmp', [$a, 17]);
        } else {
            $this->i('cmp', [$a, $this->src($op->srcs[1], 17)]);
        }
    }
}
