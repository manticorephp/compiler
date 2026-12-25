<?php

/**
 * Pure-PHP implementations of common PHP filesystem std functions on top
 * of libc primitives bound via #[Ffi\Library, Symbol] in {@see Runtime\Libc}.
 * No external runtime, no external libs — the same compile-time-FFI mechanism the
 * compiler uses internally (Manticore\read_file).
 *
 * Global namespace so user code calling `file_get_contents($p)` resolves here
 * (the compiler's inline-builtin table does not handle these, so they fall
 * through to user-function resolution).
 *
 * A libc buffer from calloc has no rc header, so a raw read is copied into a
 * real (rc-headered) string via `substr($buf, 0, $len)` before returning.
 */

/**
 * Read an entire file into a string, or false on failure.
 */
/**
 * Read up to $size bytes of the open FILE* $fp into $buf and return the count.
 *
 * A regular file has no readiness signal — `O_NONBLOCK` is a no-op for files on
 * both targets. Under a scheduler with the offload pool ($pool) the whole read is
 * one pool job and the task parks. Without the pool it is
 * made cooperative instead: under a scheduler this splits the transfer into 1 MiB pieces
 * and yields between them, so one big read no longer freezes every other task for
 * its whole duration. MEASURED on a 64 MB page-cache-hot file with a 1 ms ticker
 * beside the reader: a single libc fread stole 15-25 ms of loop time, chunk+yield
 * keeps the worst gap at ~2 ms. Outside a scheduler (or below the chunk size) it is
 * exactly the single libc call it always was.
 */
function __mc_file_read_yielding(\Ffi\Ptr $buf, int $size, \Ffi\Ptr $fp, bool $pool = true): int
{
    if ($pool && \__mc_offload_active()) {
        $n = \__mc_offload(__MC_OFF_FREAD, \ptr_to_int($buf), $size, \ptr_to_int($fp));
        return $n < 0 ? 0 : $n;
    }
    $chunk = 1048576;
    if ($size <= $chunk || !\Runtime\AsyncHook::active()) {
        $n = \Runtime\Libc\fread($buf, 1, $size, $fp);
        return $n < 0 ? 0 : $n;
    }
    $sleeper = \Runtime\AsyncHook::sleeper();
    $off = 0;
    while ($off < $size) {
        $want = $size - $off;
        if ($want > $chunk) {
            $want = $chunk;
        }
        $got = \Runtime\Libc\fread(\ptr_offset($buf, $off), 1, $want, $fp);
        if ($got <= 0) {
            break;
        }
        $off = $off + $got;
        if ($got < $want) {
            break;      // short read — end of file
        }
        $sleeper(0.0);   // one loop turn, so siblings and timers make progress
    }
    return $off;
}

/**
 * Read an open stream to EOF, growing the buffer as it goes. For files whose
 * length cannot be known in advance: procfs/sysfs report st_size 0 and hand out
 * their contents only on read.
 */
function __mc_read_until_eof(\Ffi\Ptr $fp): string
{
    $cap = 65536;
    $len = 0;
    $buf = \Runtime\Libc\calloc($cap, 1);
    if ($buf === null) {
        return '';
    }
    while (true) {
        if ($len === $cap) {
            $cap = $cap * 2;
            $bigger = \Runtime\Libc\realloc($buf, $cap);
            if ($bigger === null) {
                \Runtime\Libc\free($buf);
                return '';
            }
            $buf = $bigger;
        }
        if (\__mc_offload_active()) {
            $got = \__mc_offload(__MC_OFF_FREAD, \ptr_to_int(\ptr_offset($buf, $len)), $cap - $len, \ptr_to_int($fp));
        } else {
            $got = \Runtime\Libc\fread(\ptr_offset($buf, $len), 1, $cap - $len, $fp);
        }
        if ($got <= 0) {
            break;
        }
        $len = $len + $got;
    }
    $s = \str_from_buffer($buf, $len);
    \Runtime\Libc\free($buf);
    return $s;
}

/** fclose(3) of a FILE* the stdlib opened itself — on the pool under the scheduler. */
function __mc_file_fclose(\Ffi\Ptr $fp): int
{
    if (\__mc_offload_active()) {
        return \__mc_offload(__MC_OFF_FCLOSE, \ptr_to_int($fp));
    }
    return \Runtime\Libc\fclose($fp);
}

function file_get_contents(string $filename, bool $use_include_path = false, ?\Resource $context = null, int $offset = 0, ?int $length = null): string|false
{
    if ($length !== null && $length < 0) {
        throw new \ValueError('file_get_contents(): Argument #5 ($length) must be greater than or equal to 0');
    }
    $s = \__mc_file_get_contents_whole($filename, $context);
    if ($s === false) {
        \__mc_stream_fail_open($context, $filename, 'file_get_contents', 'r');
    }
    if ($s === false || ($offset === 0 && $length === null)) {
        return $s;
    }
    return $length === null ? \substr($s, $offset) : \substr($s, $offset, $length);
}

/** {@see __mc_stream_fail} for a local open by a function other than fopen. */
function __mc_stream_fail_errno(mixed $context, int $code, string $function): void
{
    // ponytail: errno is the calling thread's — a call that ran on the offload pool reads a stale one.
    $errno = \__mc_errno();
    if ($context !== null) { \__mc_stream_fail($context, $code, \__mc_errno_msg($errno), $function); }
}

function __mc_stream_fail_open(mixed $context, string $path, string $function, string $kind): void
{
    if ($context === null || \__mc_scheme_of($path) !== 'file') { return; }
    \__mc_stream_fail($context, 21, 'Failed to open stream: ' . \__mc_fopen_reason(\__mc_file_path($path), $kind),
        $function);
}

/** The whole of `$path` (a file, http(s):// or php://input) — {@see file_get_contents}. */
function __mc_file_get_contents_whole(string $path, ?\Resource $context): string|false
{
    // The seam. http:// and https:// share the HTTP layer; the only difference is
    // the transport __mc_http_get opens (plain socket vs TLS), so both route here.
    // A stream context (POST body, extra headers, ssl verify flags) is threaded
    // through a \Resource-typed helper so the (nullable, hence cell) $context is
    // unboxed before its fields are read.
    $scheme = \__mc_scheme_of($path);
    if ($scheme === 'http' || $scheme === 'https') {
        if ($context !== null) {
            return \__mc_http_get_with_context($path, $context);
        }
        return \__mc_http_get($path);
    }
    if ($scheme === 'php' && \strtolower($path) === 'php://input') {
        return \__mc_input();
    }
    if ($scheme !== 'file') {
        return false;
    }
    if (\__mc_offload_active()) {
        \__mc_offload_cancel_point();
        $fpAddr = \__mc_offload_path2(__MC_OFF_FOPEN, \__mc_file_path($path), "rb");
        if ($fpAddr === 0) {
            return false;
        }
        $fp = \int_to_ptr($fpAddr);
    } else {
        $fp = \Runtime\Libc\fopen(\__mc_file_path($path), "rb");
    }
    if ($fp === null) {
        return false;
    }
    // SEEK_END = 2, SEEK_SET = 0 on both Linux and macOS.
    \Runtime\Libc\fseek($fp, 0, 2);
    $size = \Runtime\Libc\ftell($fp);
    \Runtime\Libc\fseek($fp, 0, 0);
    // A file whose length ftell cannot report — every procfs and sysfs entry says
    // 0, a FIFO says -1 — has to be read until EOF instead. Sizing the buffer from
    // ftell alone made `file_get_contents('/proc/self/status')` return the empty
    // string, which is not an error anyone would notice: it reads as "the file is empty".
    if ($size <= 0) {
        $s = \__mc_read_until_eof($fp);
        \__mc_file_fclose($fp);
        return $s;
    }
    $buf = \Runtime\Libc\calloc($size + 1, 1);
    if ($buf === null) {
        \__mc_file_fclose($fp);
        return false;
    }
    \__mc_file_read_yielding($buf, $size, $fp);
    \__mc_file_fclose($fp);
    // str_from_buffer, NOT substr: $buf is a raw \Ffi\Ptr (calloc), NOT a
    // headered string — substr would read a bogus header (and truncate a file
    // with an embedded NUL). str_from_buffer copies exactly $size bytes into a
    // proper headered string (binary-safe). Mirrors Manticore\read_file.
    $s = \str_from_buffer($buf, $size);
    // str_from_buffer copies, so the raw block is ours to release. \Ffi\Ptr is
    // excluded from refcounting — without this every call leaks the buffer.
    \Runtime\Libc\free($buf);
    return $s;
}

/**
 * Write a string to a file. `$flags & FILE_APPEND` (8) appends instead of
 * truncating. Returns the byte count, or false on failure.
 */
function file_put_contents(string $filename, string $data, int $flags = 0, mixed $context = null): int|false
{
    $path = $filename;
    $mode = ($flags & 8) !== 0 ? "ab" : "wb";
    if (\__mc_offload_active()) {
        \__mc_offload_cancel_point();
        $fpAddr = \__mc_offload_path2(__MC_OFF_FOPEN, $path, $mode);
        if ($fpAddr === 0) {
            \__mc_stream_fail_open($context, $path, 'file_put_contents', 'w');
            return false;
        }
        $n = \__mc_offload_fwrite($data, \strlen($data), $fpAddr);
        // the buffered tail is written by fclose: a full disk fails there
        return \__mc_offload(__MC_OFF_FCLOSE, $fpAddr) !== 0 ? false : $n;
    }
    $fp = \Runtime\Libc\fopen($path, $mode);
    if ($fp === null) {
        \__mc_stream_fail_open($context, $path, 'file_put_contents', 'w');
        return false;
    }
    $len = \strlen($data);
    $n = \Runtime\Libc\fwrite($data, 1, $len, $fp);
    // the buffered tail is written by fclose: a full disk fails there
    return \Runtime\Libc\fclose($fp) !== 0 ? false : $n;
}

// ── file handle (resource) functions, php.net semantics ────────────────
// A PHP "resource" is a \Resource object owning a libc FILE*; the raw Ptr never
// leaves this file's libc calls. The f* family follows php.net argument order.

// ── resource predicates (php.net) ──────────────────────────────────────
// A closed resource stays an object but reports type "Unknown" and is no
// longer a resource — `is_resource($f)` is false after fclose($f), which is
// php's own behaviour and the reason `closed` is state rather than a free().

/**
 * The cached \Resource wrapping a standard stream: 0=stdin, 1=stdout, 2=stderr.
 *
 * STDIN/STDOUT/STDERR lower to a call here (see LowerPrelude) because the f*
 * family is typed \Resource. The FILE* is passed IN rather than fetched here on
 * purpose: fetching it means the `__mir_std*` builtin, whose emitter resolves
 * the platform global via host_os() — and host_os() rides libc bindings that are
 * empty stubs under the Zend seed. A stdlib fn mentioning those builtins makes
 * the compiler's own src/ use a stream and kills the cold bootstrap.
 *
 * Cached per stream, so `STDOUT === STDOUT` and its id is stable; a fresh object
 * per mention would also hand a destructor the real stdout. Marked persistent —
 * these are libc's globals, never ours to close. Built lazily, so the ids follow
 * first use rather than php's fixed 1/2/3 (php's numbering is unreachable anyway:
 * it hands the first fopen() id 5).
 * @param \Ffi\Ptr $handle libc's FILE* for this stream
 */
