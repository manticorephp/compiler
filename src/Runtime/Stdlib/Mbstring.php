<?php

/**
 * The mbstring family (docs/ROADMAP.md, "Unicode"). UTF-8 is handled here
 * directly, with Zend's exact treatment of malformed input; every other encoding
 * goes through the codecs in MbstringCodecs.php. Case mapping and width need
 * Unicode tables and are not here yet.
 *
 * Zend reads malformed UTF-8 three different ways and the difference is
 * observable, so each is reproduced where Zend uses it:
 *   - the DECODER (`__mc_mb_u8_step`): maximal-subpart errors, one per ill-formed
 *     prefix — what mb_strlen counts and what mb_substr/mb_scrub/mb_trim rebuild
 *     through, an error becoming the substitute character;
 *   - the MBLEN TABLE (`__mc_mb_u8_mblen`): the lead byte alone decides the
 *     length — what mb_str_split cuts by and what a search offset walks;
 *   - the FAST COUNT: bytes that are not 10xxxxxx — what a search position is
 *     measured in.
 * A valid string reads the same all three ways.
 *
 * Each public function resolves its encoding to a canonical name and a KIND:
 * 0 UTF-8; 1 single-byte (length and cuts are byte arithmetic on the raw
 * string); 2 fixed-width UCS-2 / UCS-4 / UTF-32 (the same, per code unit —
 * which is what Zend does, a partial trailing unit included); 3 the rest, which
 * is decoded to marked UTF-8, worked on as UTF-8, and encoded back.
 */

/**
 * The internal encoding (canonical name). php starts it from `mbstring.internal_encoding`
 * / `default_charset`; a compiled binary has no ini, so it starts at UTF-8.
 */
function __mc_mb_internal(?string $set = null): string
{
    static $name = "UTF-8";
    if ($set !== null) {
        $name = $set;
        __McMbState::$utf8 = $set === "UTF-8";
    }
    return $name;
}

/** Whether the internal encoding is UTF-8: asked by every ASCII shortcut, which needs no owned copy of the name. */
class __McMbState
{
    public static bool $utf8 = true;
}

/**
 * The substitute setting: mode 0 a character, 1 "none", 2 "long", 3 "entity".
 * For malformed INPUT `long` and `entity` still emit the last codepoint set —
 * php's error markers carry no bytes to spell out; an unrepresentable character
 * gets `U+XXXX` / `&#xXXXX;`. Returns `[mode, codepoint]`.
 * @return int[]
 */
function __mc_mb_subst(int $mode = -1, int $cp = -1): array
{
    static $m = 0;
    static $c = 63;
    if ($mode >= 0) { $m = $mode; }
    if ($cp >= 0) { $c = $cp; }
    return [$m, $c];
}

/** Resolve an `$encoding` argument (null = the internal encoding) to its canonical name; ValueError if unknown. */
function __mc_mb_enc(?string $encoding, string $fn, int $arg): string
{
    if ($encoding === null) { return \__mc_mb_internal(); }
    $canon = \__mc_mb_canon($encoding);
    if ($canon === "") {
        throw new \ValueError($fn . "(): Argument #" . $arg . " (\$encoding) must be a valid encoding, \"" . $encoding . "\" given");
    }
    return $canon;
}

/**
 * First offset of `[$from, $to)` holding a byte >= 0x80, `$to` when there is none. Text is nearly
 * always ASCII, so the UTF-8 walks skip it here instead of a call per byte. On LLVM the codegen builtin
 * of this name (a word at a time) replaces the body.
 */
function __mc_mb_ascii_run(string $s, int $from, int $to): int
{
    // the walks ask at every character of non-ASCII text: answer there without a scan
    if ($from >= $to || \ord($s[$from]) >= 0x80) { return $from; }
    // and a lone space between words is not worth a scan
    $next = $from + 1;
    if ($next >= $to || \ord($s[$next]) >= 0x80) { return $next; }
    return $next + \Runtime\Unsafe\ascii_len(\Runtime\Unsafe\offset(\Runtime\Unsafe\addr($s), $next), $to - $next);
}

/** Whether `$s` is well-formed UTF-8; its header remembers a yes. */
function __mc_mb_u8_valid(string $s): bool
{
    if (\Runtime\Unsafe\utf8_flags($s) >= 2) { return true; }
    $f = \__mc_mb_u8_scan($s);
    if ($f === 0) { return false; }
    \Runtime\Unsafe\utf8_mark($s, $f);
    return true;
}

/** `\Runtime\Unsafe\utf8_flags` of `$s` from its bytes alone: the ranges of {@see __mc_mb_u8_step}, without a call per character. */
function __mc_mb_u8_scan(string $s): int
{
    $n = \strlen($s);
    $p = \Runtime\Unsafe\addr($s);
    $i = \__mc_mb_ascii_run($s, 0, $n);
    if ($i === $n) { return 3; }
    while ($i < $n) {
        $b = \Runtime\Unsafe\load_u8($p, $i);
        if ($b < 0x80) {
            $i = $i + 1;
            // a lone space between non-ASCII words is not worth the call
            if ($i < $n && \Runtime\Unsafe\load_u8($p, $i) < 0x80) { $i = \__mc_mb_ascii_run($s, $i + 1, $n); }
            continue;
        }
        if ($b < 0xC2 || $b > 0xF4) { return 0; }
        if ($b < 0xE0) {
            if ($i + 1 >= $n || (\Runtime\Unsafe\load_u8($p, $i + 1) & 0xC0) !== 0x80) { return 0; }
            $i = $i + 2;
            continue;
        }
        $len = $b < 0xF0 ? 3 : 4;
        if ($i + $len > $n) { return 0; }
        $c = \Runtime\Unsafe\load_u8($p, $i + 1);
        if (($c & 0xC0) !== 0x80 || (\Runtime\Unsafe\load_u8($p, $i + 2) & 0xC0) !== 0x80) { return 0; }
        if ($len === 3) {
            if (($b === 0xE0 && $c < 0xA0) || ($b === 0xED && $c > 0x9F)) { return 0; }
        } elseif (($b === 0xF0 && $c < 0x90) || ($b === 0xF4 && $c > 0x8F) || (\Runtime\Unsafe\load_u8($p, $i + 3) & 0xC0) !== 0x80) {
            return 0;
        }
        $i = $i + $len;
    }
    return 2;
}

/** mb_strwidth of well-formed UTF-8. */
function __mc_mb_u8_width(string $s): int
{
    $n = \strlen($s);
    if (\Runtime\Unsafe\utf8_flags($s) === 3) { return $n; }
    $p = \Runtime\Unsafe\addr($s);
    $i = 0;
    $width = 0;
    while ($i < $n) {
        $b = \Runtime\Unsafe\load_u8($p, $i);
        if ($b < 0x80) {
            $next = $i + 1;
            if ($next < $n && \Runtime\Unsafe\load_u8($p, $next) < 0x80) { $next = \__mc_mb_ascii_run($s, $next + 1, $n); }
            $width = $width + ($next - $i);
            $i = $next;
        } elseif ($b < 0xE0) {
            // two bytes end at U+07FF, below the first wide codepoint
            $width = $width + 1;
            $i = $i + 2;
        } else {
            $len = $b < 0xF0 ? 3 : 4;
            $cp = $b & ($len === 3 ? 0x0F : 0x07);
            for ($k = 1; $k < $len; $k = $k + 1) {
                $cp = ($cp << 6) | (\Runtime\Unsafe\load_u8($p, $i + $k) & 0x3F);
            }
            $width = $width + \__mc_mb_cwidth($cp);
            $i = $i + $len;
        }
    }
    return $width;
}

/** UTF-8 `$s` converted to `$to` without the general path's round trip, or null when it needs that path. */
function __mc_mb_u8_fast(string $s, string $to): ?string
{
    if (!\__mc_mb_u8_valid($s)) { return null; }
    return $to === "UTF-8" ? $s : \__mc_mb_u8_transcode($s, $to);
}

