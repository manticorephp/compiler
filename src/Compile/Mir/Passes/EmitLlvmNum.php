<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Add;
use Compile\Mir\Box_;
use Compile\Mir\Call;
use Compile\Mir\Cmp;
use Compile\Mir\Div;
use Compile\Mir\IntConst;
use Compile\Mir\Mul;
use Compile\Mir\Neg;
use Compile\Mir\Node;
use Compile\Mir\StoreLocal;
use Compile\Mir\LoadLocal;
use Compile\Mir\Sub;
use Compile\Mir\Type;

/**
 * An `int|float` value unboxed (docs/design/numeric-union.md): a pair of SSA values, the 64-bit payload (the int, or
 * the double's bits) in `lastValue` and the subtype bit (i1, true = float) in {@see $numBit}. Arithmetic splits on the
 * bit into an int arm (checked op; an overflow re-enters the float arm) and a float arm and joins with two phis;
 * LLVM's jump threading versions the paths where a producer's bit is a phi of constants. A cell is built only where
 * the value leaves for a cell slot ({@see emitNumBox}).
 */
trait EmitLlvmNum
{
    /** The subtype bit of the last {@see emitNum}: an i1 register, `false` (int) or `true` (float). */
    private string $numBit = 'false';

    /** `$n` is an `int|float` cell node the pair path computes without a cell. */
    private static function numNode(Node $n): bool
    {
        $t = $n->type;
        if (!$t->isNumUnion()) { return false; }
        if ($n instanceof Add || $n instanceof Sub || $n instanceof Mul || $n instanceof Div) {
            return $n->left->type->isNumPure() && $n->right->type->isNumPure();
        }
        if ($n instanceof Neg) { return $n->operand->type->isNumPure(); }
        return $n instanceof Call && ($n->function === '__mc_int_div' && \count($n->args) === 2
            || $n->function === 'abs' && \count($n->args) === 1 && $n->args[0]->type->isNumUnion());
    }

    /** An operand of a float op that is an `int|float` cell: read as a pair and converted, never through a cell helper. */
    private static function numFloatOperand(Node $n): bool
    {
        return $n->type->isNumUnion();
    }

    /** Emit `$n` (an int / float / int|float node) as a pair: payload in lastValue (i64), subtype in {@see $numBit}. */
    private function emitNum(Node $n): string
    {
        if ($n instanceof Box_) { return $this->emitNum($n->value); }
        if ($n instanceof LoadLocal && $this->isNumLocal($n->name)) { return $this->numLoadLocal($n->name); }
        $k = $n->type->kind;
        if ($k === Type::KIND_INT && ($n instanceof Add || $n instanceof Sub || $n instanceof Mul)
            && $n->left->type->isNumPure() && $n->right->type->isNumPure()) {
            // php promotes an int overflow to a float; a pair consumer can say so
            return $this->numArith($n->left, $n->right, $n instanceof Add ? 'add' : ($n instanceof Sub ? 'sub' : 'mul'));
        }
        if ($k === Type::KIND_INT) {
            $out = $this->emitNode($n) . $this->coerceTo('i64');
            $this->numBit = 'false';
            return $out;
        }
        if ($k === Type::KIND_FLOAT) {
            $out = $this->emitNode($n) . $this->coerceTo('double');
            $b = $this->ssa->allocReg();
            $out .= '  ' . $b . ' = bitcast double ' . $this->lastValue . " to i64\n";
            $this->lastValue = $b;
            $this->lastValueType = 'i64';
            $this->numBit = 'true';
            return $out;
        }
        if (self::numNode($n)) {
            if ($n instanceof Add) { return $this->numArith($n->left, $n->right, 'add'); }
            if ($n instanceof Sub) { return $this->numArith($n->left, $n->right, 'sub'); }
            if ($n instanceof Mul) { return $this->numArith($n->left, $n->right, 'mul'); }
            if ($n instanceof Div) { return $this->numDiv($n->left, $n->right); }
            if ($n instanceof Neg) { return $this->numArith($n->operand, new IntConst(-1, Type::int_()), 'mul'); }
            if ($n instanceof Call && $n->function === 'abs') { return $this->numAbs($n->args[0]); }
            if ($n instanceof Call) { return $this->numDiv($n->args[0], $n->args[1]); }
        }
        return $this->numUnbox($n);
    }

