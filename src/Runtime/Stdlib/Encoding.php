<?php

// Web/API encoding helpers — base64, URL encoding, URL/query parsing — all pure
// PHP (byte-oriented, no FFI). Global php.net surface.

// ── base64 ─────────────────────────────────────────────────────────────

/** Two groups of three bytes, each as a 32-bit half `b2 b1 b0 b2` (first lowest): eight sextets, one per byte, first lowest. */
function __mc_b64_split(int $v): int
{
    return (($v >> 18) & 0x0000003F0000003F) | (($v >> 4) & 0x00003F0000003F00) | (($v << 10) & 0x003F0000003F0000) | ($v & 0x3F0000003F000000);
}

/** Eight sextets, one per byte, first lowest: each four of them as one 24-bit number (its first byte highest) in a 32-bit half. */
function __mc_b64_join(int $v): int
{
    $y = (($v & 0x003F003F003F003F) << 6) | (($v >> 8) & 0x003F003F003F003F);
    return (($y & 0x00000FFF00000FFF) << 12) | (($y >> 16) & 0x00000FFF00000FFF);
}

/** Native codegen builtin on LLVM; the native backend runs this body. */
function __mc_b64_enc(string $data): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
    $n = \strlen($data);
    $p = \Runtime\Unsafe\addr($data);
    $t = \Runtime\Unsafe\addr($chars);
    $out = \Runtime\Unsafe\str_alloc(\intdiv($n + 2, 3) * 4);
    $o = \Runtime\Unsafe\addr($out);
    $w = 0;
    $i = 0;
    // 24 bytes a step: the 64 bytes ahead are the table of a lookup by position, which puts each group's bytes where
    // __mc_b64_split wants them; the split, then each sextet's char, in place
    $positions = "\x02\x01\x00\x02\x05\x04\x03\x05\x08\x07\x06\x08\x0B\x0A\x09\x0B\x0E\x0D\x0C\x0E\x11\x10\x0F\x11\x14\x13\x12\x14\x17\x16\x15\x17";
    $order = \Runtime\Unsafe\addr($positions);
    while ($i + 64 <= $n) {
        $in = \Runtime\Unsafe\offset($p, $i);
        $to = \Runtime\Unsafe\offset($o, $w);
        \Runtime\Unsafe\lookup16($to, $order, 0, 0, $in);
        \Runtime\Unsafe\lookup16($to, $order, 16, 16, $in);
        \Runtime\Unsafe\store_i64($to, 0, \__mc_b64_split(\Runtime\Unsafe\load_i64($to, 0)));
        \Runtime\Unsafe\store_i64($to, 8, \__mc_b64_split(\Runtime\Unsafe\load_i64($to, 8)));
        \Runtime\Unsafe\store_i64($to, 16, \__mc_b64_split(\Runtime\Unsafe\load_i64($to, 16)));
        \Runtime\Unsafe\store_i64($to, 24, \__mc_b64_split(\Runtime\Unsafe\load_i64($to, 24)));
        \Runtime\Unsafe\lookup16($to, $to, 0, 0, $t);
        \Runtime\Unsafe\lookup16($to, $to, 16, 16, $t);
        $i = $i + 24;
        $w = $w + 32;
    }
    while ($i + 2 < $n) {
        $v = (\Runtime\Unsafe\load_u8($p, $i) << 16) | (\Runtime\Unsafe\load_u8($p, $i + 1) << 8) | \Runtime\Unsafe\load_u8($p, $i + 2);
        \Runtime\Unsafe\store_u8($o, $w, \Runtime\Unsafe\load_u8($t, $v >> 18));
        \Runtime\Unsafe\store_u8($o, $w + 1, \Runtime\Unsafe\load_u8($t, ($v >> 12) & 63));
        \Runtime\Unsafe\store_u8($o, $w + 2, \Runtime\Unsafe\load_u8($t, ($v >> 6) & 63));
        \Runtime\Unsafe\store_u8($o, $w + 3, \Runtime\Unsafe\load_u8($t, $v & 63));
        $i = $i + 3;
        $w = $w + 4;
    }
    if ($i < $n) {
        // one or two bytes left: the missing ones read as 0 and print as '='
        $two = $i + 1 < $n;
        $v = \Runtime\Unsafe\load_u8($p, $i) << 16;
        if ($two) { $v = $v | (\Runtime\Unsafe\load_u8($p, $i + 1) << 8); }
        \Runtime\Unsafe\store_u8($o, $w, \Runtime\Unsafe\load_u8($t, $v >> 18));
        \Runtime\Unsafe\store_u8($o, $w + 1, \Runtime\Unsafe\load_u8($t, ($v >> 12) & 63));
        \Runtime\Unsafe\store_u8($o, $w + 2, $two ? \Runtime\Unsafe\load_u8($t, ($v >> 6) & 63) : 61);
        \Runtime\Unsafe\store_u8($o, $w + 3, 61);
    }
    return $out;
}

