<?php

/**
 * Runtime printf-family format engine. `sprintf`/`printf` with a LITERAL format
 * are inlined by the compiler ({@see EmitLlvmBuiltins::biSprintf}); a RUNTIME
 * (variable) format, and every `v*printf` / `fprintf`, routes here.
 *
 * `__mc_format` parses the PHP spec `%[argnum$][flags][width][.precision]conv`
 * itself — positional args, the `'X` custom pad char, and `%b` (binary) have no
 * C printf equivalent — and drives one `__mc_fmt_int/float/str` codegen builtin
 * (a single-conversion snprintf) per conversion. `%e`/`%g` get PHP's minimum-
 * width exponent via `__mc_fix_exp`. Verified byte-identical to php 8.5 sprintf.
 */

/** Left/right pad $s to $width with a single-byte $pad. */
function __mc_pad(string $s, int $width, string $pad, bool $left): string
{
    $len = \strlen($s);
    if ($len >= $width || $pad === '') {
        return $s;
    }
    $fill = \str_repeat($pad, $width - $len);
    return $left ? ($s . $fill) : ($fill . $s);
}

/**
 * `%d` with at most a sign, a width and a zero / space pad (not both `-` and `0`): the digits, then the pad (C's output
 * for these). Also what the native backend calls for such a conversion of a literal format ({@see \Compile\Native\LowerBuiltins}).
 */
function __mc_fmt_d(int $iv, int $width, bool $zero, bool $left, bool $plus): string
{
    $piece = $plus && $iv >= 0 ? '+' . (string)$iv : (string)$iv;
    $len = \strlen($piece);
    if ($width <= $len) {
        return $piece;
    }
    if ($left || !$zero) {
        return \__mc_pad($piece, $width, ' ', $left);
    }
    if ($iv < 0 || $plus) {
        return $piece[0] . \str_repeat('0', $width - $len) . \substr($piece, 1);
    }
    return \str_repeat('0', $width - $len) . $piece;
}

/**
 * `%f` / `%F` by the C format `$core` (flags, width, precision, conversion; no custom pad). PHP prints negative zero
 * as `0` (C's snprintf keeps the sign bit), and a non-finite float as NaN / INF / -INF, ignoring width, sign and precision.
 */
function __mc_fmt_f(string $core, float $fv): string
{
    if ($fv === 0.0) { $fv = 0.0; }
    return ($fv !== $fv || $fv - $fv !== 0.0)
        ? ($fv !== $fv ? 'NaN' : ($fv < 0.0 ? '-INF' : 'INF'))
        : \__mc_fmt_float($core, $fv);
}

/**
 * Format $args against the PHP printf spec $fmt.
 * @param array<int,mixed> $args
 */