function __mc_std_res(int $which, \Ffi\Ptr $handle): \Resource
{
    static $in = null;
    static $out = null;
    static $err = null;
    static $haveIn = 0;
    static $haveOut = 0;
    static $haveErr = 0;
    if ($which === 0) {
        if ($haveIn === 0) { $in = new \Resource(\Resource::KIND_FILE, 'stream', \ptr_to_int($handle), true); $haveIn = 1; }
        return $in;
    }
    if ($which === 1) {
        if ($haveOut === 0) { $out = new \Resource(\Resource::KIND_FILE, 'stream', \ptr_to_int($handle), true); $haveOut = 1; }
        return $out;
    }
    if ($haveErr === 0) { $err = new \Resource(\Resource::KIND_FILE, 'stream', \ptr_to_int($handle), true); $haveErr = 1; }
    return $err;
}

/**
 * php://output — a write-only sink whose writes go through the output layer, so
 * ob_start() captures them the way it captures `echo`.
 *
 * No FILE* is involved, which is the point: a stdlib function must never name
 * `__mir_stdout` (resolving libc's platform-specific stdout global is emitter
 * work, and doing it here kills the cold bootstrap) — and this stream has no
 * handle to resolve at all.
 *
 * A FRESH resource per open, unlike {@see __mc_std_res}, which caches so that
 * STDOUT === STDOUT. There is no handle to share here, and php hands out a
 * distinct resource per fopen — so caching one would make an fclose() on any of
 * them silence every other.
 */
function __mc_output_res(): \Resource
{
    // NOT persistent: `persistent` means "libc's, never ours to close", which is
    // true of STDOUT and false of this — php lets fclose(php://output) succeed.
    return new \Resource(\Resource::KIND_OUTPUT, 'stream', 0);
}

// ── the one place a stream blocks ──────────────────────────────────────
//
// EVERY socket read goes through __mc_stream_fill(). That is a rule, not a
// convenience: for `Async\async(fn() => file_get_contents(...))` to become
// non-blocking later WITHOUT rewriting the HTTP layer, there has to be exactly
// ONE function that decides to wait. Teaching it to suspend (scheduler active ?
// Io\Poll + suspend : recv) is then a local change; a parser that called recv()
// itself would have to be rewritten instead.

/** Bytes buffered and not yet consumed. */
function __mc_buf_len(\Resource $s): int
{
    return \strlen($s->rbuf) - $s->rpos;
}

/**
 * Drop the consumed prefix. Only when it is worth the copy — compacting on every
 * read is exactly the quadratic behaviour the cursor exists to avoid.
 */
function __mc_buf_compact(\Resource $s): void
{
    if ($s->rpos === 0) {
        return;
    }
    if ($s->rpos >= \strlen($s->rbuf)) {
        $s->rbuf = '';
        $s->rpos = 0;
        return;
    }
    if ($s->rpos >= 8192) {
        $s->rbuf = \substr($s->rbuf, $s->rpos);
        $s->rpos = 0;
    }
}

/**
 * Whether $s is a network stream — a plain SOCKET or a TLS stream. Both are
 * non-seekable, buffer their reads, and carry their own eof; the ONLY thing that
 * differs is the byte primitive (recv/send vs SSL_read/SSL_write), funnelled
 * through __mc_transport_recv/_send. Every f*-family dispatch that used to test
 * `=== KIND_SOCKET` tests this instead, so TLS inherits the whole socket path.
 */
function __mc_stream_is_net(\Resource $s): bool
{
    return $s->kind === \Resource::KIND_SOCKET || $s->kind === \Resource::KIND_TLS;
}

/**
 * Whether $s reads through the rbuf/rpos buffer rather than a FILE*: a network
 * stream OR an in-memory one. A KIND_MEMORY stream has $eof set, so the same
 * readers drain it and never attempt a socket fill. Used by the read/eof/seek
 * dispatch; only fwrite distinguishes further (a memory stream is read-only).
 */
function __mc_stream_is_buffered(\Resource $s): bool
{
    // KIND_OUTPUT belongs here for a different reason than the rest: it is not
    // buffered, it has NO HANDLE AT ALL ($addr 0). Every reader/seeker below
    // funnels through this predicate to decide whether it may touch libc, so
    // answering true is what keeps ftell/rewind/fseek/fread off int_to_ptr(0).
    return $s->kind === \Resource::KIND_SOCKET || $s->kind === \Resource::KIND_TLS
        || $s->kind === \Resource::KIND_MEMORY || $s->kind === \Resource::KIND_OUTPUT;
}

/**
 * Read up to $n bytes off the transport into $buf. For a TLS stream this is
 * SSL_read (which handles the record layer); for a plain socket, recv(2).
 * Returns the byte count, <=0 on close/error.
 */
function __mc_transport_recv(\Resource $s, \Ffi\Ptr $buf, int $n): int
{
    if ($s->kind === \Resource::KIND_TLS) {
        return \Runtime\Openssl\read($s->ssl, $buf, $n);
    }
    return \Runtime\Libc\sys_recv($s->addr, $buf, $n, 0);
}

/**
 * Write $n bytes of $data to the transport — SSL_write for TLS, send(2) for a
 * plain socket. Returns the byte count, <=0 on error.
 */
function __mc_transport_send(\Resource $s, string $data, int $n): int
{
    if ($s->kind === \Resource::KIND_TLS) {
        return \Runtime\Openssl\write($s->ssl, $data, $n);
    }
    return \Runtime\Libc\sys_send($s->addr, $data, $n, 0);
}

/**
 * Advance a PHP-built iovec array past $bytes already sent, in-place. Zero-lens
 * the fully-consumed leading entries (writev of a zero-len entry is a no-op, so
 * the retry does not need to shift the array) and trims the first partial one.
 */
function __mc_iov_advance(\Ffi\Ptr $iov, int $n, int $bytes): void
{
    $remain = $bytes;
    $i = 0;
    while ($i < $n && $remain > 0) {
        $l = \peek_i64($iov, $i * 16 + 8);
        if ($l === 0) { $i = $i + 1; continue; }
        if ($remain >= $l) {
            $remain = $remain - $l;
            \poke_i64($iov, $i * 16 + 8, 0);
            $i = $i + 1;
            continue;
        }
        $base = \peek_i64($iov, $i * 16);
        \poke_i64($iov, $i * 16, $base + $remain);
        \poke_i64($iov, $i * 16 + 8, $l - $remain);
        return;
    }
}

/**
 * Vectored send for a plain socket: `writev(2)` on the built iov, with the same
 * suspend-on-EWOULDBLOCK loop as `fwrite`'s single-buffer path under AsyncHook.
 * SOCKET ONLY — `fwrite`'s array path is the one caller, and it gates on
 * `KIND_SOCKET` before reaching here (a TLS `\Resource` never does; OpenSSL's
 * stream API has no writev primitive, so a TLS array write goes through
 * `fwrite`'s concat+recurse arm instead and lands on the retrying single-buffer
 * path below via {@see __mc_stream_send_retry}). Callers keep the $chunks array
 * alive for the duration of the call; the iov's `iov_base` fields point INTO
 * those strings' byte data via `str_bytes()`.
 *
 * Returns the total bytes written (all chunks concatenated), 0 on early error.
 *
 * @param string[] $chunks
 */
function __mc_stream_sendv(\Resource $s, array $chunks): int
{
    $n = \count($chunks);
    if ($n === 0) { return 0; }
    $total = 0;
    foreach ($chunks as $c) { $total = $total + \strlen($c); }
    if ($total === 0) { return 0; }
    // Build iovec[$n] as [base:i64, len:i64] × n = 16 bytes/entry. iov_base is a
    // raw address into a live PHP string's data (str_bytes); the caller's $chunks
    // array keeps those strings pinned for the duration.
    $iov = \Runtime\Libc\malloc($n * 16);
    if ($iov === null) { return 0; }
    for ($i = 0; $i < $n; $i = $i + 1) {
        $sc = $chunks[$i];
        \poke_i64($iov, $i * 16, \str_bytes($sc));
        \poke_i64($iov, $i * 16 + 8, \strlen($sc));
    }
    if (\Runtime\AsyncHook::active()) {
        $sent = 0;
        while ($sent < $total) {
            $w = \Runtime\Libc\sys_writev($s->addr, $iov, $n);
            if ($w > 0) {
                $sent = $sent + $w;
                if ($sent >= $total) { break; }
                \__mc_iov_advance($iov, $n, $w);
                continue;
            }
            if ($w === 0) { break; }
            // -1 → EWOULDBLOCK (the plain-socket write path never sees a hard
            // error here: EPIPE/ECONNRESET surface as 0 after the next park).
            // The park is BOUNDED: on expiry this reports what it managed to send.
            // No post-park retry — a wake is a hint, so the loop head re-writes anyway.
            if (\__mc_wait_write($s) === 0) { break; }
        }
        \Runtime\Libc\free($iov);
        return $sent;
    }
    // Blocking / synchronous socket: one shot; short writes are the caller's
    // problem to notice (mirrors the plain fwrite path, which also does not
    // retry a partial send outside AsyncHook).
    $w = \Runtime\Libc\sys_writev($s->addr, $iov, $n);
    \Runtime\Libc\free($iov);
    return $w < 0 ? 0 : $w;
}

/**
 * Wait (bounded) for a network stream to be readable before a blocking recv, so a
 * hung peer cannot block forever. Returns 1 to proceed, 0 on timeout (records
 * $timedOut). For TLS, buffered plaintext (SSL_pending) counts as readable — the
 * fd may be idle while the engine already holds data.
 */
function __mc_wait_read(\Resource $s): int
{
    if ($s->kind === \Resource::KIND_TLS && \Runtime\Openssl\pending($s->ssl) > 0) {
        return 1;
    }
    // Netpoller: inside a scheduler+fiber, suspend on the reactor until the fd is
    // readable instead of blocking the process (or, on a non-blocking stream,
    // returning empty). The park is BOUNDED by the same deadline the synchronous
    // branch below uses — stream_set_timeout()'s value, else 60 s. An unbounded
    // park (what this did) left a fiber wedged forever on a peer that never
    // answers, and stream_get_meta_data()['timed_out'] could never become true
    // under a scheduler.
    if (\Runtime\AsyncHook::active()) {
        $hf = \Runtime\AsyncHook::readableFor();
        $secs = ($s->rtimeoutMs > 0 ? (float)$s->rtimeoutMs : 60000.0) / 1000.0;
        // `=== true`: the hook is an untyped slot, so its result arrives as a
        // tagged cell and is read by tag, never as a raw word.
        if ($hf($s, $secs) === true) {
            return 1;
        }
        $s->timedOut = true;
        return 0;
    }
    // Non-blocking (stream_set_blocking(false)): never wait — a 0 timeout means a
    // read with no data ready returns immediately (fill sees 0), matching php.
    $to = $s->blocking ? ($s->rtimeoutMs > 0 ? $s->rtimeoutMs : 60000) : 0;
    if (\__mc_poll_readable($s->addr, $to) === 0) {
        $s->timedOut = $s->blocking;   // a non-blocking empty read is not a timeout
        return 0;
    }
    return 1;   // readable, POLLHUP (recv drains + reports EOF), or poll error
}

/**
 * The writable twin of {@see __mc_wait_read}: wait (bounded) for a network stream to
 * drain before a send. Returns 1 to proceed, 0 on expiry (records $timedOut).
 *
 * An UNBOUNDED writable park — what every write site did — wedged the writing fiber
 * forever on a peer that stops reading (a zero TCP window, the reverse-slowloris):
 * the task never settles, its scope never closes, the fd is never released, and
 * nothing says why, because from the scheduler's side that task is legitimately
 * waiting on I/O. Expiry here is a SHORT WRITE, never an exception — php's fwrite
 * reports the byte count and leaves timed_out to say what happened.
 */