/**
 * Well-formed UTF-8 `$s` as UTF-16 / UTF-32 / ISO-8859-1, straight into one buffer. Null for any other `$to`, and
 * for a codepoint ISO-8859-1 cannot spell: the general path writes the substitute.
 */
function __mc_mb_u8_transcode(string $s, string $to): ?string
{
    if ($to === "ISO-8859-1") { $w = 1; }
    elseif ($to === "UTF-16" || $to === "UTF-16BE" || $to === "UTF-16LE") { $w = 2; }
    elseif ($to === "UTF-32" || $to === "UTF-32BE" || $to === "UTF-32LE") { $w = 4; }
    else { return null; }
    $le = \str_ends_with($to, "LE");
    $n = \strlen($s);
    // at most one unit per input byte
    $out = \Runtime\Unsafe\str_alloc($n * $w);
    $p = \Runtime\Unsafe\addr($s);
    $d = \Runtime\Unsafe\addr($out);
    $i = 0;
    $o = 0;
    while ($i < $n) {
        $cp = \Runtime\Unsafe\load_u8($p, $i);
        if ($cp < 0x80) {
            $i = $i + 1;
        } elseif ($cp < 0xE0) {
            $cp = (($cp & 0x1F) << 6) | (\Runtime\Unsafe\load_u8($p, $i + 1) & 0x3F);
            $i = $i + 2;
        } else {
            $len = $cp < 0xF0 ? 3 : 4;
            $cp = $cp & ($len === 3 ? 0x0F : 0x07);
            for ($k = 1; $k < $len; $k = $k + 1) {
                $cp = ($cp << 6) | (\Runtime\Unsafe\load_u8($p, $i + $k) & 0x3F);
            }
            $i = $i + $len;
        }
        if ($w === 1) {
            if ($cp > 0xFF) { return null; }
            \Runtime\Unsafe\store_u8($d, $o, $cp);
        } elseif ($w === 2) {
            if ($cp > 0xFFFF) {
                $u = 0xD800 | (($cp - 0x10000) >> 10);
                \Runtime\Unsafe\store_u8($d, $o, $le ? $u : $u >> 8);
                \Runtime\Unsafe\store_u8($d, $o + 1, $le ? $u >> 8 : $u);
                $cp = 0xDC00 | ($cp & 0x3FF);
                $o = $o + 2;
            }
            \Runtime\Unsafe\store_u8($d, $o, $le ? $cp : $cp >> 8);
            \Runtime\Unsafe\store_u8($d, $o + 1, $le ? $cp >> 8 : $cp);
        } else {
            \Runtime\Unsafe\store_u8($d, $o, $le ? $cp : $cp >> 24);
            \Runtime\Unsafe\store_u8($d, $o + 1, $le ? $cp >> 8 : $cp >> 16);
            \Runtime\Unsafe\store_u8($d, $o + 2, $le ? $cp >> 16 : $cp >> 8);
            \Runtime\Unsafe\store_u8($d, $o + 3, $le ? $cp >> 24 : $cp);
        }
        $o = $o + $w;
    }
    return $o === $n * $w ? $out : \substr($out, 0, $o);
}

/**
 * One decoder step from byte `$i` (< `$n`): the offset past a well-formed
 * character, or the NEGATED offset past an ill-formed prefix (always > `$i`, so
 * the sign is free). Maximal subpart: a lead byte followed by a byte outside its
 * allowed range is an error on its own, and the next byte starts afresh.
 */
function __mc_mb_u8_step(string $s, int $i, int $n): int
{
    $b = \ord($s[$i]);
    if ($b < 0x80) { return $i + 1; }
    if ($b < 0xC2 || $b > 0xF4) { return -($i + 1); }
    $lo = 0x80;
    $hi = 0xBF;
    $need = 1;
    if ($b >= 0xF0) {
        $need = 3;
        if ($b === 0xF0) { $lo = 0x90; }
        if ($b === 0xF4) { $hi = 0x8F; }
    } elseif ($b >= 0xE0) {
        $need = 2;
        if ($b === 0xE0) { $lo = 0xA0; }
        if ($b === 0xED) { $hi = 0x9F; }
    }
    $j = $i + 1;
    if ($j >= $n) { return -$j; }
    $c = \ord($s[$j]);
    if ($c < $lo || $c > $hi) { return -$j; }
    $j = $j + 1;
    while ($need > 1) {
        if ($j >= $n) { return -$j; }
        $c = \ord($s[$j]);
        if ($c < 0x80 || $c > 0xBF) { return -$j; }
        $j = $j + 1;
        $need = $need - 1;
    }
    return $j;
}

/** Codepoint of the (generalized) UTF-8 character at `[$i, $next)`; `$kind` 1 reads one raw byte. */
function __mc_mb_cp(int $kind, string $s, int $i, int $next): int
{
    $b = \ord($s[$i]);
    if ($kind !== 0 || $next === $i + 1) { return $b; }
    $len = $next - $i;
    $cp = $len === 2 ? $b & 0x1F : ($len === 3 ? $b & 0x0F : $b & 0x07);
    $k = $i + 1;
    while ($k < $next) {
        $cp = ($cp << 6) | (\ord($s[$k]) & 0x3F);
        $k = $k + 1;
    }
    return $cp;
}

/** UTF-8 bytes of a codepoint (a surrogate is spelled too — generalized UTF-8). */
function __mc_mb_u8_chr(int $cp): string
{
    if ($cp < 0x80) { return \chr($cp); }
    if ($cp < 0x800) { return \chr(0xC0 | ($cp >> 6)) . \chr(0x80 | ($cp & 0x3F)); }
    if ($cp < 0x10000) {
        return \chr(0xE0 | ($cp >> 12)) . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
    }
    return \chr(0xF0 | ($cp >> 18)) . \chr(0x80 | (($cp >> 12) & 0x3F))
        . \chr(0x80 | (($cp >> 6) & 0x3F)) . \chr(0x80 | ($cp & 0x3F));
}

/** Whether `$cp` is a Unicode scalar value. */
function __mc_mb_scalar(int $cp): bool
{
    return $cp >= 0 && $cp <= 0x10FFFF && ($cp < 0xD800 || $cp > 0xDFFF);
}

/**
 * UTF-8 bytes `[$from, $to)` with every malformed unit replaced — by `$sub`
 * when given (the marker), else by the current substitute.
 */
function __mc_mb_scrub_range(int $kind, string $s, int $from, int $to, ?string $sub = null): string
{
    $out = "";
    $run = $from;
    $i = $from;
    $haveSub = $sub !== null;
    while (true) {
        // (here and below: natively the lead byte is tested before the call, non-ASCII text asks at every
        // character; on LLVM the builtin is inline and the extra test costs)
        if (!\__native_backend() || ($i < $to && \ord($s[$i]) < 0x80)) { $i = \__mc_mb_ascii_run($s, $i, $to); }
        if ($i >= $to) { break; }
        $next = \__mc_mb_u8_step($s, $i, $to);
        if ($next > 0) { $i = $next; continue; }
        if (!$haveSub) { $sub = \__mc_mb_bad_bytes("UTF-8"); $haveSub = true; }
        $out = $out . \substr($s, $run, $i - $run) . $sub;
        $i = -$next;
        $run = $i;
    }
    if ($run === $from) { return \substr($s, $from, $to - $from); }
    return $out . \substr($s, $run, $to - $run);
}

/** mblen table length of the UTF-8 sequence led by byte `$b`. */
function __mc_mb_u8_mblen(int $b): int
{
    if ($b < 0xC2) { return 1; }
    if ($b < 0xE0) { return 2; }
    if ($b < 0xF0) { return 3; }
    if ($b < 0xF5) { return 4; }
    return 1;
}