/**
 * One byte per input byte, 16 per row: the sextet + 48 (`0`..`o`) for an alphabet char, `p` for any other byte,
 * `q` for whitespace, `r` for `=`.
 */
function __mc_b64_table(): string
{
    return 'pppppppppqqppqpp' . 'pppppppppppppppp' . 'qppppppppppnpppo' . 'defghijklmppprpp'
        . 'p0123456789:;<=>' . '?@ABCDEFGHIppppp' . 'pJKLMNOPQRSTUVWX' . 'YZ[\\]^_`abcppppp'
        . 'pppppppppppppppp' . 'pppppppppppppppp' . 'pppppppppppppppp' . 'pppppppppppppppp'
        . 'pppppppppppppppp' . 'pppppppppppppppp' . 'pppppppppppppppp' . 'pppppppppppppppp';
}

/** Native codegen builtin on LLVM; the native backend runs this body (php strict rules). */
function __mc_b64_ok(string $data): int
{
    $table = \__mc_b64_table();
    $t = \Runtime\Unsafe\addr($table);
    $p = \Runtime\Unsafe\addr($data);
    $n = \strlen($data);
    $cnt = 0;
    $pad = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $v = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) - 48;
        if ($v < 64) {
            if ($pad > 0) { return 0; }
            $cnt = $cnt + 1;
        } elseif ($v === 66) {
            $pad = $pad + 1;
        } elseif ($v !== 65) {
            return 0;
        }
    }
    if (($cnt & 3) === 1) { return 0; }
    if ($pad > 0 && ($pad > 2 || (($cnt + $pad) & 3) !== 0)) { return 0; }
    return 1;
}

function base64_encode(string $data): string
{
    return \__mc_b64_enc($data);
}

/**
 * base64_decode. Loose mode (default) skips every non-alphabet byte and `=`; strict
 * mode applies php's rules ({@see __mc_b64_ok}).
 */
function base64_decode(string $data, bool $strict = false): string|false
{
    if (\__native_backend()) {
        return \__mc_b64_decode($data, $strict);
    }
    if ($strict && \__mc_b64_ok($data) === 0) {
        return false;
    }
    return \__mc_b64_dec($data);
}

/**
 * The first `$n` bytes of `$data` through `$table` ({@see __mc_b64_table}) and {@see __mc_b64_join}, 16 at a time (a
 * scratch buffer: whole blocks, then 16 bytes of check); '' when a byte is no alphabet char, or for under 64 bytes.
 */
