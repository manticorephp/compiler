<?php

namespace Compile\Native\X64;

use Compile\Native\Alloc;
use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Lower;
use Compile\Native\Runtime;

/**
 * LIR + allocation → x86_64 {@see Inst} list (SysV AMD64 on Darwin and Linux; docs/design/native/amd64.md).
 * Frame, rsp-relative after the prologue: [rsp] outgoing stack args, then spill slots, then frame slots;
 * the used callee-saved registers are pushed above them, then rbp (the frame pointer: rbp = the address of the
 * saved rbp), the return address above that. Every function but an empty leaf (no call, no push, no slot) sets up
 * rbp, so a frame-pointer walk and Mach-O compact unwind (UNWIND_X86_64_MODE_RBP_FRAME) describe it
 * (docs/design/native/debuginfo.md). A function that calls keeps rsp 16-aligned at every call; no red zone. Args: rdi rsi rdx rcx r8 r9 then the stack, floats xmm0–xmm7, result rax / xmm0; a variadic
 * call sets al to the number of vector registers used.
 * Scratch, never allocated: rax (operand A / spilled result), r11 (operand B), rcx (shift count, divisor),
 * rdx (idiv / imul high half, temporaries); xmm0 / xmm1 (operands), xmm2 (spilled result), xmm3 (temp).
 * r15 is the pending-exception register (callee-saved, survives every C call).
 */
final class Isel
{
    public const RAX = 0;
    public const RCX = 1;
    public const RDX = 2;
    public const RSP = 4;
    public const R11 = 11;
    /** The pending-exception register (docs/design/native/exceptions.md): callee-saved, never allocated. */
    public const XEXC = 15;
    public const ARGS = [7, 6, 2, 1, 8, 9];
    public const RBP = 5;
    public const CALLEE = [3, 12, 13, 14];
    /** SysV has no callee-saved xmm register: a float live across a call is spilled. */
    public const CALLEE_F = [];
    public const POOL = [10, 9, 8, 6, 7, 3, 12, 13, 14];
    public const POOL_F = [8, 9, 10, 11, 12, 13, 14, 15];

    /** x86 condition codes */
    public const CC = ['o' => 0, 'no' => 1, 'b' => 2, 'ae' => 3, 'e' => 4, 'ne' => 5, 'be' => 6, 'a' => 7,
        's' => 8, 'ns' => 9, 'p' => 10, 'np' => 11, 'l' => 12, 'ge' => 13, 'le' => 14, 'g' => 15];
    /** LIR (arm64-named) integer condition → x86 condition code */
    private const ICOND = ['eq' => 4, 'ne' => 5, 'hs' => 3, 'lo' => 2, 'mi' => 8, 'pl' => 9, 'vs' => 0, 'vc' => 1,
        'hi' => 7, 'ls' => 6, 'ge' => 13, 'lt' => 12, 'gt' => 15, 'le' => 14];
    /** float `==` (ZF and not PF) / `!=` (not ZF or PF): two flags, no single code */
    private const FEQ = -1;
    private const FNE = -2;

    private InstList $out;

    public function __construct()
    {
        $this->out = new InstList();
    }
    private Alloc $ra;
    private LirFunc $f;
    private int $outArea = 0;
    private int $frame = 0;
    private bool $hasCall = false;
    /** Measurement switch (NBE_OFF=leaf): give every function the call frame. */
    public static bool $noLeaf = false;
    private int $label = 0;
    private int $trap = -1;
    /** Position of the op being selected, counted as {@see \Compile\Native\Ranges} counts it */
    private int $pos = 0;
    /** rbp frame: every function but an empty leaf */
    private bool $record = false;
    private int $lastLine = 0;
    private int $lastScope = 0;

