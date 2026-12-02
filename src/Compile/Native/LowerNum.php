<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\Add;
use Compile\Mir\Box_;
use Compile\Mir\Call;
use Compile\Mir\Cmp;
use Compile\Mir\Div;
use Compile\Mir\IntConst;
use Compile\Mir\Mod;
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
        if ($this->numPre !== [] && isset($this->numPre[\spl_object_id($n)])) {
            // a leaf {@see numFast} evaluated already: its exact path reads the same value
            return [$this->cur, $this->numPre[\spl_object_id($n)], null, -1];
        }
        if ($n instanceof LoadLocal && ($this->localKind[$n->name] ?? '') === 'n') {
            return $this->numLoad($n->name);
        }
        $k = $n->type->kind;
        $arith = $n instanceof Add || $n instanceof Sub || $n instanceof Mul;
        if (($arith || $n instanceof Div) && (self::numNode($n) || self::numFloatNode($n))
            || $arith && $k === Type::KIND_INT && $n->left->type->isNumPure() && $n->right->type->isNumPure()) {
            // (an int `+ - *` read as a number promotes its overflow to a float, as php)
            $this->numPairsF = self::numFloatNode($n);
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
    /** @param array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} $o */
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
    /** @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} */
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
    /** @param array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} $o */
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
    /** @param array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} $o */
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
     * Evaluate `$l` then `$r`: one entry per reachable (left arm, right arm) combination, `[block, lf, lv, rf, rv]`
     * (`lf` / `rf` true for a float, its value then an fvreg). A left side with both arms meets in an (int vreg,
     * fvreg, bit) triple before `$r` runs, so `$r` is lowered once and a double never crosses to a general register.
     * @return array<int, array{0: LirBlock, 1: bool, 2: int, 3: bool, 4: int}>
     */
    private function numPairs(Node $l, Node $r): array
    {
        // (an operand of a float consumer: {@see numArmsF})
        $fc = $this->numPairsF;
        $this->numPairsF = false;
        $lo = $fc ? $this->numArmsF($l) : $this->numArms($l);
        $single = $lo[0] === null || $lo[2] === null;
        $lf = false;
        $lv = -1;
        $lb = -1;
        $lfv = -1;
        if ($single) {
            $lf = $lo[0] === null;
            $this->numStart($lf ? $lo[2] : $lo[0]);
            $lv = $lf ? $lo[3] : $lo[1];
        } else {
            $lv = $this->f->newVreg();
            $lfv = $this->f->newFvreg();
            $lb = $this->f->newVreg();
            $j = $this->f->newBlock();
            $this->numStart($lo[0]);
            $this->emit(new LirOp('mov', $lv, [$lo[1]]));
            $this->emit(new LirOp('const', $lb, [], 0));
            $this->emit(new LirOp('fconst', $lfv, [], 0));
            $this->br($j);
            $this->numStart($lo[2]);
            $this->emit(new LirOp('mov', $lfv, [$lo[3]]));
            $this->emit(new LirOp('const', $lb, [], 1));
            $this->emit(new LirOp('const', $lv, [], 0));
            $this->br($j);
            $this->start($j);
        }
        $ro = $fc ? $this->numArmsF($r) : $this->numArms($r);
        $out = [];
        foreach ([0, 2] as $ri) {
            if ($ro[$ri] === null) {
                continue;
            }
            $rf = $ri === 2;
            $rv = $ro[$ri + 1];
            if ($single) {
                $out[] = [$ro[$ri], $lf, $lv, $rf, $rv];
                continue;
            }
            $this->numStart($ro[$ri]);
            $li = $this->f->newBlock();
            $lfb = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$lb], 0, true, '', 'ne', $lfb->id, $li->id));
            $out[] = [$li, false, $lv, $rf, $rv];
            $out[] = [$lfb, true, $lfv, $rf, $rv];
        }
        return $out;
    }

    /**
     * Enter combination `$c` of {@see numPairs}: [lf, lv, rf, rv] with control in its block.
     * @param array{0: LirBlock, 1: bool, 2: int, 3: bool, 4: int} $c
     * @return array{0: bool, 1: int, 2: bool, 3: int}
     */
    private function numEnter(array $c): array
    {
        $this->numStart($c[0]);
        return [$c[1], $c[2], $c[3], $c[4]];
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
     * @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int}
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
     * @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int}
     */
    private function numDiv(Node $l, Node $r): array
    {
        $o = [null, -1, null, -1];
        $ru = $r instanceof Box_ ? $r->value : $r;
        $check = !self::nonZero($ru);
        $rc = $ru instanceof IntConst ? $ru->value : null;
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
            if (!$lf && !$rf && $rc !== null && $rc !== -1) {
                // a constant divisor: the quotient in this block, where LocalOpt sees the constant (a shift or a
                // multiply-high, its exactness multiply a shift and an add)
                $q = $this->f->newVreg();
                $ex = $this->f->newBlock();
                $this->emit(new LirOp('div', $q, [$lv, $rv], 1));
                $this->emit(new LirOp('cbr', -1, [$this->alu('mul', $q, $rv), $lv], 0, false, '', 'eq', $ex->id, $fl->id));
                $this->start($ex);
                $this->numTo($o, false, $q);
            } elseif (!$lf && !$rf) {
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
    /** @var array<string, int> num local → its double fvreg ({@see numFOf}) */
    private array $numFs = [];

    /**
     * Make the {@see \Compile\Mir\NumLocals} of `$fd` that {@see scan} classed as cells unboxed pairs (`'n'`): a
     * payload vreg (the int), an fvreg (the double) and a bit vreg, all zero at entry. They own nothing, so the plan's
     * ops on them are skipped.
     */
    private function numLocalsEntry(\Compile\Mir\FunctionDef $fd): void
    {
        $this->numBits = [];
        $this->numFs = [];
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
            $this->emit(new LirOp('fconst', $this->numFOf($name), [], 0));
        }
    }

    /** A num local's double, while its bit says float (its own fvreg: a float never crosses to a general register) */
    private function numFOf(string $name): int
    {
        if (!isset($this->numFs[$name])) {
            $this->numFs[$name] = $this->f->newFvreg();
        }
        return $this->numFs[$name];
    }

    private function numBitOf(string $name): int
    {
        if (!isset($this->numBits[$name])) {
            $this->numBits[$name] = $this->f->newVreg();
        }
        return $this->numBits[$name];
    }

    /** A num local's arms: split on its bit (the value copied, so a later store cannot change an arm's value). */
    /** @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} */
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
        $this->numTo($o, true, $this->numFOf($name));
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
            $this->emit(new LirOp('mov', $this->numFOf($n->name), [$o[3]]));
            $this->emit(new LirOp('const', $b, [], 1));
            $this->br($join);
        }
        $this->start($join);
        return $p;
    }

    /** `abs(x)` per arm: `fabs` of a float; an int's abs, but PHP_INT_MIN's is the float 2^63. */
    /** @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} */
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

    /** An operand of a float consumer: {@see numFast} when it applies, else its arms. @return array{0: ?LirBlock, 1: int, 2: ?LirBlock, 3: int} */
    private function numArmsF(Node $n): array
    {
        $u = $n instanceof Box_ ? $n->value : $n;
        if ($u->type->isNumUnion()) {
            $d = $this->numFast($u);
            if ($d >= 0) {
                return [null, -1, $this->cur, $d];
            }
        }
        return $this->numArms($n);
    }

    /** @var array<int, int> leaf node (spl_object_id) → its int vreg, while {@see numFast}'s exact path re-reads the leaves */
    private array $numPre = [];
    /** the next {@see numPairs} feeds a float consumer: its operands may take {@see numFast} */
    private bool $numPairsF = false;

    /**
     * An int leaf of a {@see numFast} tree: evaluated once, up front, with no side effect and no exception (a
     * constant, an int local, a `%` by a non-zero constant of a leaf).
     */
    private function numLeaf(Node $n): bool
    {
        if ($n->type->kind !== Type::KIND_INT) {
            return false;
        }
        if ($n instanceof IntConst) {
            return true;
        }
        if ($n instanceof LoadLocal) {
            return !$this->isRef($n->name) && ($this->localKind[$n->name] ?? '') === 'i';
        }
        return $n instanceof Mod && $n->right instanceof IntConst && $n->right->value !== 0 && $this->numLeaf($n->left);
    }

    /**
     * Bits of the largest magnitude php's value of `$n` can take (|v| < 2^bits) when every non-constant leaf is below
     * 2^`$lb`; -1 when `$n` is not a tree of `+ - * /` (and unary `-`) over int leaves. `$div`: a division seen.
     * @param list<Node> $leaves
     */
    private function numFastBits(Node $n, int $lb, array &$leaves, bool &$div): int
    {
        if ($n instanceof Box_) {
            return $this->numFastBits($n->value, $lb, $leaves, $div);
        }
        if ($this->numLeaf($n)) {
            $leaves[] = $n;
            if (!($n instanceof IntConst)) {
                return $lb;
            }
            $v = $n->value === \PHP_INT_MIN ? \PHP_INT_MAX : \abs($n->value);
            $b = 0;
            while ($v > 0) {
                $b++;
                $v >>= 1;
            }
            return $b;
        }
        $isDiv = $n instanceof Div || $n instanceof Call && $n->function === '__mc_int_div' && \count($n->args) === 2;
        if ($isDiv || $n instanceof Add || $n instanceof Sub || $n instanceof Mul) {
            $t = $n->type;
            if (!$t->isNumUnion() && $t->kind !== Type::KIND_INT) {
                return -1;
            }
            $l = $n instanceof Call ? $n->args[0] : $n->left;
            $r = $n instanceof Call ? $n->args[1] : $n->right;
            $a = $this->numFastBits($l, $lb, $leaves, $div);
            $b = $a < 0 ? -1 : $this->numFastBits($r, $lb, $leaves, $div);
            if ($b < 0) {
                return -1;
            }
            if ($isDiv) {
                // an exact quotient is at most the dividend (the divisor is a non-zero int); an inexact one is php's float
                $div = true;
                return $a;
            }
            return $n instanceof Mul ? $a + $b : \max($a, $b) + 1;
        }
        if ($n instanceof Neg && ($n->type->isNumUnion() || $n->type->kind === Type::KIND_INT)) {
            return $this->numFastBits($n->operand, $lb, $leaves, $div);
        }
        return -1;
    }

    /**
     * An int|float tree with a division whose only consumer reads it as a double (`$f += $i / ($i % 7 + 1)`), computed
     * in doubles: when every int php sees on the way stays below 2^53 (one range test of the leaves at run time), each
     * int is exact as a double, an exact quotient is exactly `fdiv`'s and an inexact one is php's own `fdiv`, so the
     * double equals php's value converted (a -0.0 only where php has an int 0: normalized by `+ 0.0` at the root when
     * one can arise). Out of range, the exact arms from the same leaf values. The double in an fvreg in the open
     * current block, or -1 when `$n` is not such a tree.
     */
    private function numFast(Node $n): int
    {
        $lb = 52;
        $leaves = [];
        $div = false;
        for (; $lb >= 20; $lb--) {
            $leaves = [];
            $div = false;
            $bits = $this->numFastBits($n, $lb, $leaves, $div);
            if ($bits < 0 || !$div) {
                return -1;
            }
            if ($bits <= 53) {
                break;
            }
        }
        if ($lb < 20) {
            return -1;
        }
        /** @var array<int, int> $vals */
        $vals = [];
        /** @var array<string, int> $byLocal a local read twice: one value, one range test */
        $byLocal = [];
        $acc = -1;
        foreach ($leaves as $x) {
            $id = \spl_object_id($x);
            if ($x instanceof LoadLocal && isset($byLocal[$x->name])) {
                $vals[$id] = $byLocal[$x->name];
                continue;
            }
            $v = $this->expr($x);
            $vals[$id] = $v;
            if ($x instanceof LoadLocal) {
                $byLocal[$x->name] = $v;
            }
            if (!($x instanceof IntConst)) {
                $t = $this->alu('add', $v, $this->kInt(1 << $lb));
                $acc = $acc < 0 ? $t : $this->alu('orr', $acc, $t);
            }
        }
        $d = $this->f->newFvreg();
        $join = $this->f->newBlock();
        $slow = $this->f->newBlock();
        if ($acc >= 0) {
            $fast = $this->f->newBlock();
            $this->emit(new LirOp('cbr', -1, [$this->aluK('lsri', $acc, $lb + 1)], 0, true, '', 'ne', $slow->id, $fast->id));
            $this->start($fast);
        }
        $neg = false;
        $this->emit(new LirOp('mov', $d, [$this->numFastOp($n, $vals, $neg)]));
        if ($neg) {
            $this->emit(new LirOp('fadd', $d, [$d, $this->fconst(0.0)]));
        }
        $this->br($join);
        $this->start($slow);
        if ($acc >= 0) {
            $saved = $this->numPre;
            $this->numPre = $vals;
            $this->emit(new LirOp('mov', $d, [$this->numFloat($this->numArms($n))]));
            $this->numPre = $saved;
            $this->br($join);
        } else {
            $this->emit(new LirOp('trap'));
        }
        $this->start($join);
        return $d;
    }

    /**
     * {@see numFast}'s double of `$n` from the leaf values `$vals`; `$neg`: the double may be -0.0 where php has 0.
     * @param array<int, int> $vals
     */
    private function numFastOp(Node $n, array $vals, bool &$neg): int
    {
        if ($n instanceof Box_) {
            return $this->numFastOp($n->value, $vals, $neg);
        }
        if ($n instanceof IntConst) {
            $neg = false;
            return $this->fconst((float)$n->value);
        }
        $id = \spl_object_id($n);
        if (isset($vals[$id])) {
            $neg = false;
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('i2f', $d, [$vals[$id]]));
            return $d;
        }
        if ($n instanceof Neg) {
            $x = $this->numFastOp($n->operand, $vals, $neg);
            $d = $this->f->newFvreg();
            $this->emit(new LirOp('fneg', $d, [$x]));
            $neg = true;
            return $d;
        }
        $isCall = $n instanceof Call;
        $l = $isCall ? $n->args[0] : $n->left;
        $r = $isCall ? $n->args[1] : $n->right;
        $ln = false;
        $rn = false;
        $a = $this->numFastOp($l, $vals, $ln);
        $b = $this->numFastOp($r, $vals, $rn);
        $ru = $r instanceof Box_ ? $r->value : $r;
        $rPos = $ru instanceof IntConst && $ru->value > 0;
        $d = $this->f->newFvreg();
        if ($n instanceof Add || $n instanceof Sub) {
            $this->emit(new LirOp($n instanceof Add ? 'fadd' : 'fsub', $d, [$a, $b]));
            // -0.0 from `+` only of two -0.0, from `-` only of -0.0 - +0.0
            $neg = $n instanceof Add ? $ln && $rn : $ln;
            return $d;
        }
        if ($n instanceof Mul) {
            $this->emit(new LirOp('fmul', $d, [$a, $b]));
            $lu = $l instanceof Box_ ? $l->value : $l;
            $neg = $rPos ? $ln : ($lu instanceof IntConst && $lu->value > 0 ? $rn : true);
            return $d;
        }
        if (!$rPos) {
            // php's DivisionByZeroError for an int 0 (an exact double 0, either sign here)
            $bits = $this->f->newVreg();
            $this->emit(new LirOp('fbits', $bits, [$b]));
            $this->raiseIf('eq', $this->aluK('lsli', $bits, 1), 0, true, 'DivisionByZeroError', 'Division by zero');
        }
        $c = $rPos ? $ru->value : 0;
        if ($c > 0 && ($c & ($c - 1)) === 0) {
            // a power of two: the reciprocal is exact
            $this->emit(new LirOp('fmul', $d, [$a, $this->fconst(1.0 / $c)]));
        } else {
            $this->emit(new LirOp('fdiv', $d, [$a, $b], 1));
        }
        $neg = !$rPos || $ln;
        return $d;
    }
}