    /** An `int|float` cell produced elsewhere (a load, a call): split it by its tag, then release a fresh temp. */
    private function numUnbox(Node $n): string
    {
        $this->rt->needsTagged = true;
        $out = $this->emitNode($n) . $this->coerceToI64();
        $c = $this->lastValue;
        $isF = $this->ssa->allocReg();
        $out .= '  ' . $isF . ' = icmp ule i64 ' . $c . ', ' . (string)\Compile\MemoryAbi::CELL_TAGGED_MIN . "\n";
        $fL = $this->ssa->allocLabel('num.uf');
        $iL = $this->ssa->allocLabel('num.ui');
        $eL = $this->ssa->allocLabel('num.ue');
        $out .= '  br i1 ' . $isF . ', label %' . $fL . ', label %' . $iL . "\n";
        $out .= $fL . ":\n";
        $fd = $this->ssa->allocReg();
        $out .= \Compile\Mir\RuntimeLibrary::denormDecodeIr($fd, $c, \substr($fd, 1) . 'd');
        $out .= '  br label %' . $eL . "\n";
        $out .= $iL . ":\n";
        $iv = $this->ssa->allocReg();
        $out .= '  ' . $iv . ' = call i64 @__manticore_unbox_int(i64 ' . $c . ")\n";
        $out .= '  br label %' . $eL . "\n";
        $out .= $eL . ":\n";
        $p = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = phi i64 [ ' . $fd . ', %' . $fL . ' ], [ ' . $iv . ', %' . $iL . " ]\n";
        $out .= $this->dropOperandCell($n, $c);
        $this->lastValue = $p;
        $this->lastValueType = 'i64';
        $this->numBit = $isF;
        return $out;
    }

    /** The double of pair (`$p`, `$b`): the bits as is, or the int converted. */
    private function numToDouble(string $p, string $b): string
    {
        $fb = $this->ssa->allocReg();
        $fi = $this->ssa->allocReg();
        $out = '  ' . $fb . ' = bitcast i64 ' . $p . " to double\n";
        if ($b === 'true') { $this->lastValue = $fb; $this->lastValueType = 'double'; return $out; }
        $out .= '  ' . $fi . ' = sitofp i64 ' . $p . " to double\n";
        if ($b === 'false') { $this->lastValue = $fi; $this->lastValueType = 'double'; return $out; }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $b . ', double ' . $fb . ', double ' . $fi . "\n";
        $this->lastValue = $r;
        $this->lastValueType = 'double';
        return $out;
    }

    /** `$n` for a float consumer: a pair converted once (an int arm `sitofp`, a float arm its bits). */
    private function emitNumDouble(Node $n): string
    {
        $out = $this->emitNum($n);
        return $out . $this->numToDouble($this->lastValue, $this->numBit);
    }

    /** `$n` as a cell: the pair boxed by its subtype (an int past 48 bits into a counted BIGINT). */
    private function emitNumBox(Node $n): string
    {
        return $this->numBoxLast($this->emitNum($n));
    }

    /** Box the pair `$out` left in lastValue / {@see $numBit}. */
    private function numBoxLast(string $out): string
    {
        $this->rt->needsTagged = true;
        $p = $this->lastValue;
        $b = $this->numBit;
        $reg = $this->ssa->allocReg();
        if ($b === 'false') {
            $out .= '  ' . $reg . ' = call i64 @__manticore_box_int(i64 ' . $p . ")\n";
        } elseif ($b === 'true') {
            $d = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = bitcast i64 ' . $p . " to double\n";
            $out .= '  ' . $reg . ' = call i64 @__manticore_box_float(double ' . $d . ")\n";
        } else {
            $fL = $this->ssa->allocLabel('num.bf');
            $iL = $this->ssa->allocLabel('num.bi');
            $eL = $this->ssa->allocLabel('num.be');
            $out .= '  br i1 ' . $b . ', label %' . $fL . ', label %' . $iL . "\n";
            $out .= $fL . ":\n";
            $d = $this->ssa->allocReg();
            $bf = $this->ssa->allocReg();
            $out .= '  ' . $d . ' = bitcast i64 ' . $p . " to double\n";
            $out .= '  ' . $bf . ' = call i64 @__manticore_box_float(double ' . $d . ")\n";
            $out .= '  br label %' . $eL . "\n";
            $out .= $iL . ":\n";
            $bi = $this->ssa->allocReg();
            $out .= '  ' . $bi . ' = call i64 @__manticore_box_int(i64 ' . $p . ")\n";
            $out .= '  br label %' . $eL . "\n";
            $out .= $eL . ":\n";
            $out .= '  ' . $reg . ' = phi i64 [ ' . $bf . ', %' . $fL . ' ], [ ' . $bi . ', %' . $iL . " ]\n";
        }
        $this->markCellBoxed($reg);
        return $this->finishI64($out, $reg);
    }

    /**
     * `l op r` (`add` / `sub` / `mul`) over two pairs. Both ints: the checked int op, an overflow falls into the float
     * arm (php's promotion); otherwise each side converted to double and the float op.
     */
    private function numArith(Node $l, Node $r, string $op): string
    {
        $out = $this->emitNum($l);
        $lp = $this->lastValue; $lb = $this->numBit;
        $out .= $this->emitNum($r);
        $rp = $this->lastValue; $rb = $this->numBit;
        $fL = $this->ssa->allocLabel('num.f');
        $eL = $this->ssa->allocLabel('num.e');
        $iRes = '';
        $iL = '';
        if ($lb === 'true' || $rb === 'true') {
            $out .= '  br label %' . $fL . "\n";
        } else {
            $iL = $this->ssa->allocLabel('num.i');
            $okL = $this->ssa->allocLabel('num.iok');
            $any = $this->numOr($out, $lb, $rb);
            $out .= $any === 'false' ? '  br label %' . $iL . "\n" : '  br i1 ' . $any . ', label %' . $fL . ', label %' . $iL . "\n";
            $out .= $iL . ":\n";
            $intr = $op === 'add' ? 'sadd' : ($op === 'sub' ? 'ssub' : 'smul');
            $this->libcExtra["llvm." . $intr . ".with.overflow.i64"] = "declare {i64, i1} @llvm." . $intr . ".with.overflow.i64(i64, i64)";
            $pair = $this->ssa->allocReg();
            $ov = $this->ssa->allocReg();
            $iRes = $this->ssa->allocReg();
            $out .= '  ' . $pair . ' = call { i64, i1 } @llvm.' . $intr . '.with.overflow.i64(i64 ' . $lp . ', i64 ' . $rp . ")\n";
            $out .= '  ' . $iRes . ' = extractvalue { i64, i1 } ' . $pair . ", 0\n";
            $out .= '  ' . $ov . ' = extractvalue { i64, i1 } ' . $pair . ", 1\n";
            $out .= '  br i1 ' . $ov . ', label %' . $fL . ', label %' . $okL . "\n";
            $out .= $okL . ":\n";
            $out .= '  br label %' . $eL . "\n";
            $iL = $okL;
        }
        $out .= $fL . ":\n";
        $out .= $this->numToDouble($lp, $lb);
        $lf = $this->lastValue;
        $out .= $this->numToDouble($rp, $rb);
        $rf = $this->lastValue;
        $fr = $this->ssa->allocReg();
        $fbits = $this->ssa->allocReg();
        $out .= '  ' . $fr . ' = f' . $op . ' double ' . $lf . ', ' . $rf . "\n";
        $out .= '  ' . $fbits . ' = bitcast double ' . $fr . " to i64\n";
        $out .= '  br label %' . $eL . "\n";
        return $out . $this->numJoin($eL, $iL, $iRes, $fL, $fbits);
    }

    /**
     * `l / r` over two pairs: a zero divisor throws DivisionByZeroError; two ints answer the exact quotient as an int
     * (b == -1 negates; PHP_INT_MIN / -1 and an inexact quotient fall into the float arm), anything else `fdiv`.
     */
    private function numDiv(Node $l, Node $r): string
    {
        $out = $this->emitNum($l);
        $lp = $this->lastValue; $lb = $this->numBit;
        $out .= $this->emitNum($r);
        $rp = $this->lastValue; $rb = $this->numBit;
        if (!$this->isNonZeroConst(self::numUnder($r))) {
            $zi = $this->ssa->allocReg();
            $out .= '  ' . $zi . ' = icmp eq i64 ' . $rp . ", 0\n";
            $z = $zi;
            if ($rb !== 'false') {
                // a float zero is +0.0 or -0.0: every bit but the sign clear
                $za = $this->ssa->allocReg();
                $zf = $this->ssa->allocReg();
                $out .= '  ' . $za . ' = shl i64 ' . $rp . ", 1\n";
                $out .= '  ' . $zf . ' = icmp eq i64 ' . $za . ", 0\n";
                if ($rb === 'true') {
                    $z = $zf;
                } else {
                    $z = $this->ssa->allocReg();
                    $out .= '  ' . $z . ' = select i1 ' . $rb . ', i1 ' . $zf . ', i1 ' . $zi . "\n";
                }
            }
            $out .= $this->emitThrowIf($z, 'DivisionByZeroError', 'Division by zero');
        }
        $fL = $this->ssa->allocLabel('num.f');
        $eL = $this->ssa->allocLabel('num.e');
        $iRes = '';
        $iL = '';
        if ($lb === 'true' || $rb === 'true') {
            $out .= '  br label %' . $fL . "\n";
        } else {
            $iL = $this->ssa->allocLabel('num.i');
            $negL = $this->ssa->allocLabel('num.neg');
            $divL = $this->ssa->allocLabel('num.div');
            $okL = $this->ssa->allocLabel('num.iok');
            $any = $this->numOr($out, $lb, $rb);
            $out .= $any === 'false' ? '  br label %' . $iL . "\n" : '  br i1 ' . $any . ', label %' . $fL . ', label %' . $iL . "\n";
            $out .= $iL . ":\n";
            $m1 = $this->ssa->allocReg();
            $out .= '  ' . $m1 . ' = icmp eq i64 ' . $rp . ", -1\n";
            $out .= '  br i1 ' . $m1 . ', label %' . $negL . ', label %' . $divL . "\n";
            $out .= $negL . ":\n";
            $mn = $this->ssa->allocReg();
            $ng = $this->ssa->allocReg();
            $out .= '  ' . $mn . ' = icmp eq i64 ' . $lp . ", -9223372036854775808\n";
            $out .= '  ' . $ng . ' = sub i64 0, ' . $lp . "\n";
            $out .= '  br i1 ' . $mn . ', label %' . $fL . ', label %' . $okL . "\n";
            $out .= $divL . ":\n";
            $q = $this->ssa->allocReg();
            $pr = $this->ssa->allocReg();
            $ex = $this->ssa->allocReg();
            $out .= '  ' . $q . ' = sdiv i64 ' . $lp . ', ' . $rp . "\n";
            $out .= '  ' . $pr . ' = mul i64 ' . $q . ', ' . $rp . "\n";
            $out .= '  ' . $ex . ' = icmp eq i64 ' . $pr . ', ' . $lp . "\n";
            $out .= '  br i1 ' . $ex . ', label %' . $okL . ', label %' . $fL . "\n";
            $out .= $okL . ":\n";
            $iRes = $this->ssa->allocReg();
            $out .= '  ' . $iRes . ' = phi i64 [ ' . $ng . ', %' . $negL . ' ], [ ' . $q . ', %' . $divL . " ]\n";
            $out .= '  br label %' . $eL . "\n";
            $iL = $okL;
        }
        $out .= $fL . ":\n";
        $out .= $this->numToDouble($lp, $lb);
        $lf = $this->lastValue;
        $out .= $this->numToDouble($rp, $rb);
        $rf = $this->lastValue;
        $fr = $this->ssa->allocReg();
        $fbits = $this->ssa->allocReg();
        $out .= '  ' . $fr . ' = fdiv double ' . $lf . ', ' . $rf . "\n";
        $out .= '  ' . $fbits . ' = bitcast double ' . $fr . " to i64\n";
        $out .= '  br label %' . $eL . "\n";
        return $out . $this->numJoin($eL, $iL, $iRes, $fL, $fbits);
    }

    /** The typed value under a materialized box. */
    private static function numUnder(Node $n): Node
    {
        return $n instanceof Box_ ? self::numUnder($n->value) : $n;
    }

    /** `lb | rb` folded over the constant bits; appends to `$out`. */
    private function numOr(string &$out, string $lb, string $rb): string
    {
        if ($lb === 'false') { return $rb; }
        if ($rb === 'false') { return $lb; }
        $r = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = or i1 ' . $lb . ', ' . $rb . "\n";
        return $r;
    }

    /** The join block of an int arm (`$iL` → `$iRes`, absent when `$iL` is '') and a float arm (`$fL` → `$fbits`). */
    private function numJoin(string $eL, string $iL, string $iRes, string $fL, string $fbits): string
    {
        $out = $eL . ":\n";
        if ($iL === '') {
            $this->lastValue = $fbits;
            $this->lastValueType = 'i64';
            $this->numBit = 'true';
            return $out;
        }
        $p = $this->ssa->allocReg();
        $b = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = phi i64 [ ' . $iRes . ', %' . $iL . ' ], [ ' . $fbits . ', %' . $fL . " ]\n";
        $out .= '  ' . $b . ' = phi i1 [ false, %' . $iL . ' ], [ true, %' . $fL . " ]\n";
        $this->lastValue = $p;
        $this->lastValueType = 'i64';
        $this->numBit = $b;
        return $out;
    }

    /** A compare of two int / float / int|float operands, at least one `int|float` (`<=>` is not one). */
    private static function numCmpNode(Cmp $c): bool
    {
        return isset(self::NUM_CMP_INT[$c->op]) && $c->left->type->isNumPure() && $c->right->type->isNumPure()
            && ($c->left->type->isNumUnion() || $c->right->type->isNumUnion());
    }

    private const NUM_CMP_INT = ['<' => 'slt', '<=' => 'sle', '>' => 'sgt', '>=' => 'sge', '==' => 'eq', '!=' => 'ne', '<>' => 'ne', '===' => 'eq', '!==' => 'ne'];
    /** Ordered (false on NaN) but `!=`. */
    private const NUM_CMP_FLOAT = ['<' => 'olt', '<=' => 'ole', '>' => 'ogt', '>=' => 'oge', '==' => 'oeq', '!=' => 'une', '<>' => 'une', '===' => 'oeq', '!==' => 'une'];

    /**
     * `l op r` over two pairs: two ints compare as ints, anything else as doubles (php 8 compares an int with a float
     * as doubles). `===` also wants the same subtype. The i64 0 / 1 in lastValue.
     */
    private function numCmp(Cmp $c): string
    {
        $out = $this->emitNum($c->left);
        $lp = $this->lastValue; $lb = $this->numBit;
        $out .= $this->emitNum($c->right);
        $rp = $this->lastValue; $rb = $this->numBit;
        $op = $c->op;
        $strict = $op === '===' || $op === '!==';
        $any = $this->numOr($out, $lb, $rb);
        $iv = $this->ssa->allocReg();
        $out .= '  ' . $iv . ' = icmp ' . self::NUM_CMP_INT[$op] . ' i64 ' . $lp . ', ' . $rp . "\n";
        $res = $iv;
        if ($any !== 'false') {
            $out .= $this->numToDouble($lp, $lb);
            $lf = $this->lastValue;
            $out .= $this->numToDouble($rp, $rb);
            $rf = $this->lastValue;
            $fv = $this->ssa->allocReg();
            $out .= '  ' . $fv . ' = fcmp ' . self::NUM_CMP_FLOAT[$op] . ' double ' . $lf . ', ' . $rf . "\n";
            $res = $fv;
            if ($any !== 'true') {
                $res = $this->ssa->allocReg();
                $out .= '  ' . $res . ' = select i1 ' . $any . ', i1 ' . $fv . ', i1 ' . $iv . "\n";
            }
            if ($strict && $lb !== $rb) {
                // an int and a float are never identical
                $same = $this->ssa->allocReg();
                $out .= '  ' . $same . ' = icmp eq i1 ' . $lb . ', ' . $rb . "\n";
                $r2 = $this->ssa->allocReg();
                $out .= $op === '==='
                    ? '  ' . $r2 . ' = and i1 ' . $same . ', ' . $res . "\n"
                    : '  ' . $r2 . ' = select i1 ' . $same . ', i1 ' . $res . ", i1 true\n";
                $res = $r2;
            }
        }
        $z = $this->ssa->allocReg();
        $out .= '  ' . $z . ' = zext i1 ' . $res . " to i64\n";
        $this->lastValue = $z;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** `$name` is an unboxed `int|float` local of the function being emitted ({@see \Compile\Mir\NumLocals}). */
    private function isNumLocal(string $name): bool
    {
        $l = $this->locals;
        return isset($l->numLocals[$name]) && !isset($l->refLocals[$name]) && !isset($l->globalBacked[$name])
            && !isset($l->byRefCaptured[$name]) && !isset($l->captureRefs[$name]) && !isset($l->aliasBoxNames[$name]);
    }

    /**
     * The [payload, bit] allocas of num local `$name`, made on first use (HoistAllocas moves them to the entry).
     * @return string[]
     */
    private function numLocalSlots(string $name, string &$out): array
    {
        if (!isset($this->locals->numSlots[$name])) {
            $p = $this->ssa->allocReg();
            $b = $this->ssa->allocReg();
            $out .= '  ' . $p . " = alloca i64\n  " . $b . " = alloca i1\n";
            $this->locals->numSlots[$name] = [$p, $b];
        }
        return $this->locals->numSlots[$name];
    }

    /** `$x = v` into a num local: the pair stored in its two slots; lastValue the payload. */
    private function numStoreLocal(StoreLocal $n): string
    {
        $out = '';
        [$ps, $bs] = $this->numLocalSlots($n->name, $out);
        $out .= $this->emitNum($n->value);
        $p = $this->lastValue;
        $out .= '  store i64 ' . $p . ', ptr ' . $ps . "\n";
        $out .= '  store i1 ' . $this->numBit . ', ptr ' . $bs . "\n";
        $this->lastValue = $p;
        $this->lastValueType = 'i64';
        return $out;
    }

    /** A num local's pair, loaded from its slots. */
    private function numLoadLocal(string $name): string
    {
        $out = '';
        [$ps, $bs] = $this->numLocalSlots($name, $out);
        $p = $this->ssa->allocReg();
        $b = $this->ssa->allocReg();
        $out .= '  ' . $p . ' = load i64, ptr ' . $ps . "\n";
        $out .= '  ' . $b . ' = load i1, ptr ' . $bs . "\n";
        $this->lastValue = $p;
        $this->lastValueType = 'i64';
        $this->numBit = $b;
        return $out;
    }

    /** `abs(x)` of a pair, branch-free: the float's sign bit cleared, the int negated when negative; abs(PHP_INT_MIN) is the float 2^63. */
    private function numAbs(Node $x): string
    {
        $out = $this->emitNum($x);
        $p = $this->lastValue;
        $b = $this->numBit;
        $fa = $this->ssa->allocReg();
        $out .= '  ' . $fa . ' = and i64 ' . $p . ", 9223372036854775807\n";
        if ($b === 'true') {
            $this->lastValue = $fa;
            return $out;
        }
        $neg = $this->ssa->allocReg();
        $lt = $this->ssa->allocReg();
        $ia = $this->ssa->allocReg();
        $mn = $this->ssa->allocReg();
        $iv = $this->ssa->allocReg();
        $out .= '  ' . $neg . ' = sub i64 0, ' . $p . "\n";
        $out .= '  ' . $lt . ' = icmp slt i64 ' . $p . ", 0\n";
        $out .= '  ' . $ia . ' = select i1 ' . $lt . ', i64 ' . $neg . ', i64 ' . $p . "\n";
        $out .= '  ' . $mn . ' = icmp eq i64 ' . $p . ", -9223372036854775808\n";
        // 2^63 as a double: 0x43E0000000000000
        $out .= '  ' . $iv . ' = select i1 ' . $mn . ', i64 4890909195324358656, i64 ' . $ia . "\n";
        if ($b === 'false') {
            $this->lastValue = $iv;
            $this->numBit = $mn;
            return $out;
        }
        $r = $this->ssa->allocReg();
        $bit = $this->ssa->allocReg();
        $out .= '  ' . $r . ' = select i1 ' . $b . ', i64 ' . $fa . ', i64 ' . $iv . "\n";
        $out .= '  ' . $bit . ' = or i1 ' . $b . ', ' . $mn . "\n";
        $this->lastValue = $r;
        $this->numBit = $bit;
        return $out;
    }
}