    /** @return InstList */
    public function select(LirFunc $f, Alloc $ra): InstList
    {
        $this->out = new InstList();
        $this->ra = $ra;
        $this->f = $f;
        // (a list, not the map `fpr`: one lookup per operand)
        $this->fl = [];
        for ($v = $f->nextVreg; $v > 0; $v--) {
            $this->fl[] = false;
        }
        foreach ($f->fpr as $v => $_) {
            $this->fl[$v] = true;
        }
        $this->label = $f->nextBlock;
        $this->trap = -1;
        $this->outArea = 0;
        $this->hasCall = false;
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->isCall()) {
                    $this->outArea = \max($this->outArea, 8 * \count($this->stackArgs($op)));
                }
                if ($op->isCall() || self::$noLeaf) {
                    $this->hasCall = true;
                }
            }
        }
        $this->frame = $this->outArea + 8 * ($ra->nSlots + $f->frameSlots);
        $this->record = $this->hasCall || $ra->usedCallee !== [] || $this->frame > 0;
        $pushed = 8 * \count($ra->usedCallee) + ($this->record ? 8 : 0);
        if ($this->hasCall) {
            $this->frame += (16 - ((8 + $pushed + $this->frame) & 15)) & 15;
        }
        $this->lastLine = 0;
        $this->lastScope = 0;
        $this->prologue();
        $nb = \count($f->blocks);
        $this->pos = 0;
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
                    $this->pos += \count($run);
                    continue;
                }
                $this->loc($ops[$k]);
                $this->op($ops[$k], $next);
                $this->pos++;
            }
        }
        if ($this->trap >= 0) {
            $this->i('label', [], 0, self::l($this->trap));
            $this->i('ud2');
        }
        // (the selector outlives the function: it keeps neither its code nor its allocation)
        $out = $this->out;
        $this->out = new InstList();
        $this->ra = new Alloc();
        return $out;
    }

    /** DWARF register numbers of the x86_64 GPRs (rax rdx rcx rbx rsi rdi rbp rsp r8–r15 order differs from the encoding). */
    public const DWARF = [0, 2, 1, 3, 7, 6, 4, 5, 8, 9, 10, 11, 12, 13, 14, 15];

    /**
     * `push rbp; mov rbp, rsp`, the callee-saved pushes, the frame (probed). The `cfi` marks feed `.eh_frame`; the
     * `compact` mark is the Mach-O encoding: UNWIND_X86_64_MODE_RBP_FRAME with the pushed registers (the one at the
     * lowest address first, 3 bits each: rbx 1, r12 2, r13 3, r14 4) at rbp - 8 * count, or an empty leaf's
     * UNWIND_X86_64_MODE_STACK_IMMD of one word (the return address).
     */
    private function prologue(): void
    {
        if (!$this->record) {
            $this->i('cfi', [], 0x02000000 | (1 << 16), 'compact');
            return;
        }
        $cs = $this->ra->usedCallee;
        $n = \count($cs);
        $regs = 0;
        for ($j = $n - 1, $k = 0; $j >= 0; $j--, $k++) {
            $regs |= [3 => 1, 12 => 2, 13 => 3, 14 => 4, 15 => 5][$cs[$j]] << (3 * $k);
        }
        $this->i('cfi', [], 0x01000000 | ($n << 16) | $regs, 'compact');
        $this->i('push', [self::RBP]);
        $this->i('cfi', [self::RSP], 16, 'cfa');
        $this->i('cfi', [self::RBP], -16, 'off');
        $this->i('mov', [self::RBP, self::RSP]);
        $this->i('cfi', [self::RBP], 16, 'cfa');
        foreach ($cs as $j => $r) {
            $this->i('push', [$r]);
        }
        foreach ($cs as $j => $r) {
            $this->i('cfi', [$r], -24 - 8 * $j, 'off');
        }
        $this->rspDown($this->frame);
    }

    /** At a `ret`, after the result is in rax / xmm0; `cfi` marks bracket it so the body's rules resume after. */
    private function epilogue(): void
    {
        if (!$this->record) {
            $this->i('ret');
            return;
        }
        $this->i('cfi', [], 0, 'remember');
        if ($this->frame > 0) {
            $this->i('addi', [self::RSP], $this->frame);
        }
        $cs = $this->ra->usedCallee;
        for ($j = \count($cs) - 1; $j >= 0; $j--) {
            $this->i('pop', [$cs[$j]]);
        }
        $this->i('pop', [self::RBP]);
        $this->i('cfi', [self::RSP], 8, 'cfa');
        $this->i('cfi', \array_merge([self::RBP], $cs), 0, 'same');
        $this->i('ret');
        $this->i('cfi', [], 0, 'restore');
    }

    /** A `loc` mark where the source position changes (an op with line 0 carries the last one over). */
    private function loc(LirOp $op): void
    {
        if ($op->line <= 0 || ($op->line === $this->lastLine && $op->scope === $this->lastScope)) {
            return;
        }
        $this->lastLine = $op->line;
        $this->lastScope = $op->scope;
        $this->i('loc', [$op->scope], $op->line);
    }

    /** One page: the smallest stack guard of any target. */
    private const PAGE = 4096;

    /**
     * rsp -= `$n`. A frame larger than a page touches every page on the way down (a store at each new rsp), so it
     * cannot step over the guard page; many pages go in a loop counted in r11 (scratch, free at entry).
     */
    private function rspDown(int $n): void
    {
        if ($n <= self::PAGE) {
            if ($n > 0) {
                $this->i('subi', [self::RSP], $n);
            }
            return;
        }
        $pages = $n >> 12;
        if ($pages <= 4) {
            for ($p = 0; $p < $pages; $p++) {
                $this->i('subi', [self::RSP], self::PAGE);
                $this->i('st', [self::RAX, self::RSP], 0);
            }
        } else {
            $loop = self::l($this->label++);
            $this->i('movi', [self::R11], $pages);
            $this->i('label', [], 0, $loop);
            $this->i('subi', [self::RSP], self::PAGE);
            $this->i('st', [self::RAX, self::RSP], 0);
            $this->i('subi', [self::R11], 1);
            $this->i('jcc', [], self::CC['ne'], $loop);
        }
        if (($n & 4095) > 0) {
            $this->i('subi', [self::RSP], $n & 4095);
        }
    }

    /**
     * `main`: the PHP entry, then the stdout buffer's flush; exit 0. `$exc`: the program can raise — save the
     * C caller's r15, run with it zeroed, and an exception left pending is uncaught. An rbp frame (plus r15 and a
     * pad word with `$exc`) keeps rsp 16-aligned. `$init`: a function to call first ({@see \Compile\Native\CrashTrace}).
     * @return Inst[]
     */
    public static function mainStub(bool $exc = false, string $init = ''): array
    {
        $o = [
            new Inst('cfi', [], 0x01000000 | ($exc ? (1 << 16) | 5 : 0), 'compact'),
            new Inst('push', [self::RBP]),
            new Inst('cfi', [self::RSP], 16, 'cfa'),
            new Inst('cfi', [self::RBP], -16, 'off'),
            new Inst('mov', [self::RBP, self::RSP]),
            new Inst('cfi', [self::RBP], 16, 'cfa'),
        ];
        if ($exc) {
            $o[] = new Inst('push', [self::XEXC]);
            $o[] = new Inst('cfi', [self::XEXC], -24, 'off');
            $o[] = new Inst('subi', [self::RSP], 8);
            $o[] = new Inst('zero', [self::XEXC]);
        }
        if ($init !== '') {
            $o[] = new Inst('call', [], 0, $init);
        }
        $o[] = new Inst('call', [], 0, Lower::symbol('__main'));
        if ($exc) {
            $o[] = new Inst('test', [self::XEXC, self::XEXC]);
            $o[] = new Inst('jcc', [], self::CC['ne'], '.Lunc');
        }
        $o[] = new Inst('call', [], 0, Runtime::FLUSH);
        $o[] = new Inst('zero', [self::RAX]);
        $o[] = new Inst('cfi', [], 0, 'remember');
        if ($exc) {
            $o[] = new Inst('addi', [self::RSP], 8);
            $o[] = new Inst('pop', [self::XEXC]);
        }
        $o[] = new Inst('pop', [self::RBP]);
        $o[] = new Inst('cfi', [self::RSP], 8, 'cfa');
        $o[] = new Inst('cfi', $exc ? [self::RBP, self::XEXC] : [self::RBP], 0, 'same');
        $o[] = new Inst('ret');
        $o[] = new Inst('cfi', [], 0, 'restore');
        if ($exc) {
            $o[] = new Inst('label', [], 0, '.Lunc');
            $o[] = new Inst('mov', [7, self::XEXC]);
            $o[] = new Inst('call', [], 0, Runtime::UNCAUGHT);
            $o[] = new Inst('ud2');
        }
        return $o;
    }

    private static function l(int $n): string
    {
        return '.L' . $n;
    }

    /** @param int[] $r */
    private function i(string $op, array $r = [], int $imm = 0, string $sym = ''): void
    {
        $this->out->add($op, $r, $imm, $sym);
    }

    private static function simm32(int $v): bool
    {
        return $v >= -2147483648 && $v <= 2147483647;
    }

    /**
     * Arguments of `$op` passed on the stack, in argument order (index into the call's own args, without a `calli`
     * target): integer-class args past the sixth, floats past the eighth.
     * @return int[]
     */
    private function stackArgs(LirOp $op): array
    {
        $srcs = $op->srcs;
        if ($op->op === 'calli') {
            \array_shift($srcs);
        }
        $ng = 0;
        $nf = 0;
        /** @var int[] $out */
        $out = [];
        foreach ($srcs as $k => $v) {
            if (isset($this->f->fpr[$v]) ? $nf++ >= 8 : $ng++ >= 6) {
                $out[] = $k;
            }
        }
        return $out;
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

    /** @var list<bool> vreg → of class float ({@see LirFunc::$fpr}) */
    private array $fl = [];

    private function isF(int $v): bool
    {
        return $this->fl[$v] ?? false;
    }

    /** Register holding `$v` (its class); a spilled value is loaded into `$scratch`. */
    private function src(int $v, int $scratch): int
    {
        if (($this->ra->reg[$v] ?? -1) >= 0) {
            return $this->ra->reg[$v];
        }
        $this->i($this->isF($v) ? 'ldsd' : 'ld', [$scratch, self::RSP], $this->slotOff($v));
        return $scratch;
    }

    private function dstReg(int $v): int
    {
        $r = $this->ra->reg[$v] ?? -1;
        return $r >= 0 ? $r : ($this->isF($v) ? 2 : self::RAX);
    }

    private function writeBack(int $v, int $r): void
    {
        if (($this->ra->reg[$v] ?? -1) < 0) {
            $this->i($this->isF($v) ? 'stsd' : 'st', [$r, self::RSP], $this->slotOff($v));
        }
    }

    /** `$v` := register `$r` of `$v`'s class. */
    private function setFrom(int $v, int $r): void
    {
        if (($this->ra->reg[$v] ?? -1) < 0) {
            $this->writeBack($v, $r);
        } elseif ($this->ra->reg[$v] !== $r) {
            $this->i($this->isF($v) ? 'movaps' : 'mov', [$this->ra->reg[$v], $r]);
        }
    }

    private function mov(int $d, int $s): void
    {
        if ($d !== $s) {
            $this->i('mov', [$d, $s]);
        }
    }

    private function movaps(int $d, int $s): void
    {
        if ($d !== $s) {
            $this->i('movaps', [$d, $s]);
        }
    }

    /** `base + index` (an indexed `ldb` / `stb`) into rdx; ponytail: no SIB form in the encoder, so one add. */
    private function indexed(int $base, int $idx): int
    {
        $x = $this->src($idx, self::RDX);
        if ($x !== self::RDX) {
            $this->mov(self::RDX, $base);
            $this->i('add', [self::RDX, $x]);
        } else {
            $this->i('add', [self::RDX, $base]);
        }
        return self::RDX;
    }

    /** `[base + off]` as an encodable (base, disp) pair: an offset past 32 bits goes through rdx. @return int[] */
    private function addr(int $base, int $off): array
    {
        if (self::simm32($off)) {
            return [$base, $off];
        }
        $this->i('movi', [self::RDX], $off);
        $this->i('add', [self::RDX, $base]);
        return [self::RDX, 0];
    }

    /** `d op= imm` for a 64-bit immediate: imm32 form, else through `$tmp`. */
    private function aluImm(string $op, int $d, int $imm, int $tmp): void
    {
        if (self::simm32($imm)) {
            $this->i($op . 'i', [$d], $imm);
            return;
        }
        $this->i('movi', [$tmp], $imm);
        $this->i($op, [$d, $tmp]);
    }

    /** `d = a op b` over two-address `$x` (GPR or, `$fp`, xmm), `$comm`: commutative. */
    private function bin(LirOp $op, string $x, bool $comm, bool $fp): void
    {
        $a = $this->src($op->srcs[0], $fp ? 0 : self::RAX);
        $b = $this->src($op->srcs[1], $fp ? 1 : self::R11);
        $d = $this->dstReg($op->dst);
        if ($d === $b && $d !== $a) {
            if ($comm) {
                $this->i($x, [$d, $a]);
            } else {
                $t = $fp ? 3 : self::RDX;
                $fp ? $this->movaps($t, $a) : $this->mov($t, $a);
                $this->i($x, [$t, $b]);
                $fp ? $this->movaps($d, $t) : $this->mov($d, $t);
            }
        } else {
            $fp ? $this->movaps($d, $a) : $this->mov($d, $a);
            $this->i($x, [$d, $b]);
        }
        $this->writeBack($op->dst, $d);
    }

    /** `d = op(a)` for a unary two-address GPR op (`$a` first copied into `d`). */
    private function un(LirOp $op): int
    {
        $a = $this->src($op->srcs[0], self::RAX);
        $d = $this->dstReg($op->dst);
        $this->mov($d, $a);
        return $d;
    }

    private function op(LirOp $op, int $next): void
    {
        $o = $op->op;
        if ($o === 'const') {
            $d = $this->dstReg($op->dst);
            $this->i($op->imm === 0 ? 'zero' : 'movi', [$d], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fconst') {
            $d = $this->dstReg($op->dst);
            if ($op->imm === 0) {
                $this->i('xorpd', [$d, $d]);
            } else {
                $this->i('movi', [self::RAX], $op->imm);
                $this->i('movq_xr', [$d, self::RAX]);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'mov') {
            $this->setFrom($op->dst, $this->src($op->srcs[0], $this->isF($op->dst) ? 0 : self::RAX));
            return;
        }
        if ($o === 'add' || $o === 'mul' || $o === 'and' || $o === 'orr' || $o === 'eor') {
            $x = ['add' => 'add', 'mul' => 'imul', 'and' => 'and', 'orr' => 'or', 'eor' => 'xor'][$o];
            $this->bin($op, $x, true, false);
            return;
        }
        if ($o === 'sub') {
            $this->bin($op, 'sub', false, false);
            return;
        }
        if ($o === 'fadd' || $o === 'fmul') {
            $this->bin($op, $o === 'fadd' ? 'addsd' : 'mulsd', true, true);
            return;
        }
        if ($o === 'fsub') {
            $this->bin($op, 'subsd', false, true);
            return;
        }
        if ($o === 'fdiv') {
            if ($op->imm !== 1) {
                $b = $this->src($op->srcs[1], 1);
                $ok = self::l($this->label++);
                $this->i('xorpd', [3, 3]);
                $this->i('ucomisd', [$b, 3]);
                $this->i('jcc', [], self::CC['p'], $ok);
                $this->i('jcc', [], self::CC['e'], $this->trapLabel());
                $this->i('label', [], 0, $ok);
            }
            $this->bin($op, 'divsd', false, true);
            return;
        }
        if ($o === 'bitsf') {
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            $this->i('movq_xr', [$d, $a]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fbits') {
            $a = $this->src($op->srcs[0], 0);
            $d = $this->dstReg($op->dst);
            $this->i('movq_rx', [$d, $a]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fneg' || $o === 'fabs') {
            $a = $this->src($op->srcs[0], 0);
            $d = $this->dstReg($op->dst);
            $this->i('movq_rx', [self::RAX, $a]);
            $this->i($o === 'fneg' ? 'btc' : 'btr', [self::RAX], 63);
            $this->i('movq_xr', [$d, self::RAX]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fsqrt' || $o === 'frintm' || $o === 'frintp' || $o === 'i2f' || $o === 'f2i') {
            $a = $this->src($op->srcs[0], $o === 'i2f' ? self::RAX : 0);
            $d = $this->dstReg($op->dst);
            if ($o === 'fsqrt') {
                $this->i('sqrtsd', [$d, $a]);
            } elseif ($o === 'i2f') {
                $this->i('cvtsi2sd', [$d, $a]);
            } elseif ($o === 'f2i') {
                // LIR f2i saturates (arm64 fcvtzs; NaN → 0); cvttsd2si answers PHP_INT_MIN for every out-of-range
                // input, so that one value is re-decided: NaN → 0, positive → PHP_INT_MAX, else it stands
                $done = self::l($this->label++);
                $nan = self::l($this->label++);
                $this->i('cvttsd2si', [$d, $a]);
                $this->i('cmpi', [$d], 1);
                $this->i('jcc', [], self::CC['no'], $done);
                $this->i('xorpd', [3, 3]);
                $this->i('ucomisd', [$a, 3]);
                $this->i('jcc', [], self::CC['p'], $nan);
                $this->i('jcc', [], self::CC['be'], $done);
                $this->i('movi', [$d], \PHP_INT_MAX);
                $this->i('jmp', [], 0, $done);
                $this->i('label', [], 0, $nan);
                $this->i('zero', [$d]);
                $this->i('label', [], 0, $done);
            } else {
                $this->i('roundsd', [$d, $a], $o === 'frintm' ? 9 : 10);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'addi' || $o === 'subi') {
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            $k = $o === 'addi' ? $op->imm : -$op->imm;
            if (self::simm32($k)) {
                if ($d === $a) {
                    if ($k !== 0) {
                        $this->i('addi', [$d], $k);
                    }
                } else {
                    $this->i('lea', [$d, $a], $k);
                }
            } else {
                $this->mov($d, $a);
                $this->aluImm('add', $d, $k, self::R11);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'ld' || $o === 'ldh') {
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            [$ab, $ao] = $this->addr($a, $op->imm);
            $this->i('ld', [$d, $ab], $ao);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'st') {
            $v = $this->src($op->srcs[0], self::RAX);
            [$ab, $ao] = $this->addr($this->src($op->srcs[1], self::R11), $op->imm);
            $this->i('st', [$v, $ab], $ao);
            return;
        }
        if ($o === 'ldf') {
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            [$ab, $ao] = $this->addr($a, $op->imm);
            $this->i('ldsd', [$d, $ab], $ao);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'stf') {
            $v = $this->src($op->srcs[0], 0);
            [$ab, $ao] = $this->addr($this->src($op->srcs[1], self::R11), $op->imm);
            $this->i('stsd', [$v, $ab], $ao);
            return;
        }
        if ($o === 'ldb') {
            $a = $this->src($op->srcs[0], self::RAX);
            if (\count($op->srcs) === 2) {
                $a = $this->indexed($a, $op->srcs[1]);
            }
            $d = $this->dstReg($op->dst);
            $this->i('ldb', [$d, $a], 0);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'addl' || $o === 'ldx' || $o === 'ldfx') {
            $a = $this->src($op->srcs[0], self::RAX);
            $x = $this->src($op->srcs[1], self::RDX);
            $d = $this->dstReg($op->dst);
            $this->i($o === 'addl' ? 'leax' : ($o === 'ldx' ? 'ldx' : 'ldsdx'), [$d, $a, $x], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'stx' || $o === 'stfx') {
            $v = $this->src($op->srcs[0], $o === 'stx' ? self::RAX : 0);
            $this->i($o === 'stx' ? 'stx' : 'stsdx', [$v, $this->src($op->srcs[1], self::R11), $this->src($op->srcs[2], self::RDX)], $op->imm);
            return;
        }
        if ($o === 'stb') {
            if (\count($op->srcs) === 3) {
                $a = $this->indexed($this->src($op->srcs[1], self::R11), $op->srcs[2]);
                $this->i('stb', [$this->src($op->srcs[0], self::RAX), $a], 0);
                return;
            }
            $this->i('stb', [$this->src($op->srcs[0], self::RAX), $this->src($op->srcs[1], self::R11)], 0);
            return;
        }
        if ($o === 'fp') {
            $d = $this->dstReg($op->dst);
            $this->i('mov', [$d, self::RBP]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fslot') {
            $d = $this->dstReg($op->dst);
            $this->i('lea', [$d, self::RSP], $this->outArea + 8 * ($this->ra->nSlots + $op->imm));
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'adr') {
            $d = $this->dstReg($op->dst);
            $this->i('learip', [$d], 0, $op->sym);
            if ($op->imm !== 0) {
                if (self::simm32($op->imm)) {
                    $this->i('lea', [$d, $d], $op->imm);
                } else {
                    $this->aluImm('add', $d, $op->imm, self::R11);
                }
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'lsli' || $o === 'lsri' || $o === 'asri') {
            $d = $this->un($op);
            $this->i(['lsli' => 'shli', 'lsri' => 'shri', 'asri' => 'sari'][$o], [$d], $op->imm);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'andi' || $o === 'orri' || $o === 'eori') {
            $d = $this->un($op);
            $this->aluImm(['andi' => 'and', 'orri' => 'or', 'eori' => 'xor'][$o], $d, $op->imm, self::R11);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'smod2') {
            // a > 0 ? a & mask : -((-a) & mask); PHP_INT_MIN gives 0 either way
            $a = $this->src($op->srcs[0], self::RAX);
            $mask = (1 << $op->imm) - 1;
            $this->mov(self::R11, $a);
            $this->i('neg', [self::R11]);
            $this->aluImm('and', self::R11, $mask, self::RCX);
            $this->i('neg', [self::R11]);
            $this->mov(self::RDX, $a);
            $this->aluImm('and', self::RDX, $mask, self::RCX);
            $this->i('test', [$a, $a]);
            $this->i('cmov', [self::R11, self::RDX], self::CC['g']);
            $this->setFrom($op->dst, self::R11);
            return;
        }
        if ($o === 'msub') {
            $n = $this->src($op->srcs[0], self::R11);
            $this->mov(self::R11, $n);
            $this->i('imul', [self::R11, $this->src($op->srcs[1], self::RCX)]);
            $this->mov(self::RDX, $this->src($op->srcs[2], self::RAX));
            $this->i('sub', [self::RDX, self::R11]);
            $this->setFrom($op->dst, self::RDX);
            return;
        }
        if ($o === 'smulh' || $o === 'umulh') {
            $b = $this->src($op->srcs[1], self::RCX);
            $this->mov(self::RAX, $this->src($op->srcs[0], self::RAX));
            $this->i($o === 'smulh' ? 'imul1' : 'mul1', [$b]);
            $this->setFrom($op->dst, self::RDX);
            return;
        }
        if ($o === 'div' || $o === 'mod') {
            $this->divmod($op);
            return;
        }
        if ($o === 'shl' || $o === 'sar' || $o === 'shr') {
            $this->mov(self::RCX, $this->src($op->srcs[1], self::RCX));
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            if ($o === 'shr' || $op->imm === 1) {
                $this->mov($d, $a);
                $this->i($o, [$d]);
            } else {
                $big = self::l($this->label++);
                $done = self::l($this->label++);
                if ($op->imm !== 2) {
                    $this->i('test', [self::RCX, self::RCX]);
                    $this->i('jcc', [], self::CC['l'], $this->trapLabel());
                }
                $this->i('cmpi', [self::RCX], 63);
                $this->i('jcc', [], self::CC['a'], $big);
                $this->mov($d, $a);
                $this->i($o, [$d]);
                $this->i('jmp', [], 0, $done);
                $this->i('label', [], 0, $big);
                if ($o === 'shl') {
                    $this->i('zero', [$d]);
                } else {
                    $this->mov($d, $a);
                    $this->i('sari', [$d], 63);
                }
                $this->i('label', [], 0, $done);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'neg' || $o === 'bnot') {
            $d = $this->un($op);
            $this->i($o === 'neg' ? 'neg' : 'not', [$d]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'veqw' || $o === 'vfindb' || $o === 'vhighb' || $o === 'vcntb' || $o === 'vrepb' || $o === 'vflipb' || $o === 'vrev16b' || $o === 'vtbl64b' || $o === 'vtbl128b') {
            $this->vector($op);
            return;
        }
        if ($o === 'eqany') {
            // per word: cmp, sete, or-ed into rcx (no conditional compare on x86)
            $x = $this->src($op->srcs[0], self::R11);
            $n = \count($op->srcs);
            for ($k = 1; $k < $n; $k++) {
                $this->i('cmp', [$this->src($op->srcs[$k], self::RAX), $x]);
                $t = $k === 1 ? self::RCX : self::RDX;
                $this->i('setcc', [$t], self::ICOND['eq']);
                $this->i('movzxb', [$t, $t]);
                if ($k > 1) {
                    $this->i('or', [self::RCX, self::RDX]);
                }
            }
            $d = $this->dstReg($op->dst);
            $this->mov($d, self::RCX);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'cset') {
            $cc = $this->compare($op);
            $d = $this->dstReg($op->dst);
            if ($cc >= 0) {
                $this->i('setcc', [$d], $cc);
                $this->i('movzxb', [$d, $d]);
            } else {
                $this->i('setcc', [self::RAX], $cc === self::FEQ ? self::CC['e'] : self::CC['ne']);
                $this->i('setcc', [self::RCX], $cc === self::FEQ ? self::CC['np'] : self::CC['p']);
                $this->i('movzxb', [self::RAX, self::RAX]);
                $this->i('movzxb', [self::RCX, self::RCX]);
                $this->i($cc === self::FEQ ? 'and' : 'or', [self::RAX, self::RCX]);
                $this->mov($d, self::RAX);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'sel') {
            // (mov and a reload leave the flags alone; an integer compare: one condition code)
            $cc = $this->compare($op);
            $n = \count($op->srcs);
            $a = $this->src($op->srcs[$n - 2], self::R11);
            $b = $this->src($op->srcs[$n - 1], self::RAX);
            $d = $this->dstReg($op->dst);
            if ($d === $a) {
                $this->i('cmov', [$d, $b], $cc ^ 1);
            } else {
                $this->mov($d, $b);
                $this->i('cmov', [$d, $a], $cc);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'call' || $o === 'calli') {
            $this->call($op);
            return;
        }
        if ($o === 'ovf' && $op->hasImm) {
            $a = $this->src($op->srcs[0], self::RAX);
            $d = $this->dstReg($op->dst);
            $this->mov($d, $a);
            $this->i($op->sym . 'i', [$d], $op->imm);
            $this->writeBack($op->dst, $d);
            $this->branch(self::CC['o'], $op->t1, $op->t2, $next);
            return;
        }
        if ($o === 'ovf') {
            $x = ['add' => 'add', 'sub' => 'sub', 'mul' => 'imul'][$op->sym];
            $this->bin($op, $x, $op->sym !== 'sub', false);
            $this->branch(self::CC['o'], $op->t1, $op->t2, $next);
            return;
        }
        if ($o === 'chkexc') {
            if ($op->t1 === $op->t2) {
                // both edges to one block: a plain jump
                if ($op->t1 !== $next) {
                    $this->i('jmp', [], 0, self::l($op->t1));
                }
                return;
            }
            $this->i('test', [self::XEXC, self::XEXC]);
            $this->branch(self::CC['ne'], $op->t1, $op->t2, $next);
            return;
        }
        if ($o === 'setexc') {
            $this->mov(self::XEXC, $this->src($op->srcs[0], self::RAX));
            return;
        }
        if ($o === 'takeexc') {
            $d = $this->dstReg($op->dst);
            $this->mov($d, self::XEXC);
            $this->i('zero', [self::XEXC]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'trap') {
            $this->i('jmp', [], 0, $this->trapLabel());
            return;
        }
        if ($o === 'br') {
            if ($op->t1 !== $next) {
                $this->i('jmp', [], 0, self::l($op->t1));
            }
            return;
        }
        if ($o === 'cbr') {
            $this->branch($this->compare($op), $op->t1, $op->t2, $next);
            return;
        }
        if ($o === 'ret') {
            if (\count($op->srcs) > 0) {
                $v = $op->srcs[0];
                if ($this->isF($v)) {
                    $this->movaps(0, $this->src($v, 0));
                } else {
                    $this->mov(self::RAX, $this->src($v, self::RAX));
                }
            } else {
                $this->i('zero', [self::RAX]);
            }
            $this->epilogue();
            return;
        }
        throw new \LogicException('isel x64: unknown LIR op ' . $o);
    }

    /**
     * idiv: dividend in rax, cqo, quotient rax / remainder rdx. php: a zero divisor traps, `div` traps on
     * PHP_INT_MIN / -1 (unless imm=1 proves it away); `mod` by -1 is 0 (idiv would fault on PHP_INT_MIN).
     */
    private function divmod(LirOp $op): void
    {
        $b = $this->src($op->srcs[1], self::RCX);
        $a = $this->src($op->srcs[0], self::RAX);
        $this->mov(self::RAX, $a);
        if ($op->imm !== 1) {
            $this->i('test', [$b, $b]);
            $this->i('jcc', [], self::CC['e'], $this->trapLabel());
        }
        if ($op->op === 'div') {
            if ($op->imm !== 1) {
                $ok = self::l($this->label++);
                $this->i('cmpi', [$b], -1);
                $this->i('jcc', [], self::CC['ne'], $ok);
                $this->i('movi', [self::RDX], \PHP_INT_MIN);
                $this->i('cmp', [self::RAX, self::RDX]);
                $this->i('jcc', [], self::CC['e'], $this->trapLabel());
                $this->i('label', [], 0, $ok);
            }
            $this->i('cqo');
            $this->i('idiv', [$b]);
            $this->setFrom($op->dst, self::RAX);
            return;
        }
        $m1 = self::l($this->label++);
        $done = self::l($this->label++);
        $this->i('cmpi', [$b], -1);
        $this->i('jcc', [], self::CC['e'], $m1);
        $this->i('cqo');
        $this->i('idiv', [$b]);
        $this->i('jmp', [], 0, $done);
        $this->i('label', [], 0, $m1);
        $this->i('zero', [self::RDX]);
        $this->i('label', [], 0, $done);
        $this->setFrom($op->dst, self::RDX);
    }

    /** Jump to t1 when condition `$cc` (an x86 code, or FEQ / FNE) holds, else to t2; `$next` falls through. */
    private function branch(int $cc, int $t1, int $t2, int $next): void
    {
        if ($cc === self::FEQ) {
            if ($t1 === $next) {
                $this->i('jcc', [], self::CC['p'], self::l($t2));
                $this->i('jcc', [], self::CC['ne'], self::l($t2));
                return;
            }
            $this->i('jcc', [], self::CC['p'], self::l($t2));
            $this->i('jcc', [], self::CC['e'], self::l($t1));
        } elseif ($cc === self::FNE) {
            if ($t1 === $next) {
                $this->i('jcc', [], self::CC['p'], self::l($t1));
                $this->i('jcc', [], self::CC['e'], self::l($t2));
                return;
            }
            $this->i('jcc', [], self::CC['p'], self::l($t1));
            $this->i('jcc', [], self::CC['ne'], self::l($t1));
        } else {
            if ($t1 === $next) {
                $this->i('jcc', [], $cc ^ 1, self::l($t2));
                return;
            }
            $this->i('jcc', [], $cc, self::l($t1));
        }
        if ($t2 !== $next) {
            $this->i('jmp', [], 0, self::l($t2));
        }
    }

    /**
     * Set flags for `$op` (cset / cbr) and answer the x86 condition to test. Floats: ucomisd, with `<` / `<=`
     * swapped into `>` / `>=` so every ordered test is false on NaN; `==` / `!=` need PF too (FEQ / FNE).
     */
    /** xmm`$x` := the low byte of GPR `$r` in all 16 lanes (SSE2: no pshufb). */
    private function bcastByte(int $x, int $r): void
    {
        $this->i('movq_xr', [$x, $r]);
        $this->i('punpcklbw', [$x, $x]);
        $this->i('punpcklwd', [$x, $x]);
        $this->i('pshufd', [$x, $x], 0);
    }

    /** The SSE2 scans ({@see LirOp}): xmm0–xmm7 are never allocated; rax / rcx / rdx / r11 are scratch. */
    private function vector(LirOp $op): void
    {
        $o = $op->op;
        if ($o === 'vrepb') {
            $this->bcastByte(0, $this->src($op->srcs[2], self::RCX));
            $this->bcastByte(2, $this->src($op->srcs[3], self::RCX));
            $d = $this->src($op->srcs[0], self::R11);
            $this->i('movdqu_ld', [1, $this->src($op->srcs[1], self::RAX)], 0);
            // xmm3 = mask; (mask & to) | (~mask & byte)
            $this->i('movaps', [3, 1]);
            $this->i('pcmpeqb', [3, 0]);
            $this->i('movaps', [4, 3]);
            $this->i('pand', [4, 2]);
            $this->i('pandn', [3, 1]);
            $this->i('por', [3, 4]);
            $this->i('movdqu_st', [3, $d], 0);
            return;
        }
        if ($o === 'vflipb') {
            $this->bcastByte(0, $this->src($op->srcs[2], self::RCX));
            $this->bcastByte(2, $this->src($op->srcs[3], self::RCX));
            $d = $this->src($op->srcs[0], self::R11);
            $this->i('movdqu_ld', [1, $this->src($op->srcs[1], self::RAX)], 0);
            // SSE2 has no unsigned compare: byte >= lo is max(byte, lo) == byte, byte <= hi is min(byte, hi) == byte
            $this->i('movaps', [3, 1]);
            $this->i('pmaxub', [3, 0]);
            $this->i('pcmpeqb', [3, 1]);
            $this->i('movaps', [4, 1]);
            $this->i('pminub', [4, 2]);
            $this->i('pcmpeqb', [4, 1]);
            $this->i('pand', [3, 4]);
            $this->i('movi', [self::RCX], 0x20);
            $this->bcastByte(0, self::RCX);
            $this->i('pand', [3, 0]);
            $this->i('pxor', [1, 3]);
            $this->i('movdqu_st', [1, $d], 0);
            return;
        }
        if ($o === 'vrev16b') {
            $d = $this->src($op->srcs[0], self::R11);
            $this->i('movdqu_ld', [1, $this->src($op->srcs[1], self::RAX)], 0);
            // the bytes of each word, the words of each half, the halves (SSE2: no pshufb)
            $this->i('movaps', [2, 1]);
            $this->i('psrlwi', [1], 8);
            $this->i('psllwi', [2], 8);
            $this->i('por', [1, 2]);
            $this->i('pshuflw', [1, 1], 0x1B);
            $this->i('pshufhw', [1, 1], 0x1B);
            $this->i('pshufd', [1, 1], 0x4E);
            $this->i('movdqu_st', [1, $d], 0);
            return;
        }
        if ($o === 'vtbl64b' || $o === 'vtbl128b') {
            // no table lookup in SSE2: byte by byte, unrolled
            $d = $this->src($op->srcs[0], self::R11);
            $s = $this->src($op->srcs[1], self::RAX);
            $t = $this->src($op->srcs[2], self::RDX);
            if ($o === 'vtbl128b') {
                $this->i('movdqu_ld', [1, $s], 0);
            }
            for ($k = 0; $k < 16; $k++) {
                $this->i('ldb', [self::RCX, $s], $k);
                // (vtbl64b: an unspecified entry, but of the table)
                $this->i('andi', [self::RCX], $o === 'vtbl128b' ? 127 : 63);
                $this->i('add', [self::RCX, $t]);
                $this->i('ldb', [self::RCX, self::RCX], 0);
                $this->i('stb', [self::RCX, $d], $k);
            }
            if ($o === 'vtbl128b') {
                // 0 > byte: 255 where the top bit is set
                $this->i('pxor', [2, 2]);
                $this->i('pcmpgtb', [2, 1]);
                $this->i('movdqu_ld', [3, $d], 0);
                $this->i('por', [3, 2]);
                $this->i('movdqu_st', [3, $d], 0);
            }
            return;
        }
        if ($o === 'veqw') {
            $p = $this->src($op->srcs[1], self::RAX);
            $this->i('movq_xr', [0, $this->src($op->srcs[0], self::R11)]);
            $this->i('punpcklqdq', [0, 0]);
            for ($k = 1; $k <= 4; $k++) {
                // a qword lane is equal when both its dwords are (no pcmpeqq in SSE2)
                $this->i('movdqu_ld', [$k, $p], 16 * ($k - 1));
                $this->i('pcmpeqd', [$k, 0]);
                $this->i('pshufd', [5, $k], 0xB1);
                $this->i('pand', [$k, 5]);
            }
            $this->i('por', [1, 2]);
            $this->i('por', [3, 4]);
            $this->i('por', [1, 3]);
            $d = $this->dstReg($op->dst);
            $this->i('pmovmskb', [$d, 1]);
            $this->writeBack($op->dst, $d);
            return;
        }
        $p = $this->src($op->srcs[0], self::RAX);
        if ($o !== 'vhighb') {
            $this->bcastByte(0, $this->src($op->srcs[1], self::RCX));
        }
        $this->i('movdqu_ld', [1, $p], 0);
        if ($o !== 'vhighb') {
            // vhighb: pmovmskb takes the top bits themselves
            $this->i('pcmpeqb', [1, 0]);
        }
        $d = $this->dstReg($op->dst);
        if ($o === 'vfindb' || $o === 'vhighb') {
            // bit 16 set: no match answers 16
            $this->i('pmovmskb', [self::RCX, 1]);
            $this->i('ori', [self::RCX], 0x10000);
            $this->i('bsf', [$d, self::RCX]);
        } else {
            // 1 per matching lane, summed by psadbw against zero into the two qwords
            $this->i('pxor', [2, 2]);
            $this->i('psubb', [2, 1]);
            $this->i('pxor', [3, 3]);
            $this->i('psadbw', [2, 3]);
            $this->i('pshufd', [3, 2], 0x4E);
            $this->i('movq_rx', [self::RCX, 2]);
            $this->i('movq_rx', [self::RDX, 3]);
            $this->i('add', [self::RCX, self::RDX]);
            $this->mov($d, self::RCX);
        }
        $this->writeBack($op->dst, $d);
    }

    private function compare(LirOp $op): int
    {
        $v = $op->srcs[0];
        if ($this->isF($v)) {
            $a = $this->src($v, 0);
            if ($op->hasImm) {
                $this->i('xorpd', [1, 1]);
                $b = 1;
            } else {
                $b = $this->src($op->srcs[1], 1);
            }
            $c = $op->cond;
            if ($c === 'mi' || $c === 'ls') {
                $this->i('ucomisd', [$b, $a]);
                return $c === 'mi' ? self::CC['a'] : self::CC['ae'];
            }
            $this->i('ucomisd', [$a, $b]);
            if ($c === 'gt') {
                return self::CC['a'];
            }
            if ($c === 'ge') {
                return self::CC['ae'];
            }
            if ($c === 'eq') {
                return self::FEQ;
            }
            if ($c === 'ne') {
                return self::FNE;
            }
            if ($c === 'vs') {
                return self::CC['p'];
            }
            if ($c === 'vc') {
                return self::CC['np'];
            }
            throw new \LogicException('isel x64: float condition ' . $c);
        }
        $a = $this->src($v, self::RAX);
        if ($op->hasImm) {
            if ($op->imm === 0) {
                $this->i('test', [$a, $a]);
            } else {
                $this->aluImm('cmp', $a, $op->imm, self::R11);
            }
        } else {
            $this->i('cmp', [$a, $this->src($op->srcs[1], self::R11)]);
        }
        return self::ICOND[$op->cond];
    }

    /**
     * SysV call: integer-class args past the sixth and floats past the eighth go to the outgoing area first (in
     * argument order), then
     * integer args reach rdi rsi rdx rcx r8 r9 as one parallel move, float args reach xmm0.. (allocated xmm
     * registers never overlap xmm0–xmm7: plain moves); spilled args load last. A variadic call sets al.
     */
    private function call(LirOp $op): void
    {
        /** @var list<int> $saved caller-saved registers held across this call ({@see \Compile\Native\Alloc::$save}) */
        $saved = [];
        foreach ($this->ra->save[$this->pos] ?? [] as $v) {
            if (($this->ra->reg[$v] ?? -1) >= 0) {
                $saved[] = $v;
                $this->i($this->isF($v) ? 'stsd' : 'st', [$this->ra->reg[$v], self::RSP], $this->slotOff($v));
            }
        }
        $srcs = $op->srcs;
        if ($op->op === 'calli') {
            $fp = \array_shift($srcs);
            $this->mov(self::R11, $this->src($fp, self::R11));
        }
        foreach ($this->stackArgs($op) as $j => $k) {
            $v = $srcs[$k];
            if ($this->isF($v)) {
                $this->i('stsd', [$this->src($v, 0), self::RSP], 8 * $j);
            } else {
                $this->i('st', [$this->src($v, self::RAX), self::RSP], 8 * $j);
            }
        }
        /** @var array<int, int> $moves */
        $moves = [];
        /** @var array<int, int> $loads X target register → spilled vreg */
        $loads = [];
        /** @var array<int, int> $floads xmm target register → spilled vreg */
        $floads = [];
        $ng = 0;
        $nf = 0;
        foreach ($srcs as $v) {
            $f = $this->isF($v);
            if ($f) {
                $t = $nf++;
                if ($t > 7) {
                    continue;
                }
            } else {
                if ($ng >= 6) {
                    $ng++;
                    continue;
                }
                $t = self::ARGS[$ng++];
            }
            if (($this->ra->reg[$v] ?? -1) < 0) {
                if ($f) {
                    $floads[$t] = $v;
                } else {
                    $loads[$t] = $v;
                }
            } elseif ($f) {
                $this->i('movaps', [$t, $this->ra->reg[$v]]);
            } else {
                $moves[$t] = $this->ra->reg[$v];
            }
        }
        $this->parallelMove($moves);
        foreach ($loads as $t => $v) {
            $this->i('ld', [$t, self::RSP], $this->slotOff($v));
        }
        foreach ($floads as $t => $v) {
            $this->i('ldsd', [$t, self::RSP], $this->slotOff($v));
        }
        if ($op->hasImm) {
            $this->i('movi', [self::RAX], $nf);
        }
        if ($op->op === 'calli') {
            $this->i('calli', [self::R11]);
        } else {
            $this->i('call', [], 0, $op->sym);
        }
        if ($op->dst >= 0) {
            $this->setFrom($op->dst, $this->isF($op->dst) ? 0 : self::RAX);
        }
        foreach ($saved as $v) {
            $this->i($this->isF($v) ? 'ldsd' : 'ld', [$this->ra->reg[$v], self::RSP], $this->slotOff($v));
        }
    }

    /**
     * Entry `param` ops ({@see \Compile\Native\RangeScan} puts them first): register args as one parallel
     * move to each home, then the stack args (integer past the sixth, float past the eighth; declaration order is
     * argument order) loaded from above the return address.
     * @param LirOp[] $run
     */
    private function params(array $run): void
    {
        /** @var array<int, int> $moves */
        $moves = [];
        /** @var LirOp[] $stack */
        $stack = [];
        foreach ($run as $p) {
            $f = $this->isF($p->dst);
            if ($f ? $p->imm > 7 : $p->imm >= 6) {
                $stack[] = $p;
                continue;
            }
            $in = $f ? $p->imm : self::ARGS[$p->imm];
            if (($this->ra->reg[$p->dst] ?? -1) >= 0) {
                if ($f) {
                    $this->i('movaps', [$this->ra->reg[$p->dst], $in]);
                } else {
                    $moves[$this->ra->reg[$p->dst]] = $in;
                }
            } elseif (($this->ra->slot[$p->dst] ?? -1) >= 0) {
                $this->i($f ? 'stsd' : 'st', [$in, self::RSP], $this->slotOff($p->dst));
            }
        }
        $this->parallelMove($moves);
        foreach ($stack as $j => $p) {
            if (($this->ra->reg[$p->dst] ?? -1) < 0 && ($this->ra->slot[$p->dst] ?? -1) < 0) {
                continue;
            }
            $off = $this->frame + 8 * \count($this->ra->usedCallee) + ($this->record ? 16 : 8) + 8 * $j;
            $d = $this->dstReg($p->dst);
            $this->i($this->isF($p->dst) ? 'ldsd' : 'ld', [$d, self::RSP], $off);
            $this->writeBack($p->dst, $d);
        }
    }

    /** GPR moves dst reg → src reg, all at once; a cycle is broken through rax. @param array<int, int> $moves */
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
            $this->i('mov', [self::RAX, $d]);
            /** @var array<int, int> $next */
            $next = [];
            foreach ($todo as $d2 => $s2) {
                $next[$d2] = $s2 === $d ? self::RAX : $s2;
            }
            $todo = $next;
        }
    }
}