function __mc_format(string $fmt, array $args): string
{
    $out = '';
    $n = \strlen($fmt);
    $i = 0;
    $seq = 0; // next sequential (non-positional) arg
    while ($i < $n) {
        // the literal run up to the next `%`, appended whole
        $q = \strpos($fmt, '%', $i);
        if ($q === false) {
            $out .= $i === 0 ? $fmt : \substr($fmt, $i);
            break;
        }
        if ($q > $i) {
            $out .= \substr($fmt, $i, $q - $i);
            $i = $q;
        }
        $j = $i + 1;
        if ($j < $n && \ord($fmt[$j]) === 37) {
            $out .= '%';
            $i = $j + 1;
            continue;
        }
        // argnum$  (positional): digits then '$'
        $argnum = -1;
        $k = $j;
        $num = '';
        while ($k < $n && \ord($fmt[$k]) >= 48 && \ord($fmt[$k]) <= 57) {
            $num .= $fmt[$k];
            $k = $k + 1;
        }
        if ($num !== '' && $k < $n && \ord($fmt[$k]) === 36) {
            $argnum = \intval($num) - 1;
            $j = $k + 1;
        }
        // flags
        $left = false;
        $plus = false;
        $zero = false;
        $pad = ' ';
        while ($j < $n) {
            $c = \ord($fmt[$j]);
            if ($c === 45) { $left = true; $j = $j + 1; }
            elseif ($c === 43) { $plus = true; $j = $j + 1; }
            elseif ($c === 32) { $j = $j + 1; } // PHP's space is the default pad, not C sign-space
            elseif ($c === 48) { $zero = true; $pad = '0'; $j = $j + 1; }
            elseif ($c === 39 && $j + 1 < $n) { $pad = $fmt[$j + 1]; $j = $j + 2; }
            else { break; }
        }
        // width
        $width = 0;
        while ($j < $n && \ord($fmt[$j]) >= 48 && \ord($fmt[$j]) <= 57) {
            $width = $width * 10 + (\ord($fmt[$j]) - 48);
            $j = $j + 1;
        }
        // .precision
        $hasPrec = false;
        $prec = '';
        if ($j < $n && \ord($fmt[$j]) === 46) {
            $hasPrec = true;
            $j = $j + 1;
            while ($j < $n && \ord($fmt[$j]) >= 48 && \ord($fmt[$j]) <= 57) {
                $prec .= $fmt[$j];
                $j = $j + 1;
            }
        }
        // C's `l` modifier is accepted and ignored
        if ($j < $n && \ord($fmt[$j]) === 108) { $j = $j + 1; }
        if ($j >= $n) { throw new \ValueError('Missing format specifier at end of string'); }
        $conv = $fmt[$j];
        $cv = \ord($conv);
        $j = $j + 1;
        $i = $j;
        // pick the arg (positional or the next sequential)
        $ai = ($argnum >= 0) ? $argnum : $seq;
        if ($argnum < 0) { $seq = $seq + 1; }
        $arg = ($ai >= 0 && $ai < \count($args)) ? $args[$ai] : null;

        // A custom pad char (anything but space/zero) has no C printf form —
        // format the core WITHOUT width, then pad by hand. Standard space/zero
        // padding + sign + width goes straight through snprintf.
        $custom = $pad !== ' ' && $pad !== '0';
        $precPart = $hasPrec ? ('.' . $prec) : '';
        $signPart = $plus ? '+' : '';
        $val = $out; // placeholder, reassigned below
        $piece = '';

        if ($cv === 98) {
            // binary — no C conversion; width/pad applies to the digit string
            $piece = \decbin((int)$arg);
        } elseif ($cv === 115 && !$custom && !$hasPrec && !$zero && \is_string($arg)) {
            // a string with at most a width: padded here, no C format built
            $piece = $width > \strlen($arg) ? \__mc_pad($arg, $width, ' ', $left) : $arg;
        } elseif (($cv === 100 || $cv === 105) && !$custom && !$hasPrec && !($left && $zero)) {
            $piece = \__mc_fmt_d(\is_int($arg) ? $arg : (int)$arg, $width, $zero, $left, $plus);
        } elseif ($cv === 115) {
            $cfmt = $custom ? ('%' . $precPart . 's') : ('%' . ($left ? '-' : '') . $width . $precPart . 's');
            $piece = \__mc_fmt_str($cfmt, $arg);
        } elseif ($cv === 102 || $cv === 70) {
            // PHP prints negative zero as `0` (C's snprintf keeps the sign bit) —
            // normalise -0.0 to +0.0 before formatting.
            $core = $custom
                ? ('%' . $signPart . $precPart . $conv)
                : ('%' . ($left ? '-' : '') . $signPart . ($zero ? '0' : '') . $width . $precPart . $conv);
            $piece = \__mc_fmt_f($core, (float)$arg);
        } elseif ($cv === 101 || $cv === 69 || $cv === 103 || $cv === 71) {
            // Exponent conversions: snprintf gives C's 2-digit exponent (`e+04`),
            // which __mc_fix_exp shrinks to PHP's minimum (`e+4`). That changes the
            // string length, so width padding MUST come AFTER — format the core
            // WITHOUT width, fix the exponent, then pad by hand (else a C-padded
            // field loses a space when the exponent shrinks).
            $ev = (float)$arg;
            // %e/%E drop a negative zero's sign like %f; %g/%G KEEP it (`-0`).
            if ($ev === 0.0 && ($cv === 101 || $cv === 69)) { $ev = 0.0; }
            $core = '%' . $signPart . $precPart . $conv;
            $nonFinite = $ev !== $ev || $ev - $ev !== 0.0;
            $piece = $nonFinite
                ? ($ev !== $ev ? 'NaN' : ($ev < 0.0 ? '-INF' : 'INF'))
                : \__mc_fix_exp(\__mc_fmt_float($core, $ev));
            // PHP keeps a fractional digit on an integral %g/%G mantissa in exponent form.
            if ($conv === 'g' || $conv === 'G') {
                $exp = \strpos($piece, $conv === 'g' ? 'e' : 'E');
                if ($exp !== false && \strpos($piece, '.') === false) {
                    $piece = \substr($piece, 0, $exp) . '.0' . \substr($piece, $exp);
                }
            }
            if ($width > 0 && !$nonFinite) {
                $pc = $custom ? $pad[0] : (($zero && !$left) ? '0' : ' ');
                if ($pc === '0' && ($piece[0] === '-' || $piece[0] === '+')) {
                    $piece = $piece[0] . \__mc_pad(\substr($piece, 1), $width - 1, $pc, false);
                } else {
                    $piece = \__mc_pad($piece, $width, $pc, $left);
                }
            }
        } elseif ($cv === 99) {
            $piece = \__mc_fmt_str('%s', \chr((int)$arg));
        } elseif ($cv === 37) {
            $piece = '%'; // `%5%`: takes an argument, no width
        } else {
            // integer conversions
            $cc = 'lld';
            if ($cv === 117) { $cc = 'llu'; }
            elseif ($cv === 120) { $cc = 'llx'; }
            elseif ($cv === 88) { $cc = 'llX'; }
            elseif ($cv === 111) { $cc = 'llo'; }
            elseif ($cv === 100 || $cv === 105) { $cc = 'lld'; }
            else {
                throw new \ValueError('Unknown format specifier "' . $conv . '"');
            }
            $core = $custom
                ? ('%' . $signPart . $precPart . $cc)
                : ('%' . ($left ? '-' : '') . $signPart . ($zero ? '0' : '') . $width . $precPart . $cc);
            $piece = \__mc_fmt_int($core, $arg);
        }
        $isExp = ($cv === 101 || $cv === 69 || $cv === 103 || $cv === 71);
        $nonFinitePiece = ($cv === 102 || $cv === 70 || $isExp)
            && ($piece === 'NaN' || $piece === 'INF' || $piece === '-INF');
        if ($nonFinitePiece) {
            // width / pad do not apply to NaN and INF
        } elseif ($custom && $width > 0 && !$isExp) {
            // e/E/g/G already padded above (after the exponent fix)
            $piece = \__mc_pad($piece, $width, $pad[0], $left);
        } elseif (($cv === 98) && $width > 0) {
            // %b without a custom pad still honours width via the flag pad
            $piece = \__mc_pad($piece, $width, ($pad === '0') ? '0' : ' ', $left);
        }
        $out .= $piece;
    }
    return $out;
}

