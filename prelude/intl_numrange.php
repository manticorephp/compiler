<?php
/** ext/intl IntlNumberRangeFormatter (php 8.6) over ICU's unumrf_* (ICU 63+). */

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_openForSkeletonWithCollapseAndIdentityFallback')]
function __mc_icu_unumrf_open(\Ffi\Ptr $skeleton, #[\Ffi\CType('int')] int $len, #[\Ffi\CType('int')] int $collapse,
    #[\Ffi\CType('int')] int $fallback, string $locale, \Ffi\Ptr $parseError, \Ffi\Ptr $err): \Ffi\Ptr {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_close')]
function __mc_icu_unumrf_close(\Ffi\Ptr $fmt): void {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_openResult')]
function __mc_icu_unumrf_openResult(\Ffi\Ptr $err): \Ffi\Ptr {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_closeResult')]
function __mc_icu_unumrf_closeResult(\Ffi\Ptr $result): void {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_formatDoubleRange')]
function __mc_icu_unumrf_formatDoubleRange(\Ffi\Ptr $fmt, #[\Ffi\CType('double')] float $first,
    #[\Ffi\CType('double')] float $second, \Ffi\Ptr $result, \Ffi\Ptr $err): void {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_formatDecimalRange')]
function __mc_icu_unumrf_formatDecimalRange(\Ffi\Ptr $fmt, string $first, #[\Ffi\CType('int')] int $firstLen,
    string $second, #[\Ffi\CType('int')] int $secondLen, \Ffi\Ptr $result, \Ffi\Ptr $err): void {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('unumrf_resultAsValue')]
function __mc_icu_unumrf_resultAsValue(\Ffi\Ptr $result, \Ffi\Ptr $err): \Ffi\Ptr {}

#[\Ffi\Library('icui18n'), \Ffi\Symbol('ufmtval_getString')]
function __mc_icu_ufmtval_getString(\Ffi\Ptr $value, \Ffi\Ptr $len, \Ffi\Ptr $err): \Ffi\Ptr {}

/** The decimal-number spelling of one end of a range: exact for any int. */
function __mc_numrange_decimal(int|float $n): string
{
    if (\is_int($n)) { return (string)$n; }
    if (\is_nan($n)) { return "NaN"; }
    if (\is_infinite($n)) { return $n > 0 ? "Infinity" : "-Infinity"; }
    return (string)\json_encode($n);
}

function __mc_numrange_exact(int|float $n): bool
{
    return \is_float($n) || ($n >= -9007199254740992 && $n <= 9007199254740992);
}

final class IntlNumberRangeFormatter
{
    public const COLLAPSE_AUTO = 0;
    public const COLLAPSE_NONE = 1;
    public const COLLAPSE_UNIT = 2;
    public const COLLAPSE_ALL = 3;
    public const IDENTITY_FALLBACK_SINGLE_VALUE = 0;
    public const IDENTITY_FALLBACK_APPROXIMATELY_OR_SINGLE_VALUE = 1;
    public const IDENTITY_FALLBACK_APPROXIMATELY = 2;
    public const IDENTITY_FALLBACK_RANGE = 3;

    private int $__mcFmt = 0;
    private int $__mcErrCode = 0;
    private string $__mcErrMessage = "";

    private function __construct() {}

    public static function createFromSkeleton(string $skeleton, string $locale, int $collapse, int $identityFallback): IntlNumberRangeFormatter
    {
        $fn = "IntlNumberRangeFormatter::createFromSkeleton";
        \__mc_intl_reset();
        if (\strlen($locale) > 156) {
            throw new \ValueError($fn . "(): Argument #2 (\$locale) must be no longer than 156 characters");
        }
        if ($locale === "") { $locale = \__mc_intl_default_locale(); }
        if (\cstr_to_str(\__mc_icu_uloc_getISO3Language($locale)) === "") {
            throw new \ValueError($fn . "(): Argument #2 (\$locale) \"" . $locale . "\" is invalid");
        }
        if ($collapse < 0 || $collapse > 3) {
            throw new \ValueError($fn . "(): Argument #3 (\$collapse) must be one of IntlNumberRangeFormatter::COLLAPSE_AUTO, "
                . "IntlNumberRangeFormatter::COLLAPSE_NONE, IntlNumberRangeFormatter::COLLAPSE_UNIT, or IntlNumberRangeFormatter::COLLAPSE_ALL");
        }
        if ($identityFallback < 0 || $identityFallback > 3) {
            throw new \ValueError($fn . "(): Argument #4 (\$identityFallback) must be one of IntlNumberRangeFormatter::IDENTITY_FALLBACK_SINGLE_VALUE, "
                . "IntlNumberRangeFormatter::IDENTITY_FALLBACK_APPROXIMATELY_OR_SINGLE_VALUE, IntlNumberRangeFormatter::IDENTITY_FALLBACK_APPROXIMATELY, "
                . "or IntlNumberRangeFormatter::IDENTITY_FALLBACK_RANGE");
        }
        // Ill-formed UTF-8 reaches ICU as U+FFFD, a skeleton syntax error.
        $u = \__mc_icu_to16($skeleton) ?? \__mc_icu_to16("\u{FFFD}");
        $e = \__mc_icu_err();
        $f = \__mc_icu_unumrf_open($u->buf, $u->len, $collapse, $identityFallback, $locale, \int_to_ptr(0), $e);
        $code = \peek_i32($e, 0);
        \__mc_icu_free($e);
        \__mc_icu_free($u->buf);
        if ($code > 0) {
            \__mc_intl_fail($fn, "Failed to create the number skeleton", $code);
            throw new IntlException($fn . "(): Failed to create the number skeleton");
        }
        $out = new IntlNumberRangeFormatter();
        $out->__mcFmt = \ptr_to_int($f);
        return $out;
    }

    public function format(int|float $start, int|float $end): string
    {
        $fn = "IntlNumberRangeFormatter::format";
        \__mc_intl_reset();
        $this->__mcErrCode = 0;
        $this->__mcErrMessage = "";
        $fmt = \int_to_ptr($this->__mcFmt);
        $e = \__mc_icu_err();
        $result = \__mc_icu_unumrf_openResult($e);
        // Doubles when both ends are exact as one: ICU tells an identical decimal-string
        // pair apart from an identical number pair.
        if (__mc_numrange_exact($start) && __mc_numrange_exact($end)) {
            \__mc_icu_unumrf_formatDoubleRange($fmt, $start, $end, $result, $e);
        } else {
            $a = \__mc_numrange_decimal($start);
            $b = \__mc_numrange_decimal($end);
            \__mc_icu_unumrf_formatDecimalRange($fmt, $a, \strlen($a), $b, \strlen($b), $result, $e);
        }
        $len = \__mc_icu_malloc(8);
        \poke_i32($len, 0, 0);
        $s = \__mc_icu_ufmtval_getString(\__mc_icu_unumrf_resultAsValue($result, $e), $len, $e);
        $code = \peek_i32($e, 0);
        $out = $code > 0 ? "" : \__mc_icu_to8($s, \peek_i32($len, 0));
        \__mc_icu_free($len);
        \__mc_icu_free($e);
        \__mc_icu_unumrf_closeResult($result);
        if ($code > 0) {
            $this->__mcErrCode = $code;
            $this->__mcErrMessage = \__mc_intl_message($fn, "Failed to format number range", $code);
            \__mc_intl_fail($fn, "Failed to format number range", $code);
            throw new IntlException($fn . "(): Failed to format number range");
        }
        return $out;
    }

    public function getErrorCode(): int
    {
        return $this->__mcErrCode;
    }

    public function getErrorMessage(): string
    {
        return $this->__mcErrMessage !== "" ? $this->__mcErrMessage : \intl_error_name($this->__mcErrCode);
    }

    public function __clone()
    {
        $this->__mcFmt = 0;
        throw new \Error("Trying to clone an uncloneable object of class IntlNumberRangeFormatter");
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \Exception("Serialization of 'IntlNumberRangeFormatter' is not allowed");
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __destruct()
    {
        if ($this->__mcFmt !== 0) {
            \__mc_icu_unumrf_close(\int_to_ptr($this->__mcFmt));
            $this->__mcFmt = 0;
        }
    }
}