function __mc_wait_write(\Resource $s): int
{
    if (\Runtime\AsyncHook::active()) {
        $hf = \Runtime\AsyncHook::writableFor();
        $secs = ($s->wtimeoutMs > 0 ? (float)$s->wtimeoutMs : 60000.0) / 1000.0;
        // `=== true`: an untyped hook slot returns a tagged cell, read by tag.
        if ($hf($s, $secs) === true) {
            return 1;
        }
        $s->timedOut = true;
        return 0;
    }
    $to = $s->blocking ? ($s->wtimeoutMs > 0 ? $s->wtimeoutMs : 60000) : 0;
    $rc = \__mc_poll_one($s->addr, true, $to);
    if ($rc === 0) {
        $s->timedOut = $s->blocking;   // a non-blocking full buffer is not a timeout
        return 0;
    }
    // POLLERR/POLLHUP (__mc_poll_one folds both into -1): stop, but do NOT record a
    // timeout — a dead fd is not a slow peer, and $timedOut is sticky.
    return $rc < 0 ? 0 : 1;
}

/**
 * Send $data (exactly $n bytes of it) once, retrying across every would-block
 * shape until *some* bytes go out, the write deadline expires, or a real error
 * stops it. Returns bytes sent, 0 on stop. The send-side twin of
 * {@see __mc_stream_recv_into}; {@see fwrite}'s AsyncHook loop calls this once
 * per outer iteration and accumulates.
 *
 * TLS is NOT the socket path's "retry once on writable" — `SSL_write` (no
 * `SSL_MODE_ENABLE_PARTIAL_WRITE`) is all-or-`-1` per call, and a `WANT_READ`
 * (a renegotiation, or a TLS 1.3 `KeyUpdate`) must park on READABLE, not
 * writable; parking on the wrong side and giving up after one retry read a
 * live connection as a short write. This loops on `SSL_get_error` exactly like
 * the read side, direction-correct — BUT unlike the read side's one absolute
 * deadline for the whole retry sequence (deliberate there: see
 * __mc_stream_recv_into's note on an alternating WANT_READ/WANT_WRITE peer),
 * each park here gets its OWN fresh `$s->wtimeoutMs` budget, exactly like
 * `__mc_wait_write` already does for a plain socket and exactly what this
 * function's caller ({@see fwrite}) says the design is ("an absolute
 * per-call budget would fail a big fwrite over a slow link where php
 * succeeds"). A one-shot deadline here failed a large frame to a
 * slow-but-steady peer after `wtimeoutMs` TOTAL even though every individual
 * park kept succeeding — and on the WS path `wtimeoutMs` is small (the same
 * value as the read timeout, which doubles as the ping interval), so a big
 * `sendBinary()` outliving one ping interval failed outright.
 */
function __mc_stream_send_retry(\Resource $s, string $data, int $n): int
{
    if ($s->kind === \Resource::KIND_SOCKET) {
        // MSG_DONTWAIT for the same reason as the read side
        // ({@see __mc_stream_recv_into}): a full send buffer on a BLOCKING-mode
        // socket parked the process in send(2) instead of this task.
        $dontWait = \__mc_sock_const(20);
        while (true) {
            $sent = \Runtime\Libc\sys_send($s->addr, $data, $n, $dontWait);
            if ($sent > 0) {
                return $sent;
            }
            if ($sent === 0) {
                return 0;
            }
            $we = \__mc_errno();
            if ($we !== 0 && $we !== \__mc_sock_const(10) && $we !== \__mc_sock_const(11) && $we !== 4) {
                return 0;   // EPIPE / ECONNRESET — a real error, not back-pressure
            }
            if (\__mc_wait_write($s) === 0) {
                return 0;   // deadline: short write
            }
        }
    }
    $sent = \__mc_transport_send($s, $data, $n);
    if ($sent <= 0) {
        $rf = \Runtime\AsyncHook::readableFor();
        $wf = \Runtime\AsyncHook::writableFor();
        $secs = ($s->wtimeoutMs > 0 ? (float)$s->wtimeoutMs : 60000.0) / 1000.0;
        while ($sent <= 0) {
            $err = \Runtime\Openssl\getError($s->ssl, $sent);
            if ($err !== 2 && $err !== 3) {
                return 0;   // a real error, not WANT_READ/WANT_WRITE
            }
            $ready = $err === 2 ? $rf($s, $secs) : $wf($s, $secs);
            if ($ready !== true) {
                $s->timedOut = true;
                return 0;
            }
            $sent = \__mc_transport_send($s, $data, $n);
        }
    }
    return $sent > 0 ? $sent : 0;
}

/**
 * Fill $buf with up to $want bytes from the transport, retrying across every
 * would-block shape until something arrives, the read deadline expires, or a
 * real error stops it. Returns bytes read; 0 means the peer closed OR the read
 * timed out (both stop the reader; $s->eof vs $s->timedOut distinguishes them).
 * The one recv-retry loop shared by {@see __mc_stream_fill} (buffered path) and
 * the bulk-bypass branch of {@see __mc_stream_read} — they differ only in what
 * they do with the bytes afterward, not in how they wait for them.
 *
 * ⚠ THE ONLY BLOCKING CALL in the stream path. See the notes below.
 */
function __mc_stream_recv_into(\Resource $s, \Ffi\Ptr $buf, int $want): int
{
    // OPTIMISTIC RECV under AsyncHook. Transparent-I/O fds are non-blocking
    // (stream_set_blocking(false)), so a recv with the next request already
    // buffered in the kernel returns immediately — no reactor round-trip, no
    // fiber park on the (very common) keep-alive case. Mirrors the raw
    // `Async\read` pattern in the raw Async\read path in prelude/async.php. Plain sockets only: TLS
    // keeps the existing wait/pending flow (SSL_read buffered-plaintext
    // accounting is done inside __mc_wait_read).
    //
    // A WAKE IS A HINT, NOT A PROMISE: the reactor may hand this task back with
    // nothing to read (a bounded wait that also armed a timer, a stale waiter, a
    // sibling that drained the fd first), so the recv is retried in a loop and
    // each would-block parks again. Reporting 0 on the first EWOULDBLOCK — what
    // this did — read as end-of-stream and truncated the response. Any OTHER
    // errno is a real error (ECONNRESET/EPIPE) and stops the reader. This is
    // the ONLY path a bare KIND_SOCKET under AsyncHook takes: skipping it (what
    // the bulk-bypass callsite used to do) fell through to the single
    // wait-then-one-recv shape below, so a spurious wake's EWOULDBLOCK read as
    // EOF with $eof left false — the caller could not tell a truncated read
    // from a closed one.
    //
    // MSG_DONTWAIT, not the fd's O_NONBLOCK: a BLOCKING-mode socket
    // (stream_socket_pair()'s ends, anything never passed to
    // stream_set_blocking(false)) otherwise blocked the whole PROCESS in this
    // recv — every other task stalled until that one peer spoke. The flag makes
    // this one call non-blocking without touching the shared file description,
    // so the stream stays in the mode php reports and a forked peer holding the
    // same fd is unaffected.
    if ($s->kind === \Resource::KIND_SOCKET && \Runtime\AsyncHook::active()) {
        $dontWait = \__mc_sock_const(20);
        while (true) {
            $got = \Runtime\Libc\sys_recv($s->addr, $buf, $want, $dontWait);
            if ($got > 0) {
                return $got;
            }
            if ($got === 0) {
                $s->eof = true;
                return 0;
            }
            // Park on would-block. The errno test is deliberately NEGATIVE: only a
            // RECOGNISED hard error stops the reader. errno is not reliably set by
            // every recv(2) failure path, and treating an unknown value as fatal
            // ended a read at zero bytes with the data still in flight.
            $e = \__mc_errno();
            if ($e !== 0 && $e !== \__mc_sock_const(10) && $e !== \__mc_sock_const(11) && $e !== 4) {
                return 0;
            }
            if (\__mc_wait_read($s) === 0) {
                return 0;   // timed out ($timedOut recorded) — do not block on recv
            }
        }
    }
    if (\__mc_wait_read($s) === 0) {
        if ($s->kind === \Resource::KIND_TLS && !$s->blocking) { $s->cryptoStatus = 1; }   // WANT_READ
        return 0;   // timed out — do not block on recv
    }
    $got = __mc_transport_recv($s, $buf, $want);
    if ($s->kind === \Resource::KIND_TLS) {
        $err = $got > 0 ? 0 : \Runtime\Openssl\getError($s->ssl, $got);
        $s->cryptoStatus = $err === 2 ? 1 : ($err === 3 ? 2 : 0);
    }
    // TLS on a non-blocking fd: SSL_read returns <= 0 with SSL_ERROR_WANT_READ (2)
    // / WANT_WRITE (3) whenever a record is only partly on the wire. That is NOT
    // end-of-stream — reporting 0 here truncated the response at a record
    // boundary. Park on the reactor and read the rest.
    //
    // BOUNDED by an ABSOLUTE deadline (the caller's rtimeoutMs, else 60 s), the way
    // __mc_tls_drive_connect bounds the handshake. Both directions parked unbounded
    // here, and the loop can ALTERNATE between them — so a per-park budget would let
    // a peer that sends half a record and stops live twice-forever, with timed_out
    // false. __mc_wait_read above already honours the deadline; this loop must not
    // then hand it away.
    if ($got <= 0 && $s->kind === \Resource::KIND_TLS && \Runtime\AsyncHook::active()) {
        $deadline = \__mc_monotonic_f()
            + ($s->rtimeoutMs > 0 ? (float)$s->rtimeoutMs : 60000.0) / 1000.0;
        $rf = \Runtime\AsyncHook::readableFor();
        $wf = \Runtime\AsyncHook::writableFor();
        while ($got <= 0) {
            $err = \Runtime\Openssl\getError($s->ssl, $got);
            if ($err !== 2 && $err !== 3) {
                break;   // clean shutdown (SSL_ERROR_ZERO_RETURN) or a hard error
            }
            $left = $deadline - \__mc_monotonic_f();
            if ($left <= 0.0) {
                $s->timedOut = true;
                break;
            }
            $ready = $err === 2 ? $rf($s, $left) : $wf($s, $left);
            if ($ready !== true) {
                $s->timedOut = true;
                break;
            }
            $got = __mc_transport_recv($s, $buf, $want);
        }
    }
    if ($got === 0) {
        $s->eof = true;
    }
    return $got > 0 ? $got : 0;
}

/**
 * Pull ONE chunk from the socket into the buffer. Returns bytes added; 0 means
 * the peer closed OR the read timed out (both stop the reader; feof vs timed_out
 * distinguishes them).
 */
function __mc_stream_fill(\Resource $s, int $want): int
{
    if ($want < 4096) {
        $want = 4096;   // a syscall costs the same for 1 byte or 4 KiB
    }
    // malloc, NOT calloc: recv/SSL_read overwrite the whole buffer before we
    // read from it, so the zero-init is pure waste. Under wrk profiling
    // `_platform_memset` on this calloc took ~4% of the request-hot time.
    // A persistent scratch buffer (reused across fills) was also tried, but
    // regressed: macOS's zone allocator has a thread-local cache so malloc(4K)
    // is effectively free, and the static-property access ended up costlier
    // than the malloc it was meant to skip.
    $buf = \Runtime\Libc\malloc($want + 1);
    if ($buf === null) {
        return 0;
    }
    $got = \__mc_stream_recv_into($s, $buf, $want);
    if ($got > 0) {
        __mc_buf_compact($s);
        $s->rbuf = $s->rbuf . \str_from_buffer($buf, $got);
    }
    \Runtime\Libc\free($buf);
    return $got;
}

