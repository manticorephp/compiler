<?php

/**
 * Runtime JSON encoder — a real PHP implementation of json_encode, linked
 * into every compiled binary (replacing the former Rust-runtime stub;
 * extensions/json.php carries only the type signatures). Global namespace
 * so an unqualified `json_encode()` in any compiler namespace resolves
 * here. Mirrors the recursive walker proven in tests/aot/cases/
 * json_roundtrip.php.
 */

/**
 * json_last_error() state. Pass -1 to read, >= 0 to set; returns the current
 * code. -2 snapshots the slot and -3 restores the snapshot: a call under
 * JSON_THROW_ON_ERROR leaves json_last_error() as it found it (php's rule),
 * while its own outcome still travels through the slot. Same shape as {@see \__preg_error}: a function-local static becomes one
 * module global with EXTERNAL linkage in `manticore_stdlib.o`, so the whole
 * program shares ONE slot. ⚠ A caller must never inline its own store to that
 * global — it would split the slot in two.
 */
function __mc_json_err(int $set = -1): int {
    static $err = 0;
    static $saved = 0;
    static $loc = 0;
    static $savedLoc = 0;
    // The FIRST error wins, php's rule — a later check must not relabel it.
    // `json_decode('[[[1]]]', true, 2)` hits the depth limit and then leaves
    // input unconsumed, and the trailing-garbage check was overwriting
    // JSON_ERROR_DEPTH with JSON_ERROR_SYNTAX. Only an explicit 0 resets.
    if ($set === 0) { $err = 0; $loc = 0; }
    elseif ($set > 0 && $err === 0) { $err = $set; }
    elseif ($set === -2) { $saved = $err; $savedLoc = $loc; }
    elseif ($set === -3) { $err = $saved; $loc = $savedLoc; }
    // the failure's location, line * 2^32 + column: -4 reads it, -100 - N stores N
    elseif ($set === -4) { return $loc; }
    elseif ($set <= -100) { $loc = -100 - $set; }
    return $err;
}

function json_last_error(): int {
    return \__mc_json_err(-1);
}

/** php's own texts, taken from the oracle rather than paraphrased; php 8.6 appends where the decoder failed. */
function json_last_error_msg(): string {
    $e = \__mc_json_err(-1);
    $msg = \__mc_json_msg($e);
    $loc = \__mc_json_err(-4);
    if ($e === 0 || $loc === 0) { return $msg; }
    return $msg . ' near location ' . ($loc >> 32) . ':' . ($loc & 0xffffffff);
}

function __mc_json_msg(int $e): string {
    if ($e === 0) { return "No error"; }
    if ($e === 1) { return "Maximum stack depth exceeded"; }
    if ($e === 2) { return "State mismatch (invalid or malformed JSON)"; }
    if ($e === 3) { return "Control character error, possibly incorrectly encoded"; }
    if ($e === 4) { return "Syntax error"; }
    if ($e === 5) { return "Malformed UTF-8 characters, possibly incorrectly encoded"; }
    if ($e === 6) { return "Recursion detected"; }
    if ($e === 7) { return "Inf and NaN cannot be JSON encoded"; }
    if ($e === 8) { return "Type is not supported"; }
    if ($e === 9) { return "The decoded property name is invalid"; }
    if ($e === 10) { return "Single unpaired UTF-16 surrogate in unicode escape"; }
    return "Non-backed enums have no default serialization";
}

/**
 * JSON_THROW_ON_ERROR, after a call that snapshotted the slot (-2): restore
 * json_last_error() to what it was — php neither sets nor clears it in this
 * mode — and raise JsonException when the call failed. `$enc`: json_encode,
 * where JSON_PARTIAL_OUTPUT_ON_ERROR turns the mode off.
 */
function __mc_json_throw(int $flags, int $enc = 0): void {
    if (($flags & 4194304) === 0) { return; }
    if ($enc !== 0 && ($flags & 512) !== 0) { return; }
    $e = \__mc_json_err(-1);
    $msg = \json_last_error_msg();
    \__mc_json_err(-3);
    if ($e === 0) { return; }
    throw new \JsonException($msg, $e);
}

/**
 * Encode a value as JSON, or `false` when it cannot be encoded — php's own
 * contract. A call the compiler can see is inlined onto the native encoder
 * (EmitLlvmBuiltins::biJsonEncode); this body serves the rest — a computed
 * `$flags`, a callable string — through the same encoder.
 */
function json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false {
    \__mc_json_err(-2);
    $s = \__mc_json_encode_native($value, $flags, $depth);
    $e = \__mc_json_err(-1);
    \__mc_json_throw($flags, 1);
    // php keeps the partial result under JSON_PARTIAL_OUTPUT_ON_ERROR.
    if ($e !== 0 && ($flags & 512) === 0) { return false; }
    return $s;
}

/**
 * The encoder alone: the JSON text, the outcome left in the error slot (reset
 * on entry). A codegen builtin over the native encoder; this compiled walker is
 * its bootstrap twin, for a compiler that does not know the builtin.
 */
function __mc_json_encode_native(mixed $value, int $flags, int $depth): string {
    \__mc_json_err(0);
    return __mc_json_enc($value, $flags, $depth, 0);
}

/**
 * serialize() of null / bool / int / float / string and arrays of those, as one
 * native pass; "" for anything else (the caller then walks in PHP). A codegen
 * builtin over {@see \Compile\Mir\RuntimeLibrary::serEnc}; this body is the
 * bootstrap twin for a compiler that does not know the builtin.
 */
function __mc_ser_native(mixed $value): string {
    return '';
}

/**
 * unserialize() of null / bool / int / float / string and arrays of them, as one
 * native pass; the value is meaningful only when {@see __mc_unser_ok} answers 1
 * right after. Codegen builtins over {@see \Compile\Mir\RuntimeLibrary::unserDec};
 * these bodies are the bootstrap twins (always "not parsed").
 */
function __mc_unser_native(string $data): mixed {
    return null;
}

function __mc_unser_ok(): int {
    return 0;
}

/**
 * JSON_NUMERIC_CHECK's reading of a string: the int or float it is numeric as
 * (php's is_numeric_string — surrounding whitespace allowed, no hex), or null
 * when it stays a string, which includes a value that overflows to INF. Called
 * by the native encoder for every string while the flag is set.
 */
function __mc_json_numcheck(mixed $s): mixed {
    if (!\is_numeric($s)) { return null; }
    $t = \trim((string)$s, " \t\n\r\v\f");
    if (\strpbrk($t, ".eE") === false) {
        $neg = $t !== "" && $t[0] === "-";
        $d = \ltrim(\ltrim($t, "+-"), "0");
        $limit = $neg ? "9223372036854775808" : "9223372036854775807";
        if (\strlen($d) < 19 || (\strlen($d) === 19 && \strcmp($d, $limit) <= 0)) { return (int)$t; }
    }
    $f = (float)$t;
    if (\is_infinite($f) || \is_nan($f)) { return null; }
    return $f;
}