/** Characters under the fast count: bytes of `[0, $to)` that are not 10xxxxxx. */
function __mc_mb_u8_fastlen(string $s, int $to): int
{
    if (\Runtime\Unsafe\utf8_flags($s) === 3) { return $to; }
    $p = \Runtime\Unsafe\addr($s);
    $c = $to;
    $i = 0;
    while ($i + 8 <= $to) {
        // a word at a time: per byte, bit 0 of $t says 10xxxxxx; up to 127 words sum in the byte lanes, then across them
        $end = $to - 8 < $i + 1008 ? $to - 8 : $i + 1008;
        $t = 0;
        while ($i <= $end) {
            $w = \Runtime\Unsafe\load_i64($p, $i);
            $t = $t + (($w >> 7) & ~($w >> 6) & 0x0101010101010101);
            $i = $i + 8;
        }
        $t = ($t & 0x00FF00FF00FF00FF) + (($t >> 8) & 0x00FF00FF00FF00FF);
        $c = $c - ((\Manticore\wrapping_mul($t, 0x0001000100010001) >> 48) & 0xFFFF);
    }
    while ($i < $to) {
        if ((\Runtime\Unsafe\load_u8($p, $i) & 0xC0) === 0x80) { $c = $c - 1; }
        $i = $i + 1;
    }
    return $c;
}

/**
 * Byte offset of character `$offset` of a UTF-8 string the way Zend's search
 * walks it: forward by the mblen table, backward (negative) by the fast count.
 * -1 when the offset falls outside the string.
 */
function __mc_mb_u8_offset(string $s, int $offset): int
{
    $n = \strlen($s);
    if (\Runtime\Unsafe\utf8_flags($s) === 3) {
        if ($offset > $n || $offset < -$n) { return -1; }
        return $offset < 0 ? $n + $offset : $offset;
    }
    if ($offset < 0) {
        $pos = $n;
        while ($offset < 0) {
            if ($pos <= 0) { return -1; }
            $pos = $pos - 1;
            if ((\ord($s[$pos]) & 0xC0) !== 0x80) { $offset = $offset + 1; }
        }
        return $pos;
    }
    $pos = 0;
    while ($offset > 0) {
        if ($pos >= $n) { return -1; }
        $pos = $pos + \__mc_mb_u8_mblen(\ord($s[$pos]));
        $offset = $offset - 1;
    }
    return $pos > $n ? $n : $pos;
}

/**
 * Zend's mb_find_strpos over UTF-8 haystack/needle: character position of the
 * first (or last) match, -1 not found, -2 offset outside the haystack.
 */
function __mc_mb_find(string $h, string $nd, int $offset, bool $reverse): int
{
    $start = \__mc_mb_u8_offset($h, $offset);
    if ($start < 0) { return -2; }
    $n = \strlen($h);
    $m = \strlen($nd);
    if ($n < $m) { return -1; }
    $at = false;
    if (!$reverse) {
        $at = \strpos($h, $nd, $start);
    } elseif ($offset >= 0) {
        $at = \strrpos(\substr($h, $start), $nd);
        if ($at !== false) { $at = $at + $start; }
    } else {
        $end = $start;
        $k = \__mc_mb_u8_fastlen($nd, $m);
        while ($k > 0 && $end < $n) {
            $end = $end + \__mc_mb_u8_mblen(\ord($h[$end]));
            $k = $k - 1;
        }
        if ($end > $n) { $end = $n; }
        $at = \strrpos(\substr($h, 0, $end), $nd);
    }
    if ($at === false) { return -1; }
    return \__mc_mb_u8_fastlen($h, $at);
}

/** Character count of UTF-8 under the decoder; the walk leaves what it found in the header. */
function __mc_mb_u8_len(string $s): int
{
    $n = \strlen($s);
    $f = \Runtime\Unsafe\utf8_flags($s);
    if ($f >= 2) { return $f === 3 ? $n : \__mc_mb_u8_fastlen($s, $n); }
    $i = 0;
    $c = 0;
    $ok = true;
    while (true) {
        $r = \__native_backend() && ($i >= $n || \ord($s[$i]) >= 0x80) ? $i : \__mc_mb_ascii_run($s, $i, $n);
        $c = $c + ($r - $i);
        $i = $r;
        if ($i >= $n) { break; }
        $b = \ord($s[$i]);
        if ($b >= 0xC2 && $b < 0xE0 && $i + 1 < $n && (\ord($s[$i + 1]) & 0xC0) === 0x80) {
            $i = $i + 2;
            $c = $c + 1;
            continue;
        }
        $next = \__mc_mb_u8_step($s, $i, $n);
        if ($next < 0) { $ok = false; }
        $i = $next < 0 ? -$next : $next;
        $c = $c + 1;
    }
    if ($ok) { \Runtime\Unsafe\utf8_mark($s, $c === $n ? 3 : 2); }
    return $c;
}

/** Unit width for the raw-arithmetic kinds: 1 single-byte, 2/4 fixed-width; 0 = walk UTF-8. */
function __mc_mb_unit_width(string $enc, int $kind): int
{
    if ($kind === 1) { return 1; }
    if ($kind === 2) { return \__mc_mb_width($enc); }
    return 0;
}

/** Character count of `$s` in `$enc`. */
function __mc_mb_len(string $enc, int $kind, string $s): int
{
    if ($kind === 0) { return \__mc_mb_u8_len($s); }
    if ($kind === 3) {
        $u = \__mc_mb_dec8($enc, $s);
        return \__mc_mb_u8_fastlen($u, \strlen($u));
    }
    return \intdiv(\strlen($s), \__mc_mb_unit_width($enc, $kind));
}

/** {@see __mc_mb_seek} over well-formed UTF-8: every byte that is not 10xxxxxx starts a character. */
function __mc_mb_u8_skip(string $s, int $i, int $chars): int
{
    $n = \strlen($s);
    $p = \Runtime\Unsafe\addr($s);
    while ($chars >= 8 && $i + 8 <= $n) {
        $x = \Runtime\Unsafe\load_i64($p, $i);
        $x = ($x >> 7) & ~($x >> 6) & 0x0101010101010101;
        $chars = $chars - 8 + ((\Manticore\wrapping_mul($x, 0x0101010101010101) >> 56) & 15);
        $i = $i + 8;
    }
    // the last word may have ended inside a character
    while ($i < $n && (\Runtime\Unsafe\load_u8($p, $i) & 0xC0) === 0x80) { $i = $i + 1; }
    while ($chars > 0 && $i < $n) {
        $i = $i + \__mc_mb_u8_mblen(\Runtime\Unsafe\load_u8($p, $i));
        $chars = $chars - 1;
    }
    return $i;
}

/** Byte offset where character `$chars` starts, counting from byte `$from`; `$w` 0 walks UTF-8. */
function __mc_mb_seek(int $w, string $s, int $from, int $chars): int
{
    $n = \strlen($s);
    if ($w === 0) {
        $f = \Runtime\Unsafe\utf8_flags($s);
        // a far seek is worth validating the whole string for: the word-wise skip repays it, and the header keeps it
        if ($f < 2 && $chars >= 256 && $chars >= ($n >> 3) && \__mc_mb_u8_valid($s)) { $f = \Runtime\Unsafe\utf8_flags($s); }
        if ($f === 2) { return \__mc_mb_u8_skip($s, $from, $chars); }
        if ($f === 3) { $w = 1; }
    }
    if ($w > 0) {
        if ($chars >= $n - $from) { return $n; }
        $at = $from + $chars * $w;
        return $at > $n ? $n : $at;
    }
    $i = $from;
    while ($chars > 0 && $i < $n) {
        $lim = $chars < $n - $i ? $i + $chars : $n;
        $r = \__native_backend() && \ord($s[$i]) >= 0x80 ? $i : \__mc_mb_ascii_run($s, $i, $lim);
        $chars = $chars - ($r - $i);
        $i = $r;
        if ($chars <= 0 || $i >= $n) { break; }
        $next = \__mc_mb_u8_step($s, $i, $n);
        $i = $next < 0 ? -$next : $next;
        $chars = $chars - 1;
    }
    return $i;
}

/**
 * mb_substr's byte range `[from, to)` over `$s` (UTF-8 when `$w` is 0, else
 * units of `$w` bytes); `$length` null = to the end. Empty range = `[0, 0]`.
 * @return int[]
 */