/** Read up to $n buffered bytes, filling from the socket only when empty. */
function __mc_stream_read(\Resource $s, int $n): string
{
    if ($n <= 0) {
        return '';
    }
    if (\__mc_buf_len($s) === 0) {
        if ($s->eof) {
            return '';
        }
        // BULK BYPASS: nothing buffered and a big ask ⇒ recv straight into the
        // result. The buffer exists so fgets() can keep the bytes past a newline;
        // a large fread() wants none of that, and routing it through the buffer
        // costs THREE copies of the data (str_from_buffer, the concat into $rbuf,
        // then the substr back out) plus a malloc — where php does one.
        // MEASURED, externally with `time`, 16 MiB over loopback:
        //   before: 0.42s vs php's 0.07s — 6x SLOWER
        // The threshold is the fill size: below it the buffered path is already
        // reading a whole chunk anyway, so there is nothing to win and the
        // read-ahead is worth keeping. Same recv-retry as the buffered path
        // ({@see __mc_stream_recv_into}) — a bulk fread() is not exempt from the
        // EWOULDBLOCK-under-AsyncHook or the TLS WANT_READ/WANT_WRITE park.
        if ($n >= 4096) {
            // malloc: recv overwrites the whole buffer, zero-init is waste.
            $buf = \Runtime\Libc\malloc($n + 1);
            if ($buf === null) {
                return '';
            }
            $got = \__mc_stream_recv_into($s, $buf, $n);
            if ($got <= 0) {
                \Runtime\Libc\free($buf);
                return '';
            }
            $out = \str_from_buffer($buf, $got);
            \Runtime\Libc\free($buf);
            return $out;
        }
        \__mc_stream_fill($s, $n);
    }
    $avail = \__mc_buf_len($s);
    if ($avail === 0) {
        return '';
    }
    if ($n > $avail) {
        $n = $avail;
    }
    $out = \substr($s->rbuf, $s->rpos, $n);
    $s->rpos = $s->rpos + $n;
    \__mc_buf_compact($s);
    return $out;
}

/**
 * fgets() for a SOCKET: a line INCLUDING its terminator, or false when nothing
 * at all could be read.
 *
 * Buffered, unlike the byte-at-a-time recv() this replaces: a recv boundary never
 * lines up with a line boundary, so the bytes past the newline have to be KEPT for
 * whoever asks next. That is the whole reason the buffer exists — reading one byte
 * per syscall was the only other way to avoid over-reading, and it cost a syscall
 * per character.
 *
 * @return string|false
 */
function __mc_socket_gets(\Resource $stream, int $cap)
{
    $searched = 0;
    while (true) {
        $len = \__mc_buf_len($stream);
        if ($len > 0) {
            $at = \strpos($stream->rbuf, "\n", $stream->rpos + $searched);
            if ($at !== false) {
                $take = ($at - $stream->rpos) + 1;
                if ($cap > 0 && $take > $cap - 1) {
                    $take = $cap - 1;
                }
                $out = \substr($stream->rbuf, $stream->rpos, $take);
                $stream->rpos = $stream->rpos + $take;
                \__mc_buf_compact($stream);
                return $out;
            }
            // php's $length caps the line even with no terminator in sight.
            if ($cap > 0 && $len >= $cap - 1) {
                $out = \substr($stream->rbuf, $stream->rpos, $cap - 1);
                $stream->rpos = $stream->rpos + ($cap - 1);
                \__mc_buf_compact($stream);
                return $out;
            }
            // Everything buffered is newline-free — do not rescan it next round.
            $searched = $len;
        }
        if ($stream->eof) {
            break;
        }
        if (\__mc_stream_fill($stream, 4096) === 0) {
            break;
        }
    }
    // Whatever is left with no terminator: php returns it, and false only when
    // there was nothing at all.
    $len = \__mc_buf_len($stream);
    if ($len === 0) {
        return false;
    }
    $out = \substr($stream->rbuf, $stream->rpos, $len);
    $stream->rpos = $stream->rpos + $len;
    \__mc_buf_compact($stream);
    return $out;
}

/** Whether $value is an open resource. */
function is_resource(mixed $value): bool
{
    if (!($value instanceof \Resource)) {
        return false;
    }
    return !$value->closed;
}

/**
 * Resource type name ("stream", "dir", …), or "Unknown" once closed.
 * @return string|false
 */
function get_resource_type(mixed $value)
{
    if (!($value instanceof \Resource)) {
        return false;
    }
    return $value->type;
}

/** The resource's id. php numbers them from 1 and never reuses one. */
function get_resource_id(\Resource $value): int
{
    return $value->id;
}

/**
 * php.net's stream_get_meta_data — the subset that is knowable here. `timed_out`
 * is the important one (whether the last read hit stream_set_timeout's deadline);
 * `eof`, `blocked`, `unread_bytes`, `seekable`, `stream_type` follow. php returns
 * a few more keys (mode, wrapper_type, uri) that carry no useful value for our
 * streams, so they are omitted rather than faked.
 * @return array<string,mixed>
 */
function stream_get_meta_data(\Resource $stream): array
{
    $net = \__mc_stream_is_buffered($stream);
    return [
        'timed_out' => $stream->timedOut,
        'blocked' => true,
        'eof' => $net ? ($stream->eof && \__mc_buf_len($stream) === 0) : false,
        'unread_bytes' => $net ? \__mc_buf_len($stream) : 0,
        'stream_type' => $net ? 'tcp_socket/ssl' : 'STDIO',
        'seekable' => !$net,
    ];
}

/**
 * The stream wrappers (schemes) fopen/file_get_contents understand here.
 *
 * @return string[]
 */
function stream_get_wrappers(): array
{
    return ['php', 'file', 'http', 'https'];
}

/**
 * `stream_wrapper_restore($protocol)` — put a built-in wrapper back after a
 * `stream_wrapper_unregister`. Nothing here can unregister one, so the honest
 * answer is php's: true for a scheme this build has, false for one it does not.
 * php also emits a notice either way ("was never changed" / "never existed");
 * this build stays quiet and answers with the return value alone.
 */
function stream_wrapper_restore(string $protocol): bool
{
    return \in_array($protocol, \stream_get_wrappers(), true);
}
/**
 * Whether $stream is a LOCAL stream (a file/memory resource), not a network one.
 * php also takes a path or a URL: no scheme is a plain file, and only the network
 * wrappers (http, https, ftp, ftps) are remote.
 */
function stream_is_local(mixed $stream, mixed $context = null): bool
{
    if ($stream instanceof \Resource) {
        $k = $stream->kind;
        return $k === \Resource::KIND_FILE || $k === \Resource::KIND_DIR
            || $k === \Resource::KIND_MEMFILE || $k === \Resource::KIND_MEMORY
            || $k === \Resource::KIND_OUTPUT;
    }
    $s = (string)$stream;
    $p = \strpos($s, '://');
    if ($p === false) { return true; }
    $scheme = \strtolower(\substr($s, 0, $p));
    return $scheme !== 'http' && $scheme !== 'https' && $scheme !== 'ftp' && $scheme !== 'ftps';
}

/** Whether $stream supports flock() — only a FILE-backed stream does. */
function stream_supports_lock(\Resource $stream): bool
{
    return $stream->kind === \Resource::KIND_FILE;
}

/**
 * Set the read buffer size. A tuning hint with no effect here (our reads are
 * already buffered by the rbuf/rpos machinery) — except size 0 on a FILE*-backed
 * stream, which makes it unbuffered (setvbuf _IONBF) so select(2)/poll(2) see every
 * pending byte; call it before the first read. 0 = success, as in php.
 */
function stream_set_read_buffer(\Resource $stream, int $size): int
{
    if ($size === 0 && !\__mc_stream_is_buffered($stream) && $stream->addr !== 0) {
        return \Runtime\Libc\setvbuf(\int_to_ptr($stream->addr), \int_to_ptr(0), 2, 0) === 0 ? 0 : -1;
    }
    return 0;
}

/** Set the write buffer size. A no-op tuning hint; 0 = success. */
function stream_set_write_buffer(\Resource $stream, int $size): int
{
    return 0;
}

/**
 * Set blocking (default) or non-blocking mode on a socket/TLS stream. Non-blocking
 * sets O_NONBLOCK on the fd and flips $blocking so the read path polls with a 0
 * timeout — a read with no data ready then returns '' instead of waiting. Only
 * meaningful for a network stream; php returns true for it, false otherwise.
 */
function stream_set_blocking(\Resource $stream, bool $enable): bool
{
    if (!\__mc_stream_is_net($stream)) {
        return false;
    }
    // F_GETFL(3) / F_SETFL(4) / O_NONBLOCK — via the socket-const table (host-split).
    $fl = \Runtime\Libc\sys_fcntl($stream->addr, \__mc_sock_const(6), 0);
    if ($fl < 0) {
        return false;
    }
    $nb = \__mc_sock_const(5);   // O_NONBLOCK
    $new = $enable ? ($fl & ~$nb) : ($fl | $nb);
    if (\Runtime\Libc\sys_fcntl($stream->addr, \__mc_sock_const(7), $new) < 0) {
        return false;
    }
    $stream->blocking = $enable;
    return true;
}

/**
 * Set the read chunk size. A tuning hint with no behavioural effect here; php
 * returns the PREVIOUS size, which defaults to 8192.
 */
function stream_set_chunk_size(\Resource $stream, int $size): int
{
    return 8192;
}

/** Whether $stream is connected to a terminal. */
function stream_isatty(\Resource $stream): bool
{
    // Only a FILE-backed stream (stdio) has a tty behind it; a socket/TLS/memory/
    // context stream never does, and has no FILE* to hand fileno().
    if ($stream->kind !== \Resource::KIND_FILE) {
        return false;
    }
    return \Runtime\Libc\sys_isatty(\__mc_fileno($stream)) === 1;
}

/**
 * Read the rest of $stream (or $maxlen bytes), optionally seeking to $offset
 * first (>= 0). Returns the bytes read.
 */
function stream_get_contents(\Resource $stream, int $maxlen = -1, int $offset = -1): string
{
    if ($offset >= 0) {
        \fseek($stream, $offset);
    }
    $out = '';
    if ($maxlen < 0) {
        while (true) {
            $chunk = \fread($stream, 8192);
            if ($chunk === '') { break; }
            $out = $out . $chunk;
        }
    } else {
        while (\strlen($out) < $maxlen) {
            $chunk = \fread($stream, $maxlen - \strlen($out));
            if ($chunk === '') { break; }
            $out = $out . $chunk;
        }
    }
    return $out;
}

/**
 * Read a line up to $length bytes, stopping at $ending (which is CONSUMED but not
 * returned — unlike fgets which keeps the newline). $ending '' reads to $length or
 * EOF. Returns the line, or false at EOF with nothing read.
 * @return string|false
 */
function stream_get_line(\Resource $stream, int $length, string $ending = "")
{
    $out = '';
    $elen = \strlen($ending);
    while ($length <= 0 || \strlen($out) < $length) {
        $c = \fread($stream, 1);
        if ($c === '') {
            break;   // EOF
        }
        $out = $out . $c;
        if ($elen > 0) {
            $olen = \strlen($out);
            if ($olen >= $elen && \substr($out, $olen - $elen, $elen) === $ending) {
                return \substr($out, 0, $olen - $elen);   // strip the delimiter
            }
        }
    }
    return $out === '' ? false : $out;
}

/**
 * Copy up to $maxlen bytes (all when -1) from $from to $to, optionally seeking
 * $from to $offset (> 0) first. Returns the number of bytes copied.
 */
