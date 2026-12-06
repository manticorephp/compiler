<?php

namespace Compile\Native;

/**
 * Constant propagation / folding, strength reduction and block-local CSE over LIR.
 * A vreg with exactly one def that is a `const` is a global constant; inside a block
 * every `const` / `mov` of a constant is tracked until the vreg is redefined.
 * mul/div/mod by a constant become shifts / smulh (exact PHP truncation semantics);
 * add/sub/cmp take immediates (negative ones as sub/add/cmn).
 * Float ops are never folded or reassociated (only CSE'd as exact repeats), and a
 * float compare keeps its operands and its NaN-false condition.
 * Per-vreg state is in lists indexed by vreg, the per-block part stamped with the block's turn (no map per block).
 * ponytail: no cross-block propagation of multi-def locals, no value ranges.
 */
final class LocalOpt
{
    private const FLIP = ['lt' => 'gt', 'le' => 'ge', 'gt' => 'lt', 'ge' => 'le', 'eq' => 'eq', 'ne' => 'ne'];
    private const PURE = ['add' => true, 'sub' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true,
        'addi' => true, 'subi' => true, 'lsli' => true, 'lsri' => true, 'asri' => true, 'smulh' => true,
        'neg' => true, 'bnot' => true, 'cset' => true, 'msub' => true,
        'andi' => true, 'orri' => true, 'eori' => true, 'smod2' => true, 'fslot' => true, 'adr' => true,
        'fconst' => true, 'fadd' => true, 'fsub' => true, 'fmul' => true, 'fneg' => true, 'fabs' => true,
        'fsqrt' => true, 'frintm' => true, 'frintp' => true, 'i2f' => true, 'f2i' => true, 'ldh' => true];
    private const COMMUTATIVE = ['add' => true, 'mul' => true, 'and' => true, 'orr' => true, 'eor' => true, 'smulh' => true];
    /** the ops {@see op} folds, as small ints for its switch (a switch over strings compares loosely, case by case) */
    private const C_MOV = 1;
    private const C_ADD = 2;
    private const C_ADDI = 3;
    private const C_MUL = 4;
    private const C_DIV = 5;
    private const C_LOGIC = 6;
    private const C_SHIFT = 7;
    private const C_NEG = 8;
    private const C_BNOT = 9;
    private const C_CMP = 10;
    private const CASES = ['mov' => self::C_MOV, 'add' => self::C_ADD, 'sub' => self::C_ADD, 'addi' => self::C_ADDI,
        'subi' => self::C_ADDI, 'mul' => self::C_MUL, 'div' => self::C_DIV, 'mod' => self::C_DIV, 'and' => self::C_LOGIC,
        'orr' => self::C_LOGIC, 'eor' => self::C_LOGIC, 'shl' => self::C_SHIFT, 'sar' => self::C_SHIFT,
        'neg' => self::C_NEG, 'bnot' => self::C_BNOT, 'cset' => self::C_CMP, 'cbr' => self::C_CMP];

    /** @var list<int> vreg → its value when it is a single-def constant ({@see $isGlobal}) */
    private array $global = [];
    /** @var list<bool> */
    private array $isGlobal = [];
    /** @var list<int> vreg → its constant in the current block, when {@see $kvAt} is the block's turn */
    private array $kv = [];
    /** @var list<int> */
    private array $kvAt = [];
    /** @var list<int> vreg → its defs so far in the current block, when {@see $verAt} is the block's turn */
    private array $ver = [];
    /** @var list<int> */
    private array $verAt = [];
    /** the current block's turn */
    private int $turn = 0;
    /** @var array<string, int> CSE key → holder vreg | its version << 32 */
    private array $avail = [];
    /** @var LirOp[] */
    private array $out = [];
    private LirFunc $f;
    private bool $cse = true;
    private bool $strength = true;