function __mc_mb_range(int $w, string $s, int $start, ?int $length): array
{
    $total = -1;
    if ($start < 0 || ($length !== null && $length < 0)) {
        $total = $w > 0 ? \intdiv(\strlen($s), $w) : \__mc_mb_u8_len($s);
    }
    if ($start < 0) {
        $start = $total + $start;
        if ($start < 0) { $start = 0; }
    }
    $from = \__mc_mb_seek($w, $s, 0, $start);
    $n = \strlen($s);
    if ($from >= $n) { return [0, 0]; }
    $to = $n;
    if ($length !== null) {
        $len = $length;
        if ($len < 0) {
            $len = $total - $start + $len;
            if ($len <= 0) { return [0, 0]; }
        }
        $to = \__mc_mb_seek($w, $s, $from, $len);
    }
    return [$from, $to];
}

/** mb_substr's body for a resolved encoding. */
function __mc_mb_substr(string $enc, int $kind, string $s, int $start, ?int $length): string
{
    if ($kind === 3) {
        $u = \__mc_mb_dec8($enc, $s);
        $r = \__mc_mb_range(0, $u, $start, $length);
        return (string)\__mc_mb_enc8($enc, \substr($u, $r[0], $r[1] - $r[0]));
    }
    $r = \__mc_mb_range(\__mc_mb_unit_width($enc, $kind), $s, $start, $length);
    if ($kind === 0 && \Runtime\Unsafe\utf8_flags($s) < 2) { return \__mc_mb_scrub_range(0, $s, $r[0], $r[1]); }
    return \substr($s, $r[0], $r[1] - $r[0]);
}

function mb_internal_encoding(?string $encoding = null): string|bool
{
    if ($encoding === null) { return \__mc_mb_internal(); }
    $canon = \__mc_mb_canon($encoding);
    if ($canon === "") {
        throw new \ValueError("mb_internal_encoding(): Argument #1 (\$encoding) must be a valid encoding, \"" . $encoding . "\" given");
    }
    \__mc_mb_internal($canon);
    return true;
}

function mb_substitute_character(string|int|null $substitute_character = null): string|int|bool
{
    if ($substitute_character === null) {
        $st = \__mc_mb_subst();
        if ($st[0] === 1) { return "none"; }
        if ($st[0] === 2) { return "long"; }
        if ($st[0] === 3) { return "entity"; }
        return $st[1];
    }
    if (\is_string($substitute_character)) {
        $v = \strtolower($substitute_character);
        $mode = $v === "none" ? 1 : ($v === "long" ? 2 : ($v === "entity" ? 3 : -1));
        if ($mode < 0) {
            throw new \ValueError("mb_substitute_character(): Argument #1 (\$substitute_character) must be \"none\", \"long\", \"entity\" or a valid codepoint");
        }
        \__mc_mb_subst($mode);
        return true;
    }
    $cp = (int)$substitute_character;
    if (!\__mc_mb_scalar($cp)) {
        throw new \ValueError("mb_substitute_character(): Argument #1 (\$substitute_character) is not a valid codepoint");
    }
    \__mc_mb_subst(0, $cp);
    return true;
}

/** @return string[] */
function mb_list_encodings(): array
{
    return \__mc_mb_list();
}

/** @return string[] */
function mb_encoding_aliases(string $encoding): array
{
    return \__mc_mb_alias_table()[\__mc_mb_enc($encoding, "mb_encoding_aliases", 1)];
}

function mb_preferred_mime_name(string $encoding): string|false
{
    $enc = \__mc_mb_enc($encoding, "mb_preferred_mime_name", 1);
    $mime = \__mc_mb_mime_table()[$enc];
    if ($mime === "") {
        throw new \ValueError("mb_preferred_mime_name(): No MIME preferred name corresponding to \"" . $encoding . "\"");
    }
    return $mime;
}

/** ASCII text in a UTF-8 call: characters are bytes, so the string functions answer without resolving the encoding. */
function __mc_mb_bytes(string $s, ?string $encoding): bool
{
    return $encoding === null && \__mc_mb_u8_valid($s) && \Runtime\Unsafe\utf8_flags($s) === 3 && __McMbState::$utf8;
}

function mb_strlen(string $string, ?string $encoding = null): int
{
    if (\__mc_mb_bytes($string, $encoding)) { return \strlen($string); }
    $enc = \__mc_mb_enc($encoding, "mb_strlen", 2);
    return \__mc_mb_len($enc, \__mc_mb_kind_of($enc), $string);
}

function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = null): string
{
    if (\__mc_mb_bytes($string, $encoding)) { return \substr($string, $start, $length); }
    $enc = \__mc_mb_enc($encoding, "mb_substr", 4);
    return \__mc_mb_substr($enc, \__mc_mb_kind_of($enc), $string, $start, $length);
}

/**
 * `mb_strcut($string, $start, $length, $encoding)` — substr measured in BYTES,
 * then pulled back to character boundaries so a cut never splits a multibyte
 * sequence. That is the whole difference from mb_substr, which counts
 * characters: mb_strcut is what you want when a byte budget is the constraint
 * (a column width, a protocol field) and a mangled tail is not acceptable.
 *
 * php's order of operations is load-bearing and reproduced here: snap the START
 * down to a boundary FIRST, and only then measure $length from the snapped
 * offset — `mb_strcut("aä中b", 2, 4)` is two bytes, not five, because the
 * length runs from 1 rather than from 2. A negative $length is resolved against
 * the UNSNAPPED start. UTF-8 snaps back over 10xxxxxx bytes; UCS-2 / UTF-16 /
 * UCS-4 / UTF-32 to a multiple of the unit.
 */
function mb_strcut(string $string, int $start, ?int $length = null, ?string $encoding = null): string
{
    $enc = \__mc_mb_enc($encoding, "mb_strcut", 4);
    $kind = \__mc_mb_kind_of($enc);
    $n = \strlen($string);
    if ($start < 0) {
        $start = $n + $start;
        if ($start < 0) { $start = 0; }
    }
    if ($start > $n) { return ''; }
    $len = $n;
    if ($length !== null) {
        $len = $length;
        if ($len < 0) {
            $len = $n - $start + $len;
            if ($len < 0) { $len = 0; }
        }
    }
    if ($kind === 1) { return \substr($string, $start, $len); }
    if ($kind !== 0) {
        // Fixed width: start and length each round down to a unit, the end clamps
        // to the last whole unit. UTF-16 instead clamps the length against
        // the UNALIGNED start, aligns start and length each on its own, and drops
        // a trailing high surrogate.
        $utf16 = \str_starts_with($enc, "UTF-16");
        $w = $utf16 ? 2 : \__mc_mb_width($enc);
        if ($w === 0) {
            $table = \__mc_mb_mblen_table($enc);
            if ($table === "") {
                throw new \Error("mb_strcut(): the \"" . $enc . "\" encoding is not supported yet");
            }
            // Zend's mbfl_strcut: walk lead bytes from the front for both ends.
            $p = 0;
            $m = 0;
            while ($p < $start) {
                $m = \ord($table[\ord($string[$p])]) - 48;
                $p = $p + $m;
            }
            if ($p > $start) { $p = $p - $m; }
            $from = $p;
            if ($len >= $n - $from) { return \substr($string, $from); }
            $q = $p + $len;
            while ($p < $q) {
                $m = \ord($table[\ord($string[$p])]) - 48;
                $p = $p + $m;
            }
            if ($p > $q) { $p = $p - $m; }
            return \substr($string, $from, $p - $from);
        }
        if (!$utf16) {
            $start = $start - $start % $w;
            $end = $start + $len - $len % $w;
            if ($end > $n) { $end = $n - $n % $w; }
            return $end > $start ? \substr($string, $start, $end - $start) : "";
        }
        // A leading byte-order mark of plain UTF-16 is not part of what is cut.
        $le = \str_ends_with($enc, "LE");
        if ($enc === "UTF-16" && $n >= 2 && ($string[0] . $string[1] === "\xFE\xFF" || $string[0] . $string[1] === "\xFF\xFE")) {
            $le = $string[0] === "\xFF";
            $string = \substr($string, 2);
            $n = $n - 2;
            $start = $start < 2 ? 0 : $start - 2;
        }
        if ($len > $n - $start) { $len = $n - $start; }
        $start = $start - $start % $w;
        $len = $len - $len % $w;
        if ($len < $w) { return ""; }
        if ($utf16) {
            $last = \__mc_mb_unit($string, $start + $len - 2, 2, $le);
            if ($last >= 0xD800 && $last <= 0xDBFF) { $len = $len - 2; }
        }
        return \substr($string, $start, $len);
    }

    while ($start > 0 && $start < $n && (\ord($string[$start]) & 0xC0) === 0x80) { $start = $start - 1; }
    $end = $start + $len;
    if ($end > $n) { $end = $n; }
    while ($end > $start && $end < $n && (\ord($string[$end]) & 0xC0) === 0x80) { $end = $end - 1; }

    return \substr($string, $start, $end - $start);
}

