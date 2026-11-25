<?php

// Hashing (ext/hash + the md5/sha1/crc32 core functions) on the host libcrypto's
// one-shot EVP_Digest/HMAC (Runtime\Crypto). Hex output reuses bin2hex; the raw
// digest bytes come back from a calloc'd buffer via str_from_buffer. crc32 is
// pure PHP (no libcrypto). Global-namespace php.net surface.

/**
 * Algorithm id for a hash name (case-insensitive): 0 md5, 1 sha1, 2 sha224,
 * 3 sha256, 4 sha384, 5 sha512; -1 when unsupported. Ints, so the digest length
 * and EVP selector below stay branchy-but-allocation-free.
 */
function __mc_algo_id(string $algo): int
{
    $a = \strtolower($algo);
    if ($a === 'md5') { return 0; }
    if ($a === 'sha1') { return 1; }
    if ($a === 'sha224') { return 2; }
    if ($a === 'sha256') { return 3; }
    if ($a === 'sha384') { return 4; }
    if ($a === 'sha512') { return 5; }
    return -1;
}

/** The digest byte length for an algo id. */
function __mc_algo_len(int $id): int
{
    if ($id === 0) { return 16; }   // md5
    if ($id === 1) { return 20; }   // sha1
    if ($id === 2) { return 28; }   // sha224
    if ($id === 3) { return 32; }   // sha256
    if ($id === 4) { return 48; }   // sha384
    return 64;                      // sha512
}

/** The opaque `const EVP_MD *` (raw i64) for an algo id. */
function __mc_algo_evp(int $id): int
{
    if ($id === 0) { return \Runtime\Crypto\md5(); }
    if ($id === 1) { return \Runtime\Crypto\sha1(); }
    if ($id === 2) { return \Runtime\Crypto\sha224(); }
    if ($id === 3) { return \Runtime\Crypto\sha256(); }
    if ($id === 4) { return \Runtime\Crypto\sha384(); }
    return \Runtime\Crypto\sha512();
}

/** Raw digest bytes of $data under algo id, via one-shot EVP_Digest. */
function __mc_raw_digest(int $id, string $data): string
{
    $len = \__mc_algo_len($id);
    $md = \Runtime\Libc\calloc($len, 1);
    $sz = \Runtime\Libc\calloc(4, 1);
    if ($md === null || $sz === null) {
        if ($md !== null) { \Runtime\Libc\free($md); }
        if ($sz !== null) { \Runtime\Libc\free($sz); }
        return '';
    }
    \Runtime\Crypto\evpDigest($data, \strlen($data), $md, $sz, \__mc_algo_evp($id), \int_to_ptr(0));
    $out = \str_from_buffer($md, $len);
    \Runtime\Libc\free($md);
    \Runtime\Libc\free($sz);
    return $out;
}

function md5(string $string, bool $binary = false): string
{
    $raw = \__mc_raw_digest(0, $string);
    return $binary ? $raw : \bin2hex($raw);
}

function sha1(string $string, bool $binary = false): string
{
    $raw = \__mc_raw_digest(1, $string);
    return $binary ? $raw : \bin2hex($raw);
}

function md5_file(string $filename, bool $binary = false): string|false
{
    $c = \file_get_contents($filename);
    if ($c === false) {
        return false;
    }
    return \md5($c, $binary);
}

function sha1_file(string $filename, bool $binary = false): string|false
{
    $c = \file_get_contents($filename);
    if ($c === false) {
        return false;
    }
    return \sha1($c, $binary);
}

/**
 * hash($algo, $data, $binary). Supports the EVP digests plus crc32b (== crc32())
 * crc32 (the MSB-first variant) and xxh128 (Xxhash.php). Throws on an unknown algo.
 */