function __mc_b64_groups(string $data, int $n, string $table): string
{
    if ($n < 64) { return ''; }
    $t = \Runtime\Unsafe\addr($table);
    $p = \Runtime\Unsafe\addr($data);
    $out = \Runtime\Unsafe\str_alloc($n + 16);
    $o = \Runtime\Unsafe\addr($out);
    $all = 0;
    for ($i = 0; $i + 16 <= $n; $i = $i + 16) {
        $to = \Runtime\Unsafe\offset($o, $i);
        \Runtime\Unsafe\map16($to, $p, 0, $i, $t);
        $a = \Runtime\Unsafe\load_i64($to, 0) - 0x3030303030303030;
        $b = \Runtime\Unsafe\load_i64($to, 8) - 0x3030303030303030;
        \Runtime\Unsafe\store_i64($to, 0, \__mc_b64_join($a));
        \Runtime\Unsafe\store_i64($to, 8, \__mc_b64_join($b));
        $all = $all | $a | $b;
    }
    \Runtime\Unsafe\map16($o, $p, $n, $n - 16, $t);
    $all = $all | (\Runtime\Unsafe\load_i64($o, $n) - 0x3030303030303030) | (\Runtime\Unsafe\load_i64($o, $n + 8) - 0x3030303030303030);
    // bit 6: any table byte past the 64 sextets
    return ($all & 0x4040404040404040) === 0 ? $out : '';
}

/** The bootstrap twin of LLVM's loose-decode builtin. */
function __mc_b64_dec(string $data): string
{
    return (string)\__mc_b64_decode($data, false);
}

/** The native backend's base64_decode: one pass over a clean input both checks and decodes it. */
function __mc_b64_decode(string $data, bool $strict): string|false
{
    $table = \__mc_b64_table();
    $t = \Runtime\Unsafe\addr($table);
    $p = \Runtime\Unsafe\addr($data);
    $n = \strlen($data);
    while ($n > 0 && \Runtime\Unsafe\load_u8($p, $n - 1) === 61) { $n = $n - 1; }
    $groups = \__mc_b64_groups($data, $n, $table);
    $clean = $groups !== '';
    if ($strict) {
        if ($clean) {
            // {@see __mc_b64_ok}'s rules for `$n` alphabet chars, then only '='
            $pad = \strlen($data) - $n;
            if (($n & 3) === 1 || ($pad > 0 && ($pad > 2 || (($n + $pad) & 3) !== 0))) { return false; }
        } elseif (\__mc_b64_ok($data) === 0) {
            return false;
        }
    }
    $cnt = $clean ? $n : 0;
    if (!$clean) {
        for ($i = 0; $i < $n; $i = $i + 1) {
            if (\Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) < 112) { $cnt = $cnt + 1; }
        }
    }
    $out = \Runtime\Unsafe\str_alloc(($cnt * 3) >> 2);
    $o = \Runtime\Unsafe\addr($out);
    $acc = 0;
    $bits = 0;
    $w = 0;
    $i = 0;
    if ($clean) {
        // 16 chars → 12 bytes, each group's three in order, and 4 bytes the next step writes again
        $m = \Runtime\Unsafe\addr($groups);
        $positions = "\x02\x01\x00\x06\x05\x04\x0A\x09\x08\x0E\x0D\x0C\x12\x11\x10\x16";
        $order = \Runtime\Unsafe\addr($positions);
        while ($i + 64 <= $n) {
            \Runtime\Unsafe\lookup16($o, $order, $w, 0, \Runtime\Unsafe\offset($m, $i));
            $i = $i + 16;
            $w = $w + 12;
        }
    }
    while ($i < $n) {
        // on a quantum boundary, four alphabet chars at once
        while ($bits === 0 && $i + 3 < $n) {
            $a = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) - 48;
            $b = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 1)) - 48;
            $c = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 2)) - 48;
            $d = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 3)) - 48;
            if (($a | $b | $c | $d) > 63) { break; }
            $v = ($a << 18) | ($b << 12) | ($c << 6) | $d;
            \Runtime\Unsafe\store_u8($o, $w, $v >> 16);
            \Runtime\Unsafe\store_u8($o, $w + 1, ($v >> 8) & 255);
            \Runtime\Unsafe\store_u8($o, $w + 2, $v & 255);
            $w = $w + 3;
            $i = $i + 4;
        }
        if ($i === $n) { break; }
        $v = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) - 48;
        $i = $i + 1;
        if ($v > 63) { continue; }
        $acc = (($acc << 6) | $v) & 0xFFFF;
        $bits = $bits + 6;
        if ($bits >= 8) {
            $bits = $bits - 8;
            \Runtime\Unsafe\store_u8($o, $w, ($acc >> $bits) & 255);
            $w = $w + 1;
        }
    }
    return $out;
}