/**
 * The per-byte class table of {@see __mc_json_escape} under `$flags` (256 bytes, cached per flag set; JSON_UNESCAPED_UNICODE only for a
 * string known to be valid UTF-8: its bytes go out as they are, but E2 starts U+2028 / U+2029): 1 = copied,
 * 6 = a `\u00XX` form (a control without a short form, or a JSON_HEX_* byte), 0 = non-ASCII (UTF-8 decoded), any
 * other value = the letter of a two-byte `\x` escape.
 */
function __mc_json_esc_table(int $flags): string {
    /** @var array<int, string> $tabs */
    static $tabs = [];
    $key = $flags & 335;   // HEX_TAG | HEX_AMP | HEX_APOS | HEX_QUOT | UNESCAPED_SLASHES | UNESCAPED_UNICODE
    if (isset($tabs[$key])) { return $tabs[$key]; }
    $t = '';
    for ($o = 0; $o < 256; $o++) {
        $k = $o >= 0x80 ? (($flags & 256) !== 0 && $o !== 0xE2 ? 1 : 0) : ($o < 0x20 ? 6 : 1);
        if ($o === 0x0a) { $k = 0x6e; }
        elseif ($o === 0x09) { $k = 0x74; }
        elseif ($o === 0x0d) { $k = 0x72; }
        elseif ($o === 0x08) { $k = 0x62; }
        elseif ($o === 0x0c) { $k = 0x66; }
        elseif ($o === 0x22) { $k = ($flags & 8) !== 0 ? 6 : 0x22; }
        elseif ($o === 0x5c) { $k = 0x5c; }
        elseif ($o === 0x2f && ($flags & 64) === 0) { $k = 0x2f; }
        elseif (($o === 0x3c || $o === 0x3e) && ($flags & 1) !== 0) { $k = 6; }
        elseif ($o === 0x26 && ($flags & 2) !== 0) { $k = 6; }
        elseif ($o === 0x27 && ($flags & 4) !== 0) { $k = 6; }
        $t .= \chr($k);
    }
    $tabs[$key] = $t;
    return $t;
}

/**
 * Escape a string for a JSON string literal, php json_encode's rules: `"` `\` and `/` are backslash-escaped; the C0
 * controls with a short form (\b \t \n \f \r) use it and any other control is `\u00XX`; every NON-ASCII byte is
 * UTF-8-decoded and emitted as `\uXXXX` (a codepoint above the BMP as a surrogate pair), or as its own bytes under
 * JSON_UNESCAPED_UNICODE; the JSON_HEX_* forms are php's uppercase literals. Two passes over the bytes on the unsafe
 * surface ({@see __mc_json_esc_size}, {@see __mc_json_esc_fill}): size, then fill an exact-size string. `$s` itself when nothing changes; "\0"
 * on malformed UTF-8 without IGNORE / SUBSTITUTE (JSON_ERROR_UTF8 set).
 */
function __mc_json_escape(string $s, int $flags = 0): string {
    $n = \strlen($s);
    if ($n === 0) { return $s; }
    $t = \__mc_json_tab(\Runtime\Unsafe\utf8_flags($s) >= 2 ? $flags & 335 : $flags & 79);
    $p = \Runtime\Unsafe\addr($s);
    $len = \__mc_json_esc_size($p, $n, $flags, $t);
    if ($len === -2) { return $s; }
    if ($len === -1) { \__mc_json_err(5); return "\0"; }
    $out = \Runtime\Unsafe\str_alloc($len);
    \__mc_json_esc_fill($p, $n, $flags, $t, \Runtime\Unsafe\addr($out));
    return $out;
}

/**
 * `"…"`, the escaped `$s` as a JSON string literal, appended to `$out` without the intermediate string when nothing
 * needs escaping; false (nothing appended, JSON_ERROR_UTF8 set) on malformed UTF-8 that fails the call.
 */
function __mc_json_esc_into(string &$out, string $s, int $flags): bool {
    $n = \strlen($s);
    if ($n === 0) { $out .= '""'; return true; }
    $t = \__mc_json_tab(\Runtime\Unsafe\utf8_flags($s) >= 2 ? $flags & 335 : $flags & 79);
    $p = \Runtime\Unsafe\addr($s);
    $len = \__mc_json_esc_size($p, $n, $flags, $t);
    if ($len === -1) { \__mc_json_err(5); return false; }
    $out .= '"';
    if ($len === -2) {
        $out .= $s;
    } else {
        $e = \Runtime\Unsafe\str_alloc($len);
        \__mc_json_esc_fill($p, $n, $flags, $t, \Runtime\Unsafe\addr($e));
        $out .= $e;
    }
    $out .= '"';
    return true;
}

/**
 * The class table of `$flags` ({@see __mc_json_esc_table}): the default flag set's is a literal (no lookup); the
 * others are built once and kept alive by the table cache, so the borrowed address stays valid.
 */
function __mc_json_tab(int $flags): \Ffi\Ptr {
    if (($flags & 335) === 0) {
        return \Runtime\Unsafe\addr("\x06\x06\x06\x06\x06\x06\x06\x06btn\x06fr\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x06\x01\x01\x22\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01/\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x5c\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00");
    }
    $t = \__mc_json_esc_table($flags);
    return \Runtime\Unsafe\addr($t);
}

/**
 * Pass 1 of {@see __mc_json_escape} over `[$p, $p + $n)` with class table `$t`: the escaped length, -2 when nothing
 * changes, -1 on malformed UTF-8 that fails the call. Kept apart from the fill so neither loop runs out of registers.
 */
function __mc_json_esc_size(\Ffi\Ptr $p, int $n, int $flags, \Ffi\Ptr $t): int {
    $rawUni = ($flags & 256) !== 0;
    $same = true;
    $len = 0;
    $i = 0;
    while ($i < $n) {
        $k = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i));
        $i = $i + 1;
        if ($k === 1) { $len = $len + 1; continue; }
        if ($k !== 0) { $same = false; $len = $len + ($k === 6 ? 6 : 2); continue; }
        $u = \__mc_json_utf8($p, $i - 1, $n);
        if ($u < 0) {
            $same = false;
            $i = $i - 1 - $u;
            if (($flags & 1048576) !== 0) { continue; }         // JSON_INVALID_UTF8_IGNORE
            if (($flags & 2097152) === 0) { return -1; }        // not SUBSTITUTE: the caller's null
            $len = $len + ($rawUni ? 3 : 6);
            continue;
        }
        $cp = $u >> 3;
        $i = $i - 1 + ($u & 7);
        if ($rawUni && (($flags & 2048) !== 0 || $cp < 0x2028 || $cp > 0x2029)) {
            $len = $len + ($u & 7);
        } else {
            $same = false;
            $len = $len + ($cp > 0xFFFF ? 12 : 6);
        }
    }
    return $same ? -2 : $len;
}