function hash(string $algo, string $data, bool $binary = false, array $options = []): string
{
    $a = \strtolower($algo);
    if ($a === 'crc32b') {
        $v = \__mc_crc32b($data);
        return $binary ? \__mc_u32be($v) : \sprintf('%08x', $v);
    }
    if ($a === 'crc32') {
        // php's hash('crc32') is CRC-32/BZIP2 (MSB-first, xorout 0xFFFFFFFF)
        // emitted LITTLE-endian — unlike crc32b, which is big-endian.
        $v = \__mc_crc32_msb($data);
        return $binary ? \__mc_u32le($v) : \bin2hex(\__mc_u32le($v));
    }
    if ($a === 'xxh128') {
        $raw = \__mc_xxh128_raw($data);
        return $binary ? $raw : \bin2hex($raw);
    }
    $id = \__mc_algo_id($algo);
    if ($id < 0) {
        throw new \ValueError('hash(): Argument #1 ($algo) must be a valid hashing algorithm');
    }
    $raw = \__mc_raw_digest($id, $data);
    return $binary ? $raw : \bin2hex($raw);
}

function hash_file(string $algo, string $filename, bool $binary = false, array $options = []): string|false
{
    $c = \file_get_contents($filename);
    if ($c === false) {
        return false;
    }
    return \hash($algo, $c, $binary);
}

/**
 * hash_hmac($algo, $data, $key, $binary). One-shot HMAC via libcrypto. Only the
 * EVP digests are keyed-hash capable (crc32 is not an HMAC algo in php either).
 */
function hash_hmac(string $algo, string $data, string $key, bool $binary = false): string
{
    $id = \__mc_algo_id($algo);
    if ($id < 0) {
        throw new \ValueError('hash_hmac(): Argument #1 ($algo) must be a valid hashing algorithm');
    }
    $len = \__mc_algo_len($id);
    $md = \Runtime\Libc\calloc($len, 1);
    $sz = \Runtime\Libc\calloc(4, 1);
    if ($md === null || $sz === null) {
        if ($md !== null) { \Runtime\Libc\free($md); }
        if ($sz !== null) { \Runtime\Libc\free($sz); }
        return false;
    }
    \Runtime\Crypto\hmac(\__mc_algo_evp($id), $key, \strlen($key), $data, \strlen($data), $md, $sz);
    $out = \str_from_buffer($md, $len);
    \Runtime\Libc\free($md);
    \Runtime\Libc\free($sz);
    return $binary ? $out : \bin2hex($out);
}

function hash_hmac_file(string $algo, string $filename, string $key, bool $binary = false): string|false
{
    $c = \file_get_contents($filename);
    if ($c === false) {
        return false;
    }
    return \hash_hmac($algo, $c, $key, $binary);
}

/** @return string[] */
function hash_algos(): array
{
    return ['md5', 'sha1', 'sha224', 'sha256', 'sha384', 'sha512', 'crc32', 'crc32b', 'xxh128'];
}

/** php's crc32() — the reflected CRC-32 (IEEE 802.3), same as hash('crc32b'). */
function crc32(string $string): int
{
    return \__mc_crc32b($string);
}

/**
 * Reflected CRC-32 (poly 0xEDB88320, init/xorout 0xFFFFFFFF) — the crc32()
 * value and hash('crc32b'). Slicing-by-8 over eight 256-entry tables (the
 * LLVM builtin's shape, `__mir_crc32b`) on the unsafe surface: one 8-byte load
 * and eight table words per step, a table step per byte for the tail. The
 * tables are one 16 KiB string of 64-bit words, table k at byte k << 11,
 * built on the first call. Little-endian hosts only (arm64, x86_64).
 */
