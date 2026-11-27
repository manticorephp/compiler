<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Add;
use Compile\Mir\Box_;
use Compile\Mir\Call;
use Compile\Mir\Cmp;
use Compile\Mir\Div;
use Compile\Mir\IntConst;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\LoadLocal;
use Compile\Mir\Sub;
use Compile\Mir\Type;

/**
 * An `int|float` value unboxed (docs/design/numeric-union.md). A numeric expression lowers to up to two ARMS: an int
 * arm (a block entered with the int in a vreg) and a float arm (a block entered with the double in an fvreg). An
 * operator continues each arm on its own (an int arm's overflow branches into the result's float arm), so a path
 * whose subtype is known never carries a bit; two arms meet in a (payload, bit) pair only where an operand must be
 * read again from both. A cell is built only where the value leaves for a cell slot ({@see numBox}).
 *
 * Arms: `[int block|null, int vreg, float block|null, float fvreg]`; every predecessor has branched into them and
 * the current block is terminated — or, for a single arm, the arm IS the open current block (a typed operand).
 */
trait LowerNum
{
    /** An `int|float` cell operand (int / float operands have their own scalar paths). */
    private static function numFloatOperand(Node $n): bool
    {
        return $n->type->isNumUnion();
    }

    /** `$n` is an `int|float` cell node the arms compute without a cell. */
    private static function numNode(Node $n): bool
    {
        $t = $n->type;
        if (!$t->isNumUnion()) {
            return false;
        }
        if ($n instanceof Add || $n instanceof Sub || $n instanceof Mul || $n instanceof Div) {
            return $n->left->type->isNumPure() && $n->right->type->isNumPure();
        }
        if ($n instanceof Neg) {
            return $n->operand->type->isNumPure();
        }
        return $n instanceof Call && ($n->function === '__mc_int_div' && \count($n->args) === 2
            || $n->function === 'abs' && \count($n->args) === 1 && $n->args[0]->type->isNumUnion());
    }

    /** A float-typed `+ - * /` with an `int|float` cell operand: the arms, read as one double. */
    private static function numFloatNode(Node $n): bool
    {
        if ($n->type->kind !== Type::KIND_FLOAT || !($n instanceof Add || $n instanceof Sub || $n instanceof Mul || $n instanceof Div)) {
            return false;
        }
        return $n->left->type->isNumPure() && $n->right->type->isNumPure()
            && (self::numFloatOperand($n->left) || self::numFloatOperand($n->right));
    }

    /** @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} */
    private function numArms(Node $n): array
    {
        if ($n instanceof Box_) {
            return $this->numArms($n->value);
        }
        if ($n instanceof LoadLocal && ($this->localKind[$n->name] ?? '') === 'n') {
            return $this->numLoad($n->name);
        }
        $k = $n->type->kind;
        $arith = $n instanceof Add || $n instanceof Sub || $n instanceof Mul;
        if (($arith || $n instanceof Div) && (self::numNode($n) || self::numFloatNode($n))
            || $arith && $k === Type::KIND_INT && $n->left->type->isNumPure() && $n->right->type->isNumPure()) {
            // (an int `+ - *` read as a number promotes its overflow to a float, as php)
            if ($n instanceof Div) {
                return $this->numDiv($n->left, $n->right);
            }
            return $this->numArith($n instanceof Add ? 'add' : ($n instanceof Sub ? 'sub' : 'mul'), $n->left, $n->right);
        }
        if ($n instanceof Neg && self::numNode($n)) {
            return $this->numArith('mul', $n->operand, new IntConst(-1, Type::int_()));
        }
        if ($n instanceof Call && self::numNode($n)) {
            return $n->function === 'abs' ? $this->numAbs($n->args[0]) : $this->numDiv($n->args[0], $n->args[1]);
        }
        if ($k === Type::KIND_INT) {
            // a single arm in the current block: no move, so a constant stays a constant for the operator
            $v = $this->expr($n);
            return [$this->cur, $v, null, -1];
        }
        if ($k === Type::KIND_FLOAT) {
            $v = $this->expr($n);
            return [null, -1, $this->cur, $v];
        }
        return $this->numUnbox($n);
    }