/** Pass 2 of {@see __mc_json_escape}: the escaped bytes of `[$p, $p + $n)` at `$d` (sized by {@see __mc_json_esc_size}). */
function __mc_json_esc_fill(\Ffi\Ptr $p, int $n, int $flags, \Ffi\Ptr $t, \Ffi\Ptr $d): void {
    $hex = \Runtime\Unsafe\addr('0123456789abcdef0123456789ABCDEF');
    $j = 0;
    $i = 0;
    while ($i < $n) {
        $o = \Runtime\Unsafe\load_u8($p, $i);
        $k = \Runtime\Unsafe\load_u8($t, $o);
        if ($k === 1) {
            \Runtime\Unsafe\store_u8($d, $j, $o);
            $j = $j + 1;
            $i = $i + 1;
            continue;
        }
        if ($k === 6) {
            // a control is php's lowercase \u00xx; a JSON_HEX_* byte its uppercase literal
            $h = $o < 0x20 ? 0 : 16;
            \Runtime\Unsafe\store_u8($d, $j, 0x5c);
            \Runtime\Unsafe\store_u8($d, $j + 1, 0x75);
            \Runtime\Unsafe\store_u8($d, $j + 2, 0x30);
            \Runtime\Unsafe\store_u8($d, $j + 3, 0x30);
            \Runtime\Unsafe\store_u8($d, $j + 4, \Runtime\Unsafe\load_u8($hex, $h + ($o >> 4)));
            \Runtime\Unsafe\store_u8($d, $j + 5, \Runtime\Unsafe\load_u8($hex, $h + ($o & 15)));
            $j = $j + 6;
            $i = $i + 1;
            continue;
        }
        if ($k !== 0) {
            \Runtime\Unsafe\store_u8($d, $j, 0x5c);
            \Runtime\Unsafe\store_u8($d, $j + 1, $k);
            $j = $j + 2;
            $i = $i + 1;
            continue;
        }
        $u = \__mc_json_utf8($p, $i, $n);
        if ($u < 0) {
            $i = $i - $u;
            if (($flags & 1048576) !== 0) { continue; }
            $cp = 0xFFFD;
            $len = 0;
        } else {
            $cp = $u >> 3;
            $len = $u & 7;
        }
        if (($flags & 256) !== 0 && (($flags & 2048) !== 0 || $cp < 0x2028 || $cp > 0x2029)) {
            if ($len === 0) {
                \Runtime\Unsafe\store_u8($d, $j, 0xEF);
                \Runtime\Unsafe\store_u8($d, $j + 1, 0xBF);
                \Runtime\Unsafe\store_u8($d, $j + 2, 0xBD);
                $j = $j + 3;
            } else {
                \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($d, $j), \Runtime\Unsafe\offset($p, $i), $len);
                $j = $j + $len;
            }
        } elseif ($cp > 0xFFFF) {
            $c = $cp - 0x10000;
            \__mc_json_u4($d, $j, 0xD800 + ($c >> 10), $hex);
            \__mc_json_u4($d, $j + 6, 0xDC00 + ($c & 0x3FF), $hex);
            $j = $j + 12;
        } else {
            \__mc_json_u4($d, $j, $cp, $hex);
            $j = $j + 6;
        }
        $i = $i + $len;
    }
}

/** `\uXXXX` (lowercase hex) of `$v` at `$d + $j`. */
function __mc_json_u4(\Ffi\Ptr $d, int $j, int $v, \Ffi\Ptr $hex): void {
    \Runtime\Unsafe\store_u8($d, $j, 0x5c);
    \Runtime\Unsafe\store_u8($d, $j + 1, 0x75);
    \Runtime\Unsafe\store_u8($d, $j + 2, \Runtime\Unsafe\load_u8($hex, ($v >> 12) & 15));
    \Runtime\Unsafe\store_u8($d, $j + 3, \Runtime\Unsafe\load_u8($hex, ($v >> 8) & 15));
    \Runtime\Unsafe\store_u8($d, $j + 4, \Runtime\Unsafe\load_u8($hex, ($v >> 4) & 15));
    \Runtime\Unsafe\store_u8($d, $j + 5, \Runtime\Unsafe\load_u8($hex, $v & 15));
}

/**
 * The UTF-8 sequence at `$p + $i` (a non-ASCII lead, `$n` bytes in all): `cp << 3 | length`, or minus the bytes php
 * skips over a malformed one (ext/standard/html.c php_next_utf8_char).
 */
function __mc_json_utf8(\Ffi\Ptr $p, int $i, int $n): int {
    $c = \Runtime\Unsafe\load_u8($p, $i);
    $avail = $n - $i;
    // the well-formed sequences first; anything else takes the exact walk below
    if ($c >= 0xC2 && $avail >= 2) {
        $b1 = \Runtime\Unsafe\load_u8($p, $i + 1);
        if (($b1 & 0xC0) === 0x80) {
            if ($c < 0xE0) { return (((($c & 0x1F) << 6) | ($b1 & 0x3F)) << 3) | 2; }
            if ($avail >= 3) {
                $b2 = \Runtime\Unsafe\load_u8($p, $i + 2);
                if (($b2 & 0xC0) === 0x80) {
                    if ($c < 0xF0) {
                        $cp = (($c & 0x0F) << 12) | (($b1 & 0x3F) << 6) | ($b2 & 0x3F);
                        if ($cp >= 0x800 && ($cp < 0xD800 || $cp > 0xDFFF)) { return ($cp << 3) | 3; }
                    } elseif ($c < 0xF5 && $avail >= 4) {
                        $b3 = \Runtime\Unsafe\load_u8($p, $i + 3);
                        $cp = (($c & 0x07) << 18) | (($b1 & 0x3F) << 12) | (($b2 & 0x3F) << 6) | ($b3 & 0x3F);
                        if (($b3 & 0xC0) === 0x80 && $cp >= 0x10000 && $cp <= 0x10FFFF) { return ($cp << 3) | 4; }
                    }
                }
            }
        }
    }
    return \__mc_json_utf8_bad($p, $i, $n);
}

