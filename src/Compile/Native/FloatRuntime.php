<?php

namespace Compile\Native;

/**
 * Float → text for a native program, generated as LIR next to {@see Runtime}: php's
 * `echo` / `(string)$f` (precision 14, `zend_gcvt` layout), bit for bit, with no libc
 * formatter. Standalone: the prelude's dtoa (`__mc_dtoa_core`) is Ryu *shortest* digits
 * (serialize_precision -1, var_dump / json) and leans on the `__ryu_msp` codegen builtin;
 * echo needs 14 correctly rounded digits, so it is a different algorithm.
 *
 * `dtoa14(m, e)` returns the 14-digit integer N in [1e13, 1e14) and the decimal exponent d
 * of `m * 2^e` (value = N/1e13 * 10^d), round-half-even on the exact value:
 *   - A: 1e-5 <= x < 1e14 (e < 0): N = m * 10^(13-d) >> -e in 128 bits (`mul` + `smulh`;
 *        m < 2^53 and 10^(13-d) <= 10^18 keep both operands non-negative), kept as
 *        floor(A / 2^(s-1)) plus a sticky bit so the half-way test is exact.
 *   - B: 1e14 <= x < 2^63: one int64 division by 2^s * 10^(d-13) (or 10^(d-13) for an integer).
 *   - slow: anything else (tiny, huge, subnormal): digit-at-a-time over two 40-limb bignums.
 * d starts at floor(log10(2^(e+52))); a truncated quotient >= 1e14 means d + 1. Result word:
 * N | (d + 1024) << 48 | keep << 60. `keep` reproduces zend_dtoa's small-integer path, which
 * leaves the trailing zero of an exact half-way tie rounded down in [1e14, 1e15)
 * ("1.0000000000000E+14" for 100000000000005.0).
 *
 * `ftoa_buf(d, buf)` writes the text (not NUL-terminated, at most 22 bytes; 64 bytes of
 * scratch needed) and returns its length.
 */
final class FloatRuntime
{
    public const FTOA_BUF = '__nrt_ftoa_buf';
    /** `short_*(bits, buf)` ({@see short}): a short decimal written, or -1 */
    public const SHORT_J = '__nrt_fshort_j';
    public const SHORT_P = '__nrt_fshort_p';
    public const DTOA14 = '__nrt_dtoa14';
    public const DTOA_SLOW = '__nrt_dtoa_slow';
    public const BIG_MUL = '__nrt_big_mul';
    public const BIG_CMP = '__nrt_big_cmp';
    public const BIG_SUB = '__nrt_big_sub';
    /** The bss scratch behind `ftoa_buf`: SLOTS slots of SLOT bytes (a fused concat formats up to SLOTS floats). */
    public const SCRATCH = 'nrt_fsc';
    public const SLOT = 64;
    public const SLOTS = 4;

    private const E13 = 10000000000000;
    private const E14 = 100000000000000;
    private const LIMBS = 40;
    private const BIG_BYTES = 320;
    private const MASK32 = 0xFFFFFFFF;

    public function __construct(private Runtime $rt)
    {
    }

    public static function owns(string $name): bool
    {
        return $name === self::FTOA_BUF || $name === self::SHORT_J || $name === self::SHORT_P || $name === self::DTOA14 || $name === self::DTOA_SLOW
            || $name === self::BIG_MUL || $name === self::BIG_CMP || $name === self::BIG_SUB;
    }

    public function gen(LirBuilder $b, string $name): void
    {
        if ($name === self::SHORT_J || $name === self::SHORT_P) {
            $this->short($b, $name === self::SHORT_P);
        } elseif ($name === self::FTOA_BUF) {
            $this->rt->bss[self::SCRATCH] = self::SLOT * self::SLOTS;
            $this->ftoaBuf($b);
        } elseif ($name === self::DTOA14) {
            $this->tables();
            $this->dtoa14($b);
        } elseif ($name === self::DTOA_SLOW) {
            $this->tables();
            $this->slow($b);
        } elseif ($name === self::BIG_MUL) {
            $this->bigMul($b);
        } elseif ($name === self::BIG_CMP) {
            $this->bigCmp($b);
        } else {
            $this->bigSub($b);
        }
    }

    private function tables(): void
    {
        $t = '';
        $p = 1;
        for ($i = 0; $i < 19; $i++) {
            $t .= \pack('P', $p);
            if ($i < 18) {
                $p = $p * 10;
            }
        }
        $this->rt->data['nrt_p10'] = $t;
    }

    // ── LIR idioms ────────────────────────────────────────────────────

    private static function lsl(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsli', $d, [$a], $k));
        return $d;
    }