    /** Continue in arm block `$b`: started, unless it is the (open) current block. */
    private function numStart(LirBlock $b): void
    {
        if ($b !== $this->cur) {
            $this->start($b);
        }
    }

    /** Branch into arm `$f` of `$o` with value `$v`, creating the arm on first use. */
    private function numTo(array &$o, bool $f, int $v): void
    {
        $i = $f ? 2 : 0;
        if ($o[$i] === null) {
            $o[$i] = $this->f->newBlock();
            $o[$i + 1] = $f ? $this->f->newFvreg() : $this->f->newVreg();
        }
        $this->emit(new LirOp('mov', $o[$i + 1], [$v]));
        $this->br($o[$i]);
    }

    /** An `int|float` cell made elsewhere (a load, a call) split by its tag; a fresh BIGINT is released once read. */
    private function numUnbox(Node $n): array
    {
        $c = $this->cellMark($this->expr($n));
        $own = $this->cellOwned($n);
        $o = [null, -1, null, -1];
        $fl = $this->f->newBlock();
        $in = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$c, $this->kInt(MemoryAbi::CELL_TAGGED_MIN)], 0, false, '', 'ls', $fl->id, $in->id));
        $this->start($fl);
        // a double is its own word, but for a tagged denormal (top 16 bits FLOAT_DENORM_TAG's): decoded by the helper
        $top = $this->f->newVreg();
        $this->emit(new LirOp('lsri', $top, [$c], 48));
        $den = $this->f->newBlock();
        $plain = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$top], MemoryAbi::FLOAT_DENORM_TAG >> 48, true, '', 'eq', $den->id, $plain->id));
        $this->start($plain);
        $fv = $this->f->newFvreg();
        $this->emit(new LirOp('bitsf', $fv, [$c]));
        $this->numTo($o, true, $fv);
        $saved = $this->enterCold($den);
        $this->numTo($o, true, $this->call(CellRuntime::TO_FLOAT, [$c], 'f'));
        $this->cur = $saved;
        $this->start($in);
        $t = $this->f->newVreg();
        $this->emit(new LirOp('asri', $t, [$c], MemoryAbi::CELL_TAG_SHIFT));
        $big = $this->f->newBlock();
        $inl = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$t], self::intHdr(), true, '', 'ne', $big->id, $inl->id));
        $this->start($inl);
        $this->numTo($o, false, $this->sext48($c));
        $saved = $this->enterCold($big);
        $v = $this->call(CellRuntime::TO_INT, [$c], 'i');
        if ($own) {
            $this->cellDrop($c);
        }
        $this->numTo($o, false, $v);
        $this->cur = $saved;
        return $o;
    }

    /** The arms as one cell (an int past 48 bits boxed into a counted BIGINT). */
    private function numBox(array $o): int
    {
        $d = $this->cellMark($this->f->newVreg());
        $join = $this->f->newBlock();
        if ($o[0] !== null) {
            $this->numStart($o[0]);
            $this->emit(new LirOp('mov', $d, [$this->boxInt($o[1])]));
            $this->br($join);
        }
        if ($o[2] !== null) {
            $this->numStart($o[2]);
            $this->emit(new LirOp('mov', $d, [$this->boxFloat($o[3])]));
            $this->br($join);
        }
        $this->start($join);
        return $d;
    }

    /** The arms as one double: the int arm converted, the float arm as is. */
    private function numFloat(array $o): int
    {
        if ($o[0] === null) {
            $this->numStart($o[2]);
            return $o[3];
        }
        $d = $this->f->newFvreg();
        $this->numStart($o[0]);
        $this->emit(new LirOp('i2f', $d, [$o[1]]));
        if ($o[2] === null) {
            return $d;
        }
        $join = $this->f->newBlock();
        $this->br($join);
        $this->numStart($o[2]);
        $this->emit(new LirOp('mov', $d, [$o[3]]));
        $this->start($join);
        return $d;
    }

    /**
     * Evaluate `$l` then `$r`: one entry per reachable (left arm, right arm) combination, `[block, lf, lv, rf, rv,
     * lbits]` (`lf` / `rf` true for a float; `lbits`: `lv` holds a float's bits, read by {@see numEnter}). A left side
     * with both arms meets in a (payload, bit) pair before `$r` runs, so `$r` is lowered once.
     * @return array<int, array{0: LirBlock, 1: bool, 2: int, 3: bool, 4: int, 5: bool}>
     */
    private function numPairs(Node $l, Node $r): array
    {
        $lo = $this->numArms($l);
        $single = $lo[0] === null || $lo[2] === null;
        $lf = false;
        $lv = -1;
        $lb = -1;
        if ($single) {
            $lf = $lo[0] === null;
            $this->numStart($lf ? $lo[2] : $lo[0]);
            $lv = $lf ? $lo[3] : $lo[1];
        } else {
            $lv = $this->f->newVreg();
            $lb = $this->f->newVreg();
            $j = $this->f->newBlock();
            $this->numStart($lo[0]);
            $this->emit(new LirOp('mov', $lv, [$lo[1]]));
            $this->emit(new LirOp('const', $lb, [], 0));
            $this->br($j);
            $this->numStart($lo[2]);
            $this->emit(new LirOp('fbits', $lv, [$lo[3]]));
            $this->emit(new LirOp('const', $lb, [], 1));
            $this->br($j);
            $this->start($j);
        }
        $ro = $this->numArms($r);
        $out = [];
        foreach ([0, 2] as $ri) {
            if ($ro[$ri] === null) {
                continue;
            }
            $rf = $ri === 2;
            $rv = $ro[$ri + 1];
            if ($single) {
                $out[] = [$ro[$ri], $lf, $lv, $rf, $rv, false];
                continue;
            }
            $this->numStart($ro[$ri]);
            $li = $this->f->newBlock();
            $lfb = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$lb], 0, true, '', 'ne', $lfb->id, $li->id));
            $out[] = [$li, false, $lv, $rf, $rv, false];
            $out[] = [$lfb, true, $lv, $rf, $rv, true];
        }
        return $out;
    }

    /**
     * Enter combination `$c` of {@see numPairs}: [lf, lv, rf, rv] with control in its block.
     * @param array{0: LirBlock, 1: bool, 2: int, 3: bool, 4: int, 5: bool} $c
     * @return array{0: bool, 1: int, 2: bool, 3: int}
     */
    private function numEnter(array $c): array
    {
        $this->numStart($c[0]);
        $lv = $c[2];
        if ($c[5]) {
            $lv = $this->f->newFvreg();
            $this->emit(new LirOp('bitsf', $lv, [$c[2]]));
        }
        return [$c[1], $lv, $c[3], $c[4]];
    }

    /** `$v` (a float when `$f`, else an int) as a double. */
    private function numDouble(bool $f, int $v): int
    {
        if ($f) {
            return $v;
        }
        $d = $this->f->newFvreg();
        $this->emit(new LirOp('i2f', $d, [$v]));
        return $d;
    }

    /**
     * `l op r` (`add` / `sub` / `mul`): two ints → the checked int op into the int arm, its overflow recomputed in
     * double into the float arm (php's promotion); otherwise both as doubles into the float arm.
     */
    private function numArith(string $op, Node $l, Node $r): array
    {
        $o = [null, -1, null, -1];
        foreach ($this->numPairs($l, $r) as $c) {
            [$lf, $lv, $rf, $rv] = $this->numEnter($c);
            if (!$lf && !$rf) {
                $d = $this->f->newVreg();
                $bad = $this->f->newBlock();
                $ok = $this->f->newBlock();
                $this->emit(new LirOp('ovf', $d, [$lv, $rv], 0, false, $op, '', $bad->id, $ok->id));
                $this->start($ok);
                $this->numTo($o, false, $d);
                $saved = $this->enterCold($bad);
                $x = $this->f->newFvreg();
                $this->emit(new LirOp('f' . $op, $x, [$this->numDouble(false, $lv), $this->numDouble(false, $rv)]));
                $this->numTo($o, true, $x);
                $this->cur = $saved;
                continue;
            }
            $x = $this->f->newFvreg();
            $this->emit(new LirOp('f' . $op, $x, [$this->numDouble($lf, $lv), $this->numDouble($rf, $rv)]));
            $this->numTo($o, true, $x);
        }
        return $o;
    }

    /**
     * `l / r`: a zero divisor (int 0, float ±0.0) raises DivisionByZeroError; two ints → the exact quotient into the
     * int arm (b == -1 negates; PHP_INT_MIN / -1 and an inexact quotient go to the float arm); otherwise `fdiv`.
     */
    private function numDiv(Node $l, Node $r): array
    {
        $o = [null, -1, null, -1];
        $check = !self::nonZero($r instanceof Box_ ? $r->value : $r);
        foreach ($this->numPairs($l, $r) as $c) {
            [$lf, $lv, $rf, $rv] = $this->numEnter($c);
            if ($check && !$rf) {
                $this->raiseIf('eq', $rv, 0, true, 'DivisionByZeroError', 'Division by zero');
            } elseif ($check) {
                $bits = $this->f->newVreg();
                $this->emit(new LirOp('fbits', $bits, [$rv]));
                $this->raiseIf('eq', $this->aluK('lsli', $bits, 1), 0, true, 'DivisionByZeroError', 'Division by zero');
            }
            $fl = $this->f->newBlock();
            if (!$lf && !$rf) {
                $neg = $this->f->newBlock();
                $negOk = $this->f->newBlock();
                $div = $this->f->newBlock();
                $ex = $this->f->newBlock();
                $this->emit(new LirOp('cbr', -1, [$rv], -1, true, '', 'eq', $neg->id, $div->id));
                $this->start($neg);
                $this->emit(new LirOp('cbr', -1, [$lv, $this->kInt(\PHP_INT_MIN)], 0, false, '', 'eq', $fl->id, $negOk->id));
                $this->start($negOk);
                $this->numTo($o, false, $this->alu('sub', $this->kInt(0), $lv));
                $this->start($div);
                $q = $this->f->newVreg();
                $this->emit(new LirOp('div', $q, [$lv, $rv], 1));
                $this->emit(new LirOp('cbr', -1, [$this->alu('mul', $q, $rv), $lv], 0, false, '', 'eq', $ex->id, $fl->id));
                $this->start($ex);
                $this->numTo($o, false, $q);
            } else {
                $this->br($fl);
            }
            $this->start($fl);
            $x = $this->f->newFvreg();
            $this->emit(new LirOp('fdiv', $x, [$this->numDouble($lf, $lv), $this->numDouble($rf, $rv)], 1));
            $this->numTo($o, true, $x);
        }
        return $o;
    }

    /** A compare of two int / float / int|float operands, at least one `int|float` (`<=>` is not one). */
    private static function numCmpNode(Cmp $n): bool
    {
        return isset(self::CONDS[$n->op]) && $n->left->type->isNumPure() && $n->right->type->isNumPure()
            && ($n->left->type->isNumUnion() || $n->right->type->isNumUnion());
    }

    /**
     * `l op r` per arm combination: two ints as ints, else as doubles (php 8 compares an int with a float as
     * doubles); `===` of an int and a float is false. `$dst` === '' → each combination branches to t1 / t2 itself;
     * else the 0 / 1 in a fresh vreg.
     */
    private function numCmp(Cmp $n, string $dst, int $t1, int $t2): int
    {
        $d = $dst === '' ? -1 : $this->f->newVreg();
        $join = $dst === '' ? null : $this->f->newBlock();
        $strict = $n->op === '===' || $n->op === '!==';
        foreach ($this->numPairs($n->left, $n->right) as $c) {
            [$lf, $lv, $rf, $rv] = $this->numEnter($c);
            if ($strict && $lf !== $rf) {
                $srcs = [$this->kInt($n->op === '!==' ? 1 : 0)];
                $cond = 'ne';
                $imm = true;
            } elseif (!$lf && !$rf) {
                $srcs = [$lv, $rv];
                $cond = self::CONDS[$n->op];
                $imm = false;
            } else {
                $srcs = [$this->numDouble($lf, $lv), $this->numDouble($rf, $rv)];
                $cond = self::FCONDS[$n->op];
                $imm = false;
            }
            if ($dst === '') {
                $this->emit(new LirOp('cbr', -1, $srcs, 0, $imm, '', $cond, $t1, $t2));
                continue;
            }
            $this->emit(new LirOp('cset', $d, $srcs, 0, $imm, '', $cond));
            $this->br($join);
        }
        if ($join !== null) {
            $this->start($join);
        }
        return $d;
    }

    /** @var array<string, int> num local → its subtype-bit vreg (the payload is {@see Lower::local}'s vreg) */
    private array $numBits = [];

    /**
     * Make the {@see \Compile\Mir\NumLocals} of `$fd` that {@see scan} classed as cells unboxed pairs (`'n'`): a
     * payload vreg and a bit vreg, both zero at entry. They own nothing, so the plan's ops on them are skipped.
     */
    private function numLocalsEntry(\Compile\Mir\FunctionDef $fd): void
    {
        $this->numBits = [];
        if ($this->genPhase !== 0) {
            return;
        }
        foreach (\Compile\Mir\NumLocals::of($fd) as $name => $_) {
            if (($this->localKind[$name] ?? '') !== 'c' || $this->isRef($name) || isset($this->locals[$name])) {
                continue;
            }
            $this->localKind[$name] = 'n';
            unset($this->ownLocals[$name]);
            $this->emit(new LirOp('const', $this->local($name), [], 0));
            $this->emit(new LirOp('const', $this->numBitOf($name), [], 0));
        }
    }

    private function numBitOf(string $name): int
    {
        if (!isset($this->numBits[$name])) {
            $this->numBits[$name] = $this->f->newVreg();
        }
        return $this->numBits[$name];
    }

    /** A num local's arms: split on its bit (the payload copied, so a later store cannot change an arm's value). */
    private function numLoad(string $name): array
    {
        $p = $this->local($name);
        $o = [null, -1, null, -1];
        $fb = $this->f->newBlock();
        $ib = $this->f->newBlock();
        $this->emit(new LirOp('cbr', -1, [$this->numBitOf($name)], 0, true, '', 'ne', $fb->id, $ib->id));
        $this->start($ib);
        $this->numTo($o, false, $p);
        $this->start($fb);
        $fv = $this->f->newFvreg();
        $this->emit(new LirOp('bitsf', $fv, [$p]));
        $this->numTo($o, true, $fv);
        return $o;
    }

    /** `$x = v` into a num local: payload and bit set on each arm; the payload vreg is the value. */
    private function numStore(\Compile\Mir\StoreLocal $n): int
    {
        $o = $this->numArms($n->value);
        $p = $this->local($n->name);
        $b = $this->numBitOf($n->name);
        $join = $this->f->newBlock();
        if ($o[0] !== null) {
            $this->numStart($o[0]);
            $this->emit(new LirOp('mov', $p, [$o[1]]));
            $this->emit(new LirOp('const', $b, [], 0));
            $this->br($join);
        }
        if ($o[2] !== null) {
            $this->numStart($o[2]);
            $this->emit(new LirOp('fbits', $p, [$o[3]]));
            $this->emit(new LirOp('const', $b, [], 1));
            $this->br($join);
        }
        $this->start($join);
        return $p;
    }

    /** `abs(x)` per arm: `fabs` of a float; an int's abs, but PHP_INT_MIN's is the float 2^63. */
    private function numAbs(Node $x): array
    {
        $a = $this->numArms($x);
        $o = [null, -1, null, -1];
        if ($a[0] !== null) {
            $this->numStart($a[0]);
            $min = $this->f->newBlock();
            $ok = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$a[1], $this->kInt(\PHP_INT_MIN)], 0, false, '', 'eq', $min->id, $ok->id));
            $this->start($ok);
            $this->numTo($o, false, $this->absInt($a[1]));
            $saved = $this->enterCold($min);
            $this->numTo($o, true, $this->fconst(9.2233720368547758E+18));
            $this->cur = $saved;
        }
        if ($a[2] !== null) {
            $this->numStart($a[2]);
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('fabs', $d, [$a[3]]));
            $this->numTo($o, true, $d);
        }
        return $o;
    }
}