// ── URL encoding ───────────────────────────────────────────────────────

/**
 * One digit per byte value, 16 per row: '0' kept as is, '1' written as '+', '2' written as `%XX`. `rawurlencode`
 * differs in two places: space is `%20`, `~` is kept.
 */
function __mc_url_encode(string $s, bool $raw): string
{
    $form = '2222222222222222' . '2222222222222222'
        . '1222222222222002' . '0000000000222222'
        . '2000000000000000' . '0000000000022220'
        . '2000000000000000' . '0000000000022222'
        . '2222222222222222' . '2222222222222222' . '2222222222222222' . '2222222222222222'
        . '2222222222222222' . '2222222222222222' . '2222222222222222' . '2222222222222222';
    $rfc = '2222222222222222' . '2222222222222222'
        . '2222222222222002' . '0000000000222222'
        . '2000000000000000' . '0000000000022220'
        . '2000000000000000' . '0000000000022202'
        . '2222222222222222' . '2222222222222222' . '2222222222222222' . '2222222222222222'
        . '2222222222222222' . '2222222222222222' . '2222222222222222' . '2222222222222222';
    $table = $raw ? $rfc : $form;
    $hex = '0123456789ABCDEF';
    $n = \strlen($s);
    $p = \Runtime\Unsafe\addr($s);
    $t = \Runtime\Unsafe\addr($table);
    $extra = 0;
    $any = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $class = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i)) - 48;
        $extra = $extra + ($class & 2);
        $any = $any | $class;
    }
    // Nothing to escape (the common case): hand the input back, no copy.
    if ($any === 0) { return $s; }
    $out = \Runtime\Unsafe\str_alloc($n + $extra);
    $o = \Runtime\Unsafe\addr($out);
    $h = \Runtime\Unsafe\addr($hex);
    $w = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        $class = \Runtime\Unsafe\load_u8($t, $c);
        if ($class === 48) {
            \Runtime\Unsafe\store_u8($o, $w, $c);
            $w = $w + 1;
        } elseif ($class === 49) {
            \Runtime\Unsafe\store_u8($o, $w, 43);
            $w = $w + 1;
        } else {
            \Runtime\Unsafe\store_u8($o, $w, 37);
            \Runtime\Unsafe\store_u8($o, $w + 1, \Runtime\Unsafe\load_u8($h, $c >> 4));
            \Runtime\Unsafe\store_u8($o, $w + 2, \Runtime\Unsafe\load_u8($h, $c & 15));
            $w = $w + 3;
        }
    }
    return $out;
}
function urlencode(string $string): string { return \__mc_url_encode($string, false); }
function rawurlencode(string $string): string { return \__mc_url_encode($string, true); }

/** Hex value of an ASCII hex digit, or -1. */
function __mc_unhex(int $c): int
{
    if ($c >= 48 && $c <= 57) { return $c - 48; }
    if ($c >= 65 && $c <= 70) { return $c - 55; }
    if ($c >= 97 && $c <= 102) { return $c - 87; }
    return -1;
}