/** {@see __mc_json_utf8} past its well-formed fast path: php's exact skip lengths. */
function __mc_json_utf8_bad(\Ffi\Ptr $p, int $i, int $n): int {
    $c = \Runtime\Unsafe\load_u8($p, $i);
    $avail = $n - $i;
    $b1 = $avail > 1 ? \Runtime\Unsafe\load_u8($p, $i + 1) : 0;
    $b2 = $avail > 2 ? \Runtime\Unsafe\load_u8($p, $i + 2) : 0;
    $b3 = $avail > 3 ? \Runtime\Unsafe\load_u8($p, $i + 3) : 0;
    $t1 = $b1 >= 0x80 && $b1 <= 0xBF;
    $t2 = $b2 >= 0x80 && $b2 <= 0xBF;
    $t3 = $b3 >= 0x80 && $b3 <= 0xBF;
    $l1 = $b1 < 0x80 || ($b1 >= 0xC2 && $b1 <= 0xF4);
    $l2 = $b2 < 0x80 || ($b2 >= 0xC2 && $b2 <= 0xF4);
    $l3 = $b3 < 0x80 || ($b3 >= 0xC2 && $b3 <= 0xF4);
    if ($c < 0xC2) { return -1; }
    if ($c < 0xE0) {
        if ($avail < 2) { return -1; }
        if (!$t1) { return $l1 ? -1 : -2; }
        return (((($c & 0x1F) << 6) | ($b1 & 0x3F)) << 3) | 2;
    }
    if ($c < 0xF0) {
        if ($avail < 3 || !$t1 || !$t2) {
            if ($avail < 2 || $l1) { return -1; }
            if ($avail < 3 || $l2) { return -2; }
            return -3;
        }
        $cp = (($c & 0x0F) << 12) | (($b1 & 0x3F) << 6) | ($b2 & 0x3F);
        if ($cp < 0x800 || ($cp >= 0xD800 && $cp <= 0xDFFF)) { return -3; }
        return ($cp << 3) | 3;
    }
    if ($c < 0xF5) {
        if ($avail < 4 || !$t1 || !$t2 || !$t3) {
            if ($avail < 2 || $l1) { return -1; }
            if ($avail < 3 || $l2) { return -2; }
            if ($avail < 4 || $l3) { return -3; }
            return -4;
        }
        $cp = (($c & 0x07) << 18) | (($b1 & 0x3F) << 12) | (($b2 & 0x3F) << 6) | ($b3 & 0x3F);
        if ($cp < 0x10000 || $cp > 0x10FFFF) { return -4; }
        return ($cp << 3) | 4;
    }
    return -1;
}

/**
 * Decode a JSON string. A JSON object becomes a stdClass by DEFAULT, php's
 * own rule, and an assoc array when $associative is true (or when it is null
 * and JSON_OBJECT_AS_ARRAY is set). Arrays → vecs, scalars →
 * int/float/string/bool/null. Delegates to {@see \Runtime\Json\Parser}.
 */
function json_decode(string $json, ?bool $associative = null, int $depth = 512,
                     int $flags = 0): mixed {
    if ($depth <= 0) { throw new \ValueError('json_decode(): Argument #3 ($depth) must be greater than 0'); }
    if ($depth >= 2147483647) { throw new \ValueError('json_decode(): Argument #3 ($depth) must be less than 2147483647'); }
    // php's rule: arrays when $associative is true, or when it is null (the
    // DEFAULT) and JSON_OBJECT_AS_ARRAY is set. Otherwise stdClass.
    $assoc = $associative === true
        || ($associative === null && ($flags & 1) !== 0);
    // the native decoder (`Compile\Native\JsonRuntime`, a codegen builtin of the native backend) under no flag but
    // JSON_OBJECT_AS_ARRAY / JSON_THROW_ON_ERROR; the parser below takes whatever it does not decode, errors included
    if (($flags & ~4194305) === 0) {
        $v = \__mc_json_dec($json, $assoc, $depth);
        if (\__mc_json_dec_ok() === 1) {
            if (($flags & 4194304) === 0) { \__mc_json_err(0); }
            return $v;
        }
    }
    \__mc_json_err(-2);
    \__mc_json_err(0);
    $parser = new \Runtime\Json\Parser($json, $assoc, $depth, $flags);
    $v = $parser->parse();
    $e = \__mc_json_err(-1);
    \__mc_json_throw($flags);
    if ($e !== 0) { return null; }
    return $v;
}

/**
 * A rejected document's location for json_last_error_msg(): the inline decoder keeps none, so it has the compiled
 * parser (same grammar, same precedence) walk the document again. Failure path only.
 */
function __mc_json_locate(string $json, int $depth, int $flags, int $assoc): void {
    (new \Runtime\Json\Parser($json, $assoc !== 0, $depth, $flags))->parse();
}

/**
 * The native decoder's value of `$json` (objects as assoc arrays when `$assoc`, else stdClass), meaningful only when
 * {@see __mc_json_dec_ok} answers 1 right after; codegen builtins of the native backend. These bodies are the twins
 * for a compiler without them (and LLVM): never decoded.
 */
function __mc_json_dec(string $json, bool $assoc, int $depth): mixed { return null; }

function __mc_json_dec_ok(): int { return 0; }

/**
 * The stdClass the native decoder makes of a decoded JSON object (`(object)`: the array becomes its property bag).
 * @param array<string, mixed> $a
 */
function __mc_json_object(array $a): object { return (object)$a; }

/**
 * json_validate() (php 8.3+). Parses without keeping the result and reports
 * whether the document was accepted, leaving json_last_error() set exactly as a
 * decode would. A call the compiler can see runs the strict native decoder
 * (EmitLlvmBuiltins::biJsonValidate); this body, like json_decode's, is the
 * compiled parser — the bootstrap twin, laxer than php.
 */
function json_validate(string $json, int $depth = 512, int $flags = 0): bool {
    if ($flags !== 0 && $flags !== 1048576) {
        throw new \ValueError('json_validate(): Argument #3 ($flags) must be a valid flag (allowed flags: JSON_INVALID_UTF8_IGNORE)');
    }
    if ($depth <= 0) { throw new \ValueError('json_validate(): Argument #2 ($depth) must be greater than 0'); }
    if ($depth >= 2147483647) { throw new \ValueError('json_validate(): Argument #2 ($depth) must be less than 2147483647'); }
    \__mc_json_err(0);
    $parser = new \Runtime\Json\Parser($json, true, $depth, $flags);
    $parser->parse();
    return \__mc_json_err(-1) === 0;
}

/**
 * Shortest round-tripping decimal for a double, formatted as PHP's json /
 * serialize_precision=-1 does it (Ryu, Ulf Adams). Replaces the `%.14g`
 * snprintf that was both slow (locale + dtoa per call) and WRONG (14 sig
 * digits, not shortest). The 128-bit power-of-five math is the `__ryu_msp`
 * codegen builtin; everything here is 64-bit and reads as the reference d2s.c.
 */
function __mc_dtoa(float $value): string {
    $a = \abs($value);
    if ($a >= 0.0001 && $a < 1.0e15) {
        // a short decimal (`3.25`, `0.1`, `1999.99`): the fewest fraction digits k with m / 10^k == the double (m < 2^52,
        // so one ulp is under 10^-k and no other m of that k reads back the same) is the shortest round-trip
        // representation Ryu finds; anything else (or a product that misses by rounding) takes Ryu
        $p = 1.0;
        for ($k = 0; $k <= 15; $k++) {
            $t = $a * $p;
            if ($t >= 4503599627370496.0) { break; }
            $m = (int)($t + 0.5);
            if ((float)$m === $t && (float)$m / $p === $a) {
                return __mc_dtoa_dec($value < 0.0, $m, $k);
            }
            $p *= 10.0;
        }
    }
    return \__mc_dtoa_bits(\__float_bits($value));
}