/** @return string[] */
function mb_str_split(string $string, int $length = 1, ?string $encoding = null): array
{
    if ($length < 1) {
        throw new \ValueError("mb_str_split(): Argument #2 (\$length) must be greater than 0");
    }
    if ($length > 1073741823) {
        throw new \ValueError("mb_str_split(): Argument #2 (\$length) is too large");
    }
    $enc = \__mc_mb_enc($encoding, "mb_str_split", 3);
    $kind = \__mc_mb_kind_of($enc);
    $out = [];
    if ($kind === 1 || $kind === 2) {
        $step = $length * \__mc_mb_unit_width($enc, $kind);
        $n = \strlen($string);
        $i = 0;
        while ($i < $n) {
            $out[] = \substr($string, $i, $step);
            $i = $i + $step;
        }
        return $out;
    }
    if ($kind === 0 && $length === 1) {
        $n = \strlen($string);
        $i = 0;
        while ($i < $n) {
            $b = \ord($string[$i]);
            $l = $b < 0xC2 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : ($b < 0xF5 ? 4 : 1)));
            if ($i + $l > $n) { $l = $n - $i; }
            if ($l === 1) { $out[] = $string[$i]; } else { $out[] = \substr($string, $i, $l); }
            $i = $i + $l;
        }
        return $out;
    }
    $table = $kind === 3 ? \__mc_mb_mblen_table($enc) : "";
    if ($table !== "") {
        $n = \strlen($string);
        $i = 0;
        while ($i < $n) {
            $j = $i;
            $k = $length;
            while ($k > 0 && $j < $n) {
                $j = $j + (\ord($table[\ord($string[$j])]) - 48);
                $k = $k - 1;
            }
            if ($j > $n) { $j = $n; }
            $out[] = \substr($string, $i, $j - $i);
            $i = $j;
        }
        return $out;
    }
    $s = $kind === 3 ? \__mc_mb_dec8($enc, $string) : $string;
    $n = \strlen($s);
    $i = 0;
    while ($i < $n) {
        $j = $i;
        $k = $length;
        while ($k > 0 && $j < $n) {
            $j = $j + \__mc_mb_u8_mblen(\ord($s[$j]));
            $k = $k - 1;
        }
        if ($j > $n) { $j = $n; }
        $piece = \substr($s, $i, $j - $i);
        $out[] = $kind === 3 ? (string)\__mc_mb_enc8($enc, $piece) : $piece;
        $i = $j;
    }
    return $out;
}

/**
 * Search position shared by the strpos family; throws on an offset outside the
 * haystack. UTF-8 is searched raw, anything else decoded (marked) first.
 */
function __mc_mb_pos(string $fn, string $enc, string $haystack, string $needle, int $offset, bool $reverse): int
{
    if (\__mc_mb_kind_of($enc) !== 0) {
        $haystack = \__mc_mb_fast($haystack, $enc, "UTF-8", true);
        $needle = \__mc_mb_fast($needle, $enc, "UTF-8", true);
    }
    $at = \__mc_mb_find($haystack, $needle, $offset, $reverse);
    if ($at === -2) {
        throw new \ValueError($fn . "(): Argument #3 (\$offset) must be contained in argument #1 (\$haystack)");
    }
    return $at;
}

function mb_strpos(string $haystack, string $needle, int $offset = 0, ?string $encoding = null): int|false
{
    $at = \__mc_mb_pos("mb_strpos", \__mc_mb_enc($encoding, "mb_strpos", 4), $haystack, $needle, $offset, false);
    return $at < 0 ? false : $at;
}

function mb_strrpos(string $haystack, string $needle, int $offset = 0, ?string $encoding = null): int|false
{
    $at = \__mc_mb_pos("mb_strrpos", \__mc_mb_enc($encoding, "mb_strrpos", 4), $haystack, $needle, $offset, true);
    return $at < 0 ? false : $at;
}

function mb_strstr(string $haystack, string $needle, bool $before_needle = false, ?string $encoding = null): string|false
{
    $enc = \__mc_mb_enc($encoding, "mb_strstr", 4);
    $at = \__mc_mb_pos("mb_strstr", $enc, $haystack, $needle, 0, false);
    if ($at < 0) { return false; }
    $kind = \__mc_mb_kind_of($enc);
    return $before_needle ? \__mc_mb_substr($enc, $kind, $haystack, 0, $at) : \__mc_mb_substr($enc, $kind, $haystack, $at, null);
}

function mb_strrchr(string $haystack, string $needle, bool $before_needle = false, ?string $encoding = null): string|false
{
    $enc = \__mc_mb_enc($encoding, "mb_strrchr", 4);
    $at = \__mc_mb_pos("mb_strrchr", $enc, $haystack, $needle, 0, true);
    if ($at < 0) { return false; }
    $kind = \__mc_mb_kind_of($enc);
    return $before_needle ? \__mc_mb_substr($enc, $kind, $haystack, 0, $at) : \__mc_mb_substr($enc, $kind, $haystack, $at, null);
}

function mb_substr_count(string $haystack, string $needle, ?string $encoding = null): int
{
    if ($needle === "") {
        throw new \ValueError("mb_substr_count(): Argument #2 (\$needle) must not be empty");
    }
    $enc = \__mc_mb_enc($encoding, "mb_substr_count", 3);
    $n = \__mc_mb_fast($needle, $enc, "UTF-8", true);
    if ($n === "") {
        throw new \ValueError("mb_substr_count(): Argument #2 (\$needle) must not be empty");
    }
    return \substr_count(\__mc_mb_fast($haystack, $enc, "UTF-8", true), $n);
}

/** Whether `$s` has no malformed unit in `$enc`. */
function __mc_mb_valid(string $enc, string $s): bool
{
    if ($enc === "UTF-8") { return \__mc_mb_u8_valid($s); }
    if (\str_starts_with($enc, "UCS-4")) { return \strlen($s) % 4 === 0; }
    if ($enc === "UTF-7" || $enc === "UTF7-IMAP") { return \__mc_mb_utf7_check($s, $enc === "UTF7-IMAP"); }
    if (\__mc_mb_kind_of($enc) !== 0) { return !\str_contains(\__mc_mb_dec8($enc, $s), "\xFF"); }
    return \__mc_mb_u8_valid($s);
}

/** @param array<mixed> $value */
function __mc_mb_valid_array(string $enc, array $value): bool
{
    foreach ($value as $k => $v) {
        if (\is_string($k) && !\__mc_mb_valid($enc, $k)) { return false; }
        if (\is_string($v)) {
            if (!\__mc_mb_valid($enc, $v)) { return false; }
        } elseif (\is_array($v)) {
            if (!\__mc_mb_valid_array($enc, $v)) { return false; }
        }
    }
    return true;
}

function mb_check_encoding(array|string|null $value = null, ?string $encoding = null): bool
{
    if ($encoding === "UTF-8" && \is_string($value)) { return \__mc_mb_u8_valid($value); }
    $enc = \__mc_mb_enc($encoding, "mb_check_encoding", 2);
    if ($value === null) { return true; }
    if (\is_array($value)) { return \__mc_mb_valid_array($enc, $value); }
    return \__mc_mb_valid($enc, (string)$value);
}

