<?php

namespace Compile\Native;

use Compile\MemoryAbi;

/**
 * Cell helpers for {@see Runtime} (docs/design/native/cells.md §3.2), generated as LIR on demand.
 * A cell is one NaN-boxed word; every bit pattern comes from {@see MemoryAbi}. Operand descriptor
 * `mode = op | (ka << 4) | (kb << 8)`: op 0 add, 1 sub, 2 mul (a cell back, +1), 3 div (raw double
 * bits back), 4 mod (raw int back); kind 0 cell, 1 raw int, 2 raw float bits, 3 raw bool, 4 borrowed
 * string pointer. A typed operand is never boxed to feed a helper. Readers decode tags 1–8 only
 * (a REF never reaches a consumer, cells.md §2.6 R4); the rc walks dispatch on the tag.
 */
final class CellRuntime
{
    public const BOX_BIG = '__nrt_box_big';
    public const BOX_F = '__nrt_box_f';
    public const ARITH = '__nrt_arith';
    /** `ARITH` for int|float operands only (numeric atoms say so): no string / null / bool arms, never raises. */
    public const ARITH_N = '__nrt_arith_n';
    public const STR_NUM = '__nrt_str_num';
    public const ECHO = '__nrt_cell_echo';
    public const STR = '__nrt_cell_str';
    public const RETAIN = '__nrt_cell_retain';
    public const DROP = '__nrt_cell_drop';
    public const TO_INT = '__nrt_cell_int';
    public const TO_FLOAT = '__nrt_cell_float';
    public const TRUTHY = '__nrt_cell_truthy';
    public const EQ = '__nrt_cell_eq';
    public const SAME = '__nrt_cell_same';
    public const CMP = '__nrt_cell_cmp';
    /** `(c, site, suffix) → value`: php's coercive typed-boundary conversion; the TypeError reads `<site>, <type><suffix>`. */
    public const ARG_INT = '__nrt_cell_arg_int';
    public const ARG_FLOAT = '__nrt_cell_arg_float';
    public const ARG_BOOL = '__nrt_cell_arg_bool';
    public const ARG_STR = '__nrt_cell_arg_str';
    public const TYPENAME = '__nrt_cell_typename';
    /** `(c, site, suffix)`: raise the boundary TypeError for `c` (an array / object slot it does not fit). */
    public const ARG_FAIL = '__nrt_cell_arg_fail';
    /** `(c, k)`: php's value name in an Error (`zend_zval_value_name`): `true` / `false` for a bool, else the type name. */
    public const VALNAME = '__nrt_cell_valname';
    public const ARR_STR = '__nrt_arr_to_str';
    /** php's Error for a compare that meets an object it is already comparing (a cycle) */
    public const NEST_ERR = '__nrt_nest_err';
    /** `(c, dec)` → the cell stepped by php's `++` / `--` (a fresh +1). */
    public const INCDEC = '__nrt_cell_incdec';
    /**
     * `(c, key, mode)` → the element `key` of the array in cell `c`, as a BORROWED cell, or {@see MISSING}.
     * mode: key class (0 int, 1 string, 2 cell) | 32 for a destructuring element (a base that is no array answers the null cell) | 16 for a probe (`??` / isset: never raises). A string base with
     * an int key answers its one-byte string; any other non-array raises TypeError (a probe answers MISSING).
     */
    public const ELEM = '__nrt_cell_elem';
    /** `(c)` → the raw array pointer of the array in cell `c`, unique and cell-hinted, ready for an element write; 0 for null / false / an empty array. */
    public const SEP = '__nrt_cell_sep';
    /** No cell has this word: the answer of {@see ELEM} for an absent key. */
    public const MISSING = -1;
    /** bss value slot of `STR_NUM` (int value or float bits). ponytail: one slot, single thread; a 2-word return when LIR has one. */
    public const NUM = 'nrt_num';
    /** bss slot beside {@see NUM}: 1 / -1 when `STR_NUM` read an integer above / below int64, else 0. */
    public const NUM_SIDE = 'nrt_num_side';
    /** Lowered by {@see Lower}: class id → immortal class-name string (object type names in messages). */
    public const CNAME = 'nrt_cname';
    /** Lowered by {@see Lower}: object → its `__toString()` string (+1), 0 when the class has none or it threw (x28 set). */
    public const TOSTR = 'nrt_tostr';
    /** Lowered by {@see Lower}: `(a, b, mode)` two distinct objects: property-wise `==` (0/1, mode 0) or `<=>` (-1 / 0 / 1, 2 uncomparable; mode 2). */
    public const OCMP = 'nrt_ocmp';

    public const K_CELL = 0;
    public const K_INT = 1;
    public const K_FLOAT = 2;
    public const K_BOOL = 3;
    public const K_STR = 4;
    public const OP_ADD = 0;
    public const OP_SUB = 1;
    public const OP_MUL = 2;
    public const OP_DIV = 3;
    public const OP_MOD = 4;

    private const HDR = MemoryAbi::STRING_HEADER_SIZE;
    private const PM = MemoryAbi::CELL_PAYLOAD_MASK;
    private const NAN = 9221120237041090560;
    /** decode result kinds beyond 1 int / 2 float */
    private const BAD = 16;
    private const LEADING = 17;