/** `[-]m / 10^k` written plainly (no exponent: the caller keeps it in [1e-4, 1e15)), trailing zeros dropped. */
function __mc_dtoa_dec(bool $neg, int $m, int $k): string {
    while ($k > 0 && $m % 10 === 0) { $m = \intdiv($m, 10); $k--; }
    $digits = (string)$m;
    $sign = $neg ? "-" : "";
    if ($k === 0) { return $sign . $digits; }
    $dp = \strlen($digits) - $k;
    if ($dp <= 0) { return $sign . "0." . \str_repeat("0", -$dp) . $digits; }
    return $sign . \substr($digits, 0, $dp) . "." . \substr($digits, $dp);
}

/** As {@see __mc_dtoa} but from the raw IEEE-754 i64 bit pattern — the json
 *  encoder already holds a float cell (bits == cell for a non-tagged double),
 *  so it calls this directly and skips the re-bitcast. json_encode cannot
 *  represent INF/NAN and emits 0; otherwise it is the shared shortest formatter
 *  with a lowercase `e` and no trailing `.0`. */
function __mc_dtoa_bits(int $bits): string {
    $ieeeExponent = ($bits >> 52) & 2047;
    // INF / NAN: php refuses them outright. Flagged HERE because the NATIVE
    // encoder's float emitter also falls back to this function for a non-finite
    // double, so one line covers both paths.
    if ($ieeeExponent === 2047) { \__mc_json_err(7); return "0"; }
    return \__mc_dtoa_core($bits, 0, 0);
}

/**
 * Scalar half of the shortest-decimal core, for a caller that formats the
 * digits itself (the native json float emitter `__mir_json_double`): runs the
 * Ryu loop and returns ONE scalar — `$which === 0` the decimal digits
 * (`$output`, always >= 1 for a finite nonzero double), else
 * `(($exp + 1024) << 1) | $sign`. A non-finite or ±0 input returns -1 (both
 * calls) and the caller falls back to the string path. Two calls run the
 * integer core twice — that is still far cheaper than the old per-float
 * string tail (temp substr/concat/str_repeat allocations per value); the
 * string tail in {@see __mc_dtoa_core} now unpacks these same two scalars, so
 * the Ryu math lives in exactly one place.
 */
function __mc_dtoa_scal(int $bits, int $which): int {
    $sign = ($bits >> 63) & 1;
    $ieeeMantissa = $bits & 4503599627370495;      // (1<<52)-1
    $ieeeExponent = ($bits >> 52) & 2047;          // 0x7FF
    if (($bits & 9223372036854775807) === 0) { return -1; }
    if ($ieeeExponent === 2047) { return -1; }

    if ($ieeeExponent === 0) {
        $e2 = 1 - 1023 - 52 - 2;
        $m2 = $ieeeMantissa;
    } else {
        $e2 = $ieeeExponent - 1023 - 52 - 2;
        $m2 = 4503599627370496 | $ieeeMantissa;    // (1<<52) | mantissa
    }
    $even = ($m2 & 1) === 0;
    $acceptBounds = $even;
    $mv = 4 * $m2;
    $mmShift = ($ieeeMantissa !== 0 || $ieeeExponent <= 1) ? 1 : 0;

    $vmIsTrailingZeros = false;
    $vrIsTrailingZeros = false;
    if ($e2 >= 0) {
        $q = \__mc_log10pow2($e2) - ($e2 > 3 ? 1 : 0);
        $e10 = $q;
        $k = 125 + \__mc_pow5bits($q) - 1;
        $i = -$e2 + $q + $k;
        $vr = \__ryu_msp(4 * $m2, $q, $i, 1);
        $vp = \__ryu_msp(4 * $m2 + 2, $q, $i, 1);
        $vm = \__ryu_msp(4 * $m2 - 1 - $mmShift, $q, $i, 1);
        if ($q <= 21) {
            if (($mv % 5) === 0) {
                $vrIsTrailingZeros = \__mc_multiple_pow5($mv, $q);
            } elseif ($acceptBounds) {
                $vmIsTrailingZeros = \__mc_multiple_pow5($mv - 1 - $mmShift, $q);
            } else {
                if (\__mc_multiple_pow5($mv + 2, $q)) { $vp = $vp - 1; }
            }
        }
    } else {
        $q = \__mc_log10pow5(-$e2) - (-$e2 > 1 ? 1 : 0);
        $e10 = $q + $e2;
        $i = -$e2 - $q;
        $k = \__mc_pow5bits($i) - 125;
        $j = $q - $k;
        $vr = \__ryu_msp(4 * $m2, $i, $j, 0);
        $vp = \__ryu_msp(4 * $m2 + 2, $i, $j, 0);
        $vm = \__ryu_msp(4 * $m2 - 1 - $mmShift, $i, $j, 0);
        if ($q <= 1) {
            $vrIsTrailingZeros = true;
            if ($acceptBounds) {
                $vmIsTrailingZeros = $mmShift === 1;
            } else {
                $vp = $vp - 1;
            }
        } elseif ($q < 63) {
            $vrIsTrailingZeros = ($mv & ((1 << $q) - 1)) === 0;
        }
    }

    $removed = 0;
    $lastRemovedDigit = 0;
    if ($vmIsTrailingZeros || $vrIsTrailingZeros) {
        while (true) {
            $vpDiv10 = \intdiv($vp, 10);
            $vmDiv10 = \intdiv($vm, 10);
            if ($vpDiv10 <= $vmDiv10) { break; }
            $vmMod10 = $vm - 10 * $vmDiv10;
            $vrDiv10 = \intdiv($vr, 10);
            $vrMod10 = $vr - 10 * $vrDiv10;
            $vmIsTrailingZeros = $vmIsTrailingZeros && $vmMod10 === 0;
            $vrIsTrailingZeros = $vrIsTrailingZeros && $lastRemovedDigit === 0;
            $lastRemovedDigit = $vrMod10;
            $vr = $vrDiv10;
            $vp = $vpDiv10;
            $vm = $vmDiv10;
            $removed = $removed + 1;
        }
        if ($vmIsTrailingZeros) {
            while (true) {
                $vmDiv10 = \intdiv($vm, 10);
                $vmMod10 = $vm - 10 * $vmDiv10;
                if ($vmMod10 !== 0) { break; }
                $vpDiv10 = \intdiv($vp, 10);
                $vrDiv10 = \intdiv($vr, 10);
                $vrMod10 = $vr - 10 * $vrDiv10;
                $vrIsTrailingZeros = $vrIsTrailingZeros && $lastRemovedDigit === 0;
                $lastRemovedDigit = $vrMod10;
                $vr = $vrDiv10;
                $vp = $vpDiv10;
                $vm = $vmDiv10;
                $removed = $removed + 1;
            }
        }
        if ($vrIsTrailingZeros && $lastRemovedDigit === 5 && ($vr % 2) === 0) {
            $lastRemovedDigit = 4;
        }
        $roundUp = ($vr === $vm && (!$acceptBounds || !$vmIsTrailingZeros)) || $lastRemovedDigit >= 5;
        $output = $vr + ($roundUp ? 1 : 0);
    } else {
        $roundUp = false;
        $vpDiv100 = \intdiv($vp, 100);
        $vmDiv100 = \intdiv($vm, 100);
        if ($vpDiv100 > $vmDiv100) {
            $vrDiv100 = \intdiv($vr, 100);
            $vrMod100 = $vr - 100 * $vrDiv100;
            $roundUp = $vrMod100 >= 50;
            $vr = $vrDiv100;
            $vp = $vpDiv100;
            $vm = $vmDiv100;
            $removed = $removed + 2;
        }
        while (true) {
            $vpDiv10 = \intdiv($vp, 10);
            $vmDiv10 = \intdiv($vm, 10);
            if ($vpDiv10 <= $vmDiv10) { break; }
            $vrDiv10 = \intdiv($vr, 10);
            $vrMod10 = $vr - 10 * $vrDiv10;
            $roundUp = $vrMod10 >= 5;
            $vr = $vrDiv10;
            $vp = $vpDiv10;
            $vm = $vmDiv10;
            $removed = $removed + 1;
        }
        $output = $vr + (($vr === $vm || $roundUp) ? 1 : 0);
    }
    $exp = $e10 + $removed;
    if ($which === 0) { return $output; }
    if ($which === 1) { return (($exp + 1024) << 1) | $sign; }
    // $which === 2: ONE-CALL packed form — digits<<13 | (exp+1024)<<2 |
    // sign<<1 | 0. Digits above 51 bits (rare 16-17-digit shortest outputs)
    // return 1 (flag bit): caller re-runs via which=0/1.
    if ($output >= 2251799813685248) { return 1; }             // 1<<51
    return ($output << 13) | (($exp + 1024) << 2) | ($sign << 1);
}