function __mc_crc32b(string $s): int
{
    static $tab = '';
    if ($tab === '') {
        $tab = \__mc_crc32_tables();
    }
    $t = \Runtime\Unsafe\addr($tab);
    $p = \Runtime\Unsafe\addr($s);
    $n = \strlen($s);
    $crc = 0xFFFFFFFF;
    $i = 0;
    $lim = $n - 7;
    while ($i < $lim) {
        $w = \Runtime\Unsafe\load_i64($p, $i);
        $lo = ($crc ^ $w) & 0xFFFFFFFF;
        $crc = \Runtime\Unsafe\load_i64($t, 0x3800 | (($lo & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x3000 | ((($lo >> 8) & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x2800 | ((($lo >> 16) & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x2000 | (($lo >> 24) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x1800 | ((($w >> 32) & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x1000 | ((($w >> 40) & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, 0x0800 | ((($w >> 48) & 0xFF) << 3))
            ^ \Runtime\Unsafe\load_i64($t, (($w >> 56) & 0xFF) << 3);
        $i = \Manticore\wrapping_add($i, 8);
    }
    while ($i < $n) {
        $crc = \Runtime\Unsafe\load_i64($t, (($crc ^ \Runtime\Unsafe\load_u8($p, $i)) & 0xFF) << 3) ^ ($crc >> 8);
        $i = $i + 1;
    }
    return $crc ^ 0xFFFFFFFF;
}

/** {@see __mc_crc32b}'s eight slicing tables: T0 the byte table, Tk[i] = (Tk-1[i] >> 8) ^ T0[Tk-1[i] & 0xFF]. */
function __mc_crc32_tables(): string
{
    $tab = \Runtime\Unsafe\str_alloc(16384);
    $t = \Runtime\Unsafe\addr($tab);
    for ($i = 0; $i < 256; $i++) {
        $c = $i;
        for ($j = 0; $j < 8; $j++) {
            $c = ($c & 1) !== 0 ? (($c >> 1) ^ 0xEDB88320) : ($c >> 1);
        }
        \Runtime\Unsafe\store_i64($t, $i << 3, $c);
    }
    for ($k = 1; $k < 8; $k++) {
        for ($i = 0; $i < 256; $i++) {
            $prev = \Runtime\Unsafe\load_i64($t, (($k - 1) << 11) | ($i << 3));
            \Runtime\Unsafe\store_i64($t, ($k << 11) | ($i << 3), ($prev >> 8) ^ \Runtime\Unsafe\load_i64($t, ($prev & 0xFF) << 3));
        }
    }
    return $tab;
}

/** MSB-first CRC-32/BZIP2 (poly 0x04C11DB7, init/xorout 0xFFFFFFFF, no reflect) —
 *  the value behind php's hash('crc32'). */
function __mc_crc32_msb(string $s): int
{
    $crc = 0xFFFFFFFF;
    $n = \strlen($s);
    for ($i = 0; $i < $n; $i = $i + 1) {
        $crc = $crc ^ ((\ord($s[$i]) << 24) & 0xFFFFFFFF);
        for ($j = 0; $j < 8; $j = $j + 1) {
            $hi = $crc & 0x80000000;
            $crc = ($crc << 1) & 0xFFFFFFFF;
            if ($hi !== 0) {
                $crc = $crc ^ 0x04C11DB7;
            }
        }
    }
    return ($crc ^ 0xFFFFFFFF) & 0xFFFFFFFF;
}

/** A u32 as 4 little-endian bytes (php hash('crc32') binary output). */
function __mc_u32le(int $v): string
{
    return \chr($v & 255) . \chr(($v >> 8) & 255)
        . \chr(($v >> 16) & 255) . \chr(($v >> 24) & 255);
}

/** A u32 as 4 big-endian bytes (php hash('crc32b') binary output). */
function __mc_u32be(int $v): string
{
    return \chr(($v >> 24) & 255) . \chr(($v >> 16) & 255)
        . \chr(($v >> 8) & 255) . \chr($v & 255);
}

/**
 * `hash_equals()` — a comparison whose duration does not depend on WHERE the
 * strings differ. A length mismatch is php's one early exit (the lengths are not
 * secret); past that every byte is read and folded into the same accumulator.
 */
function hash_equals(string $known_string, string $user_string): bool
{
    $len = \strlen($known_string);
    if ($len !== \strlen($user_string)) { return false; }
    $diff = 0;
    for ($i = 0; $i < $len; $i = $i + 1) {
        $diff = $diff | (\ord($known_string[$i]) ^ \ord($user_string[$i]));
    }

    return $diff === 0;
}

/**
 * php's opaque incremental-hash handle.
 *
 * php's own `HashContext` is a final, uncloneable object whose state is the
 * running digest. This one BUFFERS instead: `hash_final` re-hashes what was fed
 * in, through the same one-shot libcrypto path `hash()` already uses. The answer
 * is identical for every caller; what differs is that a gigabyte streamed
 * through `hash_update` is held rather than folded. That is the honest trade to
 * state here — a streaming EVP context is the follow-up, and it changes only the
 * memory profile, never a digest.
 */
#[\Manticore\Attr\CompareNone]
final class HashContext
{
    public string $algo = '';
    public string $buf = '';
    public string $key = '';
    public bool $hmac = false;
    public bool $done = false;
}

/**
 * `hash_init($algo, $flags, $key)` — `HASH_HMAC` (1) selects the keyed form,
 * which `hash_hmac()` below already implements.
 */
function hash_init(string $algo, int $flags = 0, string $key = '', array $options = []): HashContext
{
    // The same list hash() answers to: crc32 and xxh128 are not EVP algos (id -1) but hash_final() reaches them through hash().
    if (!\in_array(\strtolower($algo), hash_algos(), true)) {
        throw new \ValueError('hash_init(): Argument #1 ($algo) must be a valid hashing algorithm');
    }
    $ctx = new HashContext();
    $ctx->algo = $algo;
    $ctx->hmac = ($flags & 1) !== 0;
    if ($ctx->hmac && $key === '') {
        throw new \ValueError('hash_init(): Argument #3 ($key) cannot be empty when HMAC is requested');
    }
    $ctx->key = $key;

    return $ctx;
}

/** Feed more data. php returns true and throws on a finalised context. */
function hash_update(HashContext $context, string $data): bool
{
    // php raises a TYPE error here, not a plain Error: a finalised context is no
    // longer a valid HashContext, so the failure is the parameter check.
    if ($context->done) {
        throw new \TypeError('hash_update(): Argument #1 ($context) must be a valid, non-finalized HashContext');
    }
    $context->buf = $context->buf . $data;

    return true;
}

/**
 * Finalise. php's context is unusable afterwards, and so is this one — the flag
 * is what makes a second `hash_update` fail the way php's does.
 */
function hash_final(HashContext $context, bool $binary = false): string
{
    $context->done = true;
    if ($context->hmac) {
        return hash_hmac($context->algo, $context->buf, $context->key, $binary);
    }

    return hash($context->algo, $context->buf, $binary);
}

/** Algorithms usable with HMAC / pbkdf2 / hkdf (the cryptographic ones). @return string[] */
function hash_hmac_algos(): array
{
    return ['md5', 'sha1', 'sha224', 'sha256', 'sha384', 'sha512'];
}

/** A copy of a running context; php's HashContext is cloneable only through here. */
function hash_copy(HashContext $context): HashContext
{
    if ($context->done) {
        throw new \TypeError('hash_copy(): Argument #1 ($context) must be a valid, non-finalized HashContext');
    }
    $c = new HashContext();
    $c->algo = $context->algo;
    $c->buf = $context->buf;
    $c->key = $context->key;
    $c->hmac = $context->hmac;

    return $c;
}

function hash_update_file(HashContext $context, string $filename, $stream_context = null): bool
{
    $c = \file_get_contents($filename);
    if ($c === false) {
        return false;
    }

    return \hash_update($context, $c);
}

/** Feed up to $length bytes (all, for -1) of $stream; returns the bytes consumed. */
function hash_update_stream(HashContext $context, $stream, int $length = -1): int
{
    $n = 0;
    while ($length < 0 || $n < $length) {
        $want = 8192;
        if ($length >= 0 && $length - $n < $want) { $want = $length - $n; }
        $chunk = \fread($stream, $want);
        if ($chunk === false || $chunk === '') { break; }
        \hash_update($context, $chunk);
        $n = $n + \strlen($chunk);
    }

    return $n;
}

function __mc_hmac_algo_or_throw(string $fn, string $algo): int
{
    $id = \__mc_algo_id($algo);
    if ($id < 0) {
        throw new \ValueError($fn . '(): Argument #1 ($algo) must be a valid cryptographic hashing algorithm');
    }

    return $id;
}

function hash_pbkdf2(string $algo, string $password, string $salt, int $iterations, int $length = 0,
    bool $binary = false, array $options = []): string
{
    $id = \__mc_hmac_algo_or_throw('hash_pbkdf2', $algo);
    if ($iterations <= 0) {
        throw new \ValueError('hash_pbkdf2(): Argument #4 ($iterations) must be greater than 0');
    }
    if ($length < 0) {
        throw new \ValueError('hash_pbkdf2(): Argument #5 ($length) must be greater than or equal to 0');
    }
    $dlen = \__mc_algo_len($id);
    if ($length === 0) { $length = $binary ? $dlen : 2 * $dlen; }
    $want = $binary ? $length : intdiv($length + 1, 2);
    $out = '';
    $block = 1;
    while (\strlen($out) < $want) {
        $u = \hash_hmac($algo, $salt . \__mc_u32be($block), $password, true);
        $t = $u;
        for ($i = 1; $i < $iterations; $i = $i + 1) {
            $u = \hash_hmac($algo, $u, $password, true);
            $t = $t ^ $u;
        }
        $out = $out . $t;
        $block = $block + 1;
    }
    $out = \substr($out, 0, $want);

    return $binary ? $out : \substr(\bin2hex($out), 0, $length);
}

/** RFC 5869 HKDF; always raw bytes. */
function hash_hkdf(string $algo, string $key, int $length = 0, string $info = '', string $salt = ''): string
{
    $id = \__mc_hmac_algo_or_throw('hash_hkdf', $algo);
    if ($key === '') {
        throw new \ValueError('hash_hkdf(): Argument #2 ($key) must not be empty');
    }
    $dlen = \__mc_algo_len($id);
    if ($length < 0) {
        throw new \ValueError('hash_hkdf(): Argument #3 ($length) must be greater than or equal to 0');
    }
    if ($length === 0) {
        $length = $dlen;
    } elseif ($length > $dlen * 255) {
        throw new \ValueError('hash_hkdf(): Argument #3 ($length) must be less than or equal to ' . ($dlen * 255));
    }
    if ($salt === '') { $salt = \str_repeat("\0", $dlen); }
    $prk = \hash_hmac($algo, $key, $salt, true);
    $out = '';
    $t = '';
    for ($i = 1; \strlen($out) < $length; $i = $i + 1) {
        $t = \hash_hmac($algo, $t . $info . \chr($i), $prk, true);
        $out = $out . $t;
    }

    return \substr($out, 0, $length);
}

/** mhash id -> hash() algo name; '' for ids this build does not carry. */
function __mc_mhash_name(int $id): string
{
    if ($id === 0) { return 'crc32'; }
    if ($id === 1) { return 'md5'; }
    if ($id === 2) { return 'sha1'; }
    if ($id === 9) { return 'crc32b'; }
    if ($id === 17) { return 'sha256'; }
    if ($id === 19) { return 'sha224'; }
    if ($id === 20) { return 'sha512'; }
    if ($id === 21) { return 'sha384'; }
    if ($id === 41) { return 'xxh128'; }
    return '';
}

function mhash_count(): int
{
    return 41;
}

function mhash_get_hash_name(int $algo): string|false
{
    $n = \__mc_mhash_name($algo);

    return $n === '' ? false : \strtoupper($n);
}

function mhash_get_block_size(int $algo): int|false
{
    $n = \__mc_mhash_name($algo);
    if ($n === '') { return false; }

    return \strlen(\hash($n, '', true));
}

function mhash(int $algo, string $data, ?string $key = null): string|false
{
    $n = \__mc_mhash_name($algo);
    if ($n === '') { return false; }
    if ($key !== null) {
        if (\__mc_algo_id($n) < 0) { return false; }

        return \hash_hmac($n, $data, $key, true);
    }

    return \hash($n, $data, true);
}
