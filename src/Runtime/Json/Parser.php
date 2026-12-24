<?php

namespace Runtime\Json;

/**
 * Recursive-descent JSON parser backing the stdlib `json_decode` /
 * `json_validate` bodies: php's scanner exactly (RFC 8259 grammar, strict
 * UTF-8, `\u` surrogate pairs, php's error codes and their precedence,
 * `$depth`, JSON_BIGINT_AS_STRING and the INVALID_UTF8 flags), so the native
 * backend, which compiles this body, answers what php and the LLVM builtin
 * decoder ({@see \Compile\Mir\RuntimeLibrary::jsonDec}) answer.
 *
 * Position lives in instance state (not by-ref params) — the self-host
 * compiler drops writes through `&$pos` across recursive calls. The first
 * error wins and unwinds the descent; {@see parse} reports it through
 * `__mc_json_err`.
 */
final class Parser
{
    private string $src;
    private int $pos;
    private int $len;
    /** false → a JSON object becomes a stdClass, php's DEFAULT. */
    private bool $assoc;
    private int $maxDepth;
    private int $depth;
    private int $flags;
    /** php's JSON_ERROR_* of the first failure, 0 while none. */
    private int $err;
    /** Where the last token started: php reports a failure there. */
    private int $tok = 0;

    public function __construct(string $src, bool $assoc = true, int $maxDepth = 512, int $flags = 0)
    {
        $this->src = $src;
        $this->pos = 0;
        $this->len = \strlen($src);
        $this->assoc = $assoc;
        $this->maxDepth = $maxDepth;
        $this->depth = 0;
        $this->flags = $flags;
        $this->err = 0;
    }

    public function parse(): mixed
    {
        $v = $this->parseValue();
        if ($this->err === 0) {
            $this->skipWs();
            if ($this->pos < $this->len) { $this->failAt(); }
        }
        if ($this->err !== 0) {
            \__mc_json_err($this->err);
            if ($this->len > 0) { \__mc_json_err(-100 - $this->location()); }
            return null;
        }
        return $v;
    }

    /** line * 2^32 + column of the failing token: lines end at \n, a column counts code points. */
    private function location(): int
    {
        $line = 1;
        $col = 1;
        for ($i = 0; $i < $this->tok; $i++) {
            $b = \ord($this->src[$i]);
            if ($b === 10) { $line++; $col = 1; }
            elseif (($b & 0xC0) !== 0x80) { $col++; }
        }
        return ($line << 32) + $col;
    }

    private function fail(int $code): void
    {
        if ($this->err === 0) { $this->err = $code; }
    }

    private function skipWs(): void
    {
        $src = $this->src;
        $p = \Runtime\Unsafe\addr($src);
        $i = $this->pos;
        $n = $this->len;
        while ($i < $n) {
            $b = \Runtime\Unsafe\load_u8($p, $i);
            if ($b !== 32 && $b !== 9 && $b !== 10 && $b !== 13) { break; }
            $i = $i + 1;
        }
        $this->pos = $i;
    }

    /** The literal `$w` at the cursor (php's literals are lower-case only). */
    private function word(string $w): bool
    {
        $n = \strlen($w);
        if (\substr_compare($this->src, $w, $this->pos, $n) !== 0) { return false; }
        $this->pos = $this->pos + $n;
        return true;
    }

    private function parseValue(): mixed
    {
        $this->skipWs();
        $this->tok = $this->pos;
        if ($this->pos >= $this->len) { $this->fail(4); return null; }
        $c = $this->src[$this->pos];
        if ($c === '{' || $c === '[') {
            // php counts the scalar level too: a container at nesting d needs
            // $depth > d, and the whole call fails rather than the node degrading.
            if ($this->depth + 1 >= $this->maxDepth) { $this->fail(1); return null; }
            $this->depth = $this->depth + 1;
            $this->pos = $this->pos + 1;
            if ($c === '[') {
                $a = $this->parseArray();
                $this->depth = $this->depth - 1;
                return $a;
            }
            $o = $this->parseObject();
            $this->depth = $this->depth - 1;
            // The cast is five instructions and no copy: the assoc just built
            // BECOMES the object's dynamic-property bag.
            return $this->assoc ? $o : (object)$o;
        }
        if ($c === '"') { return $this->parseString(); }
        if ($c === 't' && $this->word('true')) { return true; }
        if ($c === 'f' && $this->word('false')) { return false; }
        if ($c === 'n' && $this->word('null')) { return null; }
        $b = \ord($c);
        if ($b === 45 || ($b >= 48 && $b <= 57)) { return $this->parseNumber(); }
        $this->fail($this->badByte());
        return null;
    }