    private static function lsr(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('lsri', $d, [$a], $k));
        return $d;
    }

    private static function asr(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('asri', $d, [$a], $k));
        return $d;
    }

    /** `$a << $n` / `$a >> $n` (arithmetic) with `$n` proven 0..63. */
    private static function shv(LirBuilder $b, string $op, int $a, int $n): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp($op, $d, [$a, $n], 1));
        return $d;
    }

    private static function set(LirBuilder $b, string $cond, int $a, int $c): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('cset', $d, [$a, $c], 0, false, '', $cond));
        return $d;
    }

    private static function seti(LirBuilder $b, string $cond, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('cset', $d, [$a], $k, true, '', $cond));
        return $d;
    }

    private static function divk(LirBuilder $b, int $a, int $k): int
    {
        $d = $b->f->newVreg();
        $b->emit(new LirOp('div', $d, [$a, $k], 1));
        return $d;
    }

    /** `10^$idx` from the table (`$idx` in 0..18). */
    private static function pow10(LirBuilder $b, int $idx): int
    {
        return $b->ld($b->op('add', $b->adr('nrt_p10'), self::lsl($b, $idx, 3)), 0);
    }

    /** Store the bytes of `$s` at `$p` + 0.. (a short literal). */
    private static function putBytes(LirBuilder $b, int $p, string $s): void
    {
        $n = \strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $b->stb($b->k(\ord($s[$i])), $b->addi($p, $i));
        }
    }

    // ── dtoa14 ────────────────────────────────────────────────────────

    private function dtoa14(LirBuilder $b): void
    {
        $m = $b->param();
        $e = $b->param();
        $e14 = $b->k(self::E14);
        $e13 = $b->k(self::E13);
        $d = $b->f->newVreg();
        $k0 = self::asr($b, $b->op('mul', $b->addi($e, 52), $b->k(78913)), 18);
        $b->mov($d, $k0);
        $q = $b->f->newVreg();
        $keep = $b->k(0);
        $loop = $b->block();
        $chkA2 = $b->block();
        $chkA3 = $b->block();
        $pathA = $b->block();
        $notA = $b->block();
        $chkB = $b->block();
        $chkB2 = $b->block();
        $pathB = $b->block();
        $slow = $b->block();
        $bump = $b->block();
        $fin = $b->block();
        $b->at($loop);
        $b->cbr('lt', $b->addi($d, 5), 0, true, $notA, $chkA2);
        $b->at($chkA2);
        $b->cbr('gt', $d, 13, true, $notA, $chkA3);
        $b->at($chkA3);
        $b->cbr('lt', $e, 0, true, $pathA, $notA);
        $b->at($notA);
        $b->cbr('lt', $d, 14, true, $slow, $chkB);
        $b->at($chkB);
        $b->cbr('lt', $e, 0, true, $pathB, $chkB2);
        $b->at($chkB2);
        $b->cbr('gt', $e, 10, true, $slow, $pathB);

        $b->at($slow);
        $b->ret($b->call(self::DTOA_SLOW, [$m, $e, $k0]));

        // A: 128-bit product, shift by s - 1 with a sticky bit
        $b->at($pathA);
        $c = self::pow10($b, $b->op('sub', $b->k(13), $d));
        $hi = $b->f->newVreg();
        $b->emit(new LirOp('smulh', $hi, [$m, $c]));
        $lo = $b->op('mul', $m, $c);
        $sh = $b->addi($b->op('sub', $b->k(0), $e), -1);
        $t = $b->f->newVreg();
        $sticky = $b->f->newVreg();
        $a1 = $b->block();
        $a2 = $b->block();
        $aj = $b->block();
        $b->cbr('lt', $sh, 64, true, $a1, $a2);
        $b->at($a1);
        $w = $b->op('sub', $b->k(64), $sh);
        $one = $b->k(1);
        $mask = $b->addi(self::shv($b, 'shl', $one, $w), -1);
        $b->mov($t, $b->op('orr', $b->op('and', self::shv($b, 'sar', $lo, $sh), $mask), self::shv($b, 'shl', $hi, $w)));
        $smask = $b->addi(self::shv($b, 'shl', $one, $sh), -1);
        $b->mov($sticky, self::seti($b, 'ne', $b->op('and', $lo, $smask), 0));
        $b->br($aj);
        $b->at($a2);
        $tt = $b->addi($sh, -64);
        $b->mov($t, self::shv($b, 'sar', $hi, $tt));
        $hmask = $b->addi(self::shv($b, 'shl', $b->k(1), $tt), -1);
        $b->mov($sticky, self::seti($b, 'ne', $b->op('orr', $lo, $b->op('and', $hi, $hmask)), 0));
        $b->at($aj);
        $b->mov($q, self::lsr($b, $t, 1));
        $rb = $b->op('and', $t, $b->k(1));
        $round = $b->block();
        $b->cbr('ge', $q, $e14, false, $bump, $round);
        $b->at($round);
        $odd = $b->op('and', $q, $b->k(1));
        $up = $b->op('and', $rb, $b->op('orr', $sticky, $odd));
        $b->op('add', $q, $up, $q);
        $b->br($fin);

        // B: one int64 division
        $b->at($pathB);
        $pw = self::pow10($b, $b->addi($d, -13));
        $num = $b->f->newVreg();
        $den = $b->f->newVreg();
        $s = $b->f->newVreg();
        $b1 = $b->block();
        $b2 = $b->block();
        $bj = $b->block();
        $b->cbr('lt', $e, 0, true, $b1, $b2);
        $b->at($b1);
        $b->mov($num, $m);
        $b->mov($s, $b->op('sub', $b->k(0), $e));
        $b->mov($den, $b->op('mul', self::shv($b, 'shl', $b->k(1), $s), $pw));
        $b->br($bj);
        $b->at($b2);
        $b->mov($num, self::shv($b, 'shl', $m, $e));
        $b->mov($den, $pw);
        $b->mov($s, $b->k(0));
        $b->at($bj);
        $dq = $b->f->newVreg();
        $b->emit(new LirOp('div', $dq, [$num, $den], 1));
        $b->mov($q, $dq);
        $r = $b->op('sub', $num, $b->op('mul', $dq, $den));
        $bb = $b->block();
        $b->cbr('ge', $q, $e14, false, $bump, $bb);
        $b->at($bb);
        $r2 = $b->op('add', $r, $r);
        $gt = self::set($b, 'gt', $r2, $den);
        $eq = self::set($b, 'eq', $r2, $den);
        $odd2 = $b->op('and', $q, $b->k(1));
        $up2 = $b->op('orr', $gt, $b->op('and', $eq, $odd2));
        $kp = $b->block();
        $nk = $b->block();
        $kp2 = $b->block();
        $b->cbr('eq', $d, 14, true, $kp, $nk);
        $b->at($kp);
        $b->cbr('lt', $e, 0, true, $kp2, $nk);
        $b->at($kp2);
        $intg = self::seti($b, 'eq', $b->op('and', $m, $b->addi(self::shv($b, 'shl', $b->k(1), $s), -1)), 0);
        $keepv = $b->op('and', $b->op('and', $eq, $intg), self::seti($b, 'eq', $up2, 0));
        $b->mov($keep, $keepv);
        $b->at($nk);
        $b->op('add', $q, $up2, $q);
        $b->br($fin);

        $b->at($bump);
        $b->addi($d, 1, $d);
        $b->br($loop);

        $b->at($fin);
        $keepAtOne = $b->block();
        $pack = $b->block();
        $b->cbr('eq', $q, $e14, false, $keepAtOne, $pack);
        $b->at($keepAtOne);
        $b->mov($q, $e13);
        $b->addi($d, 1, $d);
        $b->mov($keep, $b->k(0));
        $b->at($pack);
        $w2 = $b->op('orr', $q, self::lsl($b, $b->addi($d, 1024), 48));
        $b->ret($b->op('orr', $w2, self::lsl($b, $keep, 60)));
    }

    // ── slow path: two 40-limb bignums (limb = 32 bits in a 64-bit slot) ──

    private function bigMul(LirBuilder $b): void
    {
        $p = $b->param();
        $c = $b->param();
        $mask = $b->k(self::MASK32);
        $carry = $b->k(0);
        $q = $b->f->newVreg();
        $b->mov($q, $p);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, self::LIMBS, true, $done, $body);
        $b->at($body);
        $t = $b->op('add', $b->op('mul', $b->ld($q, 0), $c), $carry);
        $b->st($b->op('and', $t, $mask), $q, 0);
        $b->mov($carry, self::lsr($b, $t, 32));
        $b->addi($q, 8, $q);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($done);
        $b->ret();
    }

    private function bigCmp(LirBuilder $b): void
    {
        $a = $b->param();
        $c = $b->param();
        $qa = $b->addi($a, self::BIG_BYTES - 8);
        $qc = $b->addi($c, self::BIG_BYTES - 8);
        $i = $b->k(self::LIMBS);
        $loop = $b->block();
        $body = $b->block();
        $diff = $b->block();
        $less = $b->block();
        $more = $b->block();
        $same = $b->block();
        $b->at($loop);
        $b->cbr('le', $i, 0, true, $same, $body);
        $b->at($body);
        $va = $b->ld($qa, 0);
        $vc = $b->ld($qc, 0);
        $adv = $b->block();
        $b->cbr('ne', $va, $vc, false, $diff, $adv);
        $b->at($adv);
        $b->addi($qa, -8, $qa);
        $b->addi($qc, -8, $qc);
        $b->addi($i, -1, $i);
        $b->br($loop);
        $b->at($diff);
        $b->cbr('lt', $va, $vc, false, $less, $more);
        $b->at($less);
        $b->ret($b->k(-1));
        $b->at($more);
        $b->ret($b->k(1));
        $b->at($same);
        $b->ret($b->k(0));
    }

    private function bigSub(LirBuilder $b): void
    {
        $a = $b->param();
        $c = $b->param();
        $mask = $b->k(self::MASK32);
        $borrow = $b->k(0);
        $qa = $b->f->newVreg();
        $qc = $b->f->newVreg();
        $b->mov($qa, $a);
        $b->mov($qc, $c);
        $i = $b->k(0);
        $loop = $b->block();
        $body = $b->block();
        $done = $b->block();
        $b->at($loop);
        $b->cbr('ge', $i, self::LIMBS, true, $done, $body);
        $b->at($body);
        $t = $b->op('sub', $b->op('sub', $b->ld($qa, 0), $b->ld($qc, 0)), $borrow);
        $b->mov($borrow, self::lsr($b, $t, 63));
        $b->st($b->op('and', $t, $mask), $qa, 0);
        $b->addi($qa, 8, $qa);
        $b->addi($qc, 8, $qc);
        $b->addi($i, 1, $i);
        $b->br($loop);
        $b->at($done);
        $b->ret();
    }

    /** `x * 2^n` into `$x` (n >= 0), 28 bits per pass. */
    private function mulPow2(LirBuilder $b, int $x, int $n): void
    {
        $loop = $b->block();
        $step = $b->block();
        $done = $b->block();
        $b->at($loop);
        $b->cbr('lt', $n, 28, true, $done, $step);
        $b->at($step);
        $b->call(self::BIG_MUL, [$x, $b->k(1 << 28)], false);
        $b->addi($n, -28, $n);
        $b->br($loop);
        $b->at($done);
        $b->call(self::BIG_MUL, [$x, self::shv($b, 'shl', $b->k(1), $n)], false);
    }

    /** `x * 10^n` into `$x` (n >= 0), 10^9 per pass. */
    private function mulPow10(LirBuilder $b, int $x, int $n): void
    {
        $loop = $b->block();
        $step = $b->block();
        $done = $b->block();
        $b->at($loop);
        $b->cbr('lt', $n, 9, true, $done, $step);
        $b->at($step);
        $b->call(self::BIG_MUL, [$x, $b->k(1000000000)], false);
        $b->addi($n, -9, $n);
        $b->br($loop);
        $b->at($done);
        $b->call(self::BIG_MUL, [$x, self::pow10($b, $n)], false);
    }

    /**
     * Dragon-style digits: A / B scaled into [1, 10) from d = k0 + 1 (always >= the true
     * exponent for a normal double, so only `A < B` ever needs fixing), 14 digits by
     * repeated subtraction, then a half-way test on 2 * remainder.
     */
    private function slow(LirBuilder $b): void
    {
        $m = $b->param();
        $e = $b->param();
        $k0 = $b->param();
        $e14 = $b->k(self::E14);
        $buf = $b->call('malloc', [$b->k(2 * self::BIG_BYTES)]);
        $b->call('memset', [$buf, $b->k(0), $b->k(2 * self::BIG_BYTES)], false);
        $a = $buf;
        $bb = $b->addi($buf, self::BIG_BYTES);
        $b->st($b->op('and', $m, $b->k(self::MASK32)), $a, 0);
        $b->st(self::lsr($b, $m, 32), $a, 8);
        $b->st($b->k(1), $bb, 0);
        $x = $b->f->newVreg();
        $n = $b->f->newVreg();
        $epos = $b->block();
        $eneg = $b->block();
        $ej = $b->block();
        $b->cbr('gt', $e, 0, true, $epos, $eneg);
        $b->at($epos);
        $b->mov($x, $a);
        $b->mov($n, $e);
        $b->br($ej);
        $b->at($eneg);
        $b->mov($x, $bb);
        $b->mov($n, $b->op('sub', $b->k(0), $e));
        $b->at($ej);
        $this->mulPow2($b, $x, $n);
        $d = $b->f->newVreg();
        $b->mov($d, $b->addi($k0, 1));
        $dpos = $b->block();
        $dneg = $b->block();
        $dj = $b->block();
        $b->cbr('gt', $d, 0, true, $dpos, $dneg);
        $b->at($dpos);
        $b->mov($x, $bb);
        $b->mov($n, $d);
        $b->br($dj);
        $b->at($dneg);
        $b->mov($x, $a);
        $b->mov($n, $b->op('sub', $b->k(0), $d));
        $b->at($dj);
        $this->mulPow10($b, $x, $n);

        $fix = $b->block();
        $fixStep = $b->block();
        $digits = $b->block();
        $ten = $b->k(10);
        $b->at($fix);
        $c0 = $b->call(self::BIG_CMP, [$a, $bb]);
        $b->cbr('lt', $c0, 0, true, $fixStep, $digits);
        $b->at($fixStep);
        $b->call(self::BIG_MUL, [$a, $ten], false);
        $b->addi($d, -1, $d);
        $b->br($fix);

        $b->at($digits);
        $nn = $b->k(0);
        $i = $b->k(0);
        $dl = $b->block();
        $dbody = $b->block();
        $dmul = $b->block();
        $dsub = $b->block();
        $dsubStep = $b->block();
        $dnext = $b->block();
        $ddone = $b->block();
        $dg = $b->f->newVreg();
        $b->at($dl);
        $b->cbr('ge', $i, 14, true, $ddone, $dbody);
        $b->at($dbody);
        $b->cbr('gt', $i, 0, true, $dmul, $dsub);
        $b->at($dmul);
        $b->call(self::BIG_MUL, [$a, $ten], false);
        $b->at($dsub);
        $b->mov($dg, $b->k(0));
        $sl = $b->block();
        $b->at($sl);
        $c1 = $b->call(self::BIG_CMP, [$a, $bb]);
        $b->cbr('lt', $c1, 0, true, $dnext, $dsubStep);
        $b->at($dsubStep);
        $b->call(self::BIG_SUB, [$a, $bb], false);
        $b->addi($dg, 1, $dg);
        $b->br($sl);
        $b->at($dnext);
        $b->mov($nn, $b->op('add', $b->op('mul', $nn, $ten), $dg));
        $b->addi($i, 1, $i);
        $b->br($dl);

        $b->at($ddone);
        $b->call(self::BIG_MUL, [$a, $b->k(2)], false);
        $c2 = $b->call(self::BIG_CMP, [$a, $bb]);
        $b->call('free', [$buf], false);
        $odd = $b->op('and', $nn, $b->k(1));
        $up = $b->op('orr', self::seti($b, 'gt', $c2, 0), $b->op('and', self::seti($b, 'eq', $c2, 0), $odd));
        $b->op('add', $nn, $up, $nn);
        $wrap = $b->block();
        $pack = $b->block();
        $b->cbr('eq', $nn, $e14, false, $wrap, $pack);
        $b->at($wrap);
        $b->mov($nn, $b->k(self::E13));
        $b->addi($d, 1, $d);
        $b->at($pack);
        $b->ret($b->op('orr', $nn, self::lsl($b, $b->addi($d, 1024), 48)));
    }

    // ── ftoa_buf ──────────────────────────────────────────────────────

    /**
     * `short_*(bits, buf)`: a double that is a short decimal (`m / 10^k` exactly, m < 2^52: the fewest fraction digits k
     * with `(float)m / 10^k` the double, the `__mc_dtoa` fast path, fuzzed against php's json_encode there) written at
     * `buf` as `[-]digits[.digits]` (at most 18 bytes): the length, | 256 when a fraction was written; -1 for anything
     * else. `_J`: json / var_export's shortest form, 1e-4 <= |x| < 1e15. `_P`: echo's precision 14, 1e-4 <= |x| < 1e14 and
     * at most 14 digits (the 14-digit rounding of such a double is m itself, trailing zeros stripped).
     */
    private function short(LirBuilder $b, bool $p14): void
    {
        $bits = $b->param();
        $buf = $b->param();
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('bitsf', $d, [$bits]));
        $a = $b->f->newFvreg();
        $b->emit(new LirOp('fabs', $a, [$d]));
        $slow = $b->block();
        $r1 = $b->block();
        $r2 = $b->block();
        $b->cbr('ge', $a, $this->fk($b, 0.0001), false, $r1, $slow);
        $b->at($r1);
        $b->cbr('ge', $a, $this->fk($b, $p14 ? 1.0e14 : 1.0e15), false, $slow, $r2);
        $b->at($r2);
        $p = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $p, [], \__float_bits(1.0)));
        $ten = $this->fk($b, 10.0);
        $half = $this->fk($b, 0.5);
        $lim = $this->fk($b, 4503599627370496.0);
        $k = $b->k(0);
        $m = $b->f->newVreg();
        $loop = $b->block();
        $l1 = $b->block();
        $l2 = $b->block();
        $l3 = $b->block();
        $next = $b->block();
        $found = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('gt', $k, 15, true, $slow, $l1);
        $b->at($l1);
        $t = $b->f->newFvreg();
        $b->emit(new LirOp('fmul', $t, [$a, $p]));
        $b->cbr('ge', $t, $lim, false, $slow, $l2);
        $b->at($l2);
        $th = $b->f->newFvreg();
        $b->emit(new LirOp('fadd', $th, [$t, $half]));
        $b->emit(new LirOp('f2i', $m, [$th]));
        $mf = $b->f->newFvreg();
        $b->emit(new LirOp('i2f', $mf, [$m]));
        $b->cbr('eq', $mf, $t, false, $l3, $next);
        $b->at($l3);
        $back = $b->f->newFvreg();
        $b->emit(new LirOp('fdiv', $back, [$mf, $p], 1));
        $b->cbr('eq', $back, $a, false, $found, $next);
        $b->at($next);
        $b->emit(new LirOp('fmul', $p, [$p, $ten]));
        $b->addi($k, 1, $k);
        $b->br($loop);
        $b->at($found);
        // trailing zeros of the fraction dropped
        $strip = $b->block();
        $s1 = $b->block();
        $s2 = $b->block();
        $emit = $b->block();
        $tenI = $b->k(10);
        $b->br($strip);
        $b->at($strip);
        $b->cbr('eq', $k, 0, true, $emit, $s1);
        $b->at($s1);
        $q = $b->f->newVreg();
        $b->emit(new LirOp('div', $q, [$m, $tenI], 1));
        $b->cbr('ne', $b->op('sub', $m, $b->op('mul', $q, $tenI)), 0, true, $emit, $s2);
        $b->at($s2);
        $b->mov($m, $q);
        $b->addi($k, -1, $k);
        $b->br($strip);
        $b->at($emit);
        $neg = self::lsr($b, $bits, 63);
        $L = self::digitCount($b, $m);
        $body = $b->f->newVreg();
        $int = $b->block();
        $frac = $b->block();
        $sized = $b->block();
        $b->cbr('eq', $k, 0, true, $int, $frac);
        $b->at($int);
        $b->mov($body, $L);
        $b->br($sized);
        $b->at($frac);
        // `L + 1` digits and a dot, or `0.` and k digits
        $big = $b->block();
        $small = $b->block();
        $b->cbr('gt', $L, $k, false, $big, $small);
        $b->at($big);
        $b->mov($body, $b->addi($L, 1));
        $b->br($sized);
        $b->at($small);
        $b->mov($body, $b->addi($k, 2));
        $b->at($sized);
        if ($p14) {
            $fits = $b->block();
            $b->cbr('gt', $L, 14, true, $slow, $fits);
            $b->at($fits);
        }
        $start = $b->op('add', $buf, $neg);
        self::digits($b, $b->op('add', $start, $body), $m, $k);
        $sgn = $b->block();
        $tail = $b->block();
        $b->cbr('ne', $neg, 0, true, $sgn, $tail);
        $b->at($sgn);
        $b->stb($b->k(0x2d), $buf);
        $b->at($tail);
        $total = $b->op('add', $body, $neg);
        $int = $b->block();
        $frac2 = $b->block();
        $b->cbr('eq', $k, 0, true, $int, $frac2);
        $b->at($int);
        $b->ret($total);
        $b->at($frac2);
        $b->ret($b->op('orr', $total, $b->k(256)));
        $b->at($slow);
        $b->ret($b->k(-1));
    }

    private function fk(LirBuilder $b, float $v): int
    {
        $d = $b->f->newFvreg();
        $b->emit(new LirOp('fconst', $d, [], \__float_bits($v)));
        return $d;
    }

    /** Decimal digits of `$n` (0 <= n < 2^63): 1..19. */
    public static function digitCount(LirBuilder $b, int $n): int
    {
        $cnt = $b->k(1);
        $p = $b->k(10);
        $loop = $b->block();
        $more = $b->block();
        $done = $b->block();
        $step = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('ge', $cnt, 19, true, $done, $more);
        $b->at($more);
        $b->cbr('lt', $n, $p, false, $done, $step);
        $b->at($step);
        $b->op('mul', $p, $b->k(10), $p);
        $b->addi($cnt, 1, $cnt);
        $b->br($loop);
        $b->at($done);
        return $cnt;
    }

    /**
     * The digits of `$n` (>= 0) written backwards, ending just before `$end`, with a `.` before the last `$k` of them
     * (and a leading `0.` / zeros when `$n` has no more than `$k` digits). `$n` is consumed.
     */
    public static function digits(LirBuilder $b, int $end, int $n, int $k): void
    {
        $q = $b->f->newVreg();
        $b->mov($q, $end);
        $w = $b->k(0);
        $ten = $b->k(10);
        $loop = $b->block();
        $dot = $b->block();
        $dig = $b->block();
        $more = $b->block();
        $tail = $b->block();
        $done = $b->block();
        $b->br($loop);
        $b->at($loop);
        $b->cbr('eq', $w, $k, false, $dot, $dig);
        $b->at($dot);
        $nodot = $b->block();
        $put = $b->block();
        $b->cbr('eq', $k, 0, true, $nodot, $put);
        $b->at($put);
        $b->addi($q, -1, $q);
        $b->stb($b->k(0x2e), $q);
        $b->at($nodot);
        $b->at($dig);
        $d = $b->f->newVreg();
        $b->emit(new LirOp('div', $d, [$n, $ten], 1));
        $b->addi($q, -1, $q);
        $b->stb($b->addi($b->op('sub', $n, $b->op('mul', $d, $ten)), 0x30), $q);
        $b->mov($n, $d);
        $b->addi($w, 1, $w);
        $b->cbr('ne', $n, 0, true, $loop, $more);
        $b->at($more);
        // out of digits: zeros until the `.` and one before it
        $b->cbr('gt', $w, $k, false, $done, $tail);
        $b->at($tail);
        $b->br($loop);
        $b->at($done);
    }

    private function ftoaBuf(LirBuilder $b): void
    {
        $x = $b->fparam();
        $buf = $b->param();
        $bits = $b->f->newVreg();
        $b->emit(new LirOp('fbits', $bits, [$x]));
        // a short decimal (`0.5`, `1999.99`) without the 14-digit rounding
        $sh = $b->call(self::SHORT_P, [$bits, $buf]);
        $isShort = $b->block();
        $gen = $b->block();
        $b->cbr('ge', $sh, 0, true, $isShort, $gen);
        $b->at($isShort);
        $b->ret($b->op('and', $sh, $b->k(255)));
        $b->at($gen);
        $neg = self::lsr($b, $bits, 63);
        $ab = $b->op('and', $bits, $b->k(\PHP_INT_MAX));
        $ef = self::lsr($b, $ab, 52);
        $mant = $b->op('and', $ab, $b->k((1 << 52) - 1));
        $p = $b->f->newVreg();
        $b->mov($p, $buf);
        $nan = $b->block();
        $sign = $b->block();
        $b->cbr('eq', $ef, 2047, true, $nan, $sign);
        $nan2 = $b->block();
        $b->at($nan);
        $b->cbr('ne', $mant, 0, true, $nan2, $sign);
        $b->at($nan2);
        self::putBytes($b, $buf, 'NAN');
        $b->ret($b->k(3));
        $b->at($sign);
        // reached from the first test with ef != 2047, or from $nan with mant == 0 (INF)
        $minus = $b->block();
        $afterSign = $b->block();
        $b->cbr('ne', $neg, 0, true, $minus, $afterSign);
        $b->at($minus);
        $b->stb($b->k(45), $p);
        $b->addi($p, 1, $p);
        $b->at($afterSign);
        $inf = $b->block();
        $notInf = $b->block();
        $b->cbr('eq', $ef, 2047, true, $inf, $notInf);
        $b->at($inf);
        self::putBytes($b, $p, 'INF');
        $b->ret($b->op('sub', $b->addi($p, 3), $buf));
        $b->at($notInf);
        $zero = $b->block();
        $nz = $b->block();
        $b->cbr('eq', $ab, 0, true, $zero, $nz);
        $b->at($zero);
        $b->stb($b->k(48), $p);
        $b->ret($b->op('sub', $b->addi($p, 1), $buf));
        $b->at($nz);
        $m = $b->f->newVreg();
        $e = $b->f->newVreg();
        $sub = $b->block();
        $norm = $b->block();
        $mj = $b->block();
        $b->cbr('eq', $ef, 0, true, $sub, $norm);
        $b->at($sub);
        $b->mov($m, $mant);
        $b->mov($e, $b->k(-1074));
        $b->br($mj);
        $b->at($norm);
        $b->mov($m, $b->op('orr', $mant, $b->k(1 << 52)));
        $b->mov($e, $b->addi($ef, -1075));
        $b->at($mj);
        $w = $b->call(self::DTOA14, [$m, $e]);
        $n = $b->f->newVreg();
        $b->mov($n, $b->op('and', $w, $b->k((1 << 48) - 1)));
        $d = $b->op('sub', $b->op('and', self::lsr($b, $w, 48), $b->k(2047)), $b->k(1024));
        $keep = $b->op('and', self::lsr($b, $w, 60), $b->k(1));
        $nd = $b->k(14);
        $ten = $b->k(10);
        $stripStep = $b->block();
        $emit = $b->block();
        $stripChk = $b->block();
        $b->cbr('ne', $keep, 0, true, $emit, $stripChk);
        $b->at($stripChk);
        $q = self::divk($b, $n, $ten);
        $rem = $b->op('sub', $n, $b->op('mul', $q, $ten));
        $b->cbr('ne', $rem, 0, true, $emit, $stripStep);
        $b->at($stripStep);
        $b->mov($n, $q);
        $b->addi($nd, -1, $nd);
        $b->br($stripChk);

        // digits at buf + 40 .. buf + 40 + nd
        $b->at($emit);
        $digs = $b->addi($buf, 40);
        $dp = $b->op('add', $digs, $nd);
        $j = $b->f->newVreg();
        $b->mov($j, $nd);
        $dl = $b->block();
        $dbody = $b->block();
        $dd = $b->block();
        $b->at($dl);
        $b->cbr('le', $j, 0, true, $dd, $dbody);
        $b->at($dbody);
        $q2 = self::divk($b, $n, $ten);
        $dg = $b->op('sub', $n, $b->op('mul', $q2, $ten));
        $b->addi($dp, -1, $dp);
        $b->stb($b->addi($dg, 48), $dp);
        $b->mov($n, $q2);
        $b->addi($j, -1, $j);
        $b->br($dl);
        $b->at($dd);

        $sci = $b->block();
        $fixed = $b->block();
        $fneg = $b->block();
        $fpos = $b->block();
        $chkHi = $b->block();
        $b->cbr('lt', $b->addi($d, 4), 0, true, $sci, $chkHi);
        $b->at($chkHi);
        $b->cbr('ge', $d, 14, true, $sci, $fixed);

        // scientific: D.DDDE+X
        $b->at($sci);
        $b->stb($b->ldb($digs), $p);
        $b->stb($b->k(46), $b->addi($p, 1));
        $b->addi($p, 2, $p);
        $multi = $b->block();
        $single = $b->block();
        $mj2 = $b->block();
        $b->cbr('gt', $nd, 1, true, $multi, $single);
        $b->at($multi);
        $rest = $b->addi($nd, -1);
        $b->call('memcpy', [$p, $b->addi($digs, 1), $rest], false);
        $b->op('add', $p, $rest, $p);
        $b->br($mj2);
        $b->at($single);
        $b->stb($b->k(48), $p);
        $b->addi($p, 1, $p);
        $b->at($mj2);
        $b->stb($b->k(69), $p);
        $dneg = $b->block();
        $dpos = $b->block();
        $ej = $b->block();
        $a = $b->f->newVreg();
        $b->cbr('lt', $d, 0, true, $dneg, $dpos);
        $b->at($dneg);
        $b->stb($b->k(45), $b->addi($p, 1));
        $b->mov($a, $b->op('sub', $b->k(0), $d));
        $b->br($ej);
        $b->at($dpos);
        $b->stb($b->k(43), $b->addi($p, 1));
        $b->mov($a, $d);
        $b->at($ej);
        $b->addi($p, 2, $p);
        $el = $b->op('add', $b->op('add', $b->k(1), self::seti($b, 'ge', $a, 10)), self::seti($b, 'ge', $a, 100));
        $q3 = $b->op('add', $p, $el);
        $k = $b->f->newVreg();
        $b->mov($k, $el);
        $xl = $b->block();
        $xb = $b->block();
        $xd = $b->block();
        $b->at($xl);
        $b->cbr('le', $k, 0, true, $xd, $xb);
        $b->at($xb);
        $a2 = self::divk($b, $a, $ten);
        $dg2 = $b->op('sub', $a, $b->op('mul', $a2, $ten));
        $b->addi($q3, -1, $q3);
        $b->stb($b->addi($dg2, 48), $q3);
        $b->mov($a, $a2);
        $b->addi($k, -1, $k);
        $b->br($xl);
        $b->at($xd);
        $b->op('add', $p, $el, $p);
        $b->ret($b->op('sub', $p, $buf));

        // fixed
        $b->at($fixed);
        $b->cbr('lt', $d, 0, true, $fneg, $fpos);
        $b->at($fneg);
        $b->stb($b->k(48), $p);
        $b->stb($b->k(46), $b->addi($p, 1));
        $b->addi($p, 2, $p);
        $zk = $b->op('sub', $b->k(-1), $d);
        $zl = $b->block();
        $zb = $b->block();
        $zd = $b->block();
        $b->at($zl);
        $b->cbr('le', $zk, 0, true, $zd, $zb);
        $b->at($zb);
        $b->stb($b->k(48), $p);
        $b->addi($p, 1, $p);
        $b->addi($zk, -1, $zk);
        $b->br($zl);
        $b->at($zd);
        $b->call('memcpy', [$p, $digs, $nd], false);
        $b->op('add', $p, $nd, $p);
        $b->ret($b->op('sub', $p, $buf));

        $b->at($fpos);
        $ip = $b->addi($d, 1);
        $whole = $b->block();
        $frac = $b->block();
        $b->cbr('le', $nd, $ip, false, $whole, $frac);
        $b->at($whole);
        $b->call('memcpy', [$p, $digs, $nd], false);
        $b->op('add', $p, $nd, $p);
        $pad = $b->op('sub', $ip, $nd);
        $pl = $b->block();
        $pb = $b->block();
        $pd = $b->block();
        $b->at($pl);
        $b->cbr('le', $pad, 0, true, $pd, $pb);
        $b->at($pb);
        $b->stb($b->k(48), $p);
        $b->addi($p, 1, $p);
        $b->addi($pad, -1, $pad);
        $b->br($pl);
        $b->at($pd);
        $b->ret($b->op('sub', $p, $buf));
        $b->at($frac);
        $b->call('memcpy', [$p, $digs, $ip], false);
        $b->op('add', $p, $ip, $p);
        $b->stb($b->k(46), $p);
        $b->addi($p, 1, $p);
        $tail = $b->op('sub', $nd, $ip);
        $b->call('memcpy', [$p, $b->op('add', $digs, $ip), $tail], false);
        $b->op('add', $p, $tail, $p);
        $b->ret($b->op('sub', $p, $buf));
    }
}