/**
 * Shared shortest-decimal core. `$upperE` picks `E` (var_dump / var_export)
 * over `e` (json); `$forceDot` appends `.0` to an integer-valued decimal
 * (var_export, which must round-trip as a float) where var_dump / json leave it
 * bare. Non-finite renders as INF / -INF / NAN (what var_dump / var_export
 * want; the json entry point intercepts those first). The digit math is
 * {@see __mc_dtoa_scal}; this is only the string tail.
 */
function __mc_dtoa_core(int $bits, int $upperE, int $forceDot): string {
    // one Ryu run: the packed form, unless the digits need more than 51 bits
    $pk = \__mc_dtoa_scal($bits, 2);
    // (a packed word may have bit 63 set: digits up to 51 bits; -1 is never packed, its bit 0 is set)
    $sig = $pk === -1 ? -1 : ($pk === 1 ? \__mc_dtoa_scal($bits, 0) : ($pk >> 13) & 2251799813685247);
    if ($sig < 0) {
        // ±0 / INF / NAN — the only -1 producers.
        $sign = ($bits >> 63) & 1;
        $ieeeMantissa = $bits & 4503599627370495;
        if (($bits & 9223372036854775807) === 0) {
            $z = $forceDot === 1 ? "0.0" : "0";
            return $sign === 1 ? ("-" . $z) : $z;
        }
        if ($ieeeMantissa !== 0) { return "NAN"; }
        return $sign === 1 ? "-INF" : "INF";
    }
    if ($pk === 1) {
        $meta = \__mc_dtoa_scal($bits, 1);
        $sign = $meta & 1;
        $exp = ($meta >> 1) - 1024;
    } else {
        $sign = ($pk >> 1) & 1;
        $exp = (($pk >> 2) & 2047) - 1024;
    }
    $output = $sig;

    // ── format like PHP: shortest digits placed decimal or scientific ──
    $digits = (string)$output;
    $olen = \strlen($digits);
    $eSci = $exp + $olen - 1;
    $neg = $sign === 1 ? "-" : "";

    $eChar = $upperE === 1 ? "E" : "e";
    if ($eSci < -4 || $eSci > 16) {
        $mant = $olen > 1 ? ($digits[0] . "." . \substr($digits, 1)) : ($digits . ".0");
        $es = $eSci >= 0 ? ($eChar . "+" . (string)$eSci) : ($eChar . "-" . (string)(-$eSci));
        return $neg . $mant . $es;
    }
    if ($exp >= 0) {
        // integer-valued; var_export appends `.0` so it round-trips as a float.
        $tail = $forceDot === 1 ? ".0" : "";
        return $neg . $digits . \str_repeat("0", $exp) . $tail;
    }
    $dp = $olen + $exp;                                    // digits before '.'
    // `[-]int.frac` / `[-]0.000frac`, written once into an exact-size string
    $sn = $sign;
    $lead = $dp <= 0 ? 2 - $dp : 0;                         // "0." and the zeros after it
    $out = \Runtime\Unsafe\str_alloc($sn + $olen + ($dp <= 0 ? $lead : 1));
    $o = \Runtime\Unsafe\addr($out);
    $d = \Runtime\Unsafe\addr($digits);
    if ($sn === 1) { \Runtime\Unsafe\store_u8($o, 0, 0x2d); }
    if ($dp <= 0) {
        \Runtime\Unsafe\store_u8($o, $sn, 0x30);
        \Runtime\Unsafe\store_u8($o, $sn + 1, 0x2e);
        for ($z = 2; $z < $lead; $z++) { \Runtime\Unsafe\store_u8($o, $sn + $z, 0x30); }
        \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $sn + $lead), $d, $olen);
        return $out;
    }
    \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $sn), $d, $dp);
    \Runtime\Unsafe\store_u8($o, $sn + $dp, 0x2e);
    \Runtime\Unsafe\copy(\Runtime\Unsafe\offset($o, $sn + $dp + 1), \Runtime\Unsafe\offset($d, $dp), $olen - $dp);
    return $out;
}

/** pow5bits(e) = ((e * 1217359) >> 19) + 1. */
function __mc_pow5bits(int $e): int {
    return (($e * 1217359) >> 19) + 1;
}

/** log10Pow2(e) = (e * 78913) >> 18. */
function __mc_log10pow2(int $e): int {
    return ($e * 78913) >> 18;
}

/** log10Pow5(e) = (e * 732923) >> 20. */
function __mc_log10pow5(int $e): int {
    return ($e * 732923) >> 20;
}

/** multipleOfPowerOf5(value, p): value is divisible by 5^p (Ryu pow5Factor). */
function __mc_multiple_pow5(int $value, int $p): bool {
    // Ryu's pow5Factor: the multiplicity of 5 in a positive mantissa (< 2^55). Plain division;
    // the reference's modular-inverse trick needs a wrapping multiply.
    $count = 0;
    while ($value > 0 && $value % 5 === 0) {
        $value = \intdiv($value, 5);
        $count = $count + 1;
    }
    return $count >= $p;
}