    public static function run(LirFunc $f, bool $cse = true, bool $strength = true): void
    {
        $p = new self();
        $p->f = $f;
        $p->cse = $cse;
        $p->strength = $strength;
        $defs = $f->vregZeros();
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->dst >= 0) {
                    $defs[$op->dst]++;
                }
            }
        }
        $p->global = $f->vregZeros();
        $p->kv = $p->global;
        $p->ver = $p->global;
        $nv = $f->nextVreg;
        for ($v = 0; $v < $nv; $v++) {
            $p->isGlobal[] = false;
            $p->kvAt[] = -1;
            $p->verAt[] = -1;
        }
        foreach ($f->blocks as $b) {
            foreach ($b->ops as $op) {
                if ($op->op === 'const' && $defs[$op->dst] === 1) {
                    $p->global[$op->dst] = $op->imm;
                    $p->isGlobal[$op->dst] = true;
                }
            }
        }
        foreach ($f->blocks as $b) {
            $p->block($b);
        }
    }

    private function block(LirBlock $b): void
    {
        $this->turn++;
        $this->avail = [];
        $this->out = [];
        foreach ($b->ops as $op) {
            $this->op($op);
        }
        $b->ops = $this->out;
    }

    private function c(int $v): ?int
    {
        if ($this->kvAt[$v] === $this->turn) {
            return $this->kv[$v];
        }
        return $this->isGlobal[$v] ? $this->global[$v] : null;
    }

    /** {@see $ver} of `$v` in the current block */
    private function verOf(int $v): int
    {
        return $this->verAt[$v] === $this->turn ? $this->ver[$v] : 0;
    }

    private static function imm12(int $c): bool
    {
        return $c >= -4095 && $c <= 4095;
    }

    private static function pow2(int $c): int
    {
        return $c > 0 && ($c & ($c - 1)) === 0 ? \strlen(\decbin($c)) - 1 : -1;
    }

    /** @param int[] $srcs */
    private function mk(string $op, int $dst, array $srcs, int $imm = 0, bool $hasImm = false, string $cond = ''): LirOp
    {
        return new LirOp($op, $dst, $srcs, $imm, $hasImm, '', $cond);
    }

    private function put(LirOp $op): void
    {
        $this->out[] = $op;
        if ($op->dst < 0) {
            return;
        }
        $d = $op->dst;
        // (a vreg this pass made: strength reduction's temporaries)
        while ($d >= \count($this->verAt)) {
            $this->global[] = 0;
            $this->isGlobal[] = false;
            $this->kv[] = 0;
            $this->kvAt[] = -1;
            $this->ver[] = 0;
            $this->verAt[] = -1;
        }
        if ($op->op === 'const') {
            $this->kv[$d] = $op->imm;
            $this->kvAt[$d] = $this->turn;
        } else {
            $this->kvAt[$d] = -1;
        }
        if ($this->verAt[$d] === $this->turn) {
            $this->ver[$d]++;
        } else {
            $this->verAt[$d] = $this->turn;
            $this->ver[$d] = 1;
        }
    }

    private function cseKey(LirOp $op): string
    {
        $s = $op->srcs;
        if (isset(self::COMMUTATIVE[$op->op]) && \count($s) === 2 && $s[0] > $s[1]) {
            $s = [$s[1], $s[0]];
        }
        $k = $op->op . '|' . $op->imm . '|' . ($op->hasImm ? 1 : 0) . '|' . $op->cond . '|' . $op->sym;
        foreach ($s as $v) {
            $k .= '|' . $v . ':' . $this->verOf($v);
        }
        return $k;
    }

    private function op(LirOp $op): void
    {
        $o = $op->op;
        $s = $op->srcs;
        $d = $op->dst;
        $ca = isset($s[0]) ? $this->c($s[0]) : null;
        $cb = isset($s[1]) ? $this->c($s[1]) : null;
        switch (self::CASES[$o] ?? 0) {
            case self::C_MOV:
                if ($ca !== null) {
                    $this->put($this->mk('const', $d, [], $ca));
                    return;
                }
                break;
            case self::C_ADD:
                $isAdd = $o === 'add';
                if ($ca !== null && $cb !== null) {
                    $r = $isAdd ? $ca + $cb : $ca - $cb;
                    if (\is_int($r)) {
                        $this->put($this->mk('const', $d, [], $r));
                        return;
                    }
                }
                if ($cb !== null && self::imm12($cb)) {
                    $this->addImm($d, $s[0], $isAdd ? $cb : -$cb);
                    return;
                }
                if ($isAdd && $ca !== null && self::imm12($ca)) {
                    $this->addImm($d, $s[1], $ca);
                    return;
                }
                break;
            case self::C_ADDI:
                if ($ca !== null) {
                    $r = $o === 'addi' ? $ca + $op->imm : $ca - $op->imm;
                    if (\is_int($r)) {
                        $this->put($this->mk('const', $d, [], $r));
                        return;
                    }
                }
                if ($op->imm === 0) {
                    $this->put($this->mk('mov', $d, [$s[0]]));
                    return;
                }
                break;
            case self::C_MUL:
                if ($ca !== null && $cb !== null && \is_int($ca * $cb)) {
                    $this->put($this->mk('const', $d, [], $ca * $cb));
                    return;
                }
                if ($this->strength) {
                    if ($cb !== null && $this->mulConst($d, $s[0], $cb)) {
                        return;
                    }
                    if ($ca !== null && $this->mulConst($d, $s[1], $ca)) {
                        return;
                    }
                }
                break;
            case self::C_DIV:
                if ($cb !== null && $cb !== 0 && $cb !== -1) {
                    if ($ca !== null) {
                        $this->put($this->mk('const', $d, [], $o === 'div' ? \intdiv($ca, $cb) : $ca % $cb));
                        return;
                    }
                    if ($this->strength && $this->divConst($o === 'div', $d, $s[0], $s[1], $cb)) {
                        return;
                    }
                    $op = new LirOp($o, $d, $s, 1);
                }
                break;
            case self::C_LOGIC:
                if ($ca !== null && $cb !== null) {
                    $this->put($this->mk('const', $d, [], $o === 'and' ? $ca & $cb : ($o === 'orr' ? $ca | $cb : $ca ^ $cb)));
                    return;
                }
                if ($cb !== null && $this->logicalConst($o, $d, $s[0], $cb)) {
                    return;
                }
                if ($ca !== null && $this->logicalConst($o, $d, $s[1], $ca)) {
                    return;
                }
                break;
            case self::C_SHIFT:
                if ($cb !== null && $cb >= 0 && $cb <= 63) {
                    if ($ca !== null) {
                        $this->put($this->mk('const', $d, [], $o === 'shl' ? $ca << $cb : $ca >> $cb));
                        return;
                    }
                    $this->put($this->mk($o === 'shl' ? 'lsli' : 'asri', $d, [$s[0]], $cb));
                    return;
                }
                break;
            case self::C_NEG:
                if ($ca !== null && \is_int(-$ca)) {
                    $this->put($this->mk('const', $d, [], -$ca));
                    return;
                }
                break;
            case self::C_BNOT:
                if ($ca !== null) {
                    $this->put($this->mk('const', $d, [], ~$ca));
                    return;
                }
                break;
            case self::C_CMP:
                if (isset($this->f->fpr[$s[0]])) {
                    break;
                }
                $op = $this->compare($op, $ca, $cb);
                if ($op->op === 'const' || $op->op === 'br') {
                    $this->put($op);
                    return;
                }
                break;
        }
        if ($this->cse && isset(self::PURE[$op->op]) && $op->dst >= 0) {
            $key = $this->cseKey($op);
            $hit = $this->avail[$key] ?? -1;
            if ($hit >= 0 && $this->verOf($hit & 0xFFFFFFFF) === $hit >> 32) {
                if (($hit & 0xFFFFFFFF) !== $op->dst) {
                    $this->put($this->mk('mov', $op->dst, [$hit & 0xFFFFFFFF]));
                }
                return;
            }
            $this->put($op);
            $this->avail[$key] = $op->dst | ($this->ver[$op->dst] << 32);
            return;
        }
        $this->put($op);
    }

    private function logicalConst(string $o, int $d, int $x, int $c): bool
    {
        if ($c === 0) {
            $this->put($o === 'and' ? $this->mk('const', $d, [], 0) : $this->mk('mov', $d, [$x]));
            return true;
        }
        if ($c === -1) {
            if ($o === 'and') {
                $this->put($this->mk('mov', $d, [$x]));
            } elseif ($o === 'orr') {
                $this->put($this->mk('const', $d, [], -1));
            } else {
                $this->put($this->mk('bnot', $d, [$x]));
            }
            return true;
        }
        if (Arm64\Encoder::bitmask($c) < 0) {
            return false;
        }
        $this->put($this->mk($o . 'i', $d, [$x], $c, true));
        return true;
    }

    private function addImm(int $d, int $x, int $k): void
    {
        if ($k === 0) {
            $this->put($this->mk('mov', $d, [$x]));
        } elseif ($k > 0) {
            $this->put($this->mk('addi', $d, [$x], $k, true));
        } else {
            $this->put($this->mk('subi', $d, [$x], -$k, true));
        }
    }

    /** Fold a compare with known operands, or move a small constant into the immediate slot. */
    private function compare(LirOp $op, ?int $ca, ?int $cb): LirOp
    {
        $s = $op->srcs;
        $cond = $op->cond;
        if ($cond === 'vs' || $cond === 'vc') {
            // a float compare's unordered test: its operands are float registers, never an int constant
            return $op;
        }
        $b = $op->hasImm ? $op->imm : $cb;
        if ($ca !== null && $b !== null) {
            $r = self::eval($cond, $ca, $b);
            if ($op->op === 'cset') {
                return $this->mk('const', $op->dst, [], $r ? 1 : 0);
            }
            return new LirOp('br', -1, [], 0, false, '', '', $r ? $op->t1 : $op->t2);
        }
        if ($op->hasImm) {
            return $op;
        }
        if ($cb !== null && self::imm12($cb)) {
            return new LirOp($op->op, $op->dst, [$s[0]], $cb, true, '', $cond, $op->t1, $op->t2);
        }
        if ($ca !== null && self::imm12($ca) && isset(self::FLIP[$cond])) {
            return new LirOp($op->op, $op->dst, [$s[1]], $ca, true, '', self::FLIP[$cond], $op->t1, $op->t2);
        }
        return $op;
    }

    private static function eval(string $cond, int $a, int $b): bool
    {
        return match ($cond) {
            'lt' => $a < $b, 'le' => $a <= $b, 'gt' => $a > $b, 'ge' => $a >= $b,
            'eq' => $a === $b, 'ne' => $a !== $b,
            'lo' => MagicDiv::ult($a, $b), 'ls' => !MagicDiv::ult($b, $a),
            'hi' => MagicDiv::ult($b, $a), 'hs' => !MagicDiv::ult($a, $b),
        };
    }

    private function mulConst(int $d, int $x, int $c): bool
    {
        if ($c === 0) {
            $this->put($this->mk('const', $d, [], 0));
            return true;
        }
        if ($c === 1) {
            $this->put($this->mk('mov', $d, [$x]));
            return true;
        }
        if ($c === -1) {
            $this->put($this->mk('neg', $d, [$x]));
            return true;
        }
        $k = self::pow2($c);
        if ($k >= 0) {
            $this->put($this->mk('lsli', $d, [$x], $k));
            return true;
        }
        if ($c !== \PHP_INT_MIN && ($k = self::pow2(-$c)) >= 0) {
            $t = $this->f->newVreg();
            $this->put($this->mk('lsli', $t, [$x], $k));
            $this->put($this->mk('neg', $d, [$t]));
            return true;
        }
        if ($c > 2 && ($k = self::pow2($c - 1)) >= 0) {
            $t = $this->f->newVreg();
            $this->put($this->mk('lsli', $t, [$x], $k));
            $this->put($this->mk('add', $d, [$t, $x]));
            return true;
        }
        if ($c > 2 && $c < \PHP_INT_MAX && ($k = self::pow2($c + 1)) >= 0) {
            $t = $this->f->newVreg();
            $this->put($this->mk('lsli', $t, [$x], $k));
            $this->put($this->mk('sub', $d, [$t, $x]));
            return true;
        }
        return false;
    }

    /** `$cv` is the vreg that holds `$c`; reused by the mod path's multiply. */
    private function divConst(bool $isDiv, int $d, int $x, int $cv, int $c): bool
    {
        if ($c === 1) {
            $this->put($isDiv ? $this->mk('mov', $d, [$x]) : $this->mk('const', $d, [], 0));
            return true;
        }
        if ($c === \PHP_INT_MIN) {
            return false;
        }
        $ad = $c < 0 ? -$c : $c;
        $k = self::pow2($ad);
        if ($k >= 1 && !$isDiv) {
            $this->put($this->mk('smod2', $d, [$x], $k));
            return true;
        }
        if ($k >= 1) {
            $t = $this->f->newVreg();
            $u = $this->f->newVreg();
            $this->put($this->mk('asri', $t, [$x], 63));
            $this->put($this->mk('lsri', $u, [$t], 64 - $k));
            $w = $this->f->newVreg();
            $this->put($this->mk('add', $w, [$x, $u]));
            if ($c > 0) {
                $this->put($this->mk('asri', $d, [$w], $k));
            } else {
                $q = $this->f->newVreg();
                $this->put($this->mk('asri', $q, [$w], $k));
                $this->put($this->mk('neg', $d, [$q]));
            }
            return true;
        }
        [$mg, $sh] = MagicDiv::magic($c);
        $mv = $this->f->newVreg();
        $this->put($this->mk('const', $mv, [], $mg));
        $q = $this->f->newVreg();
        $this->put($this->mk('smulh', $q, [$mv, $x]));
        if ($c > 0 && $mg < 0) {
            $q2 = $this->f->newVreg();
            $this->put($this->mk('add', $q2, [$q, $x]));
            $q = $q2;
        } elseif ($c < 0 && $mg > 0) {
            $q2 = $this->f->newVreg();
            $this->put($this->mk('sub', $q2, [$q, $x]));
            $q = $q2;
        }
        if ($sh > 0) {
            $q2 = $this->f->newVreg();
            $this->put($this->mk('asri', $q2, [$q], $sh));
            $q = $q2;
        }
        $t = $this->f->newVreg();
        $this->put($this->mk('lsri', $t, [$q], 63));
        if ($isDiv) {
            $this->put($this->mk('add', $d, [$q, $t]));
            return true;
        }
        $q3 = $this->f->newVreg();
        $this->put($this->mk('add', $q3, [$q, $t]));
        $this->put($this->mk('msub', $d, [$q3, $cv, $x]));
        return true;
    }
}
