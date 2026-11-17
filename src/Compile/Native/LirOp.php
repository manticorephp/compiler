<?php

namespace Compile\Native;

/**
 * One 3-address LIR op over virtual registers.
 *
 * ops: param(imm=index) const(imm) mov add sub mul and orr eor addi subi
 *      shl sar (imm=1: amount proven 0..63) div mod (imm=1: divisor proven ∉ {0,-1}) neg not bnot cset(cond)
 *      call(sym) echo_i echo_b echo_s(sym)
 * terminators: br(t1) cbr(cond, t1 taken, t2 not taken) ret(srcs 0|1)
 * `hasImm` on addi/subi/cset/cbr: second operand is `imm`.
 */
final class LirOp
{
    /** @param int[] $srcs */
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

    public function isTerminator(): bool
    {
        return $this->op === 'br' || $this->op === 'cbr' || $this->op === 'ret';
    }

    public function isCall(): bool
    {
        return $this->op === 'call' || $this->op === 'echo_i' || $this->op === 'echo_b' || $this->op === 'echo_s';
    }
}