function stream_copy_to_stream(\Resource $from, \Resource $to, ?int $length = null, int $offset = 0, mixed $context = null): int
{
    $maxlen = $length ?? -1;
    if ($offset > 0) {
        \fseek($from, $offset);
    }
    $copied = 0;
    while ($maxlen < 0 || $copied < $maxlen) {
        $want = 8192;
        if ($maxlen >= 0) {
            $rem = $maxlen - $copied;
            if ($rem < $want) { $want = $rem; }
        }
        $chunk = \fread($from, $want);
        if ($chunk === '') {
            break;
        }
        $w = \fwrite($to, $chunk);
        $copied = $copied + $w;
        if ($w < \strlen($chunk)) {
            break;   // short write (deadline/closed peer) — stop, do not skip bytes
        }
    }
    return $copied;
}

// ── stream wrappers: scheme -> handler ─────────────────────────────────
//
// This is the seam, and it is why it is not `if (strpos($p,'http://')===0)`:
// https:// is the SAME protocol over a different transport, so a hardcoded
// http check would be torn out again immediately. Every opener funnels through
// __mc_scheme_of() so a new scheme is one arm, not a new call path.
//
// NOT stream_wrapper_register(): a user-registered wrapper dispatches methods on
// a class known only at runtime, which needs dynamic class resolution — a
// separate epic. This table is the INTERNAL set.

/**
 * The scheme of $path, lowercased, or 'file' when it carries none.
 * Returns '' when a scheme is present but not one we handle — php reports
 * "Unable to find the wrapper" and the call returns false.
 *
 * Rules MEASURED against php 8.5.8, not assumed:
 *   /tmp/x                     -> file    (no scheme at all)
 *   file:///tmp/x              -> file
 *   FILE:///tmp/x              -> file    (scheme is CASE-INSENSITIVE)
 *   file://localhost/tmp/x     -> file    (a host is allowed, and ignored)
 *   2bad://x                   -> ''      (a scheme may not START with a digit)
 *   nosuch://x                 -> ''      (unregistered -> false, not a filename)
 * A bare `://` at offset 0 is not a scheme either.
 */
function __mc_scheme_of(string $path): string
{
    $at = \strpos($path, '://');
    if ($at === false || $at === 0) {
        return 'file';
    }
    $raw = \substr($path, 0, $at);
    // [A-Za-z][A-Za-z0-9+.-]* — anything else is not a scheme, so php treats the
    // whole string as a filename rather than a URL. That is why '/tmp/a://b'
    // opens a FILE and '2bad://x' does not.
    $n = \strlen($raw);
    for ($i = 0; $i < $n; $i = $i + 1) {
        $c = $raw[$i];
        $isAlpha = ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z');
        if ($i === 0) {
            if (!$isAlpha) { return 'file'; }
            continue;
        }
        $ok = $isAlpha || ($c >= '0' && $c <= '9') || $c === '+' || $c === '.' || $c === '-';
        if (!$ok) { return 'file'; }
    }
    $scheme = \strtolower($raw);
    if ($scheme === 'file' || $scheme === 'http' || $scheme === 'https'
        || $scheme === 'php') {
        return $scheme;
    }
    // Known-but-unimplemented schemes are still NOT files: php would find no
    // wrapper and fail, and so must we — silently opening an unknown scheme as a
    // relative filename would be worse than failing.
    return '';
}

/**
 * The filesystem path inside a `file://` URL. php accepts an (ignored) host, so
 * `file://localhost/tmp/x` and `file:///tmp/x` are the same file.
 *
 * ⚠ Strips ONLY a real `file://` prefix. Containing `://` is not enough: for
 * `2bad:///tmp/x` the scheme is invalid (a scheme may not start with a digit), so
 * php treats the WHOLE string as a filename — one that does not exist. Stripping
 * it anyway turned that into a successful read of /tmp/x: not an error, just the
 * wrong file. Caught by stream_scheme.php, which is why the case is in it.
 */
function __mc_file_path(string $path): string
{
    $at = \strpos($path, '://');
    if ($at === false) {
        return $path;
    }
    // Only a literal `file` scheme is a URL here; anything else (invalid, or
    // simply a path that happens to contain '://') is a plain filename.
    if (\strtolower(\substr($path, 0, $at)) !== 'file') {
        return $path;
    }
    $rest = \substr($path, $at + 3, \strlen($path) - ($at + 3));
    // Everything up to the first '/' is the host component — php ignores it.
    $slash = \strpos($rest, '/');
    if ($slash === false) {
        return $rest;
    }
    return \substr($rest, $slash, \strlen($rest) - $slash);
}

// ── stream context ─────────────────────────────────────────────────────
//
// stream_context_create() returns a php `resource(stream-context)` — a
// KIND_CONTEXT \Resource with no backing handle. Its options are serialised into
// the resource's `$rbuf` string rather than parked as a nested array: an array
// built in the stdlib and handed back to user code (or reread later) does not
// survive the boundary — the same reason http_get_last_response_headers keeps a
// STRING. A length-prefixed encoding (`<len>|<bytes>`) is binary-safe, so a
// request body with embedded NULs/newlines round-trips intact.

/** `<decimal length>|<bytes>` — length-prefixed so any byte string is safe. */
function __mc_ctx_pack(string $s): string
{
    return (string)\strlen($s) . '|' . $s;
}

/**
 * Unpack the KIND_CONTEXT blob into [method, header, content, localCert, localPk,
 * verifyPeer, verifyName, socketBacklog]. The two flags are '1'/'0' strings and the
 * backlog is its decimal ('' = unset) so the result is a homogeneous string array
 * (no cell), which callers turn back into bools / ints.
 * @return string[]
 */
function __mc_ctx_unpack(string $blob): array
{
    $pos = 0;
    $n = \strlen($blob);
    /** @var string[] $out */
    $out = [];
    // Five length-prefixed strings: method, header, content, local_cert, local_pk.
    $i = 0;
    while ($i < 5) {
        $bar = \strpos($blob, '|', $pos);
        if ($bar === false) {
            $out[] = '';
            $i = $i + 1;
            continue;
        }
        $len = (int)\substr($blob, $pos, $bar - $pos);
        $out[] = \substr($blob, $bar + 1, $len);
        $pos = $bar + 1 + $len;
        $i = $i + 1;
    }
    // Two trailing flag chars.
    $out[] = ($pos < $n) ? $blob[$pos] : '1';
    $out[] = ($pos + 1 < $n) ? $blob[$pos + 1] : '1';
    // socket.backlog, length-prefixed after the flags.
    $pos = $pos + 2;
    $bar = $pos < $n ? \strpos($blob, '|', $pos) : false;
    $out[] = $bar === false ? '' : \substr($blob, $bar + 1, (int)\substr($blob, $pos, $bar - $pos));
    return $out;
}

/**
 * Normalise a context 'header' option to a header block where each line ends
 * with CRLF, for SPLICING into a request. php accepts a string ("A: b\r\nC: d")
 * or a string[] (["A: b", …]). Not what the blob stores — see
 * __mc_ctx_header_raw, which keeps the caller's own spelling so
 * stream_context_get_options can hand it back unchanged.
 * @param mixed $h
 */
function __mc_ctx_header_block($h): string
{
    if (\is_array($h)) {
        $block = '';
        foreach ($h as $line) {
            $l = (string)$line;
            if ($l !== '') { $block = $block . $l . "\r\n"; }
        }
        return $block;
    }
    $s = (string)$h;
    if ($s === '') {
        return '';
    }
    // A single string may already carry its own CRLFs; add a trailing one only
    // when it is missing so the request builder can just splice it in.
    if (\substr($s, \strlen($s) - 2, 2) === "\r\n") {
        return $s;
    }
    return $s . "\r\n";
}

/**
 * The header option AS STORED. php hands stream_context_get_options() back what
 * the caller set, so the blob keeps that and nothing else: an array is joined
 * with CRLF (the blob is strings only) but nothing is appended to it. The
 * trailing CRLF a request needs is added at SPLICE time by
 * __mc_ctx_header_block — storing it here made a round-tripped header carry a
 * blank line php never put in it.
 *
 * @param mixed $h
 */
function __mc_ctx_header_raw($h): string
{
    if (\is_array($h)) {
        $lines = [];
        foreach ($h as $line) {
            $l = (string)$line;
            if ($l !== '') { $lines[] = $l; }
        }
        return \implode("\r\n", $lines);
    }

    return (string)$h;
}

/**
 * php's stream_context_create(). Only the option subset the HTTP/TLS client
 * and the listener honour is stored: http.method / http.header / http.content,
 * ssl.verify_peer / ssl.verify_peer_name / ssl.local_cert / ssl.local_pk and
 * socket.backlog. Everything else is accepted and
 * ignored (php does the same for options a wrapper does not implement).
 *
 * @param array<string,mixed>|null $options
 * @param array<string,mixed>|null $params
 */
function stream_context_create(?array $options = null, ?array $params = null): \Resource
{
    $method = 'GET';
    $header = '';
    $content = '';
    $localCert = '';
    $localPk = '';
    $verifyPeer = '1';
    $verifyName = '1';
    $backlog = '';
    if ($options !== null) {
        if (isset($options['http']) && \is_array($options['http'])) {
            $h = $options['http'];
            if (isset($h['method'])) { $method = (string)$h['method']; }
            if (isset($h['header'])) { $header = \__mc_ctx_header_raw($h['header']); }
            if (isset($h['content'])) { $content = (string)$h['content']; }
        }
        if (isset($options['ssl']) && \is_array($options['ssl'])) {
            $s = $options['ssl'];
            // Only an explicit `false` turns verification off; the default is on.
            if (isset($s['verify_peer']) && $s['verify_peer'] === false) { $verifyPeer = '0'; }
            if (isset($s['verify_peer_name']) && $s['verify_peer_name'] === false) { $verifyName = '0'; }
            // Server certificate/key (a TLS listener). local_pk defaults to
            // local_cert — a combined cert+key PEM, which php also accepts.
            if (isset($s['local_cert'])) { $localCert = (string)$s['local_cert']; }
            $localPk = $localCert;
            if (isset($s['local_pk'])) { $localPk = (string)$s['local_pk']; }
        }
        if (isset($options['socket']) && \is_array($options['socket'])
            && isset($options['socket']['backlog'])) {
            $backlog = (string)(int)$options['socket']['backlog'];
        }
    }
    $blob = \__mc_ctx_repack($method, $header, $content, $localCert, $localPk, $verifyPeer, $verifyName, $backlog);
    $r = new \Resource(\Resource::KIND_CONTEXT, 'stream-context', 0);
    $r->rbuf = $blob;
    if ($options !== null) {
        foreach (['stream', 'socket'] as $group) {
            if (isset($options[$group]) && \is_array($options[$group])) { \__mc_ctx_group($r, $group, $options[$group]); }
        }
    }
    return $r;
}

/** Merge option $values into the context's $group (`stream` / `socket`). */
function __mc_ctx_group(\Resource $context, string $group, mixed $values): void
{
    $all = $context->options ?? [];
    $have = $all[$group] ?? [];
    foreach ($values as $k => $v) { $have[$k] = $v; }
    $all[$group] = $have;
    $context->options = $all;
}

/**
 * The stream error API's reporter (prelude/stream_errors.php installs it): the stdlib cannot name the
 * prelude's classes, so it only reports the failure.
 */
function __mc_stream_error_hook(mixed $callback = null, int $op = 0): mixed
{
    static $hook = null;
    if ($op === 1) { $hook = $callback; }
    return $hook;
}