function __mc_url_decode(string $s, bool $raw): string
{
    // hex digit value + 48 per byte, '@' (16) for a non-digit, 16 per row
    $hex = '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '0123456789@@@@@@'
        . '@:;<=>?@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@:;<=>?@@@@@@@@@' . '@@@@@@@@@@@@@@@@'
        . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@'
        . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@' . '@@@@@@@@@@@@@@@@';
    $n = \strlen($s);
    $p = \Runtime\Unsafe\addr($s);
    $t = \Runtime\Unsafe\addr($hex);
    $plus = $raw ? -1 : 43;
    $codes = 0;
    $spaces = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        if ($c === 37) {
            if ($i + 2 < $n
                && ((\Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 1)) - 48)
                    | (\Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 2)) - 48)) < 16) {
                $codes = $codes + 1;
                $i = $i + 2;
            }
        } elseif ($c === $plus) {
            $spaces = $spaces + 1;
        }
    }
    // Nothing to decode (the common case): hand the input back, no copy.
    if ($codes === 0 && $spaces === 0) { return $s; }
    $out = \Runtime\Unsafe\str_alloc($n - 2 * $codes);
    $o = \Runtime\Unsafe\addr($out);
    $w = 0;
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \Runtime\Unsafe\load_u8($p, $i);
        if ($c === 37) {
            if ($i + 2 < $n) {
                $hi = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 1)) - 48;
                $lo = \Runtime\Unsafe\load_u8($t, \Runtime\Unsafe\load_u8($p, $i + 2)) - 48;
                if (($hi | $lo) < 16) {
                    $c = ($hi << 4) | $lo;
                    $i = $i + 2;
                }
            }
        } elseif ($c === $plus) {
            $c = 32;
        }
        \Runtime\Unsafe\store_u8($o, $w, $c);
        $w = $w + 1;
    }
    return $out;
}

function urldecode(string $string): string { return \__mc_url_decode($string, false); }
function rawurldecode(string $string): string { return \__mc_url_decode($string, true); }

// ── parse_url ──────────────────────────────────────────────────────────

/**
 * parse_url($url, $component=-1). Returns an assoc array with the keys that are
 * present (scheme/host/port/user/pass/path/query/fragment), or — when $component
 * is a PHP_URL_* int — that single value (string, or int for port), or null.
 *
 * @return array<string,mixed>|string|int|null|false
 */
function parse_url(string $url, int $component = -1): mixed
{
    // A function that returns BOTH an array and scalars in different branches
    // boxes the array-return inconsistently across the stdlib `.sig` boundary
    // (the caller read it as raw bits, is_array()/var_dump() faulted). So the
    // parse lives in __mc_url_parse(), which returns a CLEANLY `array`-typed
    // value — exactly the shape stat()/scandir() use — and this wrapper either
    // hands that array back or pulls one component out of it.
    $parts = \__mc_url_parse($url);
    if ($component < 0) {
        return $parts;
    }
    if ($component === 0) { return $parts['scheme'] ?? null; }
    if ($component === 1) { return $parts['host'] ?? null; }
    if ($component === 2) { return $parts['port'] ?? null; }
    if ($component === 3) { return $parts['user'] ?? null; }
    if ($component === 4) { return $parts['pass'] ?? null; }
    if ($component === 5) { return $parts['path'] ?? null; }
    if ($component === 6) { return $parts['query'] ?? null; }
    if ($component === 7) { return $parts['fragment'] ?? null; }
    return null;
}

/**
 * The parser proper — returns the full assoc array of present components.
 *
 * Declared `array|false` (never actually false) rather than `array` ON PURPOSE:
 * a plain-`array` return coerced into parse_url()'s `mixed` return did not box
 * across the stdlib boundary (is_array()/var_dump() on the result faulted). An
 * `array|false` return is already a tagged CELL — the exact shape stat()/scandir()
 * hand back — so parse_url() passes it straight through with no re-box.
 *
 * @return array<string,mixed>|false
 */