/** Bootstrap twin of the `__mc_json_ser` builtin: the value json encodes in an
 *  object's place — itself, for a compiler that does not know the builtin. */
function __mc_json_ser(mixed $v): mixed { return $v; }

/**
 * The buffer address of array `$v` (0 for anything else, or an empty array): identity while it is held.
 * A codegen builtin on both backends; this body is the bootstrap twin (no identity: no recursion check).
 */
function __mc_array_id(mixed $v): int { return 0; }

/**
 * The JSON text of array `$v` from the native walker (`Compile\Native\JsonRuntime`: a codegen builtin of the native
 * backend), or "" when it does not walk it; this body is the twin for a compiler without the builtin (and LLVM, whose
 * own encoder is a builtin of `json_encode`).
 */
function __mc_json_walk(mixed $v, int $flags, int $maxDepth, int $depth): string { return ''; }

/**
 * For the native walker, object `$v` at `$depth` (< 32, no JSON_PARTIAL_OUTPUT_ON_ERROR: no recursion bookkeeping): its
 * property view (`(array)`, read through the get hooks) the walker writes as `{…}` without the non-public members, or, when json encodes it as
 * something else (a JsonSerializable's result, `Ds\JsonNumber`'s digits), that JSON text — {@see __mc_json_put}'s
 * object arm, split at the point where the walk can go on natively.
 */
function __mc_json_props(mixed $v, int $flags, int $maxDepth, int $depth): mixed {
    // a resource (an object natively): php's JSON_ERROR_UNSUPPORTED_TYPE, null in its place
    if (\is_resource($v)) { \__mc_json_err(8); return "null"; }
    $js = __mc_json_ser($v);
    if (\is_string($js) && $js !== '' && \ctype_digit($js) && \get_class($v) === 'Manticore\\Ds\\JsonNumber') { return $js; }
    if (!\is_object($js) || \spl_object_id($js) !== \spl_object_id($v)) { return __mc_json_enc($js, $flags, $maxDepth, $depth); }
    return (array)$v;
}

function __mc_json_enc(mixed $v, int $flags = 0, int $maxDepth = 512, int $depth = 0): string {
    $out = \__mc_json_walk($v, $flags, $maxDepth, $depth);
    if ($out !== '') { return $out; }
    __mc_json_put($out, $v, $flags, $maxDepth, $depth);
    return $out;
}

/**
 * The encoder proper: appends the JSON text of `$v` to `$out`. One buffer for the whole document, grown in place by
 * `.=` (a by-ref string appends without a copy on both backends), instead of a fresh string per node concatenated
 * into its parent's.
 */
function __mc_json_put(string &$out, mixed $v, int $flags, int $maxDepth, int $depth): void {
    if (is_string($v)) { __mc_json_put_str($out, $v, $flags); return; }
    if (is_int($v)) { $out .= (string)$v; return; }
    if (is_null($v)) { $out .= "null"; return; }
    if (is_bool($v)) { $out .= $v ? "true" : "false"; return; }
    if (is_float($v)) { $out .= __mc_json_float($v, $flags); return; }
    // a resource: php's JSON_ERROR_UNSUPPORTED_TYPE, null in its place
    if (\is_resource($v)) { \__mc_json_err(8); $out .= "null"; return; }
    // php stops at $depth and fails the WHOLE call; the caller turns a set slot into `false`.
    // Under JSON_PARTIAL_OUTPUT_ON_ERROR php sets the error and keeps encoding: `json_encode([[1]], PARTIAL, 1)` is "[[1]]".
    if ($depth >= $maxDepth) { \__mc_json_err(1); if (($flags & 512) === 0) { $out .= "null"; return; } }
    if (is_object($v)) {
        // A JsonSerializable object is encoded as what its method returns, in
        // its place (same depth); the same object back means it has none.
        $js = __mc_json_ser($v);
        // `Manticore\Ds\JsonNumber` (prelude/ds.php): a number php's int cannot hold, its digits written bare
        if (\is_string($js) && $js !== '' && \ctype_digit($js) && \get_class($v) === 'Manticore\\Ds\\JsonNumber') { $out .= $js; return; }
        // (compared by id: `!==` on two mixed is a generic cell compare)
        $id = \spl_object_id($v);
        if (!\is_object($js) || \spl_object_id($js) !== $id) { __mc_json_put($out, $js, $flags, $maxDepth, $depth); return; }
        // its public properties (read through their get hooks), not the `(array)` view's mangled non-public keys
        if (!__mc_json_track($flags, $maxDepth, $depth)) {
            $all = \__mc_public_object_vars($v);
            if (!__mc_json_obj_keyed($out, $all, \get_class($v), $flags, $maxDepth, $depth)) { __mc_json_obj($out, $all, $flags, $maxDepth, $depth); }
            return;
        }
        // an object already being encoded further up: php's JSON_ERROR_RECURSION, null in its place
        static $open = [];
        if (isset($open[$id])) { \__mc_json_err(6); $out .= "null"; return; }
        $open[$id] = true;
        __mc_json_obj($out, \__mc_public_object_vars($v), $flags, $maxDepth, $depth);
        unset($open[$id]);
        return;
    }
    // an array already being encoded further up (reached through a reference to itself): php's
    // JSON_ERROR_RECURSION, null in its place. Arrays have no identity in php; the buffer address
    // is one while the array is open (a by-value copy shares it, a cycle needs a reference).
    if (!__mc_json_track($flags, $maxDepth, $depth)) { __mc_json_arr($out, $v, $flags, $maxDepth, $depth); return; }
    static $openA = [];
    $aid = \__mc_array_id($v);
    if ($aid !== 0) {
        if (isset($openA[$aid])) { \__mc_json_err(6); $out .= "null"; return; }
        $openA[$aid] = true;
    }
    __mc_json_arr($out, $v, $flags, $maxDepth, $depth);
    if ($aid !== 0) { unset($openA[$aid]); }
}

/**
 * An object's public properties `$all` ({@see __mc_public_object_vars}) written with class `$cls`'s keys escaped once:
 * `"k":` / `,"k":` per class, kept while the escaping flags are the defaults and pretty print is off. The object's keys are
 * checked against the class's first (an unset or a dynamic property changes them); false, nothing written, when the
 * object does not fit (the generic {@see __mc_json_obj} writes it).
 *
 * @param array<mixed> $all
 */