function mb_scrub(string $string, ?string $encoding = null): string
{
    $enc = \__mc_mb_enc($encoding, "mb_scrub", 2);
    $kind = \__mc_mb_kind_of($enc);
    if ($kind === 0) { return \__mc_mb_scrub_range(0, $string, 0, \strlen($string)); }
    if (\str_starts_with($enc, "UCS-4")) {
        $out = "";
        foreach (\__mc_mb_fixed_units($enc, $string) as $v) {
            $out = $out . ($v < 0 ? \__mc_mb_bad_bytes($enc) : \__mc_mb_pack($v, 4, \str_ends_with($enc, "LE")));
        }
        return $out;
    }
    return \__mc_mb_fast($string, $enc, $enc);
}

/** The encodings mb_ord / mb_chr refuse (Zend's php_mb_is_unsupported_no_encoding). */
function __mc_mb_no_ord(string $enc): bool
{
    return $enc === "BASE64" || $enc === "UUENCODE" || $enc === "HTML-ENTITIES" || $enc === "Quoted-Printable"
        || $enc === "UTF-7" || $enc === "UTF7-IMAP" || $enc === "JIS" || \str_starts_with($enc, "ISO-2022-JP")
        || \str_starts_with($enc, "CP5022");
}

function mb_ord(string $string, ?string $encoding = null): int|false
{
    if ($string === "") {
        throw new \ValueError("mb_ord(): Argument #1 (\$string) must not be empty");
    }
    $enc = \__mc_mb_enc($encoding, "mb_ord", 2);
    if (\__mc_mb_no_ord($enc)) {
        throw new \ValueError("mb_ord() does not support the \"" . $enc . "\" encoding");
    }
    if (\__mc_mb_kind_of($enc) === 0) {
        $next = \__mc_mb_u8_step($string, 0, \strlen($string));
        return $next < 0 ? false : \__mc_mb_cp(0, $string, 0, $next);
    }
    $units = \str_starts_with($enc, "UCS-4") ? \__mc_mb_fixed_units($enc, $string) : \__mc_mb_units(\__mc_mb_dec8($enc, $string));
    if ($units === [] || $units[0] < 0) { return false; }
    return $units[0];
}

function mb_chr(int $codepoint, ?string $encoding = null): string|false
{
    $enc = \__mc_mb_enc($encoding, "mb_chr", 2);
    if (\__mc_mb_no_ord($enc)) {
        throw new \ValueError("mb_chr() does not support the \"" . $enc . "\" encoding");
    }
    if (\__mc_mb_kind_of($enc) === 0) { return \__mc_mb_scalar($codepoint) ? \__mc_mb_u8_chr($codepoint) : false; }
    // Past UTF-8 a surrogate is just a codepoint: UTF-16 and UCS-2 spell it, UTF-32 refuses it.
    if ($codepoint < 0 || $codepoint > 0x10FFFF) { return false; }
    $u = \__mc_mb_u8_chr($codepoint);
    $b = \__mc_mb_enc8($enc, $u, true);
    return $b === null ? false : $b;
}

function mb_str_pad(string $string, int $length, string $pad_string = " ", int $pad_type = STR_PAD_RIGHT, ?string $encoding = null): string
{
    if ($pad_string === "") {
        throw new \ValueError("mb_str_pad(): Argument #3 (\$pad_string) must not be empty");
    }
    if ($pad_type !== STR_PAD_LEFT && $pad_type !== STR_PAD_RIGHT && $pad_type !== STR_PAD_BOTH) {
        throw new \ValueError("mb_str_pad(): Argument #4 (\$pad_type) must be STR_PAD_LEFT, STR_PAD_RIGHT, or STR_PAD_BOTH");
    }
    $enc = \__mc_mb_enc($encoding, "mb_str_pad", 5);
    $kind = \__mc_mb_kind_of($enc);
    $have = \__mc_mb_len($enc, $kind, $string);
    if ($length <= $have) { return $string; }
    $fill = $length - $have;
    $left = 0;
    if ($pad_type === STR_PAD_LEFT) {
        $left = $fill;
    } elseif ($pad_type === STR_PAD_BOTH) {
        $left = \intdiv($fill, 2);
    }
    $padLen = \__mc_mb_len($enc, $kind, $pad_string);
    if ($padLen === 0) {
        throw new \ValueError("mb_str_pad(): Argument #3 (\$pad_string) must not be empty");
    }
    return \__mc_mb_pad_run($enc, $kind, $pad_string, $padLen, $left) . $string
        . \__mc_mb_pad_run($enc, $kind, $pad_string, $padLen, $fill - $left);
}

/** `$chars` characters of the pad string repeated. */
function __mc_mb_pad_run(string $enc, int $kind, string $pad, int $padLen, int $chars): string
{
    if ($chars <= 0 || $padLen <= 0) { return ""; }
    $out = \str_repeat($pad, \intdiv($chars, $padLen));
    $rest = $chars % $padLen;
    if ($rest > 0) { $out = $out . \__mc_mb_substr($enc, $kind, $pad, 0, $rest); }
    return $out;
}

/**
 * The trim set as a codepoint => true map: `$characters` decoded, or php's
 * default (ASCII whitespace + NUL + the Unicode spaces).
 * @return array<int,bool>
 */
function __mc_mb_trim_set(string $enc, ?string $characters): array
{
    $set = [];
    if ($characters !== null) {
        $units = \__mc_mb_kind_of($enc) === 2 ? \__mc_mb_fixed_units($enc, $characters) : \__mc_mb_units(\__mc_mb_dec8($enc, $characters));
        foreach ($units as $cp) { $set[$cp] = true; }
        return $set;
    }
    foreach ([0x20, 0x0C, 0x0A, 0x0D, 0x09, 0x0B, 0x00, 0xA0, 0x1680, 0x2028, 0x2029, 0x202F, 0x205F,
        0x3000, 0x85, 0x180E] as $cp) {
        $set[$cp] = true;
    }
    $cp = 0x2000;
    while ($cp <= 0x200A) {
        $set[$cp] = true;
        $cp = $cp + 1;
    }
    return $set;
}

/**
 * Shared trim body: `$side` 1 left, 2 right, 3 both. Zend's shape, kept because
 * it is observable: count the leading and trailing trimmable characters in one
 * pass, then answer mb_substr(left, total - left - right). When BOTH sides
 * swallow everything that length goes negative (a size_t underflow in C) and
 * the cut runs to the end of the string; for a fixed-width encoding the counts
 * are of units after any byte-order mark while the cut is raw, mark included.
 */
function __mc_mb_trim(string $fn, int $side, string $string, ?string $characters, ?string $encoding): string
{
    $enc = \__mc_mb_enc($encoding, $fn, 3);
    $set = \__mc_mb_trim_set($enc, $characters);
    $kind = \__mc_mb_kind_of($enc);
    $cps = $kind === 2 ? \__mc_mb_fixed_units($enc, $string) : \__mc_mb_units(\__mc_mb_dec8($enc, $string));
    $left = 0;
    $right = 0;
    $leading = ($side & 1) !== 0;
    foreach ($cps as $cp) {
        if (isset($set[$cp])) {
            if ($leading) { $left = $left + 1; }
            if (($side & 2) !== 0) { $right = $right + 1; }
        } else {
            $leading = false;
            $right = 0;
        }
    }
    if ($left === 0 && $right === 0) { return $string; }
    $len = \count($cps) - $left - $right;
    return \__mc_mb_substr($enc, $kind, $string, $left, $len < 0 ? null : $len);
}

function mb_trim(string $string, ?string $characters = null, ?string $encoding = null): string
{
    return \__mc_mb_trim("mb_trim", 3, $string, $characters, $encoding);
}

function mb_ltrim(string $string, ?string $characters = null, ?string $encoding = null): string
{
    return \__mc_mb_trim("mb_ltrim", 1, $string, $characters, $encoding);
}