/**
 * A failed wrapper operation. $code is php's internal StreamErrorCode number (21 open, 24 unlink,
 * 25 rename, 26 mkdir, 27 rmdir); $function names the warning (`unlink(): ...`, as php 8.6). A context with `stream`
 * options answers through the error API; without one only fopen warned before, and still does ($warn).
 */
function __mc_stream_fail(mixed $context, int $code, string $message, string $function, bool $warn = false, string $wrapper = 'plainfile'): void
{
    $hook = \__mc_stream_error_hook();
    if ($hook !== null && $context instanceof \Resource && isset($context->options['stream'])) {
        $hook($context->options['stream'], $code, $wrapper, $message, $function . '(): ' . $message);
        return;
    }
    if ($warn) { \__mc_warn($function . '(): ' . $message); }
}

/**
 * The context-aware HTTP fetch. $context is \Resource-typed (unboxed) on purpose:
 * a `?\Resource` cell would deref the boxed handle when read. A non-context
 * resource is ignored, matching php's tolerance.
 * @return string|false
 */
function __mc_http_get_with_context(string $path, \Resource $context)
{
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return \__mc_http_get($path);
    }
    $o = \__mc_ctx_unpack($context->rbuf);
    // [0]=method [1]=header [2]=content, [3]=local_cert [4]=local_pk (server-only),
    // [5]=verify_peer [6]=verify_peer_name.
    return \__mc_http_get($path, 20, $o[0], \__mc_ctx_header_block($o[1]), $o[2], $o[5] === '1', $o[6] === '1');
}

/**
 * A stream context's server cert + private key paths (ssl.local_cert /
 * ssl.local_pk), for a TLS listener. Empty strings when absent. $context is
 * \Resource-typed on purpose (a cell would deref the boxed handle).
 * @return string[]
 */
function __mc_ctx_server_certs(\Resource $context): array
{
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return ['', ''];
    }
    $o = \__mc_ctx_unpack($context->rbuf);
    return [$o[3], $o[4]];
}

/**
 * A stream context's ssl.verify_peer / ssl.verify_peer_name flags (blob slots
 * [5][6]), for a client STARTTLS. Both default true when absent or not a context.
 * $context is \Resource-typed on purpose (a cell would deref the boxed handle).
 * @return bool[]
 */
function __mc_ctx_verify_flags(\Resource $context): array
{
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return [true, true];
    }
    $o = \__mc_ctx_unpack($context->rbuf);
    return [$o[5] === '1', $o[6] === '1'];
}

/**
 * A stream context's socket.backlog — the listen() queue a server binds with —
 * or php's default 32 when absent or not a context.
 */
function __mc_ctx_backlog(\Resource $context): int
{
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return 32;
    }
    $b = \__mc_ctx_unpack($context->rbuf)[7];
    return $b === '' ? 32 : (int)$b;
}

/** Reassemble the 8-field context blob from its parts. */
function __mc_ctx_repack(string $method, string $header, string $content, string $cert, string $pk, string $vp, string $vn, string $backlog = ''): string
{
    return \__mc_ctx_pack($method) . \__mc_ctx_pack($header) . \__mc_ctx_pack($content)
         . \__mc_ctx_pack($cert) . \__mc_ctx_pack($pk) . $vp . $vn
         . ($backlog === '' ? '' : \__mc_ctx_pack($backlog));
}

/**
 * The options set on a context, as php's nested array. ⚠ BEST-EFFORT / lossy: the
 * context stores only the honored ssl/http subset (not arbitrary wrapper keys), and
 * with no "was set" marker it can only emit the NON-DEFAULT honored values — which
 * matches php for the common explicit sets (verify_peer=false, POST, headers, certs)
 * but omits an option a caller redundantly set to its default. Insertion order is
 * ssl-before-http (the storage order), not the caller's.
 * @return array<string,array<string,mixed>>
 */
function stream_context_get_options(\Resource $context): array
{
    /** @var array<string,array<string,mixed>> $out */
    $out = [];
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return $out;
    }
    $o = \__mc_ctx_unpack($context->rbuf);
    /** @var array<string,mixed> $ssl */
    $ssl = [];
    if ($o[5] === '0') { $ssl['verify_peer'] = false; }
    if ($o[6] === '0') { $ssl['verify_peer_name'] = false; }
    if ($o[3] !== '') { $ssl['local_cert'] = $o[3]; }
    if ($o[4] !== '' && $o[4] !== $o[3]) { $ssl['local_pk'] = $o[4]; }
    if (\count($ssl) > 0) { $out['ssl'] = $ssl; }
    /** @var array<string,mixed> $http */
    $http = [];
    if ($o[0] !== '' && $o[0] !== 'GET') { $http['method'] = $o[0]; }
    if ($o[1] !== '') { $http['header'] = $o[1]; }
    if ($o[2] !== '') { $http['content'] = $o[2]; }
    if (\count($http) > 0) { $out['http'] = $http; }
    if ($o[7] !== '') { $out['socket'] = ['backlog' => (int)$o[7]]; }
    if ($context->options !== null) {
        foreach ($context->options as $group => $values) { $out[$group] = $values; }
    }
    return $out;
}

/**
 * `stream_context_get_params($context)` — php's two-key view of a context. The
 * `notification` callback is only present once one has been set, and nothing
 * here sets one, so what comes back is the options array under its own key.
 * Lossy in exactly the way stream_context_get_options is, and for the same
 * reason: the stored blob holds the honored subset, not every key handed in.
 *
 * @return array<string,mixed>
 */
function stream_context_get_params(\Resource $context): array
{
    return ['options' => \stream_context_get_options($context)];
}
/**
 * Set one honored option on a context (or a whole ['ns'=>['k'=>v]] array), re-packing
 * the stored blob so a later STARTTLS / http fetch honors it. Non-honored keys are
 * accepted and ignored, matching php's tolerance. Returns true for a context.
 * @param string|array<string,mixed> $wrapper_or_options
 * @param mixed $value
 */
function stream_context_set_option(\Resource $context, $wrapper_or_options, ?string $option = null, $value = null): bool
{
    if ($context->kind !== \Resource::KIND_CONTEXT) {
        return false;
    }
    $o = \__mc_ctx_unpack($context->rbuf);
    $method = $o[0]; $header = $o[1]; $content = $o[2];
    $cert = $o[3]; $pk = $o[4]; $vp = $o[5]; $vn = $o[6]; $backlog = $o[7];
    if (\is_array($wrapper_or_options)) {
        // The array form: ['ssl'=>['verify_peer'=>false,...], 'http'=>[...]].
        if (isset($wrapper_or_options['ssl']) && \is_array($wrapper_or_options['ssl'])) {
            $s = $wrapper_or_options['ssl'];
            if (isset($s['verify_peer'])) { $vp = $s['verify_peer'] === false ? '0' : '1'; }
            if (isset($s['verify_peer_name'])) { $vn = $s['verify_peer_name'] === false ? '0' : '1'; }
            if (isset($s['local_cert'])) { $cert = (string)$s['local_cert']; }
            if (isset($s['local_pk'])) { $pk = (string)$s['local_pk']; }
        }
        if (isset($wrapper_or_options['http']) && \is_array($wrapper_or_options['http'])) {
            $h = $wrapper_or_options['http'];
            if (isset($h['method'])) { $method = (string)$h['method']; }
            if (isset($h['header'])) { $header = \__mc_ctx_header_raw($h['header']); }
            if (isset($h['content'])) { $content = (string)$h['content']; }
        }
        if (isset($wrapper_or_options['socket']) && \is_array($wrapper_or_options['socket'])
            && isset($wrapper_or_options['socket']['backlog'])) {
            $backlog = (string)(int)$wrapper_or_options['socket']['backlog'];
        }
    } else {
        // The (wrapper, option, value) form.
        $wrapper = (string)$wrapper_or_options;
        $opt = $option ?? '';
        if ($wrapper === 'ssl') {
            if ($opt === 'verify_peer') { $vp = $value === false ? '0' : '1'; }
            elseif ($opt === 'verify_peer_name') { $vn = $value === false ? '0' : '1'; }
            elseif ($opt === 'local_cert') { $cert = (string)$value; }
            elseif ($opt === 'local_pk') { $pk = (string)$value; }
        } elseif ($wrapper === 'http') {
            if ($opt === 'method') { $method = (string)$value; }
            elseif ($opt === 'header') { $header = \__mc_ctx_header_raw($value); }
            elseif ($opt === 'content') { $content = (string)$value; }
        } elseif ($wrapper === 'socket' && $opt === 'backlog') {
            $backlog = (string)(int)$value;
        }
    }
    $context->rbuf = \__mc_ctx_repack($method, $header, $content, $cert, $pk, $vp, $vn, $backlog);
    if (\is_array($wrapper_or_options)) {
        foreach (['stream', 'socket'] as $group) {
            if (isset($wrapper_or_options[$group]) && \is_array($wrapper_or_options[$group])) { \__mc_ctx_group($context, $group, $wrapper_or_options[$group]); }
        }
    } elseif ($wrapper_or_options === 'stream' || $wrapper_or_options === 'socket') {
        \__mc_ctx_group($context, (string)$wrapper_or_options, [$option ?? '' => $value]);
    }
    return true;
}

/**
 * php 8.3's stream_context_set_options(): the array form of stream_context_set_option.
 * @param array<string,mixed> $options
 */
function stream_context_set_options(\Resource $context, array $options): bool
{
    return \stream_context_set_option($context, $options);
}

/**
 * Open a file. Returns a file resource, or false on failure.
 * @return \Resource|false
 */
/** The raw request body `php://input` reads; `$set` publishes a new one. */
function __mc_input(?string $set = null): string
{
    static $body = '';
    if ($set !== null) { $body = $set; }
    return $body;
}

