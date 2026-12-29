<?php

namespace Compile\Native;

/**
 * One 3-address LIR op over virtual registers.
 *
 * ops: param(imm = index within its class) const(imm) mov add sub mul and orr eor addi subi
 *      lsli lsri asri andi orri eori (imm: shift amount / logical immediate) smulh umulh msub(srcs [n, m, a]: a - n*m)
 *      shr (logical shift right by a register, amount 0..63 — the caller guarantees the range)
 *      smod2(imm = k: signed x mod 2^k)
 *      shl sar (imm=1: amount proven 0..63, imm=2: proven ≥ 0) div mod (imm=1: divisor proven ≠ 0, and for div ≠ -1 or the dividend ≠ PHP_INT_MIN) neg not bnot cset(cond)
 *      sel(cond; srcs [a, b, x, y], or [a, x, y] with hasImm (b = imm): dst = x when `a cond b` holds, else y; integers only, made by {@see IfConvert})
 *      eqany(srcs [x, w1, …, wn], n ≥ 1: dst = 1 when some wk === x, else 0; arm64 cmp + ccmp chain + cset)
 *      vector scans (arm64 NEON / x86_64 SSE2 inside the op; v0–v7 / xmm0–xmm7 scratch, no vector vregs), unaligned:
 *      veqw(srcs [x, p]: dst ≠ 0 when one of the 8 words at [p, p + 64) is x, else 0)
 *      vfindb(srcs [p, c]: dst = offset of the first byte c (low 8 bits) in [p, p + 16), 16 when none)
 *      vhighb(srcs [p]: dst = offset of the first byte >= 0x80 in [p, p + 16), 16 when none)
 *      vcntb(srcs [p, c]: dst = how many bytes of [p, p + 16) are c)
 *      vrepb(srcs [d, s, c, r]: the 16 bytes at [d] := those at [s] with every byte c replaced by r; no dst)
 *      vsetb(srcs [p, m0, m1, m2, m3]: dst = offset of the first byte of [p, p + 16) in the 256-bit set m0..m3, 16 when none; arm64 only)
 *      vflipb(srcs [d, s, lo, hi]: the 16 bytes at [d] := those at [s] with bit 0x20 flipped in every byte of [lo, hi]; no dst)
 *      vrev16b(srcs [d, s]: the 16 bytes at [d] := those at [s] reversed; no dst)
 *      vtbl64b / vtbl128b(srcs [d, s, t]: each of the 16 bytes at [s] as its entry in the 64 / 128-byte table at [t], to [d];
 *          d = s is fine; a source byte past the table: unspecified for vtbl64b, 255 for vtbl128b; no dst)
 *      crc32(srcs [crc, data], imm = bytes 1|2|4|8: dst = the low 32 bits of crc with that many low bytes of data folded in, zlib's reflected polynomial; arm64 CRC32B/H/W/X, the arm64 isel only)
 *      fconst(imm = IEEE bits) fadd fsub fmul fdiv (imm=1: divisor proven ≠ 0) fneg fabs fsqrt frintm frintp
 *      i2f f2i (int → double; double → int toward zero, saturating, NaN → 0) bitsf fbits (raw bits X → d / d → X: an array element word)
 *      ld st (srcs [value, base]) at [base + imm]; ldb stb: one byte at [base] (a second / third source: at [base + index])
 *      made by {@see Fuse} for selection only: addl(srcs [a, x], imm = k | disp << 4: dst = a + (x << k) + disp; disp 0 on arm64) ldx stx ldfx stfx (srcs
 *          [base, x] / [value, base, x], the same imm: ld st ldf stf at that address) bfx(srcs [x], imm = lsb | width << 8: those bits of x, zero-extended)
 *      ldf stf: a float (d vreg) at [base + imm]; ldh: ld of an IMMUTABLE header word (an object's
 *      descriptor, a descriptor's class id) — pure: CSE'd and DCE'd like arithmetic
 *      adr(sym: data symbol, imm: added offset — a string literal's data pointer is +header)
 *      fslot(imm = frame slot index < LirFunc::$frameSlots): the address of that 8-byte frame slot — pure
 *      fp: dst = the frame pointer (x29 / rbp: [fp] the caller's fp, [fp + 8] the return address; only in a
 *          function that calls, which always has the frame record) — for the NBE_CHECK trace, never moved
 *      call(sym; integer-class args then float args in order, each Isel maps them to its ABI (AAPCS64 / SysV);
 *           dst -1 = void; hasImm: args from index imm on are variadic — Darwin arm64 puts them on the stack, SysV sets al)
 *      calli(srcs[0] = function pointer, rest = args; sym = its possible targets, comma-separated, or empty; a last target `*`: and others
 *           not named (a thunk an inline cache holds); otherwise exactly `call`)
 * terminators: br(t1) cbr(cond, t1 taken, t2 not taken) ret(srcs 0|1) trap
 *      ovf(sym add|sub|mul; srcs [a, b]; dst = a op b wrapped; t1 taken when the signed result overflows, else t2;
 *      add / sub with hasImm (from Gcse): srcs [a], b = imm, |imm| < 4096;
 *      arm64: `adds` / `subs` + b.vs, mul by `smulh` against the sign of the low word; x86_64: OF of add / sub / imul)
 *      chkexc(t1 landing if the pending-exception register is nonzero, else t2)
 * exception state (the pending Throwable lives in a reserved callee-saved register: x28 / r15, docs/design/native/exceptions.md): setexc(srcs [v]: xexc = v)
 *      takeexc(dst = xexc; xexc = 0). Both side-effecting, never folded, moved or removed.
 * `hasImm` on addi/subi/cset/cbr: second operand is `imm` (a float compare: only 0.0).
 * Conditions use the arm64 names as the LIR vocabulary (X64\Isel maps them). cset/cbr over float vregs: `cond` is
 * one that is false on NaN (mi ls gt ge eq), ne, or vs (unordered). `mod` by -1 answers 0 (x86 idiv would fault).
 */