    /** @return array<string, mixed> */
    private function parseObject(): array
    {
        /** @var array<string, mixed> $obj */
        $obj = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->src[$this->pos] === '}') {
            $this->tok = $this->pos;
            $this->pos = $this->pos + 1;
            return $obj;
        }
        if ($this->pos < $this->len && $this->src[$this->pos] === ']') { $this->failHere(2); return $obj; }
        while (true) {
            $this->skipWs();
            if ($this->pos >= $this->len || $this->src[$this->pos] !== '"') { $this->failAt(); return $obj; }
            $key = $this->parseString();
            if ($this->err !== 0) { return $obj; }
            $this->skipWs();
            if ($this->pos >= $this->len || $this->src[$this->pos] !== ':') { $this->failAt(); return $obj; }
            $this->pos = $this->pos + 1;
            $val = $this->parseValue();
            if ($this->err !== 0) { return $obj; }
            // php: a property name starting with NUL is invalid (mangled names)
            if (!$this->assoc && $key !== '' && $key[0] === "\0") { $this->fail(9); return $obj; }
            $obj[$key] = $val;
            $this->skipWs();
            if ($this->pos < $this->len && $this->src[$this->pos] === ',') {
                $this->pos = $this->pos + 1;
                continue;
            }
            if ($this->pos < $this->len && $this->src[$this->pos] === '}') {
                $this->tok = $this->pos;
                $this->pos = $this->pos + 1;
                return $obj;
            }
            // php's object_end: a `]` closing an object is a state mismatch
            if ($this->pos < $this->len && $this->src[$this->pos] === ']') { $this->failHere(2); return $obj; }
            $this->failAt();
            return $obj;
        }
    }

    /** @return mixed[] */
    private function parseArray(): array
    {
        /** @var mixed[] $arr */
        $arr = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->src[$this->pos] === ']') {
            $this->tok = $this->pos;
            $this->pos = $this->pos + 1;
            return $arr;
        }
        if ($this->pos < $this->len && $this->src[$this->pos] === '}') { $this->failHere(2); return $arr; }
        while (true) {
            $val = $this->parseValue();
            if ($this->err !== 0) { return $arr; }
            $arr[] = $val;
            $this->skipWs();
            if ($this->pos < $this->len && $this->src[$this->pos] === ',') {
                $this->pos = $this->pos + 1;
                continue;
            }
            if ($this->pos < $this->len && $this->src[$this->pos] === ']') {
                $this->tok = $this->pos;
                $this->pos = $this->pos + 1;
                return $arr;
            }
            if ($this->pos < $this->len && $this->src[$this->pos] === '}') { $this->failHere(2); return $arr; }
            $this->failAt();
            return $arr;
        }
    }

    /** A failure on the byte at the cursor. */
    private function failHere(int $code): void
    {
        $this->tok = $this->pos;
        $this->fail($code);
    }

    /** php's error for the unexpected byte at the cursor outside a string. */
    private function badByte(): int
    {
        $b = \ord($this->src[$this->pos]);
        if ($b < 32) { return 3; }
        if ($b >= 128 && $this->utf8Len($this->pos, $this->len) === 0) { return 5; }
        return 4;
    }

    /**
     * The unexpected token at the cursor: a string token is scanned first (its
     * own error — control character, UTF-8 — wins, as php's scanner reports it
     * before the parser sees the token); a control character (NUL included) is php's CTRL_CHAR.
     */
    private function failAt(): void
    {
        $this->tok = $this->pos;
        if ($this->pos < $this->len) {
            $c = $this->src[$this->pos];
            if ($c === '"') { $this->parseString(); }
            else { $this->fail($this->badByte()); }
        }
        $this->fail(4);
    }

    /**
     * Scan a string literal: a plain ASCII literal (no `\`, control or non-ASCII byte before its closing `"`, the
     * common case) is one byte loop and one copy; anything else goes by RUNS, `strcspn` walking to the next byte
     * that needs a look and the run validated as UTF-8.
     */
    private function parseString(): string
    {
        $this->tok = $this->pos;
        $this->pos = $this->pos + 1; // skip opening '"'
        $start = $this->pos;
        $src = $this->src;
        $sp = \Runtime\Unsafe\addr($src);
        $len = $this->len;
        $i = $start;
        $b = 0;
        while ($i < $len) {
            $b = \Runtime\Unsafe\load_u8($sp, $i);
            if ($b === 0x22 || $b === 0x5c || $b < 0x20 || $b >= 0x80) { break; }
            $i = $i + 1;
        }
        if ($i < $len && $b === 0x22) {
            $this->pos = $i + 1;
            return \Runtime\Unsafe\str_from(\Runtime\Unsafe\offset($sp, $start), $i - $start);
        }
        $stop = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
            . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";
        $out = '';
        while (true) {
            $r = \strcspn($this->src, $stop, $this->pos);
            if ($r > 0) {
                $out = $out . $this->utf8Run($this->pos, $r);
                if ($this->err !== 0) { return ''; }
                $this->pos = $this->pos + $r;
            }
            // end of input inside a string: php reports a syntax error (an embedded NUL is the control character)
            if ($this->pos >= $this->len) { $this->fail(4); return ''; }
            $c = $this->src[$this->pos];
            if ($c === '"') {
                $this->pos = $this->pos + 1;
                return $out;
            }
            if ($c !== '\\') { $this->fail(3); return ''; }
            $this->pos = $this->pos + 1;
            $e = $this->pos < $this->len ? $this->src[$this->pos] : '';
            $this->pos = $this->pos + 1;
            if ($e === '"' || $e === '\\' || $e === '/') { $out = $out . $e; }
            elseif ($e === 'n') { $out = $out . "\n"; }
            elseif ($e === 't') { $out = $out . "\t"; }
            elseif ($e === 'r') { $out = $out . "\r"; }
            elseif ($e === 'b') { $out = $out . "\x08"; }
            elseif ($e === 'f') { $out = $out . "\x0c"; }
            elseif ($e === 'u') {
                $cp = $this->hex4();
                if ($cp < 0) { $this->fail(4); return ''; }
                if ($cp >= 0xDC00 && $cp <= 0xDFFF) { $this->fail(10); return ''; }
                if ($cp >= 0xD800 && $cp <= 0xDBFF) {
                    $lo = -1;
                    if ($this->pos + 1 < $this->len && $this->src[$this->pos] === '\\' && $this->src[$this->pos + 1] === 'u') {
                        $this->pos = $this->pos + 2;
                        $lo = $this->hex4();
                    }
                    if ($lo < 0xDC00 || $lo > 0xDFFF) { $this->fail(10); return ''; }
                    $cp = 0x10000 + (($cp - 0xD800) << 10) + ($lo - 0xDC00);
                }
                $out = $out . $this->utf8Encode($cp);
            } else {
                $this->fail(4);
                return '';
            }
        }
    }

    /** Four hex digits at the cursor (consumed), or -1 (cursor unchanged). */
    private function hex4(): int
    {
        if ($this->pos + 4 > $this->len) { return -1; }
        $cp = 0;
        for ($k = 0; $k < 4; $k++) {
            $hv = $this->hexDigit($this->src[$this->pos + $k]);
            if ($hv < 0) { return -1; }
            $cp = $cp * 16 + $hv;
        }
        $this->pos = $this->pos + 4;
        return $cp;
    }

    private function ascii(int $start, int $n): bool
    {
        $src = $this->src;
        $p = \Runtime\Unsafe\addr($src);
        $end = $start + $n;
        for ($i = $start; $i < $end; $i++) {
            if (\Runtime\Unsafe\load_u8($p, $i) >= 128) { return false; }
        }
        return true;
    }

    /**
     * The bytes `[$start, $start+$n)` (no control characters, quotes or
     * backslashes) with php's strict UTF-8 check: a byte that does not start a
     * well-formed sequence is dropped (JSON_INVALID_UTF8_IGNORE), replaced by
     * U+FFFD (JSON_INVALID_UTF8_SUBSTITUTE), or fails the decode (JSON_ERROR_UTF8).
     */
    private function utf8Run(int $start, int $n): string
    {
        if ($this->ascii($start, $n)) { return \substr($this->src, $start, $n); }
        $out = '';
        $i = $start;
        $end = $start + $n;
        while ($i < $end) {
            $b = \ord($this->src[$i]);
            $k = $b < 128 ? 1 : $this->utf8Len($i, $end);
            if ($k > 0) {
                $out = $out . \substr($this->src, $i, $k);
                $i = $i + $k;
                continue;
            }
            if (($this->flags & 1048576) !== 0) { $i = $i + 1; continue; }
            if (($this->flags & 2097152) !== 0) { $out = $out . "\xEF\xBF\xBD"; $i = $i + 1; continue; }
            $this->fail(5);
            return '';
        }
        return $out;
    }

    /** Length of the well-formed UTF-8 sequence at `$i` (lead byte >= 0x80), or 0. */
    private function utf8Len(int $i, int $end): int
    {
        $b = \ord($this->src[$i]);
        $lo = 0x80; $hi = 0xBF;
        if ($b >= 0xC2 && $b <= 0xDF) { $k = 2; }
        elseif ($b >= 0xE0 && $b <= 0xEF) {
            $k = 3;
            if ($b === 0xE0) { $lo = 0xA0; } elseif ($b === 0xED) { $hi = 0x9F; }
        } elseif ($b >= 0xF0 && $b <= 0xF4) {
            $k = 4;
            if ($b === 0xF0) { $lo = 0x90; } elseif ($b === 0xF4) { $hi = 0x8F; }
        } else {
            return 0;
        }
        if ($i + $k > $end) { return 0; }
        $c = \ord($this->src[$i + 1]);
        if ($c < $lo || $c > $hi) { return 0; }
        for ($j = 2; $j < $k; $j++) {
            $c = \ord($this->src[$i + $j]);
            if ($c < 0x80 || $c > 0xBF) { return 0; }
        }
        return $k;
    }

    /** Hex-digit value of `$c`, or -1. */
    private function hexDigit(string $c): int
    {
        $o = \ord($c);
        if ($o >= 48 && $o <= 57) { return $o - 48; }
        if ($o >= 97 && $o <= 102) { return $o - 97 + 10; }
        if ($o >= 65 && $o <= 70) { return $o - 65 + 10; }
        return -1;
    }

    /** UTF-8 bytes for a code point (1-4 bytes). */
    private function utf8Encode(int $cp): string
    {
        if ($cp < 128) { return \chr($cp); }
        if ($cp < 2048) {
            return \chr(192 + (($cp >> 6) & 31)) . \chr(128 + ($cp & 63));
        }
        if ($cp < 65536) {
            return \chr(224 + (($cp >> 12) & 15))
                . \chr(128 + (($cp >> 6) & 63))
                . \chr(128 + ($cp & 63));
        }
        return \chr(240 + (($cp >> 18) & 7))
            . \chr(128 + (($cp >> 12) & 63))
            . \chr(128 + (($cp >> 6) & 63))
            . \chr(128 + ($cp & 63));
    }

    private function digit(): bool
    {
        if ($this->pos >= $this->len) { return false; }
        $b = \ord($this->src[$this->pos]);
        return $b >= 48 && $b <= 57;
    }

    /**
     * php's number grammar: `-? (0 | [1-9][0-9]*) (. [0-9]+)? ([eE] [+-]? [0-9]+)?`.
     * An integer of up to 18 digits accumulates; one past the int range is
     * a float, or its digits with JSON_BIGINT_AS_STRING (php's 19-digit test
     * against "9223372036854775808").
     */
    private function parseNumber(): mixed
    {
        $start = $this->pos;
        $neg = false;
        if ($this->src[$this->pos] === '-') {
            $neg = true;
            $this->pos = $this->pos + 1;
        }
        if (!$this->digit()) { $this->fail(4); return null; }
        $d0 = $this->pos;
        if ($this->src[$this->pos] === '0') {
            $this->pos = $this->pos + 1;
        } else {
            while ($this->digit()) {
                $this->pos = $this->pos + 1;
            }
        }
        $digits = $this->pos - $d0;
        $isFloat = false;
        if ($this->pos < $this->len && $this->src[$this->pos] === '.') {
            $this->pos = $this->pos + 1;
            // php lexes the number that ended before the `.`, then rejects the `.`
            if (!$this->digit()) { $this->pos = $this->pos - 1; $this->failHere(4); return null; }
            while ($this->digit()) { $this->pos = $this->pos + 1; }
            $isFloat = true;
        }
        if ($this->pos < $this->len && ($this->src[$this->pos] === 'e' || $this->src[$this->pos] === 'E')) {
            $e = $this->pos;
            $this->pos = $this->pos + 1;
            if ($this->pos < $this->len && ($this->src[$this->pos] === '+' || $this->src[$this->pos] === '-')) {
                $this->pos = $this->pos + 1;
            }
            if (!$this->digit()) { $this->pos = $e; $this->failHere(4); return null; }
            while ($this->digit()) { $this->pos = $this->pos + 1; }
            $isFloat = true;
        }
        if ($isFloat) { return (float)\substr($this->src, $start, $this->pos - $start); }
        if ($digits >= 19) {
            $big = $digits > 19;
            if (!$big) {
                $cmp = \strcmp(\substr($this->src, $d0, 19), '9223372036854775808');
                $big = !($cmp < 0 || ($cmp === 0 && $neg));
            }
            if ($big) {
                $tok = \substr($this->src, $start, $this->pos - $start);
                if (($this->flags & 2) !== 0) { return $tok; }
                return (float)$tok;
            }
            return (int)\substr($this->src, $start, $this->pos - $start);
        }
        // at most 18 digits: no overflow
        $iv = 0;
        for ($i = $d0; $i < $this->pos; $i++) {
            $iv = $iv * 10 + (\ord($this->src[$i]) - 48);
        }
        return $neg ? -$iv : $iv;
    }
}