function __mc_url_parse(string $url): array|false
{
    $scheme = '';
    $host = '';
    $port = -1;
    $user = '';
    $pass = '';
    $path = '';
    $query = '';
    $fragment = '';
    $hasScheme = false;
    $hasHost = false;
    $hasPort = false;
    $hasUser = false;
    $hasPass = false;
    $hasPath = false;
    $hasQuery = false;
    $hasFragment = false;

    $rest = $url;

    // fragment (first '#')
    $hpos = \strpos($rest, '#');
    if ($hpos !== false) {
        $fragment = \substr($rest, $hpos + 1);
        $hasFragment = true;
        $rest = \substr($rest, 0, $hpos);
    }
    // query (first '?')
    $qpos = \strpos($rest, '?');
    if ($qpos !== false) {
        $query = \substr($rest, $qpos + 1);
        $hasQuery = true;
        $rest = \substr($rest, 0, $qpos);
    }
    // scheme: leading `name:` where name is [a-zA-Z][a-zA-Z0-9+.-]*
    $cpos = \strpos($rest, ':');
    if ($cpos > 0) {
        $cand = \substr($rest, 0, $cpos);
        if (\__mc_is_scheme($cand)) {
            // require it to be followed by "//" OR by a non-digit (so "host:80"
            // is NOT read as scheme "host") — php treats "host:80/x" as authority.
            $after = \substr($rest, $cpos + 1);
            if (\substr($after, 0, 2) === '//' || !\__mc_all_digits_until_slash($after)) {
                $scheme = $cand;
                $hasScheme = true;
                $rest = $after;
            }
        }
    }
    // authority: only when the remainder starts with "//"
    if (\substr($rest, 0, 2) === '//') {
        $rest = \substr($rest, 2);
        // authority runs up to the first '/', which begins the path
        $slash = \strpos($rest, '/');
        $auth = $slash === false ? $rest : \substr($rest, 0, $slash);
        $rest = $slash === false ? '' : \substr($rest, $slash);
        // userinfo before '@'
        $at = \strrpos($auth, '@');
        if ($at !== false) {
            $userinfo = \substr($auth, 0, $at);
            $auth = \substr($auth, $at + 1);
            $ucolon = \strpos($userinfo, ':');
            if ($ucolon !== false) {
                $user = \substr($userinfo, 0, $ucolon);
                $pass = \substr($userinfo, $ucolon + 1);
                $hasUser = true;
                $hasPass = true;
            } else {
                $user = $userinfo;
                $hasUser = true;
            }
        }
        // host[:port]
        $pcolon = \strrpos($auth, ':');
        if ($pcolon !== false && \__mc_all_digits(\substr($auth, $pcolon + 1))) {
            $host = \substr($auth, 0, $pcolon);
            $portStr = \substr($auth, $pcolon + 1);
            if ($portStr !== '') {
                $port = (int)$portStr;
                $hasPort = true;
            }
        } else {
            $host = $auth;
        }
        $hasHost = true;
    }
    // whatever remains is the path
    if ($rest !== '') {
        $path = $rest;
        $hasPath = true;
    }

    // Full array — include only present components, php's key order. The @var
    // forces MIXED (cell) values: `port` is an int among string values, and
    // without it the assoc is inferred homogeneous `string`, so the raw int is
    // stored into a string-repr slot and read back as a garbage pointer.
    /** @var array<string,mixed> $out */
    $out = [];
    if ($hasScheme) { $out['scheme'] = $scheme; }
    if ($hasHost) { $out['host'] = \__mc_url_ctl($host); }
    if ($hasPort) { $out['port'] = $port; }
    if ($hasUser) { $out['user'] = \__mc_url_ctl($user); }
    if ($hasPass) { $out['pass'] = \__mc_url_ctl($pass); }
    if ($hasPath) { $out['path'] = \__mc_url_ctl($path); }
    if ($hasQuery) { $out['query'] = \__mc_url_ctl($query); }
    if ($hasFragment) { $out['fragment'] = \__mc_url_ctl($fragment); }
    return $out;
}

/**
 * php's `php_replace_controlchars`: every control byte (0x00-0x1F, 0x7F) of a
 * component becomes `_`, so a CR/LF in a URL never reaches a request line or
 * a header built from its parts.
 */
function __mc_url_ctl(string $s): string
{
    $n = \strlen($s);
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \ord($s[$i]);
        if ($c < 32 || $c === 127) { $s[$i] = '_'; }
    }
    return $s;
}

function __mc_is_scheme(string $s): bool
{
    $n = \strlen($s);
    if ($n === 0) { return false; }
    $c0 = \ord($s[0]);
    if (!(($c0 >= 65 && $c0 <= 90) || ($c0 >= 97 && $c0 <= 122))) { return false; }
    for ($i = 1; $i < $n; $i = $i + 1) {
        $c = \ord($s[$i]);
        $ok = ($c >= 65 && $c <= 90) || ($c >= 97 && $c <= 122) || ($c >= 48 && $c <= 57)
            || $c === 43 || $c === 46 || $c === 45;   // + . -
        if (!$ok) { return false; }
    }
    return true;
}