function fopen(string $filename, string $mode, bool $use_include_path = false, mixed $context = null)
{
    $scheme = \__mc_scheme_of($filename);
    if ($scheme === 'php') {
        // php://memory and php://temp are both an in-memory read-write file here
        // (php://temp spills to disk past 2 MB; we keep it in memory — behaviour is
        // identical up to that size).
        $lower = \strtolower($filename);
        if ($lower === 'php://memory' || \strpos($lower, 'php://temp') === 0) {
            return new \Resource(\Resource::KIND_MEMFILE, 'stream', 0);
        }
        // A RUNTIME-computed std stream name answers what the literal folds to
        // (LowerPrelude::stdStreamResource): the cached STDIN/STDOUT/STDERR. It
        // returned false, and a docblock-typed `@var resource` slot then held a
        // bool — VarDumper's `static::$defaultOutput = 'php://stdout'` crashed
        // every CliDumper. The stdlib could not name the std streams while the
        // compiler had a Zend seed; it has none.
        if ($lower === 'php://stdout') { return \STDOUT; }
        if ($lower === 'php://stderr') { return \STDERR; }
        if ($lower === 'php://stdin') { return \STDIN; }
        // php://input: the live request's raw body, published by the SAPI layer
        // (`Manticore\Sapi\requestBegin`); empty outside a request.
        if ($lower === 'php://input') {
            $res = new \Resource(\Resource::KIND_MEMFILE, 'stream', 0);
            \fwrite($res, \__mc_input());
            \rewind($res);
            return $res;
        }
        // php://output: the path a RUNTIME-computed name takes — LowerPrelude
        // folds only a literal, so `$n = 'php://output'; fopen($n, 'w')` would
        // otherwise fall through to the `return false` below.
        if ($lower === 'php://output') {
            return \__mc_output_res();
        }
        \__mc_stream_fail($context, 21, 'Failed to open stream: operation failed', 'fopen', false, 'PHP');
        return false;
    }
    if ($scheme === 'http' || $scheme === 'https') {
        // php's http(s):// fopen streams the response body. We fetch it whole on
        // open into a KIND_MEMORY stream — correct fread/fgets/feof semantics, and
        // the chunked/Content-Length decoding is the client's, not re-done here.
        // (True incremental streaming would need on-the-fly dechunking in fread.)
        $body = \__mc_http_get($filename);
        if ($body === false) {
            return false;
        }
        $r = new \Resource(\Resource::KIND_MEMORY, 'stream', 0);
        // (string) forces the unbox: __mc_http_get returns string|false (a CELL),
        // and storing the boxed value straight into the string field $rbuf would
        // leave later strpos/substr derefing a NaN-boxed value. Same erasure class
        // as the Ф4 field-write trap, on the store side.
        $r->rbuf = (string)$body;
        $r->eof = true;   // the buffer is all there is — see KIND_MEMORY
        return $r;
    }
    if ($scheme !== 'file') {
        return false;   // no wrapper for it (yet) — php: "Unable to find the wrapper"
    }
    $path = \__mc_file_path($filename);
    $kind = $mode === '' ? '' : $mode[0];
    $plus = \strpos($mode, '+') !== false;
    if ($kind === 'x') {
        // C11's exclusive mode: fails when the file exists, as php's x does.
        $fpAddr = \__mc_fopen_raw($path, $plus ? 'w+x' : 'wx');
    } elseif ($kind === 'c') {
        // ponytail: `c` also opens readable (r+), a write-only descriptor needs open(2) + fdopen.
        $fpAddr = \__mc_fopen_raw($path, 'r+');
        if ($fpAddr === 0) { $fpAddr = \__mc_fopen_raw($path, 'w+x'); }
        // Lost the race to another creator: it exists now.
        if ($fpAddr === 0) { $fpAddr = \__mc_fopen_raw($path, 'r+'); }
    } else {
        $fpAddr = \__mc_fopen_raw($path, $mode);
    }
    if ($fpAddr === 0) {
        \__mc_stream_fail($context, 21, 'Failed to open stream: ' . \__mc_fopen_reason($path, $kind), 'fopen', true);
        return false;
    }
    return \__mc_pooled_res(\Resource::KIND_FILE, $fpAddr);
}

/**
 * Why a local fopen failed, in strerror's words.
 * ponytail: read off the file system, not errno (no errno binding works on both libcs and
 * across the offload thread); a race or EACCES on an existing file reads as "Permission denied".
 */
function __mc_fopen_reason(string $path, string $kind): string
{
    if (\file_exists($path)) { return $kind === 'x' ? 'File exists' : 'Permission denied'; }
    return \is_dir(\dirname($path)) && $kind !== 'r' ? 'Permission denied' : 'No such file or directory';
}

/**
 * The installed error handler, set by set_error_handler (prelude/errors.php): the stdlib cannot
 * see the prelude's handler stack, so the prelude hands it a callback.
 */
function __mc_warning_hook(mixed $callback = null, int $op = 0): mixed
{
    static $hook = null;
    if ($op === 1) { $hook = $callback; }
    return $hook;
}

/**
 * Report an E_WARNING the way php's internal functions do: to the installed error handler, which
 * may throw it (Symfony's cache retries a temp name on fopen's "File exists" so). With no handler
 * it stays silent, as before.
 * ponytail: only fopen reports so far; other functions still fail without a word.
 */
function __mc_warn(string $message): void
{
    $hook = \__mc_warning_hook();
    if ($hook !== null) { $hook(2, $message); }
}

/** libc fopen, off the fiber's thread when offload is on; 0 on failure. */
function __mc_fopen_raw(string $path, string $mode): int
{
    if (\__mc_offload_active()) {
        \__mc_offload_cancel_point();
        return \__mc_offload_path2(__MC_OFF_FOPEN, $path, $mode);
    }
    $fp = \Runtime\Libc\fopen($path, $mode);
    return $fp === null ? 0 : \ptr_to_int($fp);
}

/**
 * Close an open file resource. Returns true on success. Idempotent per
 * php.net: closing twice is false the second time, not a double fclose.
 */
function fclose(\Resource $stream): bool
{
    // Netpoller: drop the reactor registration before the fd is closed, so the loop
    // stops watching a dead fd. Safe outside a fiber (just unhooks the watcher).
    $oc = \Runtime\AsyncHook::closer();
    if ($oc !== null && \__mc_stream_is_net($stream)) {
        $oc($stream);
    }
    // TLS teardown lives here, not in Resource::close(): the prelude must not
    // reference OpenSSL (see \Resource::KIND_TLS). Send close_notify and free the
    // SSL engine BEFORE close() drops the fd; guard on $ssl so a double fclose is
    // a no-op. SSL_free does not close the fd — Resource::close() still does.
    if ($stream->kind === \Resource::KIND_TLS && $stream->ssl !== 0 && !$stream->closed) {
        \Runtime\Openssl\shutdown($stream->ssl);
        \Runtime\Openssl\sslFree($stream->ssl);
        $stream->ssl = 0;
    }
    // A KIND_SOCKET with $ssl set is a TLS LISTENER: $ssl is the shared server
    // SSL_CTX (not a connection), so free the ctx, not an SSL.
    if ($stream->kind === \Resource::KIND_SOCKET && $stream->ssl !== 0 && !$stream->closed) {
        \Runtime\Openssl\ctxFree($stream->ssl);
        $stream->ssl = 0;
    }
    if ($stream->kind === \Resource::KIND_FILE && \__mc_res_pooled($stream)) {
        return \__mc_res_offload_close($stream, __MC_OFF_FCLOSE);
    }
    return $stream->close();
}

/**
 * Write $data to $stream, at most $length bytes when given. Returns the
 * number of bytes written.
 *
 * Two forms:
 *   fwrite($s, $str)           — single string (php.net)
 *   fwrite($s, [$hdr, $body])  — VECTORED, sent to a plain socket with one
 *                                 `writev(2)` syscall (no userspace concat, no
 *                                 split into N sends). A non-socket sink or a
 *                                 TLS stream degrades to concat/loop; the
 *                                 return value is identical to the concat path.
 *
 * @param \Resource $stream
 * @param string|string[] $data
 */
function fwrite(\Resource $stream, string|array $data, ?int $length = null): int
{
    // Per-operation, same reasoning as fread()'s reset: timed_out is one shared
    // flag for both directions, and php resets it before every stream op, read
    // or write, not just once. Covers __mc_stream_sendv too (the vectored-socket
    // path) — that helper has no reset of its own, but its one caller is the
    // array branch right below, which is already past this line.
    $stream->timedOut = false;
    if (\is_array($data)) {
        // Vectored path is worthwhile only on a plain socket (writev(2)) and
        // only when the request is "send it all", i.e. no $length cap; a $length
        // that cuts a chunk mid-buffer is rare, so we handle it via a one-shot
        // concat+recurse rather than a per-entry ceiling in sendv.
        if ($stream->kind === \Resource::KIND_SOCKET && $length === null) {
            /** @var string[] $chunks */
            $chunks = [];
            foreach ($data as $c) { $chunks[] = (string)$c; }
            return \__mc_stream_sendv($stream, $chunks);
        }
        $joined = '';
        foreach ($data as $c) { $joined = $joined . (string)$c; }
        return fwrite($stream, $joined, $length);
    }
    $len = \strlen($data);
    if ($length !== null && $length >= 0 && $length < $len) {
        $len = $length;
    }
    if ($stream->kind === \Resource::KIND_OUTPUT) {
        // php://output goes through the OUTPUT LAYER, so an open ob_start()
        // captures it. Tested BEFORE __mc_stream_is_net() below, which must
        // never see this kind. Note fwrite(STDOUT, …) deliberately does NOT
        // come here: php writes that straight to fd 1 and does not capture it,
        // and ordering is already right because `echo` shares stdout's stdio
        // buffer with it.
        // (int)$len, and an `if` rather than a ternary: $len derives from the
        // `?int $length` param, so it types as a CELL — the same trap the
        // KIND_MEMFILE branch below documents. Handing a cell to a `ptr` builtin
        // inttoptr's the tagged word and the funnel dereferences garbage.
        // Through substr(), not $data directly, and over (int)$len: $data is
        // declared `string|array`, so inside the body it is a CELL rather than a
        // string, and $len derives from the `?int $length` param, so it is one
        // too. Handing either to a `ptr` builtin inttoptr's the tagged word and
        // the funnel dereferences it. substr() answers a real string — the same
        // shape the KIND_MEMFILE branch below relies on for the same reason.
        $wl = (int)$len;
        \__mir_out_write_str(\substr($data, 0, $wl));
        return $wl;
    }
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        // php://memory: overwrite $len bytes at the cursor, extending past the end;
        // the tail after the written span is preserved.
        // (int)$len: $len derives from the ?int $length param, so it types as a
        // cell; bare arithmetic (rpos = pos+len) would box the result and store
        // garbage into the int field. The socket/file paths never hit this because
        // they only pass $len across a coercing call boundary.
        $wl = (int)$len;
        $pos = $stream->rpos;
        $blen = \strlen($stream->rbuf);
        if ($pos === $blen) {
            // Appending at the end (the common write loop): extend in place
            // instead of rebuilding the whole buffer per write.
            $stream->rbuf .= \substr($data, 0, $wl);
            $stream->rpos = $pos + $wl;
            return $wl;
        }
        $before = $pos > 0 ? \substr($stream->rbuf, 0, $pos) : '';
        $after = ($pos + $wl < $blen) ? \substr($stream->rbuf, $pos + $wl, $blen - ($pos + $wl)) : '';
        $newBuf = $before . \substr($data, 0, $wl) . $after;
        $stream->rpos = $pos + $wl;
        $stream->rbuf = $newBuf;
        return $wl;
    }
    if ($stream->kind === \Resource::KIND_MEMORY) {
        // php's http(s):// stream accepts a write and reports the byte count even
        // though the body is not resent — the data is discarded here.
        return $len;
    }
    if (\__mc_stream_is_net($stream)) {
        // Netpoller: in a scheduler+fiber, write ALL of $data, suspending on the
        // reactor whenever send() reports back-pressure — blocking-looking, but the
        // process never blocks. A writability wake is a HINT: the retry may report
        // back-pressure again (another writer drained the window first), so a
        // would-block parks again instead of ending the write short. Only a real
        // error, or the stream's WRITE DEADLINE, stops us — see
        // {@see __mc_stream_send_retry} for the per-chunk retry (direction-correct
        // for TLS, not "retry once on writable").
        //
        // The deadline is PER PARK, exactly as on the read side (each fill gets a
        // whole rtimeoutMs). A peer draining slowly but steadily is alive and php
        // keeps writing to it; an absolute per-call budget would fail a big fwrite
        // over a slow link where php succeeds.
        if (\Runtime\AsyncHook::active()) {
            $total = 0;
            while ($total < $len) {
                $chunk = $total === 0 ? $data : \substr($data, $total);
                $n = \__mc_stream_send_retry($stream, $chunk, $len - $total);
                if ($n <= 0) { break; }
                $total = $total + $n;
            }
            return $total;
        }
        // A socket's addr is an fd, so int_to_ptr() would hand fwrite a small
        // integer as a FILE*. send(2) — or SSL_write for TLS — instead, and a
        // short write is a real outcome here, not an error, so report what went out.
        $n = \__mc_transport_send($stream, $data, $len);
        return $n < 0 ? 0 : $n;
    }
    if (\__mc_res_pooled($stream)) {
        \__mc_res_busy($stream);
        $n = \__mc_offload_fwrite(\substr($data, 0, (int)$len), (int)$len, $stream->addr);
        \__mc_res_done($stream);
        return $n;
    }
    return \Runtime\Libc\fwrite($data, 1, $len, \int_to_ptr($stream->addr));
}