/**
 * sprintf with the args in an array.
 * @param array<int,mixed> $args
 */
function vsprintf(string $format, #[\Manticore\Attr\CellArg] array $args): string
{
    return \__mc_format($format, $args);
}

/**
 * printf with the args in an array; returns the byte count.
 * @param array<int,mixed> $args
 */
function vprintf(string $format, #[\Manticore\Attr\CellArg] array $args): int
{
    $s = \__mc_format($format, $args);
    echo $s;
    return \strlen($s);
}

/**
 * Write a formatted string to $stream; returns the byte count.
 *
 * ⚠ `#[CellArg]`, like every other entry point here. A variadic collects its
 * arguments into an array, and a HOMOGENEOUS one (`fprintf($f, "%d", 5)`) packs
 * them RAW — while `__mc_format` reads cells. Without the attribute the raw int
 * was unboxed as a tagged word and every single-int fprintf printed 0; two args
 * of different types happened to work, because a heterogeneous literal boxes.
 *
 * @param mixed ...$args
 */
function fprintf(\Resource $stream, string $format, #[\Manticore\Attr\CellArg] ...$args): int
{
    return \fwrite($stream, \__mc_format($format, $args));
}

/**
 * fprintf with the args in an array.
 * @param array<int,mixed> $args
 */
function vfprintf(\Resource $stream, string $format, #[\Manticore\Attr\CellArg] array $args): int
{
    return \fwrite($stream, \__mc_format($format, $args));
}