function __mc_all_digits(string $s): bool
{
    $n = \strlen($s);
    if ($n === 0) { return false; }
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = \ord($s[$i]);
        if ($c < 48 || $c > 57) { return false; }
    }
    return true;
}

/** True when everything up to the first '/' (or end) is digits — i.e. `:NN` is a
 *  port, not a scheme separator (`localhost:80/x`). */
function __mc_all_digits_until_slash(string $s): bool
{
    $slash = \strpos($s, '/');
    $head = $slash === false ? $s : \substr($s, 0, $slash);
    return \__mc_all_digits($head);
}

// ── query strings ──────────────────────────────────────────────────────

/**
 * parse_str($string, &$result). Decodes an application/x-www-form-urlencoded
 * query into $result, honouring `a[b]` / `a[]` nesting and urldecoding keys and
 * values (form decoding: '+' -> space).
 *
 * @param-out array<string,mixed> $result
 */
function parse_str(string $string, #[\Manticore\Attr\RefOut] array &$result = []): void
{
    __mc_no_nul($string, 'parse_str', '#1 ($string)');
    $result = [];
    if ($string === '') {
        return;
    }
    $pairs = \explode('&', $string);
    foreach ($pairs as $pair) {
        if ($pair === '') { continue; }
        $eq = \strpos($pair, '=');
        if ($eq === false) {
            $rawKey = $pair;
            $val = '';
        } else {
            $rawKey = \substr($pair, 0, $eq);
            $val = \urldecode(\substr($pair, $eq + 1));
        }
        \__mc_parse_str_assign($result, $rawKey, $val);
    }
}

/**
 * Assign one decoded value into $arr under a possibly-bracketed key.
 *
 * @param array<string,mixed> $arr
 */
function __mc_parse_str_assign(array &$arr, string $rawKey, string $val): void
{
    // php urldecodes the WHOLE key FIRST and only then splits on brackets, so
    // `tags%5B0%5D` nests exactly like `tags[0]`. Decoding per-segment instead
    // would leave the encoded form as one flat key.
    $key = \urldecode($rawKey);
    if ($key === '') { return; }   // php skips a pair with an empty name
    $bpos = \strpos($key, '[');
    if ($bpos === false) {
        $arr[$key] = $val;
        return;
    }
    $base = \substr($key, 0, $bpos);
    // Collect the bracketed segments in order.
    /** @var string[] $segs */
    $segs = [];
    $s = \substr($key, $bpos);
    $n = \strlen($s);
    $i = 0;
    while ($i < $n) {
        if ($s[$i] === '[') {
            $close = \strpos($s, ']', $i);
            if ($close === false) { break; }
            $segs[] = \substr($s, $i + 1, $close - $i - 1);
            $i = $close + 1;
        } else {
            $i = $i + 1;
        }
    }
    // (the child taken out, filled and put back: no reference to an element)
    /** @var array<string,mixed> $child */
    $child = isset($arr[$base]) && \is_array($arr[$base]) ? $arr[$base] : [];
    $arr[$base] = [];
    \__mc_nested_assign($child, $segs, 0, $val);
    $arr[$base] = $child;
}

/**
 * True for a string php would normalise to an INT array key: "0", or a
 * digit run with no leading zero, optionally negated ("-0" excluded).
 */
function __mc_canonical_int_key(string $s): bool
{
    $n = \strlen($s);
    if ($n === 0) { return false; }
    $i = $s[0] === '-' ? 1 : 0;
    if ($i >= $n) { return false; }
    if ($s[$i] === '0') { return $n - $i === 1 && $i === 0; }
    for ($j = $i; $j < $n; $j = $j + 1) {
        $c = \ord($s[$j]);
        if ($c < 48 || $c > 57) { return false; }
    }
    // Out-of-range stays a string key (php keeps it as written).
    return $n - $i <= 18;
}

/**
 * Walk/create nested arrays for the bracket segments, then set $val. An empty
 * segment ("[]") appends.
 *
 * @param array<string,mixed> $node
 * @param string[]            $segs
 */
function __mc_nested_assign(array &$node, array $segs, int $idx, string $val): void
{
    $seg = $segs[$idx];
    $last = $idx === \count($segs) - 1;
    if ($seg === '') {
        // append
        if ($last) {
            $node[] = $val;
        } else {
            $child = [];
            \__mc_nested_assign($child, $segs, $idx + 1, $val);
            $node[] = $child;
        }
        return;
    }
    // php stores a canonical decimal-int segment under an INT key (`a[0]` is
    // key 0, not "0"). That is the generic array-key rule, which manticore does
    // not yet apply to string keys, so spell it out here.
    if (\__mc_canonical_int_key($seg)) {
        $ik = (int)$seg;
        if ($last) {
            $node[$ik] = $val;
            return;
        }
        /** @var array<string,mixed> $child */
        $child = isset($node[$ik]) && \is_array($node[$ik]) ? $node[$ik] : [];
        $node[$ik] = [];
        \__mc_nested_assign($child, $segs, $idx + 1, $val);
        $node[$ik] = $child;
        return;
    }
    if ($last) {
        $node[$seg] = $val;
        return;
    }
    /** @var array<string,mixed> $child */
    $child = isset($node[$seg]) && \is_array($node[$seg]) ? $node[$seg] : [];
    $node[$seg] = [];
    \__mc_nested_assign($child, $segs, $idx + 1, $val);
    $node[$seg] = $child;
}

/**
 * http_build_query($data, ...). Flattens an assoc/list into a form-encoded query,
 * urlencoding keys and values and using `key[sub]` for nested arrays.
 *
 * `#[CellArg]` makes the CALL SITE box the elements; the `array<string,mixed>`
 * docblock is what makes this body read them back boxed. A bare `array` hint
 * lowers to unknown-with-no-element, so the foreach value would ride raw.
 *
 * @param array<mixed,mixed> $data
 */
function http_build_query(#[\Manticore\Attr\CellArg] array|object $data, string $numeric_prefix = '', ?string $arg_separator = null, int $encoding_type = 1): string
{
    $out = '';
    if (\is_object($data)) { $data = \__mc_public_object_vars($data); }
    \__mc_build_query($data, '', $numeric_prefix, $out, $arg_separator ?? '&', $encoding_type === 2);
    return $out;
}

/**
 * @param array<mixed,mixed> $data
 */
function __mc_build_query(#[\Manticore\Attr\CellArg] array $data, string $prefix, string $numPrefix, string &$out, string $sep, bool $raw): void
{
    foreach ($data as $k => $v) {
        // php DROPS null entries entirely (they are not emitted as `k=`).
        if ($v === null) { continue; }
        $key = (string)$k;
        if ($prefix === '' && $numPrefix !== '' && \__mc_all_digits($key)) {
            $key = $numPrefix . $key;
        }
        $ek = $raw ? \rawurlencode($key) : \urlencode($key);
        $name = $prefix === '' ? $ek : $prefix . '%5B' . $ek . '%5D';
        // An object contributes its public properties, nested like an array (php's own walk).
        if (\is_object($v)) { $v = \__mc_public_object_vars($v); }
        if (\is_array($v)) {
            \__mc_build_query($v, $name, '', $out, $sep, $raw);
        } else {
            if ($out !== '') { $out .= $sep; }
            $out .= $name;
            $out .= '=';
            $ev = \__mc_scalar_str($v);
            $out .= $raw ? \rawurlencode($ev) : \urlencode($ev);
        }
    }
}

/** A scalar value as php would stringify it for a query (bool -> 0/1). */
function __mc_scalar_str(mixed $v): string
{
    if ($v === true) { return '1'; }
    if ($v === false) { return '0'; }
    return (string)$v;
}
