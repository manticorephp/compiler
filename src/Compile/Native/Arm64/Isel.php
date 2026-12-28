<?php

namespace Compile\Native\Arm64;

use Compile\Native\Inst;
use Compile\Native\InstList;
use Compile\Native\Alloc;
use Compile\Native\LirFunc;
use Compile\Native\LirOp;
use Compile\Native\Lower;
use Compile\Native\Reloc;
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
    /** Measurement switch (NBE_OFF=leaf): give every function the full call frame. */
    public static bool $noLeaf = false;
    private int $label = 0;
    private int $trap = -1;
    /** Position of the op being selected, counted as {@see \Compile\Native\Ranges} counts it */
    private int $pos = 0;
    /** Frame record (x29 / x30 pushed, x29 = the frame base): every function that calls, saves registers or has a frame past 4095 bytes */
    private bool $record = false;
    /** @var array<int, array{int, int}> callee-saved pairs in compact-unwind order: [first, second]; d registers as 64 + n */
    private array $pairs = [];
    private int $lastLine = 0;
    private int $lastScope = 0;
    /** @var array<int, LirOp> address vreg → its `adr`, when its one use is the address of an 8-byte `ld` / `st` at an aligned page offset: `adrp` + `ldr/str [x, sym@PAGEOFF]` there, no `add` ({@see foldAdr}) */
    private array $adrFold = [];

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
        $this->x16k = [0, -1];
        $this->outArea = 0;
        $this->hasCall = false;
        $this->adrFold = self::foldAdr($f);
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
        $this->pairs = self::pairs($ra->usedCallee, $ra->usedCalleeF);
        $this->frame = (($this->outArea + 8 * ($ra->nSlots + $f->frameSlots) + 15) & ~15) + 16 * \count($this->pairs);
        $this->record = $this->hasCall || $this->pairs !== [] || $this->frame > 4095;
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
            $this->i('brk', [], 1);
        }
        // (the selector outlives the function: it keeps neither its code nor its allocation)
        $out = $this->out;
        $this->out = new InstList();
        $this->ra = new Alloc();
        return $out;
    }

    /**
     * The `adr`s whose one use is the address of a `ld` / `ldh` / `st` (not its stored value) at a combined offset the
     * page-offset load/store reaches: 0..MAX_ADDEND, a multiple of 8 (every data symbol is 8-aligned, ObjectWriter::blob).
     * @return array<int, LirOp>
     */
    private static function foldAdr(LirFunc $f): array
    {
        /** @var array<int, int> $uses */
        $uses = [];
        /** @var array<int, int> $defs */
        $defs = [];
        /** @var array<int, LirOp> $adr */
        $adr = [];
        /** @var array<int, LirOp> $mem */
        $mem = [];
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                foreach ($op->srcs as $v) {
                    $uses[$v] = ($uses[$v] ?? 0) + 1;
                }
                if ($op->dst >= 0) {
                    $defs[$op->dst] = ($defs[$op->dst] ?? 0) + 1;
                    if ($op->op === 'adr') {
                        $adr[$op->dst] = $op;
                    }
                }
                if ($op->op === 'ld' || $op->op === 'ldh') {
                    $mem[$op->srcs[0]] = $op;
                } elseif ($op->op === 'st' && $op->srcs[0] !== $op->srcs[1]) {
                    $mem[$op->srcs[1]] = $op;
                }
            }
        }
        /** @var array<int, LirOp> $out */
        $out = [];
        foreach ($mem as $v => $m) {
            if (!isset($adr[$v]) || $uses[$v] !== 1 || $defs[$v] !== 1) {
                continue;
            }
            $o = $adr[$v]->imm + $m->imm;
            if ($o >= 0 && $o <= Reloc::MAX_ADDEND && ($o & 7) === 0) {
                $out[$v] = $adr[$v];
            }
        }
        return $out;
    }

    /** The pending-exception register (docs/design/native/exceptions.md): callee-saved, never allocated, never scratch. */
    public const XEXC = 28;

    /**
     * `main`: the PHP entry, then the stdout buffer's flush; exit 0. `$exc`: the program can raise —
     * save the C caller's x28, run with it zeroed, and an exception left pending is uncaught. `$init`: a
     * function to call first (the crash handler's installer, {@see CrashTrace}), '' for none.
     * @return Inst[]
     */
    public static function mainStub(bool $exc = false, string $init = ''): array
    {
        $o = [
            new Inst('cfi', [], 0x04000000, 'compact'),
            new Inst('stp_pre', [29, 30, 31], -16),
            new Inst('cfi', [31], 16, 'cfa'),
            new Inst('cfi', [29], -16, 'off'),
            new Inst('cfi', [30], -8, 'off'),
            new Inst('movsp', [29, 31]),
            new Inst('cfi', [29], 16, 'cfa'),
        ];
        if ($exc) {
            $o[] = new Inst('stp_pre', [self::XEXC, 31, 31], -16);
            $o[] = new Inst('cfi', [self::XEXC], -32, 'off');
            $o[] = new Inst('mov', [self::XEXC, 31]);
        }
        if ($init !== '') {
            $o[] = new Inst('bl', [], 0, $init);
        }
        $o[] = new Inst('bl', [], 0, Lower::symbol('__main'));
        if ($exc) {
            $o[] = new Inst('cbnz', [self::XEXC], 0, '.Lunc');
        }
        $o[] = new Inst('bl', [], 0, Runtime::FLUSH);
        $o[] = new Inst('mov', [0, 31]);
        $o[] = new Inst('cfi', [], 0, 'remember');
        if ($exc) {
            $o[] = new Inst('ldp_post', [self::XEXC, 31, 31], 16);
        }
        $o[] = new Inst('ldp_post', [29, 30, 31], 16);
        $o[] = new Inst('cfi', [31], 0, 'cfa');
        $o[] = new Inst('cfi', $exc ? [29, 30, self::XEXC] : [29, 30], 0, 'same');
        $o[] = new Inst('ret');
        $o[] = new Inst('cfi', [], 0, 'restore');
        if ($exc) {
            $o[] = new Inst('label', [], 0, '.Lunc');
            $o[] = new Inst('mov', [0, self::XEXC]);
            $o[] = new Inst('bl', [], 0, Runtime::UNCAUGHT);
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

    /**
     * The callee-saved registers in the pairs compact unwind names (x19/x20 … x27/x28, d8/d9 … d14/d15): a pair is
     * saved whole when either half is used. x28 is the pending-exception register: stored with x27, never reloaded.
     * @param int[] $x
     * @param int[] $d
     * @return array<int, array{int, int}>
     */
    private static function pairs(array $x, array $d): array
    {
        $out = [];
        foreach ([19, 21, 23, 25, 27] as $a) {
            if (\in_array($a, $x, true) || \in_array($a + 1, $x, true)) {
                $out[] = [$a, $a + 1];
            }
        }
        foreach ([8, 10, 12, 14] as $a) {
            if (\in_array($a, $d, true) || \in_array($a + 1, $d, true)) {
                $out[] = [64 + $a, 64 + $a + 1];
            }
        }
        return $out;
    }

    /** Pair `$k` sits at [x29 - 16(k+1)], its first register above its second (x19 at x29-8, x20 at x29-16, …). */
    private function pairOff(int $k): int
    {
        return -16 * ($k + 1);
    }

    /**
     * The base register and offset a save or restore of pair `$k` addresses it by: sp (sp = x29 - frame after the
     * prologue) while the offset fits a pair's scaled imm7, else x29. Apple cores forward a store to a later load
     * through the same sp slot without the memory round trip (a value live across a call, saved and restored by the
     * callee, sat a full forwarding latency on its chain when both addressed it by x29: generator_yield 1.4×).
     * @return array{int, int}
     */
    private function pairAt(int $k): array
    {
        $sp = $this->frame + $this->pairOff($k);
        return $sp <= 504 ? [31, $sp] : [29, $this->pairOff($k)];
    }

    /**
     * Frame record, then the frame (probed), then the pairs below x29; a leaf without either moves sp only. The `cfi`
     * marks describe each step for `.eh_frame`; the `compact` mark is the Mach-O compact-unwind encoding
     * (UNWIND_ARM64_MODE_FRAME with its pair bits, or MODE_FRAMELESS with the stack size). docs/design/native/debuginfo.md.
     */
    private function prologue(): void
    {
        if (!$this->record) {
            $this->i('cfi', [], 0x02000000 | (($this->frame >> 4) << 12), 'compact');
            if ($this->frame > 0) {
                $this->i('subi', [31, 31], $this->frame);
                $this->i('cfi', [31], $this->frame, 'cfa');
            }
            return;
        }
        $bits = 0;
        foreach ($this->pairs as [$a, $_]) {
            $bits |= $a >= 64 ? 0x100 << (($a - 72) >> 1) : 1 << (($a - 19) >> 1);
        }
        $this->i('cfi', [], 0x04000000 | $bits, 'compact');
        $this->i('stp_pre', [29, 30, 31], -16);
        $this->i('cfi', [31], 16, 'cfa');
        $this->i('cfi', [29], -16, 'off');
        $this->i('cfi', [30], -8, 'off');
        $this->i('movsp', [29, 31]);
        $this->i('cfi', [29], 16, 'cfa');
        $this->spDown($this->frame);
        foreach ($this->pairs as $k => [$a, $b]) {
            [$base, $off] = $this->pairAt($k);
            $this->i($a >= 64 ? 'stpd' : 'stp', [$b & 63, $a & 63, $base], $off);
        }
        foreach ($this->pairs as $k => [$a, $b]) {
            $this->i('cfi', [$a], $this->pairOff($k) - 8, 'off');
            $this->i('cfi', [$b], $this->pairOff($k) - 16, 'off');
        }
    }

    /** At a `ret`, after the result is in x0 / d0: undo the prologue; `cfi` marks bracket it so the body's rules resume after. */
    private function epilogue(): void
    {
        if (!$this->record) {
            if ($this->frame > 0) {
                $this->i('cfi', [], 0, 'remember');
                $this->i('addi', [31, 31], $this->frame);
                $this->i('cfi', [31], 0, 'cfa');
                $this->i('ret');
                $this->i('cfi', [], 0, 'restore');
                return;
            }
            $this->i('ret');
            return;
        }
        $this->i('cfi', [], 0, 'remember');
        /** @var int[] $same */
        $same = [29, 30];
        foreach ($this->pairs as $k => [$a, $b]) {
            [$base, $off] = $this->pairAt($k);
            if ($a === 27) {
                $this->i($base === 31 ? 'ldr' : 'ldur', [27, $base], $off + 8);
                $same[] = 28;
            } else {
                $this->i($a >= 64 ? 'ldpd' : 'ldp', [$b & 63, $a & 63, $base], $off);
                $same[] = $b;
            }
            $same[] = $a;
        }
        $this->i('movsp', [31, 29]);
        $this->i('ldp_post', [29, 30, 31], 16);
        $this->i('cfi', [31], 0, 'cfa');
        $this->i('cfi', $same, 0, 'same');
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

    /** One page: the smallest stack guard of any target (Linux arm64 and x86_64 thread stacks; Darwin's is 16 KB). */
    private const PAGE = 4096;

    /**
     * sp -= `$n`. A frame larger than a page touches every page on the way down (a store of xzr at each new sp), so it
     * cannot step over the guard page into whatever lies below; many pages go in a loop counted in x16 (free at entry).
     */
    private function spDown(int $n): void
    {
        if ($n <= 4095) {
            if ($n > 0) {
                $this->i('subi', [31, 31], $n);
            }
            return;
        }
        $pages = $n >> 12;
        if ($pages <= 4) {
            for ($p = 0; $p < $pages; $p++) {
                $this->i('subi12', [31, 31], 1);
                $this->i('str', [31, 31], 0);
            }
        } else {
            $loop = self::l($this->label++);
            $this->movImm(16, $pages);
            $this->i('label', [], 0, $loop);
            $this->i('subi12', [31, 31], 1);
            $this->i('str', [31, 31], 0);
            $this->i('subi', [16, 16], 1);
            $this->i('cbnz', [16], 0, $loop);
        }
        if (($n & 4095) > 0) {
            $this->i('subi', [31, 31], $n & 4095);
        }
    }

    /**
     * `$op` (ldr / str / ldrd / strd) of register `$t` at [sp + `$off`]. Past the scaled 12-bit reach (32760) the
     * address is built in X register `$s` first (`$t` itself for an X load).
     */
    private function spMem(string $op, int $t, int $off, int $s): void
    {
        if ($off <= 32760) {
            $this->i($op, [$t, 31], $off);
            return;
        }
        $this->movImm($s, $off);
        $this->i('addx', [$s, 31, $s]);
        $this->i($op, [$t, $s], 0);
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

    /** @var array{int, int} [the constant x16 holds, the instruction count right after its spill store] */
    private array $x16k = [0, -1];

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
        $f = $this->isF($v);
        $this->spMem($f ? 'ldrd' : 'ldr', $scratch, $this->slotOff($v), $f ? 8 : $scratch);
        return $scratch;
    }

    private function dstReg(int $v): int
    {
        $r = $this->ra->reg[$v] ?? -1;
        return $r >= 0 ? $r : ($this->isF($v) ? 2 : 16);
    }

    private function writeBack(int $v, int $r): void
    {
        if (($this->ra->reg[$v] ?? -1) < 0) {
            $f = $this->isF($v);
            $this->spMem($f ? 'strd' : 'str', $r, $this->slotOff($v), !$f && $r === 17 ? 16 : 17);
        }
    }

    /** `$v` := register `$r` of `$v`'s class. */
    private function setFrom(int $v, int $r): void
    {
        if (($this->ra->reg[$v] ?? -1) < 0) {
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
            if ($d === 16 && $op->imm === 0) {
                // a spilled zero: the store takes xzr
                $this->writeBack($op->dst, 31);
                return;
            }
            // a spilled constant right after the store of the same one (a run of slot initialisations): x16 still holds it
            if ($d !== 16 || $this->x16k !== [$op->imm, $this->out->count()]) {
                $this->movImm($d, $op->imm);
            }
            $this->writeBack($op->dst, $d);
            if ($d === 16) {
                $this->x16k = [$op->imm, $this->out->count()];
            }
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
            // (a spilled source loads straight into an allocated destination)
            $r = $this->ra->reg[$op->dst] ?? -1;
            $this->setFrom($op->dst, $this->src($op->srcs[0], $r >= 0 ? $r : ($this->isF($op->dst) ? 0 : 16)));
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
        if (($o === 'ld' || $o === 'ldh') && isset($this->adrFold[$op->srcs[0]])) {
            $a = $this->adrFold[$op->srcs[0]];
            $d = $this->dstReg($op->dst);
            $this->i('adrp', [$d], $a->imm + $op->imm, $a->sym);
            $this->i('ldrpo', [$d, $d], $a->imm + $op->imm, $a->sym);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'st' && isset($this->adrFold[$op->srcs[1]])) {
            $a = $this->adrFold[$op->srcs[1]];
            $t = $this->src($op->srcs[0], 16);
            $this->i('adrp', [17], $a->imm + $op->imm, $a->sym);
            $this->i('strpo', [$t, 17], $a->imm + $op->imm, $a->sym);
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
            if (\count($op->srcs) === 2) {
                $this->i('ldrbx', [$d, $a, $this->src($op->srcs[1], 17)]);
            } else {
                $this->i('ldrb', [$d, $a], 0);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'addl' || $o === 'ldx' || $o === 'ldfx' || $o === 'bfx') {
            // (made by Fuse for this target: no displacement, a load's shift is 0 or 3)
            $a = $this->src($op->srcs[0], 16);
            $x = $o === 'bfx' ? -1 : $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            if ($o === 'bfx') {
                $this->i('ubfx', [$d, $a], $op->imm);
            } else {
                $this->i($o === 'addl' ? 'addl' : ($o === 'ldx' ? 'ldrx' : 'ldrdx'), [$d, $a, $x], $op->imm);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'stx' || $o === 'stfx') {
            $v = $this->src($op->srcs[0], $o === 'stx' ? 16 : 0);
            $this->i($o === 'stx' ? 'strx' : 'strdx', [$v, $this->src($op->srcs[1], 17), $this->src($op->srcs[2], 8)], $op->imm);
            return;
        }
        if ($o === 'stb') {
            if (\count($op->srcs) === 3) {
                $this->i('strbx', [$this->src($op->srcs[0], 16), $this->src($op->srcs[1], 17), $this->src($op->srcs[2], 8)]);
                return;
            }
            $this->i('strb', [$this->src($op->srcs[0], 16), $this->src($op->srcs[1], 17)], 0);
            return;
        }
        if ($o === 'fp') {
            $d = $this->dstReg($op->dst);
            $this->i('mov', [$d, 29]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'fslot') {
            $d = $this->dstReg($op->dst);
            $off = $this->outArea + 8 * ($this->ra->nSlots + $op->imm);
            if ($off <= 4095) {
                $this->i('addi', [$d, 31], $off);
            } else {
                $this->movImm($d, $off);
                $this->i('addx', [$d, 31, $d]);
            }
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'adr') {
            if (isset($this->adrFold[$op->dst])) {
                return;
            }
            $d = $this->dstReg($op->dst);
            // a small offset rides in the relocations' addend (a string literal's bytes past its header: one `add` less)
            $fold = $op->imm >= 0 && $op->imm <= Reloc::MAX_ADDEND ? $op->imm : 0;
            $this->i('adrp', [$d], $fold, $op->sym);
            $this->i('addpo', [$d, $d], $fold, $op->sym);
            if ($op->imm !== $fold) {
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
        if ($o === 'crc32') {
            // ARMv8 CRC32 (zlib's reflected polynomial): imm = bytes of srcs[1] folded into srcs[0]
            $a = $this->src($op->srcs[0], 16);
            $b = $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            $this->i($op->imm === 8 ? 'crc32x' : ($op->imm === 4 ? 'crc32w' : ($op->imm === 2 ? 'crc32h' : 'crc32b')), [$d, $a, $b]);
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
        if ($o === 'eqany') {
            // cmp w0, x; ccmp wk, x, #4, ne …; cset d, eq
            $x = $this->src($op->srcs[0], 17);
            $n = \count($op->srcs);
            for ($k = 1; $k < $n; $k++) {
                $w = $this->src($op->srcs[$k], 16);
                $this->i($k === 1 ? 'cmp' : 'ccmpz', [$w, $x], $k === 1 ? 0 : self::COND['ne']);
            }
            $d = $this->dstReg($op->dst);
            $this->i('cset', [$d], self::COND['eq']);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'veqw' || $o === 'vfindb' || $o === 'vhighb' || $o === 'vcntb' || $o === 'vsetb' || $o === 'vrepb' || $o === 'vflipb' || $o === 'vrev16b' || $o === 'vtbl64b' || $o === 'vtbl128b') {
            $this->vector($op);
            return;
        }
        if ($o === 'cset') {
            $this->compare($op);
            $d = $this->dstReg($op->dst);
            $this->i('cset', [$d], self::COND[$op->cond]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'sel') {
            // (a reload of a spilled value leaves the flags alone)
            $this->compare($op);
            $n = \count($op->srcs);
            $a = $this->src($op->srcs[$n - 2], 16);
            $b = $this->src($op->srcs[$n - 1], 17);
            $d = $this->dstReg($op->dst);
            $this->i('csel', [$d, $a, $b], self::COND[$op->cond]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'call' || $o === 'calli') {
            $this->call($op);
            return;
        }
        if ($o === 'ovf') {
            $a = $this->src($op->srcs[0], 16);
            $b = $op->hasImm ? -1 : $this->src($op->srcs[1], 17);
            $d = $this->dstReg($op->dst);
            if ($op->hasImm) {
                // `a + -5` overflows exactly when `a - 5` does
                $this->i(($op->sym === 'add') === ($op->imm > 0) ? 'addsi' : 'subsi', [$d, $a], \abs($op->imm));
                $c = self::COND['vs'];
            } elseif ($op->sym === 'mul') {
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
            if ($op->t1 === $op->t2) {
                // both edges to one block (a call that only links Throwables, EhVerify's join): a plain branch
                if ($op->t1 !== $next) {
                    $this->i('b', [], 0, self::l($op->t1));
                }
                return;
            }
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
            $this->epilogue();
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
        /** @var list<int> $saved caller-saved registers held across this call ({@see Alloc::$save}) */
        $saved = [];
        foreach ($this->ra->save[$this->pos] ?? [] as $v) {
            if (($this->ra->reg[$v] ?? -1) >= 0) {
                $saved[] = $v;
                $f = $this->isF($v);
                $this->spMem($f ? 'strd' : 'str', $this->ra->reg[$v], $this->slotOff($v), 17);
            }
        }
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
            if (($this->ra->reg[$v] ?? -1) < 0) {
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
            $this->spMem('ldr', $t, $this->slotOff($v), $t);
        }
        foreach ($floads as $t => $v) {
            $this->spMem('ldrd', $t, $this->slotOff($v), 8);
        }
        if ($op->op === 'calli') {
            $this->i('blr', [17]);
        } else {
            $this->i('bl', [], 0, $op->sym);
        }
        if ($op->dst >= 0) {
            $this->setFrom($op->dst, 0);
        }
        foreach ($saved as $v) {
            $f = $this->isF($v);
            $this->spMem($f ? 'ldrd' : 'ldr', $this->ra->reg[$v], $this->slotOff($v), $f ? 16 : $this->ra->reg[$v]);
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
            if (($this->ra->reg[$p->dst] ?? -1) >= 0) {
                if ($f) {
                    $this->i('fmovd', [$this->ra->reg[$p->dst], $p->imm]);
                } else {
                    $moves[$this->ra->reg[$p->dst]] = $p->imm;
                }
            } elseif (($this->ra->slot[$p->dst] ?? -1) >= 0) {
                $this->spMem($f ? 'strd' : 'str', $p->imm, $this->slotOff($p->dst), 17);
            }
        }
        $this->parallelMove($moves);
        foreach ($stack as $j => $p) {
            if (($this->ra->reg[$p->dst] ?? -1) < 0 && ($this->ra->slot[$p->dst] ?? -1) < 0) {
                continue;
            }
            $f = $this->isF($p->dst);
            $d = $this->dstReg($p->dst);
            // (a stack-passed parameter sits above the frame: past ldr's reach in a function with a huge frame)
            $this->spMem($f ? 'ldrd' : 'ldr', $d, $this->frame + ($this->hasCall ? 16 : 0) + 8 * $j, $f ? 8 : $d);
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

    /** The NEON scans ({@see LirOp}): v0–v7 are float scratch here, never allocated. */
    private function vector(LirOp $op): void
    {
        $o = $op->op;
        if ($o === 'vrepb') {
            $this->i('vdup16b', [0, $this->src($op->srcs[2], 8)]);
            $this->i('vdup16b', [2, $this->src($op->srcs[3], 8)]);
            $d = $this->src($op->srcs[0], 16);
            $this->i('vldq', [1, $this->src($op->srcs[1], 17)], 0);
            $this->i('vcmeq16b', [3, 1, 0]);
            // v3 = mask ? to : byte
            $this->i('vbsl', [3, 2, 1]);
            $this->i('vstq', [3, $d], 0);
            return;
        }
        if ($o === 'vflipb') {
            $this->i('vdup16b', [0, $this->src($op->srcs[2], 8)]);
            $this->i('vdup16b', [2, $this->src($op->srcs[3], 8)]);
            $d = $this->src($op->srcs[0], 16);
            $this->i('vldq', [1, $this->src($op->srcs[1], 17)], 0);
            // v3 = (byte >= lo && hi >= byte) ? 0x20 : 0, unsigned
            $this->i('vcmhs16b', [3, 1, 0]);
            $this->i('vcmhs16b', [4, 2, 1]);
            $this->i('vand', [3, 3, 4]);
            $this->i('vmovi16b', [4], 0x20);
            $this->i('vand', [3, 3, 4]);
            $this->i('veor', [1, 1, 3]);
            $this->i('vstq', [1, $d], 0);
            return;
        }
        if ($o === 'vrev16b') {
            $d = $this->src($op->srcs[0], 16);
            $this->i('vldq', [1, $this->src($op->srcs[1], 17)], 0);
            // the bytes of each half, then the halves
            $this->i('vrev64', [1, 1]);
            $this->i('vext', [1, 1, 1], 8);
            $this->i('vstq', [1, $d], 0);
            return;
        }
        if ($o === 'vtbl64b' || $o === 'vtbl128b') {
            $d = $this->src($op->srcs[0], 16);
            $t = $this->src($op->srcs[2], 8);
            $this->i('vldq', [1, $this->src($op->srcs[1], 17)], 0);
            $this->i('vldpq', [4, 5, $t], 0);
            $this->i('vldpq', [6, 7, $t], 32);
            $this->i('vtbl4', [2, 4, 1]);
            if ($o === 'vtbl128b') {
                // an index past 63 looks up 0: the byte ^ 64 is 0..63 for the table's second half only; 255 where the top bit is set
                $this->i('vldpq', [4, 5, $t], 64);
                $this->i('vldpq', [6, 7, $t], 96);
                $this->i('vmovi16b', [0], 64);
                $this->i('veor', [0, 0, 1]);
                $this->i('vtbl4', [0, 4, 0]);
                $this->i('vorr', [2, 2, 0]);
                $this->i('vcmltz16b', [1, 1]);
                $this->i('vorr', [2, 2, 1]);
            }
            $this->i('vstq', [2, $d], 0);
            return;
        }
        if ($o === 'veqw') {
            $p = $this->src($op->srcs[1], 17);
            $this->i('vdup2d', [0, $this->src($op->srcs[0], 16)]);
            $this->i('vldpq', [1, 2, $p], 0);
            $this->i('vldpq', [3, 4, $p], 32);
            for ($k = 1; $k <= 4; $k++) {
                $this->i('vcmeq2d', [$k, $k, 0]);
            }
            $this->i('vorr', [1, 1, 2]);
            $this->i('vorr', [3, 3, 4]);
            $this->i('vorr', [1, 1, 3]);
            $this->i('vaddpd', [1, 1]);
            $d = $this->dstReg($op->dst);
            $this->i('fmov_xd', [$d, 1]);
            $this->writeBack($op->dst, $d);
            return;
        }
        if ($o === 'vsetb') {
            // v1:v2 = the set as a 32-byte table (little endian: byte b is bit b & 7 of table byte b >> 3)
            for ($k = 0; $k < 2; $k++) {
                $this->i('fmov_dx', [1 + $k, $this->src($op->srcs[1 + 2 * $k], 16)]);
                $this->i('vins_d1', [1 + $k, $this->src($op->srcs[2 + 2 * $k], 16)]);
            }
            $this->i('vldq', [0, $this->src($op->srcs[0], 16)], 0);
            $this->i('vushr16b', [3, 0], 3);
            $this->i('vtbl2', [3, 1, 3]);
            $this->i('vmovi16b', [4], 7);
            $this->i('vand', [4, 0, 4]);
            $this->i('vmovi16b', [5], 1);
            $this->i('vushl16b', [4, 5, 4]);
            $this->i('vcmtst16b', [3, 3, 4]);
            $d = $this->dstReg($op->dst);
            $this->i('vshrn4', [3, 3]);
            $this->i('fmov_xd', [$d, 3]);
            $this->i('rbit', [$d, $d]);
            $this->i('clz', [$d, $d]);
            $this->i('lsri', [$d, $d], 2);
            $this->writeBack($op->dst, $d);
            return;
        }
        $p = $this->src($op->srcs[0], 16);
        if ($o === 'vhighb') {
            $this->i('vldq', [1, $p], 0);
            $this->i('vcmltz16b', [1, 1]);
        } else {
            $this->i('vdup16b', [0, $this->src($op->srcs[1], 17)]);
            $this->i('vldq', [1, $p], 0);
            $this->i('vcmeq16b', [1, 1, 0]);
        }
        $d = $this->dstReg($op->dst);
        if ($o === 'vfindb' || $o === 'vhighb') {
            // four mask bits per byte: the first set bit / 4 (no bit: clz 64 → 16)
            $this->i('vshrn4', [1, 1]);
            $this->i('fmov_xd', [$d, 1]);
            $this->i('rbit', [$d, $d]);
            $this->i('clz', [$d, $d]);
            $this->i('lsri', [$d, $d], 2);
        } else {
            // the lanes sum to -count (mod 256)
            $this->i('vaddv16b', [1, 1]);
            $this->i('fmov_xd', [$d, 1]);
            $this->i('sub', [$d, 31, $d]);
            $this->i('andi', [$d, $d], 0xFF);
        }
        $this->writeBack($op->dst, $d);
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
