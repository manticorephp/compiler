<?php

namespace Compile\Native;

/**
 * Signed 64-bit division by a constant as a multiply-high (Hacker's Delight 10-1).
 * PHP ints overflow to float, so every wrapping step goes through the w* helpers.
 */
final class MagicDiv
{
    /** @return array{int, int} [M, shift] for `d` with |d| >= 2, d != PHP_INT_MIN */
    public static function magic(int $d): array
    {
        $two63 = \PHP_INT_MIN;
        $ad = $d < 0 ? -$d : $d;
        $t = self::wadd($two63, $d < 0 ? 1 : 0);
        $anc = self::wsub(self::wsub($t, 1), self::urem($t, $ad));
        $p = 63;
        $q1 = self::udiv($two63, $anc);
        $r1 = self::urem($two63, $anc);
        $q2 = self::udiv($two63, $ad);
        $r2 = self::urem($two63, $ad);
        do {
            $p++;
            $q1 <<= 1;
            $r1 <<= 1;
            if (!self::ult($r1, $anc)) {
                $q1 = self::wadd($q1, 1);
                $r1 = self::wsub($r1, $anc);
            }
            $q2 <<= 1;
            $r2 <<= 1;
            if (!self::ult($r2, $ad)) {
                $q2 = self::wadd($q2, 1);
                $r2 = self::wsub($r2, $ad);
            }
            $delta = self::wsub($ad, $r2);
        } while (self::ult($q1, $delta) || ($q1 === $delta && $r1 === 0));
        $m = self::wadd($q2, 1);
        return [$d < 0 ? self::wsub(0, $m) : $m, $p - 64];
    }

    /** Exact high 64 bits of the signed 128-bit product (test oracle, GMP-free). */
    public static function smulh(int $a, int $b): int
    {
        $neg = ($a < 0) !== ($b < 0);
        $x = $a < 0 ? self::wsub(0, $a) : $a;
        $y = $b < 0 ? self::wsub(0, $b) : $b;
        $x0 = $x & 0xFFFFFFFF;
        $x1 = ($x >> 32) & 0xFFFFFFFF;
        $y0 = $y & 0xFFFFFFFF;
        $y1 = ($y >> 32) & 0xFFFFFFFF;
        $p00 = self::umul32($x0, $y0);
        $mid = self::wadd(self::umul32($x1, $y0), ($p00 >> 32) & 0xFFFFFFFF);
        $mid2 = self::wadd(self::umul32($x0, $y1), $mid & 0xFFFFFFFF);
        $hi = self::wadd(self::wadd(self::umul32($x1, $y1), ($mid >> 32) & 0xFFFFFFFF), ($mid2 >> 32) & 0xFFFFFFFF);
        $lo = ($mid2 << 32) | ($p00 & 0xFFFFFFFF);
        if (!$neg) {
            return $hi;
        }
        $nhi = ~$hi;
        return $lo === 0 ? self::wadd($nhi, 1) : $nhi;
    }

    /** 32x32 → up to 64 unsigned bits, wrapped into a PHP int. */
    private static function umul32(int $a, int $b): int
    {
        $al = $a & 0xFFFF;
        $ah = $a >> 16;
        return self::wadd($al * $b, ($ah * $b) << 16);
    }

    public static function wadd(int $a, int $b): int
    {
        $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);
        $hi = ($a >> 32) + ($b >> 32) + ($lo >> 32);
        return ($hi << 32) | ($lo & 0xFFFFFFFF);
    }

    public static function wsub(int $a, int $b): int
    {
        return self::wadd($a, self::wadd(~$b, 1));
    }

    public static function ult(int $a, int $b): bool
    {
        return ($a ^ \PHP_INT_MIN) < ($b ^ \PHP_INT_MIN);
    }

    public static function udiv(int $n, int $d): int
    {
        if ($d < 0) {
            return self::ult($n, $d) ? 0 : 1;
        }
        if ($n >= 0) {
            return \intdiv($n, $d);
        }
        $q = \intdiv(($n >> 1) & \PHP_INT_MAX, $d) << 1;
        $r = self::wsub($n, self::wmul($q, $d));
        return self::ult($r, $d) ? $q : self::wadd($q, 1);
    }

    public static function urem(int $n, int $d): int
    {
        return self::wsub($n, self::wmul(self::udiv($n, $d), $d));
    }

    /** Low 64 bits of a·b (shift-and-add; never leaves int). */
    private static function wmul(int $a, int $b): int
    {
        $r = 0;
        while ($b !== 0) {
            if (($b & 1) !== 0) {
                $r = self::wadd($r, $a);
            }
            $a <<= 1;
            $b = ($b >> 1) & \PHP_INT_MAX;
        }
        return $r;
    }
}