/**
 * Alias of fwrite() — accepts a string OR a `string[]` for the writev path.
 * @param \Resource $stream
 * @param string|string[] $data
 */
function fputs(\Resource $stream, string|array $data, ?int $length = null): int
{
    return fwrite($stream, $data, $length);
}

/**
 * Read up to $length bytes from $stream. Returns the bytes read as a string.
 * @param \Resource $stream
 */
function fread(\Resource $stream, int $length): string
{
    if ($length <= 0) {
        return "";
    }
    // php's timed_out is PER OPERATION (php_stream_read resets it before every
    // read), not sticky across calls. Leaving a prior true here meant one real
    // timeout (a WS ping) poisoned every LATER read on the stream: a genuine
    // EOF right after also reports '' and stream_get_meta_data()['timed_out']
    // stayed true from the earlier call, so Connection::fill() (websocket.php)
    // read a closed peer as "still just a ping timeout" and pinged into a dead
    // socket instead of ending the connection.
    $stream->timedOut = false;
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        // Read from the seek cursor WITHOUT compacting — a seek-back must still
        // find the earlier bytes.
        $avail = \strlen($stream->rbuf) - $stream->rpos;
        if ($avail <= 0) {
            return "";
        }
        $take = $length < $avail ? $length : $avail;
        $out = \substr($stream->rbuf, $stream->rpos, $take);
        $stream->rpos = $stream->rpos + $take;
        return $out;
    }
    $buf = \Runtime\Libc\calloc($length + 1, 1);
    if ($buf === null) {
        return "";
    }
    if (\__mc_stream_is_buffered($stream)) {
        // MUST go through the buffer, not straight to recv(): fgets() reads ahead
        // by design, so bytes it already pulled would be invisible to a direct
        // recv() and the stream would silently skip them.
        \Runtime\Libc\free($buf);
        return \__mc_stream_read($stream, $length);
    }
    if (\__mc_res_pooled($stream)) {
        $n = \__mc_res_offload($stream, __MC_OFF_FREAD, \ptr_to_int($buf), $length, $stream->addr);
        if ($n < 0) {
            $n = 0;
        }
    } else {
        $n = \__mc_file_read_yielding($buf, $length, \int_to_ptr($stream->addr), false);
    }
    // str_from_buffer, NOT substr: raw \Ffi\Ptr, exactly $n bytes (binary-safe).
    $s = \str_from_buffer($buf, $n);
    \Runtime\Libc\free($buf);
    return $s;
}

/**
 * Read a line from $stream (up to $length-1 bytes, including the newline).
 * Returns the line, or false at EOF.
 * @param \Resource $stream
 * @return string|false
 */
function fgets(\Resource $stream, ?int $length = null)
{
    // Per-operation, same as fread() above — see that reset for why a sticky
    // timed_out from an earlier call is wrong.
    $stream->timedOut = false;
    $cap = ($length !== null && $length > 1) ? $length : 8192;
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        // A line from the cursor, terminator included, capped at $cap-1 like php.
        $blen = \strlen($stream->rbuf);
        if ($stream->rpos >= $blen) {
            return false;
        }
        $at = \strpos($stream->rbuf, "\n", $stream->rpos);
        $end = $at === false ? $blen : $at + 1;
        if ($length !== null && $length > 1 && $end - $stream->rpos > $cap - 1) {
            $end = $stream->rpos + ($cap - 1);
        }
        $out = \substr($stream->rbuf, $stream->rpos, $end - $stream->rpos);
        $stream->rpos = $end;
        return $out;
    }
    $buf = \Runtime\Libc\calloc($cap + 1, 1);
    if ($buf === null) {
        return false;
    }
    if (\__mc_stream_is_buffered($stream)) {
        \Runtime\Libc\free($buf);
        return \__mc_socket_gets($stream, $cap);
    }
    $r = \Runtime\Libc\fgets($buf, $cap, \int_to_ptr($stream->addr));
    if ($r === null) {
        \Runtime\Libc\free($buf);
        return false;
    }
    // cstr_to_str, NOT substr: $buf is a raw \Ffi\Ptr (no header) holding a
    // NUL-terminated line — substr would read a bogus header once substr goes
    // binary-safe. cstr_to_str is the libc-strlen boundary for FFI char*.
    $s = \cstr_to_str($buf);
    \Runtime\Libc\free($buf);
    return $s;
}

/**
 * Whether the file pointer is at end-of-file.
 * @param \Resource $stream
 */
function feof(\Resource $stream): bool
{
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        return $stream->rpos >= \strlen($stream->rbuf);
    }
    if (\__mc_stream_is_buffered($stream)) {
        // Buffered bytes mean NOT eof even after the peer closed: php reports eof
        // only once a read actually finds nothing left.
        return $stream->eof && \__mc_buf_len($stream) === 0;
    }
    return \Runtime\Libc\feof(\int_to_ptr($stream->addr)) !== 0;
}

/**
 * Seek on a file resource. $whence is SEEK_SET (0) / SEEK_CUR (1) / SEEK_END
 * (2). Returns 0 on success, -1 on failure.
 * @param \Resource $stream
 */
function fseek(\Resource $stream, int $offset, int $whence = 0): int
{
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        $blen = \strlen($stream->rbuf);
        if ($whence === 1) { $new = $stream->rpos + $offset; }   // SEEK_CUR
        elseif ($whence === 2) { $new = $blen + $offset; }       // SEEK_END
        else { $new = $offset; }                                  // SEEK_SET
        if ($new < 0) {
            return -1;
        }
        if ($new > $blen) { $new = $blen; }   // no sparse writes here
        $stream->rpos = $new;
        return 0;
    }
    if (\__mc_stream_is_buffered($stream)) {
        return -1;   // php: a socket/http stream is not seekable
    }
    return \Runtime\Libc\fseek(\int_to_ptr($stream->addr), $offset, $whence);
}

/**
 * Current position of the file pointer, or false on failure.
 * @param \Resource $stream
 * @return int|false
 */
function ftell(\Resource $stream)
{
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        return $stream->rpos;
    }
    if (\__mc_stream_is_buffered($stream)) {
        // KNOWN DIVERGENCE, measured against php 8.5.8: php DOES report a
        // position on a socket stream (it counts the bytes that passed through
        // its own buffer) — `ftell()` there returns an int, not false. Matching
        // it means carrying a byte counter on the Resource and bumping it in
        // every read/write path; that lands with the Ф3 read buffer, which needs
        // the same bookkeeping. Until then this reports "no position" rather
        // than inventing a number that would drift from php's.
        return false;
    }
    $p = \Runtime\Libc\ftell(\int_to_ptr($stream->addr));
    if ($p < 0) {
        return false;
    }
    return $p;
}

/**
 * Rewind a file resource to the start. Returns true on success.
 * @param \Resource $stream
 */
function rewind(\Resource $stream): bool
{
    if ($stream->kind === \Resource::KIND_MEMFILE) {
        $stream->rpos = 0;
        return true;
    }
    if (\__mc_stream_is_buffered($stream)) {
        return false;
    }
    return \Runtime\Libc\fseek(\int_to_ptr($stream->addr), 0, 0) === 0;
}

/**
 * Flush buffered output to a file resource. Returns true on success.
 * @param \Resource $stream
 */
function fflush(\Resource $stream): bool
{
    if (\__mc_stream_is_buffered($stream)) {
        return true;   // send(2)/memory is unbuffered — nothing to flush
    }
    if (\__mc_res_pooled($stream)) {
        return \__mc_res_offload($stream, __MC_OFF_FFLUSH, $stream->addr) === 0;
    }
    return \Runtime\Libc\fflush(\int_to_ptr($stream->addr)) === 0;
}

/**
 * Whether a path exists (file or directory). access(path, F_OK=0).
 */
function file_exists(string $path): bool
{
    __mc_no_nul($path, 'file_exists', '#1 ($filename)');
    return \Runtime\Libc\access($path, 0) === 0;
}

/**
 * Whether a path is readable. access(path, R_OK=4).
 */
function is_readable(string $path): bool
{
    __mc_no_nul($path, 'is_readable', '#1 ($filename)');
    return \Runtime\Libc\access($path, 4) === 0;
}

/**
 * Delete a file. Returns true on success.
 */
function unlink(string $filename, mixed $context = null): bool
{
    \__mc_realpath_cache(2);
    $path = $filename;
    if (\__mc_offload_active()) {
        \__mc_offload_cancel_point();
        $ok = \__mc_offload_path(__MC_OFF_UNLINK, $path) === 0;
    } else {
        $ok = \Runtime\Libc\sys_unlink($path) === 0;
    }
    if (!$ok) { \__mc_stream_fail_errno($context, 24, 'unlink'); }
    return $ok;
}

/**
 * Current working directory, or false on failure.
 */
/**
 * The working directory, from the cache {@see __mc_cwd} keeps: only chdir() moves it,
 * and it resets the cache. libc's getcwd(3) opens directories on macOS — the HTTP
 * server asked it once per request for SCRIPT_FILENAME, 7% of a Laravel `/api/ping`.
 */
function getcwd(): string|false
{
    $c = \__mc_cwd();
    return $c === '' ? \__mc_getcwd_raw() : $c;
}

/** libc getcwd(3), uncached. */
function __mc_getcwd_raw(): string|false
{
    $buf = \Runtime\Libc\calloc(4097, 1);
    if ($buf === null) {
        return false;
    }
    $r = \Runtime\Libc\sys_getcwd($buf, 4096);
    if ($r === null) {
        \Runtime\Libc\free($buf);
        return false;
    }
    // cstr_to_str, NOT substr: raw \Ffi\Ptr, NUL-terminated cwd (see fgets).
    $s = \cstr_to_str($buf);
    \Runtime\Libc\free($buf);
    return $s;
}


// ── stream defaults / include-path resolution ──────────────────────────

/** The default stream context (stream_context_get_default / _set_default). */
function __mc_default_context(): \Resource
{
    static $d = null;
    if ($d === null) { $d = \stream_context_create(); }
    return $d;
}

/** @param array<string,mixed>|null $options */
function stream_context_get_default(?array $options = null): \Resource
{
    $d = \__mc_default_context();
    if ($options !== null) { \stream_context_set_option($d, $options); }
    return $d;
}

/** @param array<string,mixed> $options */
function stream_context_set_default(array $options): \Resource
{
    $d = \__mc_default_context();
    \stream_context_set_option($d, $options);
    return $d;
}

/** Only the 'options' key is honoured; a 'notification' callback is ignored. @param array<string,mixed> $params */
function stream_context_set_params(\Resource $context, array $params): bool
{
    if (isset($params['options']) && \is_array($params['options'])) {
        \stream_context_set_option($context, $params['options']);
    }
    return true;
}

/** No stream filters are implemented yet, so the honest list is empty. @return string[] */
function stream_get_filters(): array
{
    return [];
}

function stream_resolve_include_path(string $filename): string|false
{
    $abs = \strlen($filename) > 0 && $filename[0] === '/';
    $rel = \substr($filename, 0, 2) === './' || \substr($filename, 0, 3) === '../';
    if ($abs || $rel) {
        return \file_exists($filename) ? \realpath($filename) : false;
    }
    $inc = \get_include_path();
    foreach (\explode(':', $inc === false ? '' : $inc) as $dir) {
        if ($dir === '') { continue; }
        $p = $dir . '/' . $filename;
        if (\file_exists($p)) { return \realpath($p); }
    }
    return false;
}