function mb_rtrim(string $string, ?string $characters = null, ?string $encoding = null): string
{
    return \__mc_mb_trim("mb_rtrim", 2, $string, $characters, $encoding);
}

/**
 * The current detect order (canonical names). php derives the default from
 * `mbstring.language`, which is "neutral" without an ini: ASCII, UTF-8 — and
 * that is also what "auto" expands to.
 * @param string[]|null $set
 * @return string[]
 */
function __mc_mb_detect_order_state(?array $set = null): array
{
    static $order = ["ASCII", "UTF-8"];
    if ($set !== null) { $order = $set; }
    return $order;
}

/**
 * An encoding-list argument resolved to canonical names, the way Zend parses it.
 * A string is comma-separated, may be wrapped in double quotes, and an item that
 * is a case-insensitive PREFIX of "auto" — the empty one included, Zend compares
 * with the item's own length — expands to the default detect order, once. An
 * array takes whole items and expands only "auto" itself.
 * @param string[]|string $value
 * @return string[]
 */
function __mc_mb_parse_list(array|string $value, string $fn, int $arg, string $param): array
{
    $items = [];
    $isString = \is_string($value);
    if ($isString) {
        if ($value === "") { return []; }
        $v = $value;
        if (\strlen($v) > 2 && $v[0] === '"' && $v[\strlen($v) - 1] === '"') { $v = \substr($v, 1, -1); }
        foreach (\explode(",", $v) as $part) { $items[] = \trim($part, " \t"); }
    } else {
        foreach ($value as $part) { $items[] = (string)$part; }
    }
    $out = [];
    $auto = false;
    foreach ($items as $item) {
        $isAuto = $isString ? \strncasecmp($item, "auto", \strlen($item)) === 0 : \strcasecmp($item, "auto") === 0;
        if ($isAuto) {
            if (!$auto) {
                $auto = true;
                foreach (["ASCII", "UTF-8"] as $e) { $out[] = $e; }
            }
            continue;
        }
        $canon = \__mc_mb_canon($item);
        if ($canon === "") {
            throw new \ValueError($fn . "(): Argument #" . $arg . " (\$" . $param . ") contains invalid encoding \"" . $item . "\"");
        }
        $out[] = $canon;
    }
    return $out;
}

/**
 * Drop the byte encodings that are not text (Zend's `no_encoding <= charset_min`).
 * @param string[] $list
 * @return string[]
 */
function __mc_mb_text_encodings(array $list): array
{
    $out = [];
    foreach ($list as $e) {
        if ($e === "BASE64" || $e === "UUENCODE" || $e === "HTML-ENTITIES" || $e === "Quoted-Printable"
            || $e === "7bit" || $e === "8bit") {
            continue;
        }
        $out[] = $e;
    }
    return $out;
}

/** mb_detect_encoding's score for one decoded codepoint. */
function __mc_mb_demerits(int $w): int
{
    if ($w > 0xFFFF) { return 40; }
    if ($w >= 0x21 && $w <= 0x2F) { return 6; }
    static $rare = "";
    if ($rare === "") { $rare = (string)\hex2bin(\__mc_mb_rare_hex()); }
    return ((\ord($rare[$w >> 3]) >> ($w & 7)) & 1) === 1 ? 30 : 1;
}

/**
 * Zend's mb_guess_encoding: every candidate decodes the string; a malformed unit
 * eliminates it (strict) or costs 1000, every codepoint costs its demerits, and
 * the cheapest wins, the earliest on a tie. Candidates with a validator of their
 * own (JIS, ISO-2022-JP, UTF-7, UTF7-IMAP) are pre-checked (strict: dropped,
 * else +500). With `$ordered` each later candidate's total is scaled by
 * 1 + 0.3·i/n — computed in C as a FLOAT (single precision) and truncated back
 * to an integer, both reproduced because ties hinge on them. "" when none is left.
 * @param string[] $cands
 */
function __mc_mb_guess(string $s, array $cands, bool $strict, bool $ordered): string
{
    $n = \count($cands);
    if ($n === 0) { return ""; }
    if ($n === 1) {
        if ($strict && !\__mc_mb_valid($cands[0], $s)) { return ""; }
        return $cands[0];
    }
    if ($s === "") { return $cands[0]; }
    // ASCII reads the same under every ASCII-compatible candidate: all tie, the earliest wins
    if (\__mc_mb_ascii_run($s, 0, \strlen($s)) === \strlen($s)) {
        $same = true;
        foreach ($cands as $enc) {
            if ($enc !== "UTF-8" && $enc !== "ASCII" && !\str_starts_with($enc, "ISO-8859-") && !\str_starts_with($enc, "Windows-125")) {
                $same = false;
                break;
            }
        }
        if ($same) { return $cands[0]; }
    }
    $best = "";
    $bestScore = -1;
    $i = 0;
    foreach ($cands as $enc) {
        $dem = 0;
        $ok = true;
        if ($enc === "JIS" || $enc === "ISO-2022-JP" || $enc === "UTF-7" || $enc === "UTF7-IMAP") {
            if (!\__mc_mb_valid($enc, $s)) {
                if ($strict) { $ok = false; }
                $dem = 500;
            }
        }
        if ($ok) {
            $in = $s;
            if ($enc === "UTF-8" && \str_starts_with($in, "\xEF\xBB\xBF")) { $in = \substr($in, 3); }
            if ($enc === "UTF-16BE" && \str_starts_with($in, "\xFE\xFF")) { $in = \substr($in, 2); }
            if ($enc === "UTF-16LE" && \str_starts_with($in, "\xFF\xFE")) { $in = \substr($in, 2); }
            foreach (\__mc_mb_units(\__mc_mb_dec8($enc, $in, true)) as $w) {
                if ($w < 0) {
                    if ($strict) {
                        $ok = false;
                        break;
                    }
                    $dem = $dem + 1000;
                } else {
                    $dem = $dem + \__mc_mb_demerits($w);
                }
            }
        }
        if ($ok) {
            if ($ordered) {
                $mult = \round((1.0 + (0.3 * $i) / $n) * 8388608.0) / 8388608.0;
                $dem = (int)\floor($dem * $mult);
            }
            if ($bestScore < 0 || $dem < $bestScore) {
                $best = $enc;
                $bestScore = $dem;
            }
        }
        $i = $i + 1;
    }
    return $best;
}

/**
 * Convert one string from the (first detected, when several) source encoding.
 * @param string[] $froms
 */
function __mc_mb_convert(string $s, string $to, array $froms): string
{
    $from = \count($froms) > 1 ? \__mc_mb_guess($s, $froms, false, true) : $froms[0];
    if ($from === "UTF-8") {
        $out = \__mc_mb_u8_fast($s, $to);
        if ($out !== null) { return $out; }
    }
    return \__mc_mb_fast($s, $from, $to);
}

/**
 * @param array<mixed> $a
 * @param string[] $froms
 * @return array<mixed>
 */
function __mc_mb_convert_array(array $a, string $to, array $froms): array
{
    $out = [];
    foreach ($a as $k => $v) {
        $key = \is_string($k) ? \__mc_mb_convert($k, $to, $froms) : $k;
        if (\is_string($v)) {
            $out[$key] = \__mc_mb_convert($v, $to, $froms);
        } elseif (\is_array($v)) {
            $out[$key] = \__mc_mb_convert_array($v, $to, $froms);
        } else {
            $out[$key] = $v;
        }
    }
    return $out;
}

function mb_convert_encoding(array|string $string, string $to_encoding, array|string|null $from_encoding = null): array|string|false
{
    // the usual spelling, before the name and list parsing (only canonical target names match)
    if ($from_encoding === "UTF-8" && \is_string($string)) {
        $out = \__mc_mb_u8_fast($string, $to_encoding);
        if ($out !== null) { return $out; }
    }
    $to = \__mc_mb_canon($to_encoding);
    if ($to === "") {
        throw new \ValueError("mb_convert_encoding(): Argument #2 (\$to_encoding) must be a valid encoding, \"" . $to_encoding . "\" given");
    }
    $froms = $from_encoding === null ? [\__mc_mb_internal()]
        : \__mc_mb_parse_list($from_encoding, "mb_convert_encoding", 3, "from_encoding");
    if (\count($froms) > 1) { $froms = \__mc_mb_text_encodings($froms); }
    if ($froms === []) {
        throw new \ValueError("mb_convert_encoding(): Argument #3 (\$from_encoding) must specify at least one encoding");
    }
    if (\is_array($string)) { return \__mc_mb_convert_array($string, $to, $froms); }
    return \__mc_mb_convert($string, $to, $froms);
}