function __mc_json_obj_keyed(string &$out, array $all, string $cls, int $flags, int $maxDepth, int $depth): bool {
    // HEX_* 15, UNESCAPED_SLASHES 64, PRETTY_PRINT 128, UNESCAPED_UNICODE 256, UNESCAPED_LINE_TERMINATORS 2048,
    // INVALID_UTF8_IGNORE / _SUBSTITUTE 3145728
    if (($flags & 3148239) !== 0) { return false; }
    /** @var array<string, string[]> $cache class → its n raw keys, then their n escaped fragments; ["\0"]: not cacheable */
    static $cache = [];
    $n = \count($all);
    /** @var string[] $c */
    $c = $cache[$cls] ?? [];
    if (\count($c) === 1) { return false; }
    if (\count($c) !== 2 * $n || $n === 0) {
        $c = [];
        foreach ($all as $k => $_) {
            if (!\is_string($k) || ($k !== '' && $k[0] === "\0")) { $cache[$cls] = ["\0"]; return false; }
            $c[] = $k;
        }
        for ($i = 0; $i < $n; $i++) {
            $e = $i === 0 ? '' : ',';
            if (!__mc_json_esc_into($e, $c[$i], $flags)) { return false; }
            $c[] = $e . ':';
        }
        // ponytail: one row per class, never evicted (classes are fixed per program; anonymous classes are classes too)
        $cache[$cls] = $c;
    }
    $i = 0;
    foreach ($all as $k => $_) {
        if ($k !== $c[$i]) { return false; }
        $i++;
    }
    if ($n === 0) { $out .= "{}"; return true; }
    $out .= "{";
    $i = $n;
    foreach ($all as $val) {
        $out .= $c[$i];
        $i++;
        __mc_json_put($out, $val, $flags, $maxDepth, $depth + 1);
    }
    $out .= "}";
    return true;
}

/**
 * Whether a container at `$depth` joins the recursion check. A cycle recurses without end, so without
 * JSON_PARTIAL_OUTPUT_ON_ERROR it is still found (the same error, the call still answers false) once it passes depth 32:
 * the shallow containers of every document skip the bookkeeping. Under the partial flag the text around the cycle is
 * the answer, so every level joins; a depth limit at or under 64 could fire before a late check would, so it does too.
 */
// ponytail: a cycle longer than $maxDepth - 32 levels reports the depth error where php reports the recursion; a per-call open set if one shows
function __mc_json_track(int $flags, int $maxDepth, int $depth): bool {
    return $depth >= 32 || ($flags & 512) !== 0 || $maxDepth <= 64;
}

/**
 * A JSON string literal: JSON_NUMERIC_CHECK re-reads a numeric string AS a number ("012" → 12, "1.5" → 1.5; a value
 * past the float range stays a string, php's php_json_is_valid_double); malformed UTF-8 (JSON_ERROR_UTF8 set) is
 * null in its place.
 */
function __mc_json_put_str(string &$out, string $s, int $flags): void {
    if (($flags & 32) !== 0) {
        $num = \__mc_json_numcheck($s);
        if (is_int($num)) { $out .= (string)$num; return; }
        if (is_float($num)) { $out .= __mc_json_float($num, $flags); return; }
    }
    if (!__mc_json_esc_into($out, $s, $flags)) { $out .= "null"; }
}

/** The array half of {@see __mc_json_put} (`$v` an array, kept `mixed`: the walker's own representation). */
function __mc_json_arr(string &$out, mixed $v, int $flags, int $maxDepth, int $depth): void {
    // An array encodes as a JSON list `[...]` only when its keys are
    // 0..n-1 in order; otherwise as a JSON object `{...}` with every key
    // stringified (PHP semantics). JSON_FORCE_OBJECT removes the list case.
    if (($flags & 16) !== 0 || !array_is_list($v)) { __mc_json_obj($out, $v, $flags, $maxDepth, $depth); return; }
    // `count(...) === 0`, not `=== []`: an identity compare against an array
    // literal compares HANDLES, so over an erased carrier it is always false.
    if (\count($v) === 0) { $out .= "[]"; return; }
    $pretty = ($flags & 128) !== 0;                 // JSON_PRETTY_PRINT
    $out .= $pretty ? "[\n" : "[";
    $first = true;
    foreach ($v as $val) {
        if (!$first) { $out .= $pretty ? ",\n" : ","; }
        $first = false;
        if ($pretty) { $out .= __mc_json_indent($depth + 1); }
        __mc_json_put($out, $val, $flags, $maxDepth, $depth + 1);
    }
    if ($pretty) { $out .= "\n"; $out .= __mc_json_indent($depth); }
    $out .= "]";
}

/** The `{...}` half of {@see __mc_json_put}, shared by the object arm, the
 *  hashed-array arm and JSON_FORCE_OBJECT. @param array<mixed> $a */
function __mc_json_obj(string &$out, array $a, int $flags, int $maxDepth, int $depth): void {
    if (\count($a) === 0) { $out .= "{}"; return; }
    $pretty = ($flags & 128) !== 0;
    $out .= $pretty ? "{\n" : "{";
    $first = true;
    foreach ($a as $k => $val) {
        if (!$first) { $out .= $pretty ? ",\n" : ","; }
        $first = false;
        if ($pretty) { $out .= __mc_json_indent($depth + 1); }
        if (!__mc_json_esc_into($out, is_string($k) ? $k : (string)$k, $flags)) { $out .= '""'; }
        $out .= $pretty ? ': ' : ':';
        __mc_json_put($out, $val, $flags, $maxDepth, $depth + 1);
    }
    if ($pretty) { $out .= "\n"; $out .= __mc_json_indent($depth); }
    $out .= "}";
}

/**
 * A pretty-print indent, memoised by depth. Two `str_repeat` calls PER NODE is
 * two allocations per node on a path whose whole job is to concatenate — a 10k
 * row document paid 40k of them. Documents are shallow, so the cache is tiny and
 * every level after the first is a lookup.
 * @param int $depth nesting level; 4 spaces each, php's width
 */
function __mc_json_indent(int $depth): string {
    static $pads = [];
    if (!isset($pads[$depth])) { $pads[$depth] = \str_repeat(" ", 4 * $depth); }
    return $pads[$depth];
}

/** A float, with JSON_PRESERVE_ZERO_FRACTION's trailing `.0`. php prints an
 *  integral double as `1` by default and as `1.0` under the flag.
 *  Formatted by the Ryu shortest-round-trip printer, NOT `(string)$f`: json
 *  uses serialize_precision=-1, while a string cast uses precision=14 and would
 *  answer `9.2233720368548E+18` where json says `9.223372036854776e+18`. */
function __mc_json_float(float $f, int $flags): string {
    // php refuses INF and NAN outright. __mc_dtoa answers "0" for both, which is
    // what json_encode used to emit — a wrong number instead of a failure.
    if (\is_nan($f) || \is_infinite($f)) { \__mc_json_err(7); return "0"; }
    $s = __mc_dtoa($f);
    if (($flags & 1024) === 0) { return $s; }
    if (\strpos($s, ".") !== false || \strpos($s, "e") !== false
        || \strpos($s, "E") !== false) {
        return $s;
    }
    return $s . ".0";
}
