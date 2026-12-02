<?php

namespace Compile\Native;

/** Hand-written LIR for the {@see Runtime} helpers: vregs are mutable variables. */
final class LirBuilder
{
    public LirFunc $f;
    public LirBlock $cur;
    private int $nGp = 0;
    private int $nFp = 0;

    public function __construct(string $symbol)
    {
        $this->f = new LirFunc($symbol, $symbol);
        $this->cur = $this->f->newBlock();
        $this->f->blocks[] = $this->cur;
    }

    public function emit(LirOp $op): void
    {
        $this->cur->ops[] = $op;
    }

    public function param(): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('param', $d, [], $this->nGp++));
        return $d;
    }

    public function fparam(): int
    {
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('param', $d, [], $this->nFp++));
        return $d;
    }

    public function k(int $v): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('const', $d, [], $v));
        return $d;
    }

    /** `$op` over `$a`, `$b` into a fresh vreg (or into `$into` ≥ 0). */
    public function op(string $op, int $a, int $b, int $into = -1): int
    {
        $d = $into >= 0 ? $into : $this->f->newVreg();
        $this->emit(new LirOp($op, $d, [$a, $b]));
        return $d;
    }

    /** `$a ± $k` into a fresh vreg or `$into`; Isel materializes a `k` an immediate cannot hold. */
    public function addi(int $a, int $k, int $into = -1): int
    {
        $d = $into >= 0 ? $into : $this->f->newVreg();
        $this->emit(new LirOp($k >= 0 ? 'addi' : 'subi', $d, [$a], $k >= 0 ? $k : -$k, true));
        return $d;
    }

    public function mov(int $into, int $v): void
    {
        $this->emit(new LirOp('mov', $into, [$v]));
    }

    public function ld(int $base, int $off): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('ld', $d, [$base], $off));
        return $d;
    }

    public function st(int $v, int $base, int $off): void
    {
        $this->emit(new LirOp('st', -1, [$v, $base], $off));
    }

    public function ldb(int $base): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('ldb', $d, [$base]));
        return $d;
    }

    public function stb(int $v, int $base): void
    {
        $this->emit(new LirOp('stb', -1, [$v, $base]));
    }

    /** Address of data symbol `$sym` plus `$add`. */
    public function adr(string $sym, int $add = 0): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('adr', $d, [], $add, false, $sym));
        return $d;
    }

    /**
     * @param int[] $args
     * `$variadicFrom` ≥ 0: args from that index on are variadic (Darwin arm64: on the stack; SysV: al = vector count).
     */
    public function call(string $sym, array $args, bool $result = true, int $variadicFrom = -1): int
    {
        $d = $result ? $this->f->newVreg() : -1;
        $this->emit(new LirOp('call', $d, $args, $variadicFrom, $variadicFrom >= 0, $sym));
        return $d;
    }

    /**
     * Call a C function returning `int`: AAPCS64 and SysV leave the upper half unspecified, so sign-extend the low word.
     * @param int[] $args
     */
    public function callInt32(string $sym, array $args): int
    {
        $s = $this->f->newVreg();
        $this->emit(new LirOp('lsli', $s, [$this->call($sym, $args)], 32));
        $d = $this->f->newVreg();
        $this->emit(new LirOp('asri', $d, [$s], 32));
        return $d;
    }

    public function block(): LirBlock
    {
        return $this->f->newBlock();
    }

    /** Place `$b` next; an open current block falls through into it. */
    public function at(LirBlock $b): void
    {
        if (!$this->cur->terminated()) {
            $this->br($b);
        }
        $this->f->blocks[] = $b;
        $this->cur = $b;
    }

    public function br(LirBlock $b): void
    {
        $this->emit(new LirOp('br', -1, [], 0, false, '', '', $b->id));
    }

    /** if (`$a` cond `$b`) goto t else f; `$b` is an immediate when `$imm`. */
    public function cbr(string $cond, int $a, int $b, bool $imm, LirBlock $t, LirBlock $f): void
    {
        if ($imm && ($b < 0 || $b > 4095)) {
            $b = $this->k($b);
            $imm = false;
        }
        $this->emit(new LirOp('cbr', -1, $imm ? [$a] : [$a, $b], $imm ? $b : 0, $imm, '', $cond, $t->id, $f->id));
    }

    public function ret(int $v = -1): void
    {
        $this->emit(new LirOp('ret', -1, $v >= 0 ? [$v] : []));
    }

    /** Branch to `$landing` when an exception is pending, else continue in `$cont`. */
    public function chkexc(LirBlock $landing, LirBlock $cont): void
    {
        $this->emit(new LirOp('chkexc', -1, [], 0, false, '', '', $landing->id, $cont->id));
    }

    public function setexc(int $v): void
    {
        $this->emit(new LirOp('setexc', -1, [$v]));
    }

    public function takeexc(): int
    {
        $d = $this->f->newVreg();
        $this->emit(new LirOp('takeexc', $d));
        return $d;
    }

    public function trap(): void
    {
        $this->emit(new LirOp('trap'));
    }
}