final class LirOp
{
    /** @param list<int> $srcs */
    public function __construct(
        public readonly string $op,
        public readonly int $dst = -1,
        public readonly array $srcs = [],
        public readonly int $imm = 0,
        public readonly bool $hasImm = false,
        public readonly string $sym = '',
        public readonly string $cond = '',
        public readonly int $t1 = -1,
        public readonly int $t2 = -1,
    ) {
    }

    /** Source line this op lowered from; 0 = none of its own (the line of the op before it carries over). */
    public int $line = 0;
    /** Inline scope of the op ({@see LirFunc::$scopes}); 0 = the function's own body. */
    public int $scope = 0;

    /** Take `$from`'s source position (an op rewritten or copied keeps where it came from). */
    public function at(LirOp $from): self
    {
        $this->line = $from->line;
        $this->scope = $from->scope;
        return $this;
    }

    public function isTerminator(): bool
    {
        return $this->op === 'br' || $this->op === 'cbr' || $this->op === 'ret' || $this->op === 'trap'
            || $this->op === 'chkexc' || $this->op === 'ovf';
    }

    /** Is `$v` one of the sources? (a loop, not `in_array`: the prelude helper takes cells in this program) */
    public function reads(int $v): bool
    {
        foreach ($this->srcs as $s) {
            if ($s === $v) {
                return true;
            }
        }
        return false;
    }

    /**
     * The shadow stack's depth-word protocol (LowerExceptions::traceExit): its stores (`st` marked `bt`) and the depth
     * word's address. Not work an inlining decision weighs: a copy runs them once per call either way.
     */
    public function isTraceBook(): bool
    {
        return ($this->op === 'st' && ($this->sym === 'bt' || $this->sym === 'btn')) || ($this->op === 'adr' && $this->sym === ObjectRuntime::BT_DEPTH);
    }

    public function isCall(): bool
    {
        return $this->op === 'call' || $this->op === 'calli';
    }
}