    /** The cell word of a float constant (the raw bits, except the canonical NaN and the risky denormals). */
    public static function floatWord(float $v): int
    {
        if (\is_nan($v)) {
            return self::NAN;
        }
        $x = \__float_bits($v);
        if (($x >> 48) === 0 && $x > MemoryAbi::FLOAT_DENORM_MIN_BITS) {
            return $x | MemoryAbi::FLOAT_DENORM_TAG;
        }
        return $x;
    }

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return \in_array($name, [self::BOX_BIG, self::BOX_F, self::ARITH, self::ARITH_N, self::STR_NUM, self::ECHO,
            self::STR, self::RETAIN, self::DROP, self::TO_INT, self::TO_FLOAT, self::TRUTHY, self::EQ, self::SAME,
            self::CMP, self::ARG_INT, self::ARG_FLOAT, self::ARG_BOOL, self::ARG_STR, self::ARG_FAIL, self::VALNAME, self::TYPENAME, self::ARR_STR, self::NEST_ERR, self::INCDEC, self::ELEM, self::SEP], true);
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::BOX_BIG) {
            $v = $b->param();
            $p = $b->call('malloc', [$b->k(MemoryAbi::BIGINT_BOX_SIZE)]);
            $b->st($b->k(1), $p, 0);
            $b->st($v, $p, MemoryAbi::BIGINT_BOX_VALUE_OFFSET);
            $b->ret(self::tagged($b, $b->addi($p, MemoryAbi::BIGINT_BOX_VALUE_OFFSET), MemoryAbi::CELL_TAG_BIGINT));
        } elseif ($name === self::BOX_F) {
            $this->retBoxF($b, $b->fparam());
        } elseif ($name === self::ARITH || $name === self::ARITH_N) {
            $this->arith($b, $name === self::ARITH_N);
        } elseif ($name === self::STR_NUM) {
            $this->strNum($b);
        } elseif ($name === self::ECHO || $name === self::STR) {
            $this->show($b, $name === self::ECHO);
        } elseif ($name === self::RETAIN || $name === self::DROP) {
            $this->rc($b, $name === self::RETAIN);
        } elseif ($name === self::TO_INT || $name === self::TO_FLOAT) {
            $this->cast($b, $name === self::TO_FLOAT);
        } elseif ($name === self::TRUTHY) {
            $this->truthy($b);
        } elseif ($name === self::EQ || $name === self::SAME || $name === self::CMP) {
            $this->compare($b, $name);
        } elseif ($name === self::INCDEC) {
            $this->incdec($b);
        } elseif ($name === self::ELEM) {
            $this->elem($b);
        } elseif ($name === self::SEP) {
            $this->sep($b);
        } elseif ($name === self::TYPENAME) {
            $this->typeName($b);
        } elseif ($name === self::VALNAME) {
            $c = $b->param();
            $k = $b->param();
            $isB = $b->block();
            $notB = $b->block();
            $b->cbr('eq', self::tag($b, $c), MemoryAbi::CELL_TAG_BOOL, true, $isB, $notB);
            $b->at($isB);
            $isT = $b->block();
            $isF = $b->block();
            $b->cbr('ne', $b->op('and', $c, $b->k(1)), 0, true, $isT, $isF);
            $b->at($isT);
            $b->ret($this->lit($b, 'true'));
            $b->at($isF);
            $b->ret($this->lit($b, 'false'));
            $b->at($notB);
            $b->ret($b->call(self::TYPENAME, [$c, $k]));
        } elseif ($name === self::ARG_FAIL) {
            $c = $b->param();
            $site = $b->param();
            $suffix = $b->param();
            $tn = $b->call(self::VALNAME, [$c, $b->k(self::K_CELL)]);
            $this->raiseSiteType($b, $site, $tn, $suffix);
        } elseif ($name === self::NEST_ERR) {
            $this->raise($b, 'Error', $this->lit($b, 'Nesting level too deep - recursive dependency?'), false);
        } elseif ($name === self::ARR_STR) {
            $b->param();
            $this->raise($b, 'TypeError', $this->lit($b, 'Array to string conversion'), false);
        } else {
            $this->boundary($b, $name);
        }
    }

    // ── idioms ────────────────────────────────────────────────────────

    private static function un(LirBuilder $b, string $op, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$a], $k));
        return $d;
    }

    private static function sext48(LirBuilder $b, int $v): int
    {
        return self::un($b, 'asri', self::un($b, 'lsli', $v, 16), 16);
    }

    private static function payload(LirBuilder $b, int $c): int
    {
        return $b->op('and', $c, $b->k(self::PM));
    }

    private static function tagged(LirBuilder $b, int $p, int $tag): int
    {
        return $b->op('orr', self::payload($b, $p), $b->k(MemoryAbi::cellHeader($tag)));
    }

    /** Tag nibble of a word known to be tagged (`> CELL_TAGGED_MIN`). */
    private static function tag(LirBuilder $b, int $c): int
    {
        return $b->op('and', self::un($b, 'lsri', $c, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::CELL_TAG_MASK));
    }

    /**
     * `t == tags[i]` → `blocks[i]`, chained; the builder goes on in the fall-through block.
     * @param int[] $tags
     * @param LirBlock[] $blocks
     */
    private static function dispatch(LirBuilder $b, int $t, array $tags, array $blocks): void
    {
        foreach ($tags as $i => $tt) {
            $n = $b->block();
            $b->cbr('eq', $t, $tt, true, $blocks[$i], $n);
            $b->at($n);
        }
    }

    /** Branch on "tagged" (`c >u CELL_TAGGED_MIN`); a raw double otherwise. */
    private static function isTagged(LirBuilder $b, int $c, LirBlock $yes, LirBlock $no): void
    {
        $b->cbr('hi', $c, $b->k(MemoryAbi::CELL_TAGGED_MIN), false, $yes, $no);
    }

    /** The double bits of a raw-double word: a boxed risky denormal decodes to its low 48 bits. */
    public static function floatBits(LirBuilder $b, int $w): int
    {
        $x = $b->f->newVreg();
        $b->mov($x, $w);
        $chk = $b->block();
        $den = $b->block();
        $done = $b->block();
        $b->cbr('eq', self::un($b, 'lsri', $w, 48), $b->k(MemoryAbi::FLOAT_DENORM_TAG >> 48), false, $chk, $done);
        $b->at($chk);
        $lo = self::payload($b, $w);
        $b->cbr('hi', $lo, $b->k(MemoryAbi::FLOAT_DENORM_MIN_BITS), false, $den, $done);
        $b->at($den);
        $b->mov($x, $lo);
        $b->at($done);
        return $x;
    }

    private static function bitsF(LirBuilder $b, int $bits): int
    {
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $d, [$bits]));
        return $d;
    }

    private static function fBits(LirBuilder $b, int $d): int
    {
        $x = $b->f->newVreg();
        $b->emit(new LirOp('fbits', $x, [$d]));
        return $x;
    }

    private static function i2f(LirBuilder $b, int $v): int
    {
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('i2f', $d, [$v]));
        return $d;
    }

    /** An immortal literal's data pointer. */
    private function lit(LirBuilder $b, string $s): int
    {
        $sym = 'nrt_cl_' . \bin2hex($s);
        $this->rt->data[$sym] = Runtime::literal($s);
        return $b->adr($sym, self::HDR);
    }

    /** `return box(int r)`: inline 48-bit form, else a counted BIGINT box. */
    private static function retBoxInt(LirBuilder $b, int $r): void
    {
        $big = $b->block();
        $fit = $b->block();
        $b->cbr('ne', self::sext48($b, $r), $r, false, $big, $fit);
        $b->at($fit);
        $b->ret(self::tagged($b, $r, MemoryAbi::CELL_TAG_INT));
        $b->at($big);
        $b->ret($b->call(self::BOX_BIG, [$r]));
    }

    /** `return box(float d)`: canonical NaN, risky denormal bits tagged (EmitLlvm's float box). */
    private static function retBoxF(LirBuilder $b, int $d): void
    {
        $x = self::fBits($b, $d);
        $nan = $b->block();
        $num = $b->block();
        $small = $b->block();
        $den = $b->block();
        $out = $b->block();
        $b->cbr('vs', $d, $d, false, $nan, $num);
        $b->at($nan);
        $b->ret($b->k(self::NAN));
        $b->at($num);
        $b->cbr('eq', self::un($b, 'lsri', $x, 48), 0, true, $small, $out);
        $b->at($small);
        $b->cbr('hi', $x, $b->k(MemoryAbi::FLOAT_DENORM_MIN_BITS), false, $den, $out);
        $b->at($den);
        $b->ret($b->op('orr', $x, $b->k(MemoryAbi::FLOAT_DENORM_TAG)));
        $b->at($out);
        $b->ret($x);
    }

    /**
     * `raise new $class(msg)` from inside a helper (cells.md §3.5): the exception goes into x28 and the
     * helper returns 0 through its propagate exit. `$fresh`: release `msg` after the constructor took it.
     */
    private function raise(LirBuilder $b, string $class, int $msg, bool $fresh): void
    {
        $sym = $this->rt->raiseSyms[$class] ?? '';
        if ($sym === '') {
            $b->trap();
            return;
        }
        $this->rt->raisedClasses[$class] = true;
        $e = $b->call($sym, [$msg]);
        if ($fresh) {
            $b->call(Runtime::RELEASE, [$msg], false);
        }
        $b->setexc($e);
        $b->ret($b->k(0));
    }

    /**
     * Cell `c` as an array key (php's key casts): `isStr` 1 with the string pointer in `val`, else 0 with
     * the int — INT / BIGINT as is, bool 0 / 1, a float truncated, null the empty string. An array or object
     * key is a php TypeError the front end reports; here it traps.
     */
    public static function keyOf(LirBuilder $b, Runtime $rt, int $c, int $isStr, int $val): void
    {
        $done = $b->block();
        $b->mov($isStr, $b->k(0));
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($raw);
        $b->emit(new LirOp('f2i', $val, [self::bitsF($b, self::floatBits($b, $c))]));
        $b->br($done);
        $b->at($tg);
        $t = self::tag($b, $c);
        $isI = $b->block();
        $isBig = $b->block();
        $isB = $b->block();
        $isN = $b->block();
        $isS = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_BIGINT,
            MemoryAbi::CELL_TAG_BOOL, MemoryAbi::CELL_TAG_NULL], [$isI, $isS, $isBig, $isB, $isN]);
        $b->trap();
        $b->at($isI);
        $b->mov($val, self::sext48($b, $c));
        $b->br($done);
        $b->at($isS);
        $b->mov($isStr, $b->k(1));
        $b->mov($val, self::payload($b, $c));
        $b->br($done);
        $b->at($isBig);
        $b->mov($val, $b->ld(self::payload($b, $c), 0));
        $b->br($done);
        $b->at($isB);
        $b->mov($val, $b->op('and', $c, $b->k(1)));
        $b->br($done);
        $b->at($isN);
        $rt->data['nrt_cl_'] = Runtime::literal('');
        $b->mov($isStr, $b->k(1));
        $b->mov($val, $b->adr('nrt_cl_', self::HDR));
        $b->at($done);
    }

    // ── decoding ──────────────────────────────────────────────────────

    /**
     * Operand `w` of kind `k` (a vreg) as a number for arithmetic: `kind` = 1 int / 2 float bits in
     * `val`, BAD (array, object, non-numeric string), LEADING (a leading-numeric string, its prefix in
     * `val`). `$lean`: int|float only, anything else traps.
     */
    private function decode(LirBuilder $b, int $w, int $k, int $kind, int $val, bool $lean): void
    {
        $done = $b->block();
        $b->mov($val, $w);
        $b->mov($kind, $b->k(1));
        $notI = $b->block();
        $b->cbr('eq', $k, self::K_INT, true, $done, $notI);
        $b->at($notI);
        $notF = $b->block();
        $isF = $b->block();
        $b->cbr('eq', $k, self::K_FLOAT, true, $isF, $notF);
        $b->at($isF);
        $b->mov($kind, $b->k(2));
        $b->br($done);
        $b->at($notF);
        if (!$lean) {
            $notB = $b->block();
            $b->cbr('eq', $k, self::K_BOOL, true, $done, $notB);
            $b->at($notB);
            $notS = $b->block();
            $isS = $b->block();
            $b->cbr('eq', $k, self::K_STR, true, $isS, $notS);
            $b->at($isS);
            $this->decodeStr($b, $w, $kind, $val, $done);
            $b->at($notS);
        }
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $w, $tg, $raw);
        $b->at($raw);
        $b->mov($val, self::floatBits($b, $w));
        $b->mov($kind, $b->k(2));
        $b->br($done);
        $b->at($tg);
        $t = self::tag($b, $w);
        $tInt = $b->block();
        $n1 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_INT, true, $tInt, $n1);
        $b->at($tInt);
        $b->mov($val, self::sext48($b, $w));
        $b->br($done);
        $b->at($n1);
        $tBig = $b->block();
        $n2 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BIGINT, true, $tBig, $n2);
        $b->at($tBig);
        $b->mov($val, $b->ld(self::payload($b, $w), 0));
        $b->br($done);
        $b->at($n2);
        if ($lean) {
            $b->trap();
            $b->at($done);
            return;
        }
        $tBool = $b->block();
        $n3 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BOOL, true, $tBool, $n3);
        $b->at($tBool);
        $b->mov($val, $b->op('and', $w, $b->k(1)));
        $b->br($done);
        $b->at($n3);
        $tNull = $b->block();
        $n4 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_NULL, true, $tNull, $n4);
        $b->at($tNull);
        $b->mov($val, $b->k(0));
        $b->br($done);
        $b->at($n4);
        $tStr = $b->block();
        $bad = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_PTR, true, $tStr, $bad);
        $b->at($tStr);
        $this->decodeStr($b, self::payload($b, $w), $kind, $val, $done);
        $b->at($bad);
        $b->mov($kind, $b->k(self::BAD));
        $b->br($done);
        $b->at($done);
    }

    private function decodeStr(LirBuilder $b, int $s, int $kind, int $val, LirBlock $done): void
    {
        $this->rt->bss[self::NUM] = 8;
        $r = $b->call(self::STR_NUM, [$s]);
        $num = $b->block();
        $bad = $b->block();
        $b->cbr('eq', $r, 0, true, $bad, $num);
        $b->at($bad);
        $b->mov($kind, $b->k(self::BAD));
        $b->br($done);
        $b->at($num);
        $b->mov($val, $b->ld($b->adr(self::NUM), 0));
        $b->mov($kind, $b->op('and', $r, $b->k(3)));
        $lead = $b->block();
        $b->cbr('ne', $b->op('and', $r, $b->k(4)), 0, true, $lead, $done);
        $b->at($lead);
        $b->mov($kind, $b->k(self::LEADING));
        $b->br($done);
    }

    /**
     * php's numeric-string reading (`_is_numeric_string_ex`): leading whitespace, sign, digits,
     * fraction, exponent, trailing whitespace. 0 non-numeric, 1 int, 2 float (+4 when garbage follows the
     * number: leading-numeric); the value goes to {@see NUM}, the side of an integer past int64 to
     * {@see NUM_SIDE} (php stops at 20 digits, so there a fraction or exponent changes nothing). Integer-only text that leaves int64 and every
     * fraction / exponent read through libc `strtod` over the validated prefix (hex, inf, nan never reach it).
     */
    private function strNum(LirBuilder $b): void
    {
        $this->rt->bss[self::NUM] = 8;
        $this->rt->bss[self::NUM_SIDE] = 8;
        $s = $b->param();
        $end = $b->op('add', $s, $b->ld($s, MemoryAbi::STRING_LEN_OFFSET));
        $p = $b->f->newVreg();
        $b->mov($p, $s);
        $ws = $b->block();
        $wsTest = $b->block();
        $wsGo = $b->block();
        $signed = $b->block();
        $b->at($ws);
        $b->cbr('hs', $p, $end, false, $signed, $wsTest);
        $b->at($wsTest);
        $this->isSpace($b, $b->ldb($p), $wsGo, $signed);
        $b->at($wsGo);
        $b->addi($p, 1, $p);
        $b->br($ws);
        $b->at($signed);
        $start = $b->f->newVreg();
        $b->mov($start, $p);
        $neg = $b->k(0);
        $sgn = $b->block();
        $sgnMinus = $b->block();
        $sgnPlus = $b->block();
        $digits = $b->block();
        $b->cbr('hs', $p, $end, false, $digits, $sgn);
        $b->at($sgn);
        $c0 = $b->ldb($p);
        $b->cbr('eq', $c0, \ord('-'), true, $sgnMinus, $sgnPlus);
        $b->at($sgnMinus);
        $b->mov($neg, $b->k(1));
        $b->addi($p, 1, $p);
        $b->br($digits);
        $b->at($sgnPlus);
        $plus = $b->block();
        $b->cbr('eq', $c0, \ord('+'), true, $plus, $digits);
        $b->at($plus);
        $b->addi($p, 1, $p);
        $b->at($digits);
        // acc accumulates NEGATIVELY so PHP_INT_MIN parses; ovf once it leaves int64.
        $acc = $b->k(0);
        $nd = $b->k(0);
        $sig = $b->k(0);
        $ovf = $b->k(0);
        $dl = $b->block();
        $dTest = $b->block();
        $dGo = $b->block();
        $dAcc = $b->block();
        $dOvf = $b->block();
        $dNext = $b->block();
        $intDone = $b->block();
        $b->at($dl);
        $b->cbr('hs', $p, $end, false, $intDone, $dTest);
        $b->at($dTest);
        $dg = $b->addi($b->ldb($p), -\ord('0'));
        $b->cbr('hi', $dg, 9, true, $intDone, $dGo);
        $b->at($dGo);
        $b->addi($nd, 1, $nd);
        $b->cbr('ne', $ovf, 0, true, $dNext, $dAcc);
        $b->at($dAcc);
        $ok1 = $b->block();
        $b->cbr('lt', $acc, $b->k(-922337203685477580), false, $dOvf, $ok1);
        $b->at($ok1);
        $m = $b->op('mul', $acc, $b->k(10));
        $ok2 = $b->block();
        $b->cbr('lt', $m, $b->op('add', $b->k(\PHP_INT_MIN), $dg), false, $dOvf, $ok2);
        $b->at($ok2);
        $b->op('sub', $m, $dg, $acc);
        $b->br($dNext);
        $b->at($dOvf);
        $b->mov($ovf, $b->k(1));
        $b->at($dNext);
        // leading zeros do not count towards php's 20 digits
        $dSig = $b->block();
        $dStep = $b->block();
        $b->cbr('eq', $b->op('orr', $acc, $ovf), 0, true, $dStep, $dSig);
        $b->at($dSig);
        $b->addi($sig, 1, $sig);
        $b->at($dStep);
        $b->addi($p, 1, $p);
        $b->br($dl);
        $b->at($intDone);
        // 2^63 fits an int only as PHP_INT_MIN with nothing behind it: php reads "-9223372036854775808 " as a float
        $edge = $b->block();
        $edgeNeg = $b->block();
        $edgeOvf = $b->block();
        $counted = $b->block();
        $b->cbr('eq', $acc, $b->k(\PHP_INT_MIN), false, $edge, $counted);
        $b->at($edge);
        $b->cbr('ne', $neg, 0, true, $edgeNeg, $edgeOvf);
        $b->at($edgeNeg);
        $b->cbr('hs', $p, $end, false, $counted, $edgeOvf);
        $b->at($edgeOvf);
        $b->mov($ovf, $b->k(1));
        $b->at($counted);
        $isf = $b->k(0);
        $nf = $b->k(0);
        $frac = $b->block();
        $fl = $b->block();
        $fTest = $b->block();
        $fGo = $b->block();
        $expo = $b->block();
        $noDot = $b->block();
        $b->cbr('hs', $p, $end, false, $expo, $noDot);
        $b->at($noDot);
        $b->cbr('eq', $b->ldb($p), \ord('.'), true, $frac, $expo);
        $b->at($frac);
        $b->addi($p, 1, $p);
        $b->mov($isf, $b->k(1));
        $b->at($fl);
        $b->cbr('hs', $p, $end, false, $expo, $fTest);
        $b->at($fTest);
        $b->cbr('hi', $b->addi($b->ldb($p), -\ord('0')), 9, true, $expo, $fGo);
        $b->at($fGo);
        $b->addi($nf, 1, $nf);
        $b->addi($p, 1, $p);
        $b->br($fl);
        $b->at($expo);
        $none = $b->block();
        $some = $b->block();
        $b->cbr('eq', $b->op('add', $nd, $nf), 0, true, $none, $some);
        $b->at($none);
        $b->ret($b->k(0));
        $b->at($some);
        $eChk = $b->block();
        $eIs = $b->block();
        $tail = $b->block();
        $b->cbr('hs', $p, $end, false, $tail, $eChk);
        $b->at($eChk);
        $ec = $b->op('orr', $b->ldb($p), $b->k(32));
        $b->cbr('eq', $ec, \ord('e'), true, $eIs, $tail);
        $b->at($eIs);
        $q = $b->addi($p, 1);
        $eSgn = $b->block();
        $eSgnChk = $b->block();
        $eDig = $b->block();
        $eDigChk = $b->block();
        $eTake = $b->block();
        $b->cbr('hs', $q, $end, false, $tail, $eSgnChk);
        $b->at($eSgnChk);
        $qc = $b->ldb($q);
        $isMinus = $b->block();
        $b->cbr('eq', $qc, \ord('-'), true, $eSgn, $isMinus);
        $b->at($isMinus);
        $b->cbr('eq', $qc, \ord('+'), true, $eSgn, $eDig);
        $b->at($eSgn);
        $b->addi($q, 1, $q);
        $b->at($eDig);
        $b->cbr('hs', $q, $end, false, $tail, $eDigChk);
        $b->at($eDigChk);
        $b->cbr('hi', $b->addi($b->ldb($q), -\ord('0')), 9, true, $tail, $eTake);
        $b->at($eTake);
        $b->mov($isf, $b->k(1));
        $b->mov($p, $q);
        $el = $b->block();
        $elTest = $b->block();
        $elGo = $b->block();
        $b->at($el);
        $b->cbr('hs', $p, $end, false, $tail, $elTest);
        $b->at($elTest);
        $b->cbr('hi', $b->addi($b->ldb($p), -\ord('0')), 9, true, $tail, $elGo);
        $b->at($elGo);
        $b->addi($p, 1, $p);
        $b->br($el);
        $b->at($tail);
        $lead = $b->k(0);
        $tl = $b->block();
        $tlTest = $b->block();
        $tlGo = $b->block();
        $tlEnd = $b->block();
        $tlGarbage = $b->block();
        $b->at($tl);
        $b->cbr('hs', $p, $end, false, $tlEnd, $tlTest);
        $b->at($tlTest);
        $this->isSpace($b, $b->ldb($p), $tlGo, $tlGarbage);
        $b->at($tlGo);
        $b->addi($p, 1, $p);
        $b->br($tl);
        $b->at($tlGarbage);
        $b->mov($lead, $b->k(4));
        $b->at($tlEnd);
        $side = $b->k(0);
        $past = $b->block();
        $pastF = $b->block();
        $pastSet = $b->block();
        $sided = $b->block();
        $b->cbr('eq', $ovf, 0, true, $sided, $past);
        $b->at($past);
        $b->cbr('eq', $isf, 0, true, $pastSet, $pastF);
        $b->at($pastF);
        $b->cbr('lt', $sig, 20, true, $sided, $pastSet);
        $b->at($pastSet);
        $b->op('sub', $b->op('sub', $b->k(1), $neg), $neg, $side);
        $b->at($sided);
        $b->st($side, $b->adr(self::NUM_SIDE), 0);
        $slot = $b->adr(self::NUM);
        $asF = $b->block();
        $asI = $b->block();
        $b->cbr('ne', $b->op('orr', $isf, $ovf), 0, true, $asF, $asI);
        $b->at($asI);
        $pos = $b->block();
        $store = $b->block();
        $b->cbr('ne', $neg, 0, true, $store, $pos);
        $b->at($pos);
        $b->emit(new LirOp('neg', $acc, [$acc]));
        $b->at($store);
        $b->st($acc, $slot, 0);
        $b->ret($b->op('orr', $lead, $b->k(1)));
        $b->at($asF);
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('call', $d, [$start, $b->k(0)], 0, false, 'strtod'));
        $b->st(self::fBits($b, $d), $slot, 0);
        $b->ret($b->op('orr', $lead, $b->k(2)));
    }


    private function isSpace(LirBuilder $b, int $c, LirBlock $yes, LirBlock $no): void
    {
        $n1 = $b->block();
        $b->cbr('eq', $c, 32, true, $yes, $n1);
        $b->at($n1);
        // \t \n \v \f \r = 9..13
        $b->cbr('ls', $b->addi($c, -9), 4, true, $yes, $no);
    }

    // ── arithmetic ────────────────────────────────────────────────────

    private function arith(LirBuilder $b, bool $lean): void
    {
        $a = $b->param();
        $bb = $b->param();
        $mode = $b->param();
        $op = $b->op('and', $mode, $b->k(15));
        $ka = $b->op('and', self::un($b, 'lsri', $mode, 4), $b->k(15));
        $kb = $b->op('and', self::un($b, 'lsri', $mode, 8), $b->k(15));
        $kA = $b->f->newVreg();
        $vA = $b->f->newVreg();
        $kB = $b->f->newVreg();
        $vB = $b->f->newVreg();
        $this->decode($b, $a, $ka, $kA, $vA, $lean);
        $this->decode($b, $bb, $kb, $kB, $vB, $lean);
        $err = $b->block();
        if (!$lean) {
            $okA = $b->block();
            $okB = $b->block();
            $b->cbr('ge', $kA, self::BAD, true, $err, $okA);
            $b->at($okA);
            $b->cbr('ge', $kB, self::BAD, true, $err, $okB);
            $b->at($okB);
        }
        $ints = $b->block();
        $floats = $b->block();
        $chkB = $b->block();
        $modB = $b->block();
        if (!$lean) {
            // `%` reads both operands as ints (a float truncates, php's zval_get_long).
            $notMod = $b->block();
            $b->cbr('eq', $op, self::OP_MOD, true, $modB, $notMod);
            $b->at($modB);
            /** @var int[] $kinds */
            $kinds = [$kA, $kB];
            /** @var int[] $vals */
            $vals = [$vA, $vB];
            foreach ($kinds as $ix => $kk) {
                $vv = $vals[$ix];
                $cv = $b->block();
                $nx = $b->block();
                $b->cbr('eq', $kk, 2, true, $cv, $nx);
                $b->at($cv);
                $iv = $b->f->newVreg();
                $b->emit(new LirOp('f2i', $iv, [self::bitsF($b, $vv)]));
                $b->mov($vv, $iv);
                $b->at($nx);
            }
            $zero = $b->block();
            $nz = $b->block();
            $b->cbr('eq', $vB, 0, true, $zero, $nz);
            $b->at($zero);
            $this->raise($b, 'DivisionByZeroError', $this->lit($b, 'Modulo by zero'), false);
            $b->at($nz);
            $m1 = $b->block();
            $go = $b->block();
            $b->cbr('eq', $vB, $b->k(-1), false, $m1, $go);
            $b->at($m1);
            $b->ret($b->k(0));
            $b->at($go);
            $r = $b->f->newVreg();
            $b->emit(new LirOp('mod', $r, [$vA, $vB], 1));
            $b->ret($r);
            $b->at($notMod);
        }
        $b->cbr('eq', $kA, 1, true, $chkB, $floats);
        $b->at($chkB);
        $b->cbr('eq', $kB, 1, true, $ints, $floats);
        $b->at($ints);
        $iadd = $b->block();
        $isub = $b->block();
        $imul = $b->block();
        $n0 = $b->block();
        $n1 = $b->block();
        $b->cbr('eq', $op, self::OP_ADD, true, $iadd, $n0);
        $b->at($n0);
        $b->cbr('eq', $op, self::OP_SUB, true, $isub, $n1);
        $b->at($n1);
        $b->cbr('eq', $op, self::OP_MUL, true, $imul, $floats);
        $b->at($iadd);
        $r = $b->op('add', $vA, $vB);
        $okAdd = $b->block();
        $b->cbr('lt', $b->op('and', $b->op('eor', $vA, $r), $b->op('eor', $vB, $r)), 0, true, $floats, $okAdd);
        $b->at($okAdd);
        self::retBoxInt($b, $r);
        $b->at($isub);
        $r = $b->op('sub', $vA, $vB);
        $okSub = $b->block();
        $b->cbr('lt', $b->op('and', $b->op('eor', $vA, $vB), $b->op('eor', $vA, $r)), 0, true, $floats, $okSub);
        $b->at($okSub);
        self::retBoxInt($b, $r);
        $b->at($imul);
        $lo = $b->op('mul', $vA, $vB);
        $hi = $b->op('smulh', $vA, $vB);
        $okMul = $b->block();
        $b->cbr('ne', $hi, self::un($b, 'asri', $lo, 63), false, $floats, $okMul);
        $b->at($okMul);
        self::retBoxInt($b, $lo);
        $b->at($floats);
        $fa = $this->toF($b, $kA, $vA);
        $fb = $this->toF($b, $kB, $vB);
        $fadd = $b->block();
        $fsub = $b->block();
        $fmul = $b->block();
        $fdiv = $b->block();
        $m0 = $b->block();
        $m1b = $b->block();
        $b->cbr('eq', $op, self::OP_ADD, true, $fadd, $m0);
        $b->at($m0);
        $b->cbr('eq', $op, self::OP_SUB, true, $fsub, $m1b);
        $b->at($m1b);
        $b->cbr('eq', $op, self::OP_MUL, true, $fmul, $fdiv);
        /** @var LirBlock[] $fblocks */
        $fblocks = [$fadd, $fsub, $fmul];
        foreach (['fadd', 'fsub', 'fmul'] as $ix => $fop) {
            $b->at($fblocks[$ix]);
            $d = $b->f->newFvreg();
            $b->emit(new LirOp($fop, $d, [$fa, $fb]));
            self::retBoxF($b, $d);
        }
        $b->at($fdiv);
        if ($lean) {
            $b->trap();
        } else {
            $dz = $b->block();
            $dok = $b->block();
            $b->cbr('eq', $fb, 0, true, $dz, $dok);
            $b->at($dz);
            $this->raise($b, 'DivisionByZeroError', $this->lit($b, 'Division by zero'), false);
            $b->at($dok);
            $d = $b->f->newFvreg();
            $b->emit(new LirOp('fdiv', $d, [$fa, $fb], 1));
            $b->ret(self::fBits($b, $d));
        }
        $b->at($err);
        if (!$lean) {
            // `array + array`: php's union (keys of the left win), a fresh array cell
            $chkU = $b->block();
            $chkU2 = $b->block();
            $union = $b->block();
            $notU = $b->block();
            $b->cbr('eq', $op, self::OP_ADD, true, $chkU, $notU);
            $b->at($chkU);
            $b->cbr('eq', self::un($b, 'asri', $a, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT), false, $chkU2, $notU);
            $b->at($chkU2);
            $b->cbr('eq', self::un($b, 'asri', $bb, MemoryAbi::CELL_TAG_SHIFT), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY) >> MemoryAbi::CELL_TAG_SHIFT), false, $union, $notU);
            $b->at($union);
            $this->arrayUnion($b, $a, $bb);
            $b->at($notU);
            $this->arithError($b, $a, $ka, $bb, $kb, $op, $kA, $kB);
        } else {
            $b->trap();
        }
    }

    /**
     * Return `$a + $bb` for two array cells: {@see ArrayRuntime::UNION} over buffers of one element hint, else over
     * cell-hinted copies of both ({@see ArrayRuntime::CELLIFY}); an empty side answers the other, retained
     * (an arena one copied).
     */
    private function arrayUnion(LirBuilder $b, int $a, int $bb): void
    {
        $l = self::payload($b, $a);
        $r = self::payload($b, $bb);
        $tag = $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_ARRAY));
        foreach ([[$l, $r], [$r, $l]] as [$x, $y]) {
            $empty = $b->block();
            $go = $b->block();
            $b->cbr('eq', $x, 0, true, $empty, $go);
            $b->at($empty);
            $chk = $b->block();
            $share = $b->block();
            $dup = $b->block();
            $b->cbr('eq', $y, 0, true, $share, $chk);
            $b->at($chk);
            // an arena literal (`$o + ['k' => $v]`) dies with its frame, and the result may be returned: copied
            $b->cbr('eq', $b->ld($y, MemoryAbi::RC_TAG_OFFSET), $b->k(MemoryAbi::ARRAY_TAG_ARENA), false, $dup, $share);
            $b->at($dup);
            $b->ret($b->op('orr', $b->call(ArrayRuntime::COPY, [$y]), $tag));
            $b->at($share);
            $b->call(ArrayRuntime::RETAIN, [$y], false);
            $b->ret($b->op('orr', $y, $tag));
            $b->at($go);
        }
        $same = $b->block();
        $mixed = $b->block();
        $hl = $b->op('and', $b->ld($l, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $hr = $b->op('and', $b->ld($r, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $b->cbr('eq', $hl, $hr, false, $same, $mixed);
        $b->at($same);
        $b->ret($b->op('orr', $b->call(ArrayRuntime::UNION, [$l, $r]), $tag));
        $b->at($mixed);
        $b->call(ArrayRuntime::RETAIN, [$l], false);
        $b->call(ArrayRuntime::RETAIN, [$r], false);
        $l2 = $b->call(ArrayRuntime::CELLIFY, [$l]);
        $r2 = $b->call(ArrayRuntime::CELLIFY, [$r]);
        $u = $b->call(ArrayRuntime::UNION, [$l2, $r2]);
        $b->call(ArrayRuntime::RELEASE, [$l2], false);
        $b->call(ArrayRuntime::RELEASE, [$r2], false);
        $b->ret($b->op('orr', $u, $tag));
    }

    private function toF(LirBuilder $b, int $kind, int $v): int
    {
        $d = $b->f->newFvreg();
        $isI = $b->block();
        $isF = $b->block();
        $done = $b->block();
        $b->cbr('eq', $kind, 1, true, $isI, $isF);
        $b->at($isI);
        $b->emit(new LirOp('i2f', $d, [$v]));
        $b->br($done);
        $b->at($isF);
        $b->emit(new LirOp('bitsf', $d, [$v]));
        $b->at($done);
        return $d;
    }

    /**
     * php 8's TypeError for an operand that is no number: `Unsupported operand types: L op R` (names from
     * the runtime tags), or — the superset rule for php's warning — `A non-numeric value encountered` when
     * every operand is a number or a leading-numeric string (cells.md lead decision 1).
     */
    private function arithError(LirBuilder $b, int $a, int $ka, int $bb, int $kb, int $op, int $kA, int $kB): void
    {
        $unsup = $b->block();
        $lead = $b->block();
        $chk = $b->block();
        $b->cbr('eq', $kA, self::BAD, true, $unsup, $chk);
        $b->at($chk);
        $b->cbr('eq', $kB, self::BAD, true, $unsup, $lead);
        $b->at($lead);
        $this->raise($b, 'TypeError', $this->lit($b, 'A non-numeric value encountered'), false);
        $b->at($unsup);
        $sym = $b->f->newVreg();
        $b->mov($sym, $this->lit($b, ' + '));
        foreach ([' - ', ' * ', ' / ', ' % '] as $ix => $txt) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $op, self::OP_SUB + $ix, true, $y, $n);
            $b->at($y);
            $b->mov($sym, $this->lit($b, $txt));
            $b->at($n);
        }
        $l = $b->call(self::TYPENAME, [$a, $ka]);
        $r = $b->call(self::TYPENAME, [$bb, $kb]);
        $m1 = $b->call(Runtime::CONCAT, [$this->lit($b, 'Unsupported operand types: '), $l]);
        $m2 = $b->call(Runtime::CONCAT, [$m1, $sym]);
        $b->call(Runtime::RELEASE, [$m1], false);
        $m3 = $b->call(Runtime::CONCAT, [$m2, $r]);
        $b->call(Runtime::RELEASE, [$m2], false);
        $this->raise($b, 'TypeError', $m3, true);
    }

    /** php's type name of operand `w` of kind `k` (an immortal string): int float string bool null array, or the class. */
    private function typeName(LirBuilder $b): void
    {
        $w = $b->param();
        $k = $b->param();
        /** @var int[] $kinds */
        $kinds = [self::K_INT, self::K_FLOAT, self::K_BOOL, self::K_STR];
        foreach (['int', 'float', 'bool', 'string'] as $ix => $txt) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $k, $kinds[$ix], true, $y, $n);
            $b->at($y);
            $b->ret($this->lit($b, $txt));
            $b->at($n);
        }
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $w, $tg, $raw);
        $b->at($raw);
        $b->ret($this->lit($b, 'float'));
        $b->at($tg);
        $t = self::tag($b, $w);
        /** @var int[] $tags */
        $tags = [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_BOOL, MemoryAbi::CELL_TAG_NULL,
            MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_ARRAY];
        foreach (['int', 'int', 'bool', 'null', 'string', 'array'] as $ix => $txt) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $t, $tags[$ix], true, $y, $n);
            $b->at($y);
            $b->ret($this->lit($b, $txt));
            $b->at($n);
        }
        $this->rt->needsCname = true;
        $o = self::payload($b, $w);
        $b->ret($b->call(self::CNAME, [$b->ld($b->ld($o, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET)]));
    }

    // ── element access through a cell ─────────────────────────────────

    /** Element word `$w` of an array with `$flags` as a cell: by its hint (an int past 48 bits boxes into a fresh BIGINT: ponytail, a read leaks that box). */
    public static function boxElem(LirBuilder $b, int $w, int $flags, int $nullStr): int
    {
        $out = $b->f->newVreg();
        $hint = $b->op('and', $flags, $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $done = $b->block();
        $cell = $b->block();
        $next = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cell, $next);
        $b->at($cell);
        $b->mov($out, $w);
        $b->br($done);
        $b->at($next);
        foreach ([MemoryAbi::ARRAY_ELEM_HINT_STR => MemoryAbi::CELL_TAG_PTR, MemoryAbi::ARRAY_ELEM_HINT_ARR => MemoryAbi::CELL_TAG_ARRAY,
            MemoryAbi::ARRAY_ELEM_HINT_OBJ => MemoryAbi::CELL_TAG_OBJ] as $h => $tag) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $hint, $h, true, $y, $n);
            $b->at($y);
            if ($tag === MemoryAbi::CELL_TAG_OBJ || $tag === MemoryAbi::CELL_TAG_PTR) {
                // a null element of an object array (a `?string` one: the null pointer) is the null cell
                $b->mov($out, $b->k(MemoryAbi::CELL_NULL));
                $set = $b->block();
                $b->cbr('eq', $w, 0, true, $done, $set);
                $b->at($set);
                if ($tag === MemoryAbi::CELL_TAG_PTR) {
                    // (the readable null string, Runtime::NULL_STR, is null too)
                    $set2 = $b->block();
                    $b->cbr('eq', $w, $nullStr, false, $done, $set2);
                    $b->at($set2);
                }
            }
            $b->mov($out, self::tagged($b, $w, $tag));
            $b->br($done);
            $b->at($n);
        }
        $yb = $b->block();
        $nb = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_BOOL, true, $yb, $nb);
        $b->at($yb);
        $b->mov($out, $b->op('orr', $b->op('and', $w, $b->k(1)), $b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_BOOL))));
        $b->br($done);
        $b->at($nb);
        $yf = $b->block();
        $nf = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_FLOAT, true, $yf, $nf);
        $b->at($yf);
        $b->mov($out, $b->call(self::BOX_F, [self::bitsF($b, $w)]));
        $b->br($done);
        $b->at($nf);
        $yi = $b->block();
        $ni = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_INT, true, $yi, $ni);
        $b->at($yi);
        $fit = $b->block();
        $big = $b->block();
        $b->cbr('ne', self::sext48($b, $w), $w, false, $big, $fit);
        $b->at($fit);
        $b->mov($out, self::tagged($b, $w, MemoryAbi::CELL_TAG_INT));
        $b->br($done);
        $b->at($big);
        $b->mov($out, $b->call(self::BOX_BIG, [$w]));
        $b->br($done);
        $b->at($ni);
        // an element hint with no cell form: trap, never a wrong answer
        $b->trap();
        $b->at($done);
        return $out;
    }

    private function elem(LirBuilder $b): void
    {
        $c = $b->param();
        $key = $b->param();
        $mode = $b->param();
        $kc = $b->op('and', $mode, $b->k(3));
        $probe = $b->op('and', self::un($b, 'lsri', $mode, 4), $b->k(1));
        $tg = $b->block();
        $notArr = $b->block();
        self::isTagged($b, $c, $tg, $notArr);
        $b->at($tg);
        $t = self::tag($b, $c);
        $arr = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_ARRAY, true, $arr, $notArr);
        $b->at($arr);
        $a = self::payload($b, $c);
        $p = $b->f->newVreg();
        $ki = $b->block();
        $k1 = $b->block();
        $ks = $b->block();
        $kcell = $b->block();
        $got = $b->block();
        $b->cbr('eq', $kc, 0, true, $ki, $k1);
        $b->at($ki);
        $b->mov($p, $b->call(ArrayRuntime::LOOKUP, [$a, $key]));
        $b->br($got);
        $b->at($k1);
        $b->cbr('eq', $kc, 1, true, $ks, $kcell);
        $b->at($ks);
        $b->mov($p, $b->call(ArrayRuntime::LOOKUP_S, [$a, $key]));
        $b->br($got);
        $b->at($kcell);
        $b->mov($p, $b->call(ArrayRuntime::LOOKUP_C, [$a, $key]));
        $b->at($got);
        $hit = $b->block();
        $miss = $b->block();
        $b->cbr('ne', $p, 0, true, $hit, $miss);
        $b->at($miss);
        $b->ret($b->k(self::MISSING));
        $b->at($hit);
        $ew = $b->ld($p, 0);
        if (Program::$refCells) {
            $ref = $b->block();
            $plain = $b->block();
            $cell = $b->block();
            $b->cbr('eq', $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK)), MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $cell, $plain);
            $b->at($cell);
            RefRuntime::isRef($b, $ew, $ref, $plain);
            $b->at($ref);
            $b->ret(RefRuntime::load($b, RefRuntime::boxOf($b, $ew)));
            $b->at($plain);
        }
        $this->rt->data[Runtime::NULL_STR] = Runtime::literal('');
        $b->ret(self::boxElem($b, $ew, $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->adr(Runtime::NULL_STR, MemoryAbi::STRING_HEADER_SIZE)));
        // not an array: a string base with an int key reads its byte; a probe answers MISSING; the rest is php's warning as a TypeError
        $b->at($notArr);
        $tg2 = $b->block();
        $bad = $b->block();
        self::isTagged($b, $c, $tg2, $bad);
        $b->at($tg2);
        $isS = $b->block();
        $b->cbr('eq', self::tag($b, $c), MemoryAbi::CELL_TAG_PTR, true, $isS, $bad);
        $b->at($isS);
        $intKey = $b->block();
        $cellKey = $b->block();
        $notI = $b->block();
        $b->cbr('eq', $kc, 0, true, $intKey, $notI);
        $b->at($notI);
        $b->cbr('eq', $kc, 2, true, $cellKey, $bad);
        $b->at($intKey);
        $i = $b->f->newVreg();
        $b->mov($i, $key);
        $haveI = $b->block();
        $b->br($haveI);
        $b->at($cellKey);
        $ks = $b->f->newVreg();
        $kv = $b->f->newVreg();
        self::keyOf($b, $this->rt, $key, $ks, $kv);
        $cellInt = $b->block();
        $b->cbr('ne', $ks, 0, true, $bad, $cellInt);
        $b->at($cellInt);
        $b->mov($i, $kv);
        $b->br($haveI);
        $b->at($haveI);
        $sp = self::payload($b, $c);
        $len = $b->ld($sp, MemoryAbi::STRING_LEN_OFFSET);
        $neg = $b->block();
        $chk = $b->block();
        $b->cbr('lt', $i, 0, true, $neg, $chk);
        $b->at($neg);
        $b->op('add', $i, $len, $i);
        $b->at($chk);
        $inb = $b->block();
        $oob = $b->block();
        $b->cbr('lo', $i, $len, false, $inb, $oob);
        $b->at($oob);
        $b->ret($b->k(self::MISSING));
        $b->at($inb);
        $lit = Runtime::literal('a');
        $blob = '';
        for ($ch = 0; $ch < 256; $ch++) {
            $blob .= Runtime::literal(\chr($ch));
        }
        $this->rt->data['nrt_chars'] = $blob;
        $byte = $b->ldb($b->op('add', $sp, $i));
        $ptr = $b->op('add', $b->adr('nrt_chars', self::HDR), $b->op('mul', $byte, $b->k(\strlen($lit))));
        $b->ret(self::tagged($b, $ptr, MemoryAbi::CELL_TAG_PTR));
        $b->at($bad);
        $pr = $b->block();
        $np = $b->block();
        $b->cbr('ne', $probe, 0, true, $pr, $np);
        $b->at($pr);
        $b->ret($b->k(self::MISSING));
        $b->at($np);
        $dz = $b->block();
        $rz = $b->block();
        $b->cbr('ne', $b->op('and', $mode, $b->k(32)), 0, true, $dz, $rz);
        $b->at($dz);
        $b->ret($b->k(MemoryAbi::CELL_NULL));
        $b->at($rz);
        $tn = $b->call(self::TYPENAME, [$c, $b->k(self::K_CELL)]);
        $m = $b->call(Runtime::CONCAT, [$this->lit($b, 'Trying to access array offset on value of type '), $tn]);
        $this->raise($b, 'TypeError', $m, true);
    }

    /** See {@see SEP}: separate (copy when shared) or cellify (a typed array is re-boxed to cell elements) the array a write goes to. */
    private function sep(LirBuilder $b): void
    {
        $c = $b->param();
        $tg = $b->block();
        $scalar = $b->block();
        self::isTagged($b, $c, $tg, $scalar);
        $b->at($tg);
        $t = self::tag($b, $c);
        $arr = $b->block();
        $n1 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_ARRAY, true, $arr, $n1);
        $b->at($arr);
        $a = self::payload($b, $c);
        $empty = $b->block();
        $some = $b->block();
        $b->cbr('eq', $a, 0, true, $empty, $some);
        $b->at($empty);
        $b->ret($b->k(0));
        $b->at($some);
        $hint = $b->op('and', $b->ld($a, MemoryAbi::ARRAY_FLAGS_OFFSET), $b->k(MemoryAbi::ARRAY_ELEM_HINT_MASK));
        $typed = $b->block();
        $plain = $b->block();
        $isCell = $b->block();
        $b->cbr('eq', $hint, MemoryAbi::ARRAY_ELEM_HINT_CELL, true, $plain, $isCell);
        $b->at($isCell);
        $b->cbr('eq', $hint, 0, true, $plain, $typed);
        $b->at($typed);
        $b->ret($b->call(ArrayRuntime::CELLIFY, [$a]));
        $b->at($plain);
        $b->ret($b->call(ArrayRuntime::COW, [$a]));
        $b->at($n1);
        $isNull = $b->block();
        $n2 = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_NULL, true, $isNull, $n2);
        $b->at($isNull);
        $b->ret($b->k(0));
        $b->at($n2);
        $isB = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_BOOL, true, $isB, $scalar);
        $b->at($isB);
        $truth = $b->block();
        $fls = $b->block();
        $b->cbr('ne', $b->op('and', $c, $b->k(1)), 0, true, $scalar, $fls);
        $b->at($fls);
        $b->ret($b->k(0));
        $b->at($scalar);
        $this->raise($b, 'Error', $this->lit($b, 'Cannot use a scalar value as an array'), false);
    }

    // ── ++ / -- ───────────────────────────────────────────────────────

    /**
     * `(c, dec)` → the cell `c` stepped by php's `++` (`dec` 0) / `--` (1), a fresh +1: int / BIGINT with
     * overflow into a float, float ±1.0, null (`++` 1, `--` stays null), bool unchanged, a numeric string
     * as its number, any other string alphanumerically incremented (`--` leaves it; "" `--` is -1, `++` is
     * "1"); an array / object is php's TypeError `Cannot increment|decrement <type>`.
     */
    private function incdec(LirBuilder $b): void
    {
        $c = $b->param();
        $dec = $b->param();
        $delta = $b->op('sub', $b->k(1), $b->op('add', $dec, $dec));
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($raw);
        $b->ret($this->boxStepF($b, self::bitsF($b, self::floatBits($b, $c)), $delta));
        $b->at($tg);
        $t = self::tag($b, $c);
        $p = self::payload($b, $c);
        $isI = $b->block();
        $isBig = $b->block();
        $isNull = $b->block();
        $isStr = $b->block();
        $isBool = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_NULL,
            MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_BOOL], [$isI, $isBig, $isNull, $isStr, $isBool]);
        $this->incdecError($b, $c, $dec);
        $b->at($isI);
        $b->ret($this->boxStepI($b, self::sext48($b, $c), $delta));
        $b->at($isBig);
        $b->ret($this->boxStepI($b, $b->ld($p, 0), $delta));
        $b->at($isBool);
        $b->ret($c);
        $b->at($isNull);
        $nd = $b->block();
        $ni = $b->block();
        $b->cbr('ne', $dec, 0, true, $nd, $ni);
        $b->at($nd);
        $b->ret($c);
        $b->at($ni);
        $b->ret($b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) | 1));
        $b->at($isStr);
        $this->rt->bss[self::NUM] = 8;
        $r = $b->call(self::STR_NUM, [$p]);
        $kind = $b->op('and', $r, $b->k(3));
        $nonNum = $b->block();
        $num = $b->block();
        $b->cbr('ne', $b->op('and', $r, $b->k(4)), 0, true, $nonNum, $num);
        $b->at($num);
        $isInt = $b->block();
        $isFl = $b->block();
        $isNum = $b->block();
        $b->cbr('eq', $r, 0, true, $nonNum, $isNum);
        $b->at($isNum);
        $b->cbr('eq', $kind, 1, true, $isInt, $isFl);
        $b->at($isInt);
        $b->ret($this->boxStepI($b, $b->ld($b->adr(self::NUM), 0), $delta));
        $b->at($isFl);
        $b->ret($this->boxStepF($b, $b->ld($b->adr(self::NUM), 0), $delta));
        $b->at($nonNum);
        // not a number: `--` leaves the string ("" is -1), `++` increments it alphanumerically
        $inc = $b->block();
        $decB = $b->block();
        $b->cbr('eq', $dec, 0, true, $inc, $decB);
        $b->at($decB);
        $empty = $b->block();
        $keep = $b->block();
        $b->cbr('eq', $b->ld($p, MemoryAbi::STRING_LEN_OFFSET), 0, true, $empty, $keep);
        $b->at($empty);
        $b->ret($b->k(MemoryAbi::cellHeader(MemoryAbi::CELL_TAG_INT) | MemoryAbi::CELL_PAYLOAD_MASK));
        $b->at($keep);
        $b->call(Runtime::RETAIN, [$p], false);
        $b->ret($c);
        $b->at($inc);
        $b->ret(self::tagged($b, $this->strIncrement($b, $p), MemoryAbi::CELL_TAG_PTR));
    }

    /** `box(v + delta)` for an int `v` (delta ±1): the int box, or a float past int64. */
    private function boxStepI(LirBuilder $b, int $v, int $delta): int
    {
        $r = $b->op('add', $v, $delta);
        $out = $b->f->newVreg();
        $ovf = $b->block();
        $ok = $b->block();
        $done = $b->block();
        // overflow iff `v` and `delta` share a sign the result lacks
        $b->cbr('lt', $b->op('and', $b->op('eor', $v, $r), $b->op('eor', $delta, $r)), 0, true, $ovf, $ok);
        $b->at($ovf);
        $b->mov($out, $this->boxStepF($b, self::i2f($b, $v), $delta));
        $b->br($done);
        $b->at($ok);
        $fit = $b->block();
        $big = $b->block();
        $b->cbr('ne', self::sext48($b, $r), $r, false, $big, $fit);
        $b->at($big);
        $b->mov($out, $b->call(self::BOX_BIG, [$r]));
        $b->br($done);
        $b->at($fit);
        $b->mov($out, self::tagged($b, $r, MemoryAbi::CELL_TAG_INT));
        $b->at($done);
        return $out;
    }

    /** `box(d + delta)` for a double `d` (an fp vreg, or its bits when it is an int vreg). */
    private function boxStepF(LirBuilder $b, int $d, int $delta): int
    {
        if (!isset($b->f->fpr[$d])) {
            $d = self::bitsF($b, $d);
        }
        $f = $b->f->newFvreg();
        $b->emit(new LirOp('fadd', $f, [$d, self::i2f($b, $delta)]));
        return $b->call(self::BOX_F, [$f]);
    }

    /** php's `increment_string` over the string `$s`: a fresh string. */
    private function strIncrement(LirBuilder $b, int $s): int
    {
        $len = $b->ld($s, MemoryAbi::STRING_LEN_OFFSET);
        $out = $b->f->newVreg();
        $empty = $b->block();
        $work = $b->block();
        $done = $b->block();
        $b->cbr('eq', $len, 0, true, $empty, $work);
        $b->at($empty);
        $one = $b->call(Runtime::ALLOC, [$b->k(1)]);
        $b->stb($b->k(\ord('1')), $one);
        $b->mov($out, $one);
        $b->br($done);
        $b->at($work);
        $d = $b->call(Runtime::ALLOC, [$len]);
        $b->call('memcpy', [$d, $s, $len], false);
        $pos = $b->f->newVreg();
        $b->mov($pos, $b->addi($len, -1));
        $carry = $b->f->newVreg();
        $b->mov($carry, $b->k(0));
        $last = $b->f->newVreg();
        $b->mov($last, $b->k(\ord('1')));
        $loop = $b->block();
        $body = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('lt', $pos, 0, true, $fin, $body);
        $b->at($body);
        $addr = $b->op('add', $d, $pos);
        $ch = $b->ldb($addr);
        $lower = $b->block();
        $nl = $b->block();
        $upper = $b->block();
        $nu = $b->block();
        $digit = $b->block();
        $other = $b->block();
        $b->cbr('ls', $b->addi($ch, -\ord('a')), 25, true, $lower, $nl);
        $b->at($nl);
        $b->cbr('ls', $b->addi($ch, -\ord('A')), 25, true, $upper, $nu);
        $b->at($nu);
        $b->cbr('ls', $b->addi($ch, -\ord('0')), 9, true, $digit, $other);
        foreach ([[$lower, 'z', 'a'], [$upper, 'Z', 'A'], [$digit, '9', '0']] as [$blk, $wrap, $reset]) {
            $b->at($blk);
            $b->mov($last, $b->k(\ord($wrap === '9' ? '1' : $reset)));
            $wr = $b->block();
            $step = $b->block();
            $next = $b->block();
            $b->cbr('eq', $ch, \ord($wrap), true, $wr, $step);
            $b->at($wr);
            $b->stb($b->k(\ord($reset)), $addr);
            $b->mov($carry, $b->k(1));
            $b->br($next);
            $b->at($step);
            $b->stb($b->addi($ch, 1), $addr);
            $b->mov($carry, $b->k(0));
            $b->at($next);
            $more = $b->block();
            $b->cbr('ne', $carry, 0, true, $more, $fin);
            $b->at($more);
            $b->addi($pos, -1, $pos);
            $b->br($loop);
        }
        $b->at($other);
        $b->mov($carry, $b->k(0));
        $b->at($fin);
        $grow = $b->block();
        $same = $b->block();
        $b->cbr('ne', $carry, 0, true, $grow, $same);
        $b->at($same);
        $b->mov($out, $d);
        $b->br($done);
        $b->at($grow);
        $n = $b->call(Runtime::ALLOC, [$b->addi($len, 1)]);
        $b->stb($last, $n);
        $b->call('memcpy', [$b->addi($n, 1), $d, $len], false);
        $b->call(Runtime::RELEASE, [$d], false);
        $b->mov($out, $n);
        $b->at($done);
        return $out;
    }

    /** An array / object operand: `Cannot increment array` / `Cannot decrement ClassName`. */
    private function incdecError(LirBuilder $b, int $c, int $dec): void
    {
        $name = $b->call(self::TYPENAME, [$c, $b->k(self::K_CELL)]);
        $verb = $b->f->newVreg();
        $b->mov($verb, $this->lit($b, 'Cannot increment '));
        $d = $b->block();
        $n = $b->block();
        $b->cbr('ne', $dec, 0, true, $d, $n);
        $b->at($d);
        $b->mov($verb, $this->lit($b, 'Cannot decrement '));
        $b->at($n);
        $this->raise($b, 'TypeError', $b->call(Runtime::CONCAT, [$verb, $name]), true);
    }

    // ── output / string conversion ────────────────────────────────────

    /**
     * `$echo`: print the cell (php's echo: float at precision 14, true "1", false / null nothing); else
     * the cell as a string, always +1 (a string payload retained, an immortal literal for bool / null).
     */
    private function show(LirBuilder $b, bool $echo): void
    {
        $c = $b->param();
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($raw);
        $d = self::bitsF($b, self::floatBits($b, $c));
        if ($echo) {
            $b->call(Runtime::OUT_FLOAT, [$d], false);
            $b->ret();
        } else {
            $b->ret($b->call(Runtime::FTOA, [$d]));
        }
        $b->at($tg);
        $t = self::tag($b, $c);
        $p = self::payload($b, $c);
        $isI = $b->block();
        $isBig = $b->block();
        $isB = $b->block();
        $isN = $b->block();
        $isS = $b->block();
        $isA = $b->block();
        $rest = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_BOOL,
            MemoryAbi::CELL_TAG_NULL, MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_ARRAY], [$isI, $isBig, $isB, $isN, $isS, $isA]);
        $b->br($rest);
        foreach ([$isI, $isBig] as $blk) {
            $b->at($blk);
            $iv = $blk === $isI ? self::sext48($b, $c) : $b->ld($p, 0);
            if ($echo) {
                $b->call(Runtime::OUT_INT, [$iv], false);
                $b->ret();
            } else {
                $b->ret($b->call(Runtime::ITOA, [$iv]));
            }
        }
        $b->at($isB);
        $one = $b->block();
        $zero = $b->block();
        $b->cbr('ne', $b->op('and', $c, $b->k(1)), 0, true, $one, $zero);
        $b->at($one);
        if ($echo) {
            $b->call(Runtime::OUT_STR, [$this->lit($b, '1')], false);
            $b->ret();
        } else {
            $b->ret($this->lit($b, '1'));
        }
        $b->at($zero);
        $b->br($isN);
        $b->at($isN);
        if ($echo) {
            $b->ret();
        } else {
            $b->ret($this->lit($b, ''));
        }
        $b->at($isS);
        if ($echo) {
            $b->call(Runtime::OUT_STR, [$p], false);
            $b->ret();
        } else {
            $b->call(Runtime::RETAIN, [$p], false);
            $b->ret($p);
        }
        $b->at($isA);
        $this->raise($b, 'TypeError', $this->lit($b, 'Array to string conversion'), false);
        $b->at($rest);
        if ($this->rt->hasToString) {
            $this->rt->needsTostr = true;
            $s = $b->call(self::TOSTR, [$p]);
            $prop = $b->block();
            $cont = $b->block();
            $b->chkexc($prop, $cont);
            $b->at($prop);
            $echo ? $b->ret() : $b->ret($b->k(0));
            $b->at($cont);
            $none = $b->block();
            $have = $b->block();
            $b->cbr('eq', $s, 0, true, $none, $have);
            $b->at($have);
            if ($echo) {
                $b->call(Runtime::OUT_STR, [$s], false);
                $b->call(Runtime::RELEASE, [$s], false);
                $b->ret();
            } else {
                $b->ret($s);
            }
            $b->at($none);
        }
        // an object without `__toString`: php's Error
        $this->rt->needsCname = true;
        $cn = $b->call(self::CNAME, [$b->ld($b->ld($p, MemoryAbi::OBJECT_DESCRIPTOR_OFFSET), MemoryAbi::DESCRIPTOR_CLASS_ID_OFFSET)]);
        $m1 = $b->call(Runtime::CONCAT, [$this->lit($b, 'Object of class '), $cn]);
        $m2 = $b->call(Runtime::CONCAT, [$m1, $this->lit($b, ' could not be converted to string')]);
        $b->call(Runtime::RELEASE, [$m1], false);
        $this->raise($b, 'Error', $m2, true);
    }

    // ── refcount ──────────────────────────────────────────────────────

    /** Tag dispatch: 4 string, 5 BIGINT, 7 array, 8 object (payload > enum ordinals); scalars are no-ops. */
    private function rc(LirBuilder $b, bool $retain): void
    {
        $c = $b->param();
        $tg = $b->block();
        $done = $b->block();
        self::isTagged($b, $c, $tg, $done);
        $b->at($tg);
        $t = self::tag($b, $c);
        $p = self::payload($b, $c);
        $isS = $b->block();
        $isBig = $b->block();
        $isA = $b->block();
        $isO = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_ARRAY,
            MemoryAbi::CELL_TAG_OBJ], [$isS, $isBig, $isA, $isO]);
        if (Program::$refCells) {
            // a REF cell (a slot's reference): the box's count; its value is a plain cell, dropped with the box
            $isR = $b->block();
            self::dispatch($b, $t, [MemoryAbi::CELL_TAG_REF], [$isR]);
            $b->br($done);
            $b->at($isR);
            $b->call($retain ? RefRuntime::RETAIN : RefRuntime::REL . '_c', [$p], false);
        }
        $b->br($done);
        $b->at($isS);
        if (!Program::$check) {
            // a live heap string (rc above the floor) is counted in place; null, immortal and the last release take the helper
            $sc = $b->block();
            $sl = $b->block();
            $b->cbr('eq', $p, 0, true, $done, $sc);
            $b->at($sc);
            $srcp = $b->ld($p, MemoryAbi::STRING_RC_OFFSET);
            $fast = $b->block();
            $b->cbr('gt', $srcp, $retain ? 0 : 1, true, $fast, $sl);
            $b->at($fast);
            $b->st($b->addi($srcp, $retain ? 1 : -1), $p, MemoryAbi::STRING_RC_OFFSET);
            $b->br($done);
            $b->at($sl);
        }
        $b->call($retain ? Runtime::RETAIN : Runtime::RELEASE, [$p], false);
        $b->br($done);
        $b->at($isBig);
        $rcp = $b->addi($p, MemoryAbi::BIGINT_BOX_RC_OFFSET);
        $rc = $b->ld($rcp, 0);
        if ($retain) {
            $b->st($b->addi($rc, 1), $rcp, 0);
            $b->br($done);
        } else {
            $rc1 = $b->addi($rc, -1);
            $b->st($rc1, $rcp, 0);
            $free = $b->block();
            $b->cbr('le', $rc1, 0, true, $free, $done);
            $b->at($free);
            $b->call('free', [$rcp], false);
            $b->br($done);
        }
        $b->at($isA);
        $b->call($retain ? ArrayRuntime::RETAIN : ArrayRuntime::RELEASE, [$p], false);
        $b->br($done);
        $b->at($isO);
        $real = $b->block();
        $b->cbr('hi', $p, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false, $real, $done);
        $b->at($real);
        $b->call($retain ? ObjectRuntime::RETAIN : ObjectRuntime::RELEASE, [$p], false);
        $b->at($done);
        $b->ret();
    }

    // ── casts / truthiness ────────────────────────────────────────────

    /**
     * php's `(int)` / `(float)` of a cell: int / BIGINT, bool, null 0, a string's leading number (else 0),
     * a float truncated (`fcvtzs`, saturating like every native float → int), an array 0 / 1 by count,
     * an object 1.
     */
    private function cast(LirBuilder $b, bool $toF): void
    {
        $c = $b->param();
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($raw);
        $bits = self::floatBits($b, $c);
        $this->retNum($b, $toF, 2, $bits);
        $b->at($tg);
        $t = self::tag($b, $c);
        $p = self::payload($b, $c);
        $isI = $b->block();
        $isBig = $b->block();
        $isB = $b->block();
        $isS = $b->block();
        $isA = $b->block();
        $isO = $b->block();
        $zero = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_BOOL,
            MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_ARRAY, MemoryAbi::CELL_TAG_OBJ], [$isI, $isBig, $isB, $isS, $isA, $isO]);
        $b->br($zero);
        $b->at($isI);
        $this->retNum($b, $toF, 1, self::sext48($b, $c));
        $b->at($isBig);
        $this->retNum($b, $toF, 1, $b->ld($p, 0));
        $b->at($isB);
        $this->retNum($b, $toF, 1, $b->op('and', $c, $b->k(1)));
        $b->at($isS);
        $this->rt->bss[self::NUM] = 8;
        $r = $b->call(self::STR_NUM, [$p]);
        $sNum = $b->block();
        $b->cbr('eq', $r, 0, true, $zero, $sNum);
        $b->at($sNum);
        $v = $b->ld($b->adr(self::NUM), 0);
        $sF = $b->block();
        $sI = $b->block();
        $b->cbr('ne', $b->op('and', $r, $b->k(2)), 0, true, $sF, $sI);
        $b->at($sF);
        $this->retNum($b, $toF, 2, $v);
        $b->at($sI);
        if ($toF) {
            // `(float)"-0"` is php's -0.0 (zend_strtod): the int reading has lost the sign of a zero
            $nz = $b->block();
            $z = $b->block();
            $b->cbr('eq', $v, 0, true, $z, $nz);
            $b->at($z);
            $d = $b->f->newFvreg();
            $b->emit(new LirOp('call', $d, [$p, $b->k(0)], 0, false, 'strtod'));
            // only its sign: strtod also reads what php does not ("0x1A" is 26 to it)
            $neg = $b->block();
            $b->cbr('eq', self::fBits($b, $d), $b->k(\PHP_INT_MIN), false, $neg, $nz);
            $b->at($neg);
            $b->ret($d);
            $b->at($nz);
        }
        $this->retNum($b, $toF, 1, $v);
        $b->at($isA);
        $ne = $b->block();
        $b->cbr('eq', $p, 0, true, $zero, $ne);
        $b->at($ne);
        // php: an array casts to 1 when non-empty, 0 when empty (not its count)
        $one = $b->block();
        $b->cbr('eq', $b->call(ArrayRuntime::COUNT, [$p]), 0, true, $zero, $one);
        $b->at($one);
        $this->retNum($b, $toF, 1, $b->k(1));
        $b->at($isO);
        $this->retNum($b, $toF, 1, $b->k(1));
        $b->at($zero);
        $this->retNum($b, $toF, 1, $b->k(0));
    }

    /** Return number `v` (kind 1 int / 2 float bits) as the cast's target: an int, or a double. */
    private function retNum(LirBuilder $b, bool $toF, int $kind, int $v): void
    {
        if ($toF) {
            $b->ret($kind === 1 ? self::i2f($b, $v) : self::bitsF($b, $v));
            return;
        }
        if ($kind === 1) {
            $b->ret($v);
            return;
        }
        $i = $b->f->newVreg();
        $b->emit(new LirOp('f2i', $i, [self::bitsF($b, $v)]));
        $b->ret($i);
    }

    /** php truthiness: int ≠ 0, float ≠ 0.0 (NaN true), bool bit, null false, "" / "0" false, array non-empty, object true. */
    private function truthy(LirBuilder $b): void
    {
        $c = $b->param();
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($raw);
        $d = self::bitsF($b, self::floatBits($b, $c));
        $r = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r, [$d], 0, true, '', 'ne'));
        $b->ret($r);
        $b->at($tg);
        $t = self::tag($b, $c);
        $p = self::payload($b, $c);
        $isS = $b->block();
        $isA = $b->block();
        $isBig = $b->block();
        $isO = $b->block();
        $rest = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_ARRAY, MemoryAbi::CELL_TAG_BIGINT,
            MemoryAbi::CELL_TAG_OBJ], [$isS, $isA, $isBig, $isO]);
        $b->br($rest);
        $b->at($rest);
        // INT, BOOL: payload ≠ 0 (sext48 keeps the sign; BOOL's payload is 0/1); NULL's payload is 0.
        $nul = $b->block();
        $scal = $b->block();
        $b->cbr('eq', $t, MemoryAbi::CELL_TAG_NULL, true, $nul, $scal);
        $b->at($nul);
        $b->ret($b->k(0));
        $b->at($scal);
        $r2 = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r2, [$p], 0, true, '', 'ne'));
        $b->ret($r2);
        $b->at($isBig);
        $b->ret($b->k(1));
        $b->at($isO);
        $b->ret($b->k(1));
        $b->at($isA);
        $an = $b->block();
        $ae = $b->block();
        $b->cbr('eq', $p, 0, true, $ae, $an);
        $b->at($ae);
        $b->ret($b->k(0));
        $b->at($an);
        $r3 = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r3, [$b->call(ArrayRuntime::COUNT, [$p])], 0, true, '', 'ne'));
        $b->ret($r3);
        $b->at($isS);
        $len = $b->ld($p, MemoryAbi::STRING_LEN_OFFSET);
        $sn = $b->block();
        $s1 = $b->block();
        $b->cbr('eq', $len, 0, true, $ae, $sn);
        $b->at($sn);
        $sTrue = $b->block();
        $b->cbr('ne', $len, 1, true, $sTrue, $s1);
        $b->at($s1);
        $r4 = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r4, [$b->ldb($p)], \ord('0'), true, '', 'ne'));
        $b->ret($r4);
        $b->at($sTrue);
        $b->ret($b->k(1));
    }

    // ── comparisons ───────────────────────────────────────────────────

    /**
     * `EQ(a, b, mode)` php 8 loose `==` → 0/1, `SAME` `===` → 0/1, `CMP` `<=>` → -1/0/1 (2 = uncomparable:
     * a NaN, which every ordering test reads as false). Operands as in `mode` (kinds only, no op).
     * php 8's juggling (zend_compare): null <=> string compares "" with the string, bool / null against
     * anything compares truthiness, two numeric strings and a number against a numeric string compare
     * numerically, a number against a non-numeric string compares the number's string form.
     */
    private function compare(LirBuilder $b, string $name): void
    {
        $a = $b->param();
        $bb = $b->param();
        $mode = $b->param();
        $ka = $b->op('and', self::un($b, 'lsri', $mode, 4), $b->k(15));
        $kb = $b->op('and', self::un($b, 'lsri', $mode, 8), $b->k(15));
        // Normalize each side to a class: 1 int, 2 float, 3 bool, 4 string, 5 null, 6 array, 7 object, with value.
        $ca = $b->f->newVreg();
        $va = $b->f->newVreg();
        $cb = $b->f->newVreg();
        $vb = $b->f->newVreg();
        $this->classify($b, $a, $ka, $ca, $va);
        $this->classify($b, $bb, $kb, $cb, $vb);
        if ($name === self::SAME) {
            $this->same($b, $ca, $va, $cb, $vb);
            return;
        }
        $this->loose($b, $ca, $va, $cb, $vb, $name === self::EQ);
    }

    /** Class (1 int, 2 float bits, 3 bool, 4 string ptr, 5 null, 6 array ptr, 7 object ptr) and payload of an operand. */
    private function classify(LirBuilder $b, int $w, int $k, int $cls, int $val): void
    {
        $done = $b->block();
        $b->mov($val, $w);
        $b->mov($cls, $k);
        $isCell = $b->block();
        $b->cbr('eq', $k, self::K_CELL, true, $isCell, $done);
        $b->at($isCell);
        $tg = $b->block();
        $raw = $b->block();
        self::isTagged($b, $w, $tg, $raw);
        $b->at($raw);
        $b->mov($cls, $b->k(2));
        $b->mov($val, self::floatBits($b, $w));
        $b->br($done);
        $b->at($tg);
        $t = self::tag($b, $w);
        $p = self::payload($b, $w);
        $b->mov($val, $p);
        /** @var int[] $tags */
        $tags = [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_BOOL, MemoryAbi::CELL_TAG_NULL,
            MemoryAbi::CELL_TAG_PTR, MemoryAbi::CELL_TAG_ARRAY, MemoryAbi::CELL_TAG_OBJ];
        /** @var int[] $classes */
        $classes = [1, 1, 3, 5, 4, 6, 7];
        foreach (['i', 'big', 'b', '', '', '', ''] as $ix => $how) {
            $y = $b->block();
            $n = $b->block();
            $b->cbr('eq', $t, $tags[$ix], true, $y, $n);
            $b->at($y);
            $b->mov($cls, $b->k($classes[$ix]));
            if ($how === 'i') {
                $b->mov($val, self::sext48($b, $w));
            } elseif ($how === 'big') {
                $b->mov($val, $b->ld($p, 0));
            } elseif ($how === 'b') {
                $b->mov($val, $b->op('and', $w, $b->k(1)));
            }
            $b->br($done);
            $b->at($n);
        }
        $b->trap();
        $b->at($done);
    }

    /** `===`: classes differ → 0; int / bool / null by value, float by `fcmp` (NaN ≠ NaN, -0.0 = 0.0), strings by bytes, arrays / objects by identity. */
    private function same(LirBuilder $b, int $ca, int $va, int $cb, int $vb): void
    {
        $no = $b->block();
        $sameCls = $b->block();
        $b->cbr('ne', $ca, $cb, false, $no, $sameCls);
        $b->at($no);
        $b->ret($b->k(0));
        $b->at($sameCls);
        $isF = $b->block();
        $notF = $b->block();
        $b->cbr('eq', $ca, 2, true, $isF, $notF);
        $b->at($isF);
        $r = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r, [self::bitsF($b, $va), self::bitsF($b, $vb)], 0, false, '', 'eq'));
        $b->ret($r);
        $b->at($notF);
        $isS = $b->block();
        $word = $b->block();
        $b->cbr('eq', $ca, 4, true, $isS, $word);
        $b->at($isS);
        $b->ret($this->strEq($b, $va, $vb));
        $b->at($word);
        $arr = $b->block();
        $scalar = $b->block();
        $b->cbr('eq', $ca, 6, true, $arr, $scalar);
        $b->at($arr);
        $ident = $b->block();
        $deep = $b->block();
        $b->cbr('eq', $va, $vb, false, $ident, $deep);
        $b->at($ident);
        $b->ret($b->k(1));
        $b->at($deep);
        $b->ret($b->call(ArrayRuntime::CMP, [$va, $vb, $b->k(ArrayRuntime::CMP_SAME)]));
        $b->at($scalar);
        $r2 = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r2, [$va, $vb], 0, false, '', 'eq'));
        $b->ret($r2);
    }

    /** Byte equality of two strings (0/1). */
    private function strEq(LirBuilder $b, int $x, int $y): int
    {
        $r = $b->k(0);
        $lenEq = $b->block();
        $done = $b->block();
        $lx = $b->ld($x, MemoryAbi::STRING_LEN_OFFSET);
        $b->cbr('ne', $lx, $b->ld($y, MemoryAbi::STRING_LEN_OFFSET), false, $done, $lenEq);
        $b->at($lenEq);
        $b->emit(new LirOp('cset', $r, [$b->callInt32('memcmp', [$x, $y, $lx])], 0, true, '', 'eq'));
        $b->at($done);
        return $r;
    }

    /**
     * Loose `==` (`$eq`) or `<=>` over classified operands (zend_compare's table). Returns 0/1 for `==`,
     * -1/0/1 (2 uncomparable) for `<=>`.
     */
    private function loose(LirBuilder $b, int $ca, int $va, int $cb, int $vb, bool $eq): void
    {
        // bool or null on either side (null <=> string excepted): compare truthiness.
        $boolA = $b->block();
        $n1 = $b->block();
        $b->cbr('eq', $ca, 3, true, $boolA, $n1);
        $b->at($n1);
        $n2 = $b->block();
        $b->cbr('eq', $cb, 3, true, $boolA, $n2);
        $b->at($n2);
        $nullA = $b->block();
        $n3 = $b->block();
        $b->cbr('eq', $ca, 5, true, $nullA, $n3);
        $b->at($n3);
        $nullB = $b->block();
        $n4 = $b->block();
        $b->cbr('eq', $cb, 5, true, $nullB, $n4);
        $b->at($nullA);
        $nsA = $b->block();
        $b->cbr('eq', $cb, 4, true, $nsA, $boolA);
        $b->at($nsA);
        // null vs string: "" vs the string
        $this->retOrder($b, $eq, $b->k(0), $this->cset($b, 'ne', $b->ld($vb, MemoryAbi::STRING_LEN_OFFSET), 0));
        $b->at($nullB);
        $nsB = $b->block();
        $b->cbr('eq', $ca, 4, true, $nsB, $boolA);
        $b->at($nsB);
        $this->retOrder($b, $eq, $this->cset($b, 'ne', $b->ld($va, MemoryAbi::STRING_LEN_OFFSET), 0), $b->k(0));
        $b->at($boolA);
        $ta = $this->truth($b, $ca, $va);
        $tb = $this->truth($b, $cb, $vb);
        $this->retOrder($b, $eq, $ta, $tb);
        $b->at($n4);
        // both numbers / strings / arrays / objects
        $sA = $b->block();
        $nsa = $b->block();
        $b->cbr('eq', $ca, 4, true, $sA, $nsa);
        $b->at($nsa);
        $sB = $b->block();
        $num = $b->block();
        $b->cbr('eq', $cb, 4, true, $sB, $num);
        $b->at($sA);
        $ss = $b->block();
        $sn = $b->block();
        $b->cbr('eq', $cb, 4, true, $ss, $sn);
        $b->at($ss);
        $this->strStr($b, $va, $vb, $eq);
        $b->at($sn);
        $isOb = $b->block();
        $notOb = $b->block();
        $b->cbr('eq', $cb, 7, true, $isOb, $notOb);
        $b->at($isOb);
        $this->objStrCmp($b, $vb, $va, $eq, false);
        $b->at($notOb);
        $this->strNumCmp($b, $va, $cb, $vb, $eq, false);
        $b->at($sB);
        $isOa = $b->block();
        $notOa = $b->block();
        $b->cbr('eq', $ca, 7, true, $isOa, $notOa);
        $b->at($isOa);
        $this->objStrCmp($b, $va, $vb, $eq, true);
        $b->at($notOa);
        $this->strNumCmp($b, $vb, $ca, $va, $eq, true);
        $b->at($num);
        $this->numNum($b, $ca, $va, $cb, $vb, $eq);
    }

    private function cset(LirBuilder $b, string $cond, int $a, int $imm): int
    {
        $r = $b->f->newVreg();
        $b->emit(new LirOp('cset', $r, [$a], $imm, true, '', $cond));
        return $r;
    }

    /** Truthiness of a classified operand (int, float, bool, string, null, array; object true). */
    private function truth(LirBuilder $b, int $c, int $v): int
    {
        $r = $b->f->newVreg();
        $done = $b->block();
        $isF = $b->block();
        $nf = $b->block();
        $b->cbr('eq', $c, 2, true, $isF, $nf);
        $b->at($isF);
        $b->emit(new LirOp('cset', $r, [self::bitsF($b, $v)], 0, true, '', 'ne'));
        $b->br($done);
        $b->at($nf);
        $isS = $b->block();
        $ns = $b->block();
        $b->cbr('eq', $c, 4, true, $isS, $ns);
        $b->at($isS);
        $b->mov($r, $b->call(self::TRUTHY, [self::tagged($b, $v, MemoryAbi::CELL_TAG_PTR)]));
        $b->br($done);
        $b->at($ns);
        $isA = $b->block();
        $na = $b->block();
        $b->cbr('eq', $c, 6, true, $isA, $na);
        $b->at($isA);
        $b->mov($r, $b->call(self::TRUTHY, [self::tagged($b, $v, MemoryAbi::CELL_TAG_ARRAY)]));
        $b->br($done);
        $b->at($na);
        $isO = $b->block();
        $word = $b->block();
        $b->cbr('eq', $c, 7, true, $isO, $word);
        $b->at($isO);
        $b->mov($r, $b->k(1));
        $b->br($done);
        $b->at($word);
        $b->emit(new LirOp('cset', $r, [$v], 0, true, '', 'ne'));
        $b->at($done);
        return $r;
    }

    /** `==` → x == y; `<=>` → (x > y) - (x < y), over ints. */
    private function retOrder(LirBuilder $b, bool $eq, int $x, int $y): void
    {
        if ($eq) {
            $r = $b->f->newVreg();
            $b->emit(new LirOp('cset', $r, [$x, $y], 0, false, '', 'eq'));
            $b->ret($r);
            return;
        }
        $gt = $b->f->newVreg();
        $lt = $b->f->newVreg();
        $b->emit(new LirOp('cset', $gt, [$x, $y], 0, false, '', 'gt'));
        $b->emit(new LirOp('cset', $lt, [$x, $y], 0, false, '', 'lt'));
        $b->ret($b->op('sub', $gt, $lt));
    }

    /** Two doubles: `==` (NaN false) or `<=>` (2 when unordered). */
    private function retOrderF(LirBuilder $b, bool $eq, int $x, int $y): void
    {
        if ($eq) {
            $r = $b->f->newVreg();
            $b->emit(new LirOp('cset', $r, [$x, $y], 0, false, '', 'eq'));
            $b->ret($r);
            return;
        }
        $un = $b->block();
        $ord = $b->block();
        $b->cbr('vs', $x, $y, false, $un, $ord);
        $b->at($un);
        $b->ret($b->k(2));
        $b->at($ord);
        $gt = $b->f->newVreg();
        $lt = $b->f->newVreg();
        $b->emit(new LirOp('cset', $gt, [$x, $y], 0, false, '', 'gt'));
        $b->emit(new LirOp('cset', $lt, [$x, $y], 0, false, '', 'mi'));
        $b->ret($b->op('sub', $gt, $lt));
    }

    /** int / float / array / object pairs (no bool, null, string). */
    private function numNum(LirBuilder $b, int $ca, int $va, int $cb, int $vb, bool $eq): void
    {
        $ii = $b->block();
        $nii = $b->block();
        $aInt = $b->block();
        $b->cbr('eq', $ca, 1, true, $aInt, $nii);
        $b->at($aInt);
        $b->cbr('eq', $cb, 1, true, $ii, $nii);
        $b->at($ii);
        $this->retOrder($b, $eq, $va, $vb);
        $b->at($nii);
        $numA = $b->block();
        $other = $b->block();
        $b->cbr('ls', $ca, 2, true, $numA, $other);
        $b->at($numA);
        $ff = $b->block();
        $b->cbr('ls', $cb, 2, true, $ff, $other);
        $b->at($ff);
        $this->retOrderF($b, $eq, $this->toF($b, $ca, $va), $this->toF($b, $cb, $vb));
        $b->at($other);
        // array / object against anything else, or two of them: identity for ==; arrays vs non-arrays are
        // uncomparable in php's order (array is always greater).
        $bothA = $b->block();
        $mixed = $b->block();
        $aArr = $b->block();
        $b->cbr('eq', $ca, 6, true, $aArr, $mixed);
        $b->at($aArr);
        $b->cbr('eq', $cb, 6, true, $bothA, $mixed);
        $b->at($bothA);
        $b->ret($b->call(ArrayRuntime::CMP, [$va, $vb, $b->k($eq ? ArrayRuntime::CMP_EQ : ArrayRuntime::CMP_ORDER)]));
        $b->at($mixed);
        $aIsArr = $b->block();
        $bIsArr = $b->block();
        $objs = $b->block();
        $b->cbr('eq', $ca, 6, true, $aIsArr, $bIsArr);
        $b->at($aIsArr);
        $b->ret($b->k($eq ? 0 : 1));
        $b->at($bIsArr);
        $bArr = $b->block();
        $b->cbr('eq', $cb, 6, true, $bArr, $objs);
        $b->at($bArr);
        $b->ret($b->k($eq ? 0 : -1));
        $b->at($objs);
        $both = $b->block();
        $oneO = $b->block();
        $aO = $b->block();
        $b->cbr('eq', $ca, 7, true, $aO, $oneO);
        $b->at($aO);
        $b->cbr('eq', $cb, 7, true, $both, $oneO);
        $b->at($both);
        $same = $b->block();
        $diff = $b->block();
        $b->cbr('eq', $va, $vb, false, $same, $diff);
        $b->at($same);
        $b->ret($b->k($eq ? 1 : 0));
        $b->at($diff);
        // two distinct objects: property-wise through the per-program dispatcher; an enum case (payload <= the
        // ordinal limit) is its own identity
        $real1 = $b->block();
        $real2 = $b->block();
        $noReal = $b->block();
        $b->cbr('hi', $va, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false, $real1, $noReal);
        $b->at($real1);
        $b->cbr('hi', $vb, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false, $real2, $noReal);
        $b->at($real2);
        $this->rt->needsOcmp = true;
        $oc = $b->call(self::OCMP, [$va, $vb, $b->k($eq ? ArrayRuntime::CMP_EQ : ArrayRuntime::CMP_ORDER)]);
        $ocd = $b->block();
        $b->chkexc($ocd, $ocd);
        $b->at($ocd);
        $b->ret($oc);
        $b->at($noReal);
        $b->ret($b->k($eq ? 0 : 2));
        $b->at($oneO);
        // object vs number: the object reads as 1 (php notices; uncomparable class otherwise)
        $b->ret($b->k($eq ? 0 : 1));
    }

    /**
     * An object against a string (`==` / `<=>`): php casts the object to string through `__toString` and compares
     * the two strings; an object without one is uncomparable (greater). `$objFirst`: the object is the left operand.
     * A throwing `__toString` leaves x28 set and returns 0.
     */
    private function objStrCmp(LirBuilder $b, int $obj, int $str, bool $eq, bool $objFirst): void
    {
        $un = $eq ? 0 : ($objFirst ? 1 : -1);
        if (!$this->rt->hasToString) {
            $b->ret($b->k($un));
            return;
        }
        $real = $b->block();
        $none = $b->block();
        $b->cbr('hi', $obj, $b->k(MemoryAbi::CELL_OBJ_MIN_PAYLOAD), false, $real, $none);
        $b->at($real);
        $this->rt->needsTostr = true;
        $s = $b->call(self::TOSTR, [$obj]);
        $prop = $b->block();
        $cont = $b->block();
        $b->chkexc($prop, $cont);
        $b->at($prop);
        $b->ret($b->k(0));
        $b->at($cont);
        $have = $b->block();
        $b->cbr('eq', $s, 0, true, $none, $have);
        $b->at($have);
        $mode = $b->k((self::K_STR << 4) | (self::K_STR << 8));
        $r = $b->call($eq ? self::EQ : self::CMP, $objFirst ? [$s, $str, $mode] : [$str, $s, $mode]);
        $b->call(Runtime::RELEASE, [$s], false);
        $b->ret($r);
        $b->at($none);
        $b->ret($b->k($un));
    }

    /**
     * Two strings, php's `zendi_smart_str_compare`: both numeric → numeric compare, else bytes (memcmp, then
     * length). An int against an integer past int64 is decided by that one's side. Two past int64 on the same
     * side, or two of the same infinity, whose doubles are equal compare as bytes: the doubles lost the difference.
     */
    private function strStr(LirBuilder $b, int $x, int $y, bool $eq): void
    {
        $this->rt->bss[self::NUM] = 8;
        $slot = $b->adr(self::NUM);
        $this->rt->bss[self::NUM_SIDE] = 8;
        $sideSlot = $b->adr(self::NUM_SIDE);
        $rx = $b->call(self::STR_NUM, [$x]);
        $nx = $b->ld($slot, 0);
        $sx = $b->ld($sideSlot, 0);
        $bytes = $b->block();
        $chkY = $b->block();
        $b->cbr('eq', $b->op('and', $rx, $b->k(4)), 0, true, $chkY, $bytes);
        $b->at($chkY);
        $chkY2 = $b->block();
        $b->cbr('eq', $rx, 0, true, $bytes, $chkY2);
        $b->at($chkY2);
        $ry = $b->call(self::STR_NUM, [$y]);
        $ny = $b->ld($slot, 0);
        $sy = $b->ld($sideSlot, 0);
        $numer = $b->block();
        $c3 = $b->block();
        $b->cbr('eq', $ry, 0, true, $bytes, $c3);
        $b->at($c3);
        $b->cbr('ne', $b->op('and', $ry, $b->k(4)), 0, true, $bytes, $numer);
        $b->at($numer);
        $plain = $b->block();
        $xInt = $b->block();
        $xFlt = $b->block();
        $b->cbr('eq', $rx, 1, true, $xInt, $xFlt);
        $b->at($xInt);
        $yFlt = $b->block();
        $yPast = $b->block();
        $b->cbr('eq', $ry, 1, true, $plain, $yFlt);
        $b->at($yFlt);
        $b->cbr('eq', $sy, 0, true, $plain, $yPast);
        $b->at($yPast);
        $b->ret($eq ? $b->k(0) : $b->op('sub', $b->k(0), $sy));
        $b->at($xFlt);
        $yInt = $b->block();
        $floats = $b->block();
        $xPast = $b->block();
        $b->cbr('eq', $ry, 1, true, $yInt, $floats);
        $b->at($yInt);
        $b->cbr('eq', $sx, 0, true, $plain, $xPast);
        $b->at($xPast);
        $b->ret($eq ? $b->k(0) : $sx);
        $b->at($floats);
        $tie = $b->block();
        $finite = $b->block();
        $lost = $b->block();
        $b->cbr('eq', self::bitsF($b, $nx), self::bitsF($b, $ny), false, $tie, $plain);
        $b->at($tie);
        $inf = $b->k(0x7FF0000000000000);
        $b->cbr('eq', $b->op('and', $nx, $inf), $inf, false, $bytes, $finite);
        $b->at($finite);
        $b->cbr('eq', $sx, 0, true, $plain, $lost);
        $b->at($lost);
        $b->cbr('eq', $sx, $sy, false, $bytes, $plain);
        $b->at($plain);
        $this->numNum($b, $rx, $nx, $ry, $ny, $eq);
        $b->at($bytes);
        if ($eq) {
            $b->ret($this->strEq($b, $x, $y));
            return;
        }
        $b->ret($this->strOrder($b, $x, $y));
    }

    /** `<=>` of two strings by bytes: memcmp over the shorter length, then the lengths. */
    private function strOrder(LirBuilder $b, int $x, int $y): int
    {
        $lx = $b->ld($x, MemoryAbi::STRING_LEN_OFFSET);
        $ly = $b->ld($y, MemoryAbi::STRING_LEN_OFFSET);
        $n = $b->f->newVreg();
        $b->mov($n, $lx);
        $shorter = $b->block();
        $go = $b->block();
        $b->cbr('lt', $ly, $lx, false, $shorter, $go);
        $b->at($shorter);
        $b->mov($n, $ly);
        $b->at($go);
        $m = $b->callInt32('memcmp', [$x, $y, $n]);
        $r = $b->f->newVreg();
        $byLen = $b->block();
        $byM = $b->block();
        $done = $b->block();
        $b->cbr('eq', $m, 0, true, $byLen, $byM);
        $b->at($byM);
        $gt = $this->cset($b, 'gt', $m, 0);
        $lt = $this->cset($b, 'lt', $m, 0);
        $b->op('sub', $gt, $lt, $r);
        $b->br($done);
        $b->at($byLen);
        $g2 = $b->f->newVreg();
        $l2 = $b->f->newVreg();
        $b->emit(new LirOp('cset', $g2, [$lx, $ly], 0, false, '', 'gt'));
        $b->emit(new LirOp('cset', $l2, [$lx, $ly], 0, false, '', 'lt'));
        $b->op('sub', $g2, $l2, $r);
        $b->at($done);
        return $r;
    }

    /**
     * String `s` against a number / array / object of class `c` (`$swap`: the string is the right
     * operand). A numeric string compares numerically; else the number's string form against the string
     * (php 8); an array is always greater, an object compares as 1.
     */
    private function strNumCmp(LirBuilder $b, int $s, int $c, int $v, bool $eq, bool $swap): void
    {
        $isNum = $b->block();
        $other = $b->block();
        $b->cbr('ls', $c, 2, true, $isNum, $other);
        $b->at($other);
        $isArr = $b->block();
        $isObj = $b->block();
        $b->cbr('eq', $c, 6, true, $isArr, $isObj);
        $b->at($isArr);
        $b->ret($b->k($eq ? 0 : ($swap ? 1 : -1)));
        $b->at($isObj);
        // ponytail: object vs string (`__toString`) arrives with the C4 object atoms.
        $b->trap();
        $b->at($isNum);
        $this->rt->bss[self::NUM] = 8;
        $r = $b->call(self::STR_NUM, [$s]);
        $sv = $b->ld($b->adr(self::NUM), 0);
        $numer = $b->block();
        $asStr = $b->block();
        $c1 = $b->block();
        $b->cbr('eq', $r, 0, true, $asStr, $c1);
        $b->at($c1);
        $b->cbr('ne', $b->op('and', $r, $b->k(4)), 0, true, $asStr, $numer);
        $b->at($numer);
        if ($swap) {
            $this->numNum($b, $c, $v, $r, $sv, $eq);
        } else {
            $this->numNum($b, $r, $sv, $c, $v, $eq);
        }
        $b->at($asStr);
        // a NaN is uncomparable even with a non-numeric string
        $nanChk = $b->block();
        $notNan = $b->block();
        $uncmp = $b->block();
        $b->cbr('eq', $c, 2, true, $nanChk, $notNan);
        $b->at($nanChk);
        $nd = self::bitsF($b, $v);
        $b->cbr('vs', $nd, $nd, false, $uncmp, $notNan);
        $b->at($uncmp);
        $b->ret($b->k($eq ? 0 : 2));
        $b->at($notNan);
        $ns = $b->f->newVreg();
        $isI = $b->block();
        $isF = $b->block();
        $go = $b->block();
        $b->cbr('eq', $c, 1, true, $isI, $isF);
        $b->at($isI);
        $b->mov($ns, $b->call(Runtime::ITOA, [$v]));
        $b->br($go);
        $b->at($isF);
        $b->mov($ns, $b->call(Runtime::FTOA, [self::bitsF($b, $v)]));
        $b->at($go);
        $res = $b->f->newVreg();
        if ($eq) {
            $b->mov($res, $this->strEq($b, $ns, $s));
        } else {
            $b->mov($res, $swap ? $this->strOrder($b, $ns, $s) : $this->strOrder($b, $s, $ns));
        }
        $b->call(Runtime::RELEASE, [$ns], false);
        $b->ret($res);
    }

    // ── typed boundaries ──────────────────────────────────────────────

    /**
     * Cell → typed parameter / return (php's coercive mode): int accepts int, BIGINT, bool, an integral
     * float, a numeric string with an integral value; float accepts every number and numeric string; bool
     * accepts scalars by truthiness; string accepts scalars by their string form (+1). Anything else
     * raises TypeError `<site>, <type><suffix>` (`site` = php's message prefix, `suffix` ` given, called in …` / ` returned`).
     */
    private function boundary(LirBuilder $b, string $name): void
    {
        $c = $b->param();
        $site = $b->param();
        $suffix = $b->param();
        $tg = $b->block();
        $raw = $b->block();
        $bad = $b->block();
        self::isTagged($b, $c, $tg, $raw);
        $b->at($tg);
        $t = self::tag($b, $c);
        if ($name === self::ARG_STR || $name === self::ARG_BOOL) {
            // a user function's scalar parameter refuses null (php coerces it only for internal functions)
            $notNull = $b->block();
            $b->cbr('eq', $t, MemoryAbi::CELL_TAG_NULL, true, $bad, $notNull);
            $b->at($notNull);
            if ($name === self::ARG_STR && $this->rt->hasToString) {
                // an object whose class has `__toString` is a string argument (php's coercive mode)
                $isO = $b->block();
                $notO = $b->block();
                $b->cbr('eq', $t, MemoryAbi::CELL_TAG_OBJ, true, $isO, $notO);
                $b->at($isO);
                $this->rt->needsTostr = true;
                $os = $b->call(self::TOSTR, [self::payload($b, $c)]);
                $oprop = $b->block();
                $ocont = $b->block();
                $b->chkexc($oprop, $ocont);
                $b->at($oprop);
                $b->ret($b->k(0));
                $b->at($ocont);
                $oHave = $b->block();
                $b->cbr('eq', $os, 0, true, $bad, $oHave);
                $b->at($oHave);
                $b->ret($os);
                $b->at($notO);
            }
            $b->cbr('ge', $t, MemoryAbi::CELL_TAG_ARRAY, true, $bad, $raw);
            $b->at($raw);
            $r = $b->call($name === self::ARG_STR ? self::STR : self::TRUTHY, [$c]);
            if ($name === self::ARG_STR) {
                // STR raises only for arrays / objects, refused above; EhVerify still sees the call
                $prop = $b->block();
                $cont = $b->block();
                $b->chkexc($prop, $cont);
                $b->at($prop);
                $b->ret($b->k(0));
                $b->at($cont);
            }
            $b->ret($r);
        } else {
            $this->numBoundary($b, $c, $t, $raw, $bad, $name === self::ARG_FLOAT);
        }
        $b->at($bad);
        $tn = $b->call(self::TYPENAME, [$c, $b->k(self::K_CELL)]);
        $this->raiseSiteType($b, $site, $tn, $suffix);
    }

    /** TypeError `<site>, <type><suffix>`; a site ending in a space runs into the type ("Cannot assign string to property …"). */
    private function raiseSiteType(LirBuilder $b, int $site, int $tn, int $suffix): void
    {
        $sep = $b->f->newVreg();
        $sp = $b->block();
        $comma = $b->block();
        $joined = $b->block();
        $last = $b->ldb($b->op('add', $site, $b->op('sub', $b->ld($site, MemoryAbi::STRING_LEN_OFFSET), $b->k(1))));
        $b->cbr('eq', $last, 0x20, true, $sp, $comma);
        $b->at($sp);
        $b->mov($sep, $this->lit($b, ''));
        $b->br($joined);
        $b->at($comma);
        $b->mov($sep, $this->lit($b, ', '));
        $b->br($joined);
        $b->at($joined);
        $m1 = $b->call(Runtime::CONCAT, [$site, $sep]);
        $m2 = $b->call(Runtime::CONCAT, [$m1, $tn]);
        $b->call(Runtime::RELEASE, [$m1], false);
        $m3 = $b->call(Runtime::CONCAT, [$m2, $suffix]);
        $b->call(Runtime::RELEASE, [$m2], false);
        $this->raise($b, 'TypeError', $m3, true);
    }

    private function numBoundary(LirBuilder $b, int $c, int $t, LirBlock $raw, LirBlock $bad, bool $toF): void
    {
        $isI = $b->block();
        $isBig = $b->block();
        $isB = $b->block();
        $isS = $b->block();
        self::dispatch($b, $t, [MemoryAbi::CELL_TAG_INT, MemoryAbi::CELL_TAG_BIGINT, MemoryAbi::CELL_TAG_BOOL,
            MemoryAbi::CELL_TAG_PTR], [$isI, $isBig, $isB, $isS]);
        $b->br($bad);
        $b->at($isI);
        $this->retNum($b, $toF, 1, self::sext48($b, $c));
        $b->at($isBig);
        $this->retNum($b, $toF, 1, $b->ld(self::payload($b, $c), 0));
        $b->at($isB);
        $this->retNum($b, $toF, 1, $b->op('and', $c, $b->k(1)));
        $b->at($isS);
        $this->rt->bss[self::NUM] = 8;
        $r = $b->call(self::STR_NUM, [self::payload($b, $c)]);
        $v = $b->ld($b->adr(self::NUM), 0);
        $ok = $b->block();
        $c1 = $b->block();
        $b->cbr('eq', $r, 0, true, $bad, $c1);
        $b->at($c1);
        $b->cbr('ne', $b->op('and', $r, $b->k(4)), 0, true, $bad, $ok);
        $b->at($ok);
        $sF = $b->block();
        $sI = $b->block();
        $b->cbr('eq', $r, 2, true, $sF, $sI);
        $b->at($sI);
        $this->retNum($b, $toF, 1, $v);
        $b->at($sF);
        $this->floatArg($b, $v, $toF, $bad, $c, true);
        $b->at($raw);
        $this->floatArg($b, self::floatBits($b, $c), $toF, $bad, $c, false);
    }

    /**
     * A float into an int slot must lie in [-2^63, 2^63) and not be NaN; else the boundary's TypeError. A fractional
     * one php only deprecates raises the deprecation's text (a deprecation throws): "Implicit conversion from float
     * 2.5 to int loses precision", for a float-string (`$str`, cell `$c` a string) `from float-string "2.5"`.
     */
    private function floatArg(LirBuilder $b, int $bits, bool $toF, LirBlock $bad, int $c, bool $str): void
    {
        $d = self::bitsF($b, $bits);
        if ($toF) {
            $b->ret($d);
            return;
        }
        $lim = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $lim, [], \__float_bits(9.2233720368547758E+18)));
        $nlim = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $nlim, [], \__float_bits(-9.2233720368547758E+18)));
        $ok = $b->block();
        $ok2 = $b->block();
        $b->cbr('ge', $d, $lim, false, $bad, $ok);
        $b->at($ok);
        // `ge` is false on NaN: a NaN passes neither bound test
        $b->cbr('ge', $d, $nlim, false, $ok2, $bad);
        $b->at($ok2);
        $i = $b->f->newVreg();
        $b->emit(new LirOp('f2i', $i, [$d]));
        $whole = $b->block();
        $frac = $b->block();
        $b->cbr('eq', self::i2f($b, $i), $d, false, $whole, $frac);
        $b->at($whole);
        $b->ret($i);
        $b->at($frac);
        if ($str) {
            $m1 = $b->call(Runtime::CONCAT, [$this->lit($b, 'Implicit conversion from float-string "'), self::payload($b, $c)]);
            $tail = '" to int loses precision';
        } else {
            $fs = $b->call(self::STR, [$c]);
            $prop = $b->block();
            $cont = $b->block();
            $b->chkexc($prop, $cont);
            $b->at($prop);
            $b->ret($b->k(0));
            $b->at($cont);
            $m1 = $b->call(Runtime::CONCAT, [$this->lit($b, 'Implicit conversion from float '), $fs]);
            $b->call(Runtime::RELEASE, [$fs], false);
            $tail = ' to int loses precision';
        }
        $m2 = $b->call(Runtime::CONCAT, [$m1, $this->lit($b, $tail)]);
        $b->call(Runtime::RELEASE, [$m1], false);
        $this->raise($b, 'TypeError', $m2, true);
    }
}