/** @param string[]|string|null $encodings */
function mb_detect_encoding(string $string, array|string|null $encodings = null, bool $strict = false): string|false
{
    $list = $encodings === null ? \__mc_mb_detect_order_state()
        : \__mc_mb_parse_list($encodings, "mb_detect_encoding", 2, "encodings");
    if ($list === []) {
        throw new \ValueError("mb_detect_encoding(): Argument #2 (\$encodings) must specify at least one encoding");
    }
    $list = \__mc_mb_text_encodings($list);
    if ($list === []) { return false; }
    // Passing mb_list_encodings() itself tells Zend the order means nothing.
    $ordered = !(\is_array($encodings) && $encodings === \__mc_mb_list());
    $got = \__mc_mb_guess($string, $list, $strict, $ordered);
    return $got === "" ? false : $got;
}

/**
 * @param string[]|string|null $encoding
 * @return string[]|bool
 */
function mb_detect_order(array|string|null $encoding = null): array|bool
{
    if ($encoding === null) { return \__mc_mb_detect_order_state(); }
    $list = \__mc_mb_parse_list($encoding, "mb_detect_order", 1, "encoding");
    if ($list === []) {
        throw new \ValueError("mb_detect_order(): Argument #1 (\$encoding) must specify at least one encoding");
    }
    \__mc_mb_detect_order_state($list);
    return true;
}

/**
 * A numeric-entity conversion map as C's uint32 quadruples [lo, hi, offset, mask].
 * @param array<mixed> $map
 * @return int[]
 */
function __mc_mb_convmap(array $map, string $fn): array
{
    if (\count($map) % 4 !== 0) {
        throw new \ValueError($fn . "(): Argument #2 (\$map) must have a multiple of 4 elements");
    }
    $out = [];
    foreach ($map as $v) {
        if (\is_int($v) || \is_float($v) || \is_bool($v) || $v === null || (\is_string($v) && \is_numeric($v))) {
            $out[] = ((int)$v) & 0xFFFFFFFF;
        } else {
            throw new \ValueError($fn . "(): Argument #2 (\$map) must only be composed of values of type int");
        }
    }
    return $out;
}

/**
 * Marked UTF-8 for a C wchar list: 0xFFFFFFFF is the malformed-input marker, a
 * value past U+10FFFF rides the escape (see MbstringCodecs.php).
 * @param int[] $ws
 */
function __mc_mb_wchars8(array $ws): string
{
    $out = "";
    foreach ($ws as $w) {
        if ($w === 0xFFFFFFFF) {
            $out = $out . "\xFF";
        } elseif ($w > 0x10FFFF) {
            $out = $out . "\xFE" . \__mc_mb_pack($w, 4, false);
        } else {
            $out = $out . \__mc_mb_u8_chr($w);
        }
    }
    return $out;
}

/** @param array<mixed> $map */
function mb_encode_numericentity(string $string, array $map, ?string $encoding = null, bool $hex = false): string
{
    $enc = \__mc_mb_enc($encoding, "mb_encode_numericentity", 3);
    $cm = \__mc_mb_convmap($map, "mb_encode_numericentity");
    if ($string === "") { return ""; }
    $n = \count($cm);
    $ws = [];
    foreach (\__mc_mb_raw_units(\__mc_mb_dec8($enc, $string, true)) as $w) {
        $hit = -1;
        $k = 0;
        while ($k < $n) {
            if ($w >= $cm[$k] && $w <= $cm[$k + 1]) {
                $hit = (($w + $cm[$k + 2]) & 0xFFFFFFFF) & $cm[$k + 3];
                break;
            }
            $k = $k + 4;
        }
        if ($hit < 0) {
            $ws[] = $w;
            continue;
        }
        $digits = $hex ? \strtoupper(\dechex($hit)) : (string)$hit;
        $text = "&#" . ($hex ? "x" : "") . $digits . ";";
        $len = \strlen($text);
        $i = 0;
        while ($i < $len) {
            $ws[] = \ord($text[$i]);
            $i = $i + 1;
        }
    }
    return (string)\__mc_mb_enc8($enc, \__mc_mb_wchars8($ws));
}

/**
 * Zend's html_numeric_entity_decode over the whole wchar sequence at once (its
 * 128-wchar batching carries a partial entity over, so the answer is the same):
 * `&#` + 1..10 decimal digits or `&#x` + 1..8 hex digits (lowercase x only),
 * `;` optional, mapped back through the first range whose [lo, hi] holds
 * number - offset; anything else stays literal.
 * @param array<mixed> $map
 */
function mb_decode_numericentity(string $string, array $map, ?string $encoding = null): string
{
    $enc = \__mc_mb_enc($encoding, "mb_decode_numericentity", 3);
    $cm = \__mc_mb_convmap($map, "mb_decode_numericentity");
    if ($string === "") { return ""; }
    $mapN = \count($cm);
    $w = \__mc_mb_raw_units(\__mc_mb_dec8($enc, $string, true));
    $n = \count($w);
    $out = [];
    $i = 0;
    while ($i < $n) {
        if ($w[$i] !== 0x26) {
            $out[] = $w[$i];
            $i = $i + 1;
            continue;
        }
        $p = $i;
        $p2 = $i + 1;
        if ($p2 >= $n || $w[$p2] !== 0x23) {
            $out[] = 0x26;
            $i = $p2;
            continue;
        }
        $p2 = $p2 + 1;
        $hex = $p2 < $n && $w[$p2] === 0x78;
        $value = 0;
        $valid = true;
        if ($hex) {
            $p2 = $p2 + 1;
            while ($p2 < $n && (($w[$p2] >= 0x30 && $w[$p2] <= 0x39) || ($w[$p2] >= 0x41 && $w[$p2] <= 0x46) || ($w[$p2] >= 0x61 && $w[$p2] <= 0x66))) { $p2 = $p2 + 1; }
            $valid = $p2 - $p >= 4 && $p2 - $p <= 11;
            $k = $p + 3;
            while ($valid && $k < $p2) {
                $d = $w[$k];
                $value = ($value * 16 + ($d <= 0x39 ? $d - 0x30 : ($d >= 0x61 ? $d - 0x57 : $d - 0x37))) & 0xFFFFFFFF;
                $k = $k + 1;
            }
        } else {
            while ($p2 < $n && $w[$p2] >= 0x30 && $w[$p2] <= 0x39) { $p2 = $p2 + 1; }
            $valid = $p2 - $p >= 3 && $p2 - $p <= 12;
            $k = $p + 2;
            while ($valid && $k < $p2) {
                if ($value > 0x19999999) { $valid = false; break; }
                $value = ($value * 10 + ($w[$k] - 0x30)) & 0xFFFFFFFF;
                $k = $k + 1;
            }
        }
        $cp = -1;
        if ($valid) {
            $m = 0;
            while ($m < $mapN) {
                $c = ($value - $cm[$m + 2]) & 0xFFFFFFFF;
                if ($c >= $cm[$m] && $c <= $cm[$m + 1]) {
                    $cp = $c;
                    break;
                }
                $m = $m + 4;
            }
        }
        if ($cp >= 0) {
            $out[] = $cp;
            if ($p2 < $n && $w[$p2] === 0x3B) { $p2 = $p2 + 1; }
        } else {
            $k = $p;
            while ($k < $p2) {
                $out[] = $w[$k];
                $k = $k + 1;
            }
        }
        $i = $p2;
    }
    return (string)\__mc_mb_enc8($enc, \__mc_mb_wchars8($out));
}
