<?php

namespace Manticore;

use Compile\MemoryAbi;
use Ffi\CType;
use Ffi\Library;
use Ffi\Symbol;
use Parser\Parser;

// ── libc bindings used by the driver ─────────────────────────────────
//
// These duplicate symbols `Runtime\Libc` also binds — the driver needs them
// before the stdlib exists — so their C signatures must match it EXACTLY. The
// emitter rejects a module where two bindings of one symbol disagree: the
// declare is keyed by symbol, so otherwise whichever wrapper is emitted first
// silently decides what every call site is typed against.

#[Library('c'), Symbol('puts'), CType('int')]
function puts(string $s): int
{
}

#[Library('c'), Symbol('fflush'), CType('int')]
function fflush(\Ffi\Ptr $stream): int
{
}

#[Library('c'), Symbol('write')]
function write(
    #[CType('int')] int $fd,
    string $buf,
    #[CType('size_t')] int $n
): int {
    return 0;
}

// NBE_MEM_TRACE (Compile\Native\MemTrace): malloc's live bytes. Darwin only; `$zone` 0 = every zone.
#[Library('c'), Symbol('malloc_zone_statistics'), \Ffi\Weak]
function malloc_zone_statistics(#[CType('size_t')] int $zone, \Ffi\Ptr $stats): void
{
}

#[Library('c'), Symbol('isatty'), CType('int')]
function sys_isatty(#[CType('int')] int $fd): int
{
    return 0;
}

#[Library('c'), Symbol('read')]
function read(
    #[CType('int')] int $fd,
    \Ffi\Ptr $buf,
    #[CType('size_t')] int $n
): int {
    return 0;
}

#[Library('c'), Symbol('malloc')]
function malloc(int $size): \Ffi\Ptr
{
}

#[Library('c'), Symbol('calloc')]
function calloc(int $count, int $size): \Ffi\Ptr
{
}

#[Library('c'), Symbol('free')]
function free(\Ffi\Ptr $ptr): void
{
}

#[Library('c'), Symbol('uname'), CType('int')]
function uname(\Ffi\Ptr $buf): int
{
    return 0;
}

#[Library('c'), Symbol('manticore_cli_argc')]
function argc(): int
{
    return $GLOBALS['argc'] ?? 0;
}

// Raw OS char* — converted to a headered string via cstr_to_str at the edge.
#[Library('c'), Symbol('manticore_cli_argv')]
function argv(int $i): \Ffi\Ptr
{
}

#[Library('c'), Symbol('system'), CType('int')]
function system(string $cmd): int
{
    return 0;
}

// A staged-IR temp is removed and renamed through libc, never `system('rm …')`:
// fork+exec per file cost ~57 s of a php-cs-fixer build (5810 hoisted bodies).
#[Library('c'), Symbol('unlink'), CType('int')]
function sys_unlink(string $path): int
{
    return 0;
}

#[Library('c'), Symbol('rename'), CType('int')]
function sys_rename(string $from, string $to): int
{
    return 0;
}

// Forked workers of the staged exception lowering ({@see \Compile\Mir\EhLowerIr::runFile}).
#[Library('c'), Symbol('fork'), CType('int')]
function sys_fork(): int
{
    return -1;
}

#[Library('c'), Symbol('waitpid'), CType('int')]
function sys_waitpid(#[CType('int')] int $pid, \Ffi\Ptr $status, #[CType('int')] int $options): int
{
    return -1;
}

// Leaves a forked worker without atexit handlers or a flush of the parent's stdio buffers.
#[Library('c'), Symbol('_exit')]
function sys_exit_raw(#[CType('int')] int $status): void
{
}

// Poll interval of the progress-aware split assembly ({@see clang_run_counted}).
#[Library('c'), Symbol('usleep'), CType('int')]
function sys_usleep(#[CType('unsigned int')] int $usec): int
{
    return 0;
}

#[Library('c'), Symbol('fopen')]
function fopen(string $path, string $mode): \Ffi\Ptr
{
}

#[Library('c'), Symbol('fwrite')]
function fwrite(
    string $buf,
    #[CType('size_t')] int $size,
    #[CType('size_t')] int $count,
    \Ffi\Ptr $stream
): int {
    return 0;
}

#[Library('c'), Symbol('fwrite')]
function fwrite_buf(
    \Ffi\Ptr $buf,
    #[CType('size_t')] int $size,
    #[CType('size_t')] int $count,
    \Ffi\Ptr $stream
): int {
    return 0;
}

#[Library('c'), Symbol('fread')]
function fread(
    \Ffi\Ptr $buf,
    #[CType('size_t')] int $size,
    #[CType('size_t')] int $count,
    \Ffi\Ptr $stream
): int {
    return 0;
}

#[Library('c'), Symbol('fgets')]
function fgets(
    \Ffi\Ptr $buf,
    #[CType('int')] int $size,
    \Ffi\Ptr $stream
): \Ffi\Ptr {
}

#[Library('c'), Symbol('fseek'), CType('int')]
function fseek(
    \Ffi\Ptr $stream,
    #[CType('long')] int $offset,
    #[CType('int')] int $whence
): int {
    return 0;
}

#[Library('c'), Symbol('ftell')]
function ftell(\Ffi\Ptr $stream): int
{
    return 0;
}

#[Library('c'), Symbol('fclose'), CType('int')]
function fclose(\Ffi\Ptr $stream): int
{
    return 0;
}

#[Library('c'), Symbol('getpid'), CType('int')]
function getpid(): int
{
    return 0;
}

#[Library('c'), Symbol('access'), CType('int')]
function access(string $path, #[CType('int')] int $mode): int
{
    return -1;
}

#[Library('c'), Symbol('opendir')]
function opendir(string $path): \Ffi\Ptr
{
}

#[Library('c'), Symbol('closedir'), CType('int')]
function closedir(\Ffi\Ptr $dir): int
{
    return 0;
}

/**
 * Tiny self-host shim. Under Zend the real `file_exists` shadows
 * this in user code; here it lowers to `access(path, F_OK=0)`.
 */
function file_exists(string $path): bool
{
    return access($path, 0) === 0;
}

/**
 * Cheap "is this path a directory?" probe via `opendir`. Returns
 * true when the system call succeeds (and immediately closes the
 * dir handle). False for regular files and non-existent paths.
 *
 * Used by `resolve_sources` to detect `bin/manticore compile src/`
 * style invocations where the argv path is a directory we should
 * recurse into for `*.php` files rather than feed straight to
 * `read_file`.
 */
function is_directory(string $path): bool
{
    // We deliberately do NOT capture opendir's result into a local
    // — self-host pre-scan defaults the `$dir = opendir(...)` slot
    // to i64 because Ffi-Ptr return-type inference only handles
    // the canonical `fopen` shape today. We just need a yes/no
    // answer; leaking the directory handle is acceptable for the
    // CLI lifetime (process exits before the OS cares).
    return opendir($path) !== null;
}


/**
 * Write to stderr — bypasses any stdout buffering so the line lands
 * before any subsequent crash. Under our compiled binary this is the
 * libc `write` FFI binding above. Under Zend the call is a no-op
 * (the FFI binding has an empty body); use `fwrite(STDERR, ...)`
 * directly when you need traces while running the compiler itself
 * under Zend.
 */
function dprint(string $s): void
{
    \Compile\Progress::clear();
    // error_log, NOT the libc `write` binding: the binding's body is EMPTY, so
    // every diagnostic vanished whenever the compiler ran under Zend (the old
    // cold seed, tools/compile_user_mir.php) and a real "compile failed: <reason>"
    // surfaced as a bare "compile error (MIR)". error_log is a codegen builtin
    // natively AND a php function under Zend — the message survives both.
    \error_log($s);
}

// ── Driver entry point ────────────────────────────────────────────────

/**
 * Smoke driver: parse a hard-coded PHP snippet, run the compiler,
 * print the generated LLVM IR via puts(). Proves the merged-compile
 * pipeline actually executes the Parser + Compiler classes once
 * linked into the native binary.
 *
 * Next iterations replace the snippet with argv-driven file reading.
 */
/**
 * Read the whole source from stdin into a fresh buffer.
 * Single libc `read(0, ...)` into a 1 MiB block — big enough for the
 * snippets the bootstrap currently digests; we'll grow this later.
 */
function read_stdin_source(): string
{
    $cap = 1048576; // 1 MiB
    $buf = calloc($cap + 1, 1);
    $n = read(0, $buf, $cap);
    if ($n < 0) {
        $n = 0;
    }
    // Copy the raw libc buffer into a real (rc-headered) MIR string (see
    // read_file) — the calloc block has no header and must not be released.
    return \str_from_buffer($buf, $n);
}

/**
 * Pull the process argv into a real PHP array so the CLI router can
 * iterate it without re-querying libc on every access. Stops at the
 * first NULL argv entry as a defensive bound.
 *
 * @return string[]
 */
function collect_argv(): array
{
    $n = argc();
    $out = [];
    $i = 0;
    while ($i < $n) {
        // argv($i) is a raw libc C string (no rc header). Copy it into a
        // real MIR string before it enters the vec — appending the raw
        // pointer would rc-retain a headerless buffer and corrupt the
        // adjacent argv strings on the stack.
        $raw = argv($i);
        $out[] = \cstr_to_str($raw);
        $i = $i + 1;
    }
    return $out;
}

/** `read_file` then delete it: for scratch files that capture a command's output. */
function read_file_once(string $path): ?string
{
    $c = read_file($path);
    sys_unlink($path);
    return $c;
}

/**
 * Read a file from disk into a fresh calloc'd buffer (zero-init tail
 * acts as implicit NUL terminator). Returns the buffer or null when
 * the file can't be opened.
 */
function read_file(string $path): ?string
{
    if (\class_exists('FFI')) {
        $raw = \file_get_contents($path);
        return $raw === false ? null : $raw;
    }
    $fp = fopen($path, "rb");
    if ($fp === null) {
        dprint("read_file: fopen failed: " . $path);
        return null;
    }
    // SEEK_END = 2 / SEEK_SET = 0 across both Linux and macOS libcs.
    fseek($fp, 0, 2);
    $size = ftell($fp);
    fseek($fp, 0, 0);
    if ($size < 0) {
        dprint("read_file: ftell returned <0 for " . $path);
        fclose($fp);
        return null;
    }
    $buf = calloc($size + 1, 1);
    if ($buf === null) {
        dprint("read_file: calloc returned null (size=" . (string)$size . ")");
        fclose($fp);
        return null;
    }
    $n = fread($buf, 1, $size, $fp);
    if ($n !== $size) {
        dprint("read_file: fread short read (got " . (string)$n . " expected " . (string)$size . ")");
    }
    fclose($fp);
    // Copy the raw libc buffer into a real (rc-headered) MIR string —
    // `$buf` is a calloc block with no string header and must never be
    // rc-released; str_from_buffer returns an owned, releasable string. (calloc
    // is an FFI call so $buf itself is left non-rc by InsertMemoryOps.)
    return \str_from_buffer($buf, $size);
}

/**
 * Discover bundled stdlib sources (`Runtime/Stdlib/*.php`) relative to
 * argv[0]. Tries a couple of conventional layouts:
 *   - <argv0_dir>/../src/Runtime/Stdlib/   (dev tree: bin/manticore)
 *   - <argv0_dir>/Runtime/Stdlib/          (installed flat)
 *   - MANTICORE_STDLIB env var override
 *
 * Returns the concatenated source of every `*.php` discovered, or
 * an empty string when nothing was found. Prepended to user code
 * so `array_slice` / `str_contains` / friends resolve at link time
 * without having to bundle source into the binary.
 */
/**
 * Discover bundled stdlib sources (`Runtime/Stdlib/*.php`) relative to
 * argv[0]. Returns one source string per file. Each file is parsed
 * separately by the caller so multiple `<?php` headers don't trip
 * the parser.
 *
 * NOTE: not auto-prepended in compile_sources today — the
 * self-host parse/inference path hits unresolved subclass-dispatch
 * crashes when fed the stdlib source as a guest program. Left in
 * place as a hook for the follow-up that fixes those.
 *
 * Search order:
 *   - MANTICORE_STDLIB env var override (single dir)
 *   - <argv0_dir>/../src/Runtime/Stdlib/   (dev tree: bin/manticore)
 *   - <argv0_dir>/Runtime/Stdlib/          (installed flat)
 *
 * @return string[]
 */
function discover_stdlib_files(): array
{
    // Each candidate is passed DIRECTLY to read_stdlib_dir (a `string $dir`
    // param) instead of through a shared `string[]` array — a heterogeneous
    // array (getenv cell + concat strings) mis-infers its element type to i64,
    // so reading an element back yields the pointer as a number.
    $envPath = \getenv("MANTICORE_STDLIB");
    if (\is_string($envPath) && $envPath !== "") {
        $r = read_stdlib_dir($envPath);
        if (\count($r) > 0) {
            return $r;
        }
    }
    $rawSelf = argv(0);
    $self = \cstr_to_str($rawSelf);
    $slashAt = \strrpos($self, "/");
    if ($slashAt !== false && $slashAt >= 0) {
        $selfDir = \substr($self, 0, $slashAt);
        // The bundled stdlib lives under Runtime/ (Libc.php + Stdlib/*.php);
        // the #[Symbol] libc bindings in Libc.php are required by Stdlib.
        $r = read_stdlib_dir($selfDir . "/../src/Runtime");
        if (\count($r) > 0) {
            return $r;
        }
        $r = read_stdlib_dir($selfDir . "/Runtime");
        if (\count($r) > 0) {
            return $r;
        }
    }
    return [];
}

/**
 * Read every `*.php` under `$dir` into a source-string array (empty if none).
 *
 * @return string[]
 */
function read_stdlib_dir(string $dir): array
{
    /** @var string[] $out */
    $out = [];
    $listPath = "/tmp/manticore_stdlib_" . (string)getpid() . ".txt";
    system("find " . $dir . " -name '*.php' -type f 2>/dev/null | sort > " . $listPath);
    $contents = read_file_once($listPath);
    if ($contents === null) {
        return $out;
    }
    foreach (\explode("\n", $contents) as $path) {
        if (\strlen($path) === 0) {
            continue;
        }
        $src = read_file($path);
        if ($src !== null) {
            $out[] = $src;
        }
    }
    return $out;
}

/**
 * Linker flags for the host PCRE2 (dynamic link), via `pcre2-config --libs8`
 * so the -L path is right on any host (e.g. Homebrew's non-standard prefix).
 * Falls back to a bare `-lpcre2-8`; empty only if that too would be pointless.
 * Used by the preg_* stdlib wrappers; dead-strip drops it when regex is unused.
 */
function homebrew_opt_lib(string $formula): string
{
    foreach (['/opt/homebrew/opt/' . $formula . '/lib', '/usr/local/opt/' . $formula . '/lib'] as $d) {
        if (\is_dir($d)) {
            return $d;
        }
    }
    return '';
}

function pcre2_link_flags(): string
{
    $listPath = "/tmp/manticore_pcre2_" . (string)getpid() . ".txt";
    $rc = system("pcre2-config --libs8 > " . $listPath . " 2>/dev/null");
    $c = read_file_once($listPath);
    if ($rc === 0 && $c !== null) {
        $t = \trim($c);
        if ($t !== "") {
            return $t;
        }
    }
    $home = homebrew_opt_lib('pcre2');
    if ($home !== '' && \is_file($home . '/libpcre2-8.dylib')) {
        return '-L' . $home . ' -lpcre2-8';
    }
    return '-lpcre2-8';
}

/**
 * Linker flags for the host OpenSSL (libssl + libcrypto), via `pkg-config`
 * so the -L path is right on any host (Homebrew keeps openssl off the default
 * search path). Falls back to bare `-lssl -lcrypto`. Used by the TLS transport
 * under `https://`; dead-strip drops it for a program that never opens a TLS
 * stream, exactly as pcre2 is dropped when regex is unused.
 */
function openssl_link_flags(): string
{
    $listPath = "/tmp/manticore_openssl_" . (string)getpid() . ".txt";
    $rc = system("pkg-config --libs openssl > " . $listPath . " 2>/dev/null");
    $c = read_file_once($listPath);
    if ($rc === 0 && $c !== null) {
        $t = \trim($c);
        if ($t !== "") {
            return $t;
        }
    }
    foreach (['openssl@4', 'openssl@3'] as $formula) {
        $home = homebrew_opt_lib($formula);
        if ($home !== '' && \is_file($home . '/libssl.dylib') && \is_file($home . '/libcrypto.dylib')) {
            return '-L' . $home . ' -lssl -lcrypto';
        }
    }
    return '-lssl -lcrypto';
}

/**
 * Linker flags for the host iconv. Unlike pcre2 and openssl this is NOT a
 * uniform `-l`: glibc implements iconv INSIDE libc, so `-liconv` there fails to
 * resolve, while Darwin (and musl with gnu-libiconv) needs it. Host-conditional
 * by construction rather than probed, because the answer is a property of the C
 * library, not of what happens to be installed.
 */
function iconv_link_flags(): string
{
    return \Manticore\host_os() === "Darwin" ? "-liconv" : "";
}

/** `pkg-config <args>` output, trimmed, or "" when it fails. `$path` extends PKG_CONFIG_PATH. */
function pkg_config(string $args, string $path = ""): string
{
    $listPath = "/tmp/manticore_pkgconfig_" . (string)getpid() . ".txt";
    $env = $path === "" ? "" : "PKG_CONFIG_PATH=" . $path . " ";
    $rc = system($env . "pkg-config " . $args . " > " . $listPath . " 2>/dev/null");
    $c = read_file($listPath);
    system("rm -f " . $listPath);
    if ($rc !== 0 || $c === null) {
        return "";
    }
    return \trim($c);
}

/**
 * Where the host ICU lives: `[pkg-config path to use ("" = default), include dir]`.
 * Homebrew keeps icu4c keg-only (off every default path), so its pkgconfig
 * directory is tried when the default search finds nothing.
 * @return string[]
 */
function icu_location(): array
{
    static $loc = [];
    if ($loc !== []) {
        return $loc;
    }
    $path = "";
    $inc = pkg_config("--variable=includedir icu-uc");
    if ($inc === "") {
        $home = homebrew_opt_lib('icu4c');
        if ($home !== '') {
            $path = $home . "/pkgconfig";
            $inc = pkg_config("--variable=includedir icu-uc", $path);
        }
    }
    if ($inc === "" && \is_file("/usr/include/unicode/uvernum.h")) {
        $inc = "/usr/include";
    }
    $loc = [$path, $inc];
    return $loc;
}

/**
 * ICU renames every C symbol with its major version (`u_strToUpper` is really
 * `u_strToUpper_78`) unless it was built with U_DISABLE_RENAMING. Bindings are
 * written with the plain names; the FFI emitter appends this suffix for a
 * binding whose `#[Library]` is one of ICU's (see EmitLlvmCalls::emitFfiWrapper).
 * Read from the headers the program would compile against; "" when ICU renames
 * nothing or cannot be found (the link then fails loudly on the plain name).
 */
function icu_symbol_suffix(): string
{
    static $suffix = null;
    if ($suffix !== null) {
        return $suffix;
    }
    $suffix = "";
    $inc = icu_location()[1];
    if ($inc === "") {
        return $suffix;
    }
    $config = read_file($inc . "/unicode/uconfig.h");
    if ($config !== null && \preg_match('/#\s*define\s+U_DISABLE_RENAMING\s+1\b/', $config) === 1) {
        return $suffix;
    }
    $ver = read_file($inc . "/unicode/uvernum.h");
    if ($ver !== null && \preg_match('/#\s*define\s+U_ICU_VERSION_SUFFIX\s+(_\w+)/', $ver, $m) === 1) {
        $suffix = $m[1];
    }
    return $suffix;
}

/** Whether `#[Ffi\Library('<name>')]` names one of ICU's libraries. */
function is_icu_library(string $name): bool
{
    return $name === "icuuc" || $name === "icui18n" || $name === "icuio" || $name === "icudata";
}

/** Link flags for one ICU library: pkg-config (Homebrew's keg path included), else a bare -l. */
function icu_link_flags(string $name): string
{
    $module = $name === "icuuc" ? "icu-uc" : ($name === "icui18n" ? "icu-i18n" : ($name === "icuio" ? "icu-io" : ""));
    if ($module !== "") {
        $flags = pkg_config("--libs " . $module, icu_location()[0]);
        if ($flags !== "") {
            return $flags;
        }
    }
    return "-l" . $name;
}

/**
 * Resolve a set of `#[Ffi\Library]` names to `cc` link tokens.
 *
 * The two probes above stay the RESOLVERS — they exist because Homebrew keeps
 * openssl and pcre2 off the default search path, so a bare `-lssl` would not
 * link here. What changes is who asks: the flags used to be appended
 * unconditionally from a "did we link stdlib.o" branch, which made
 * `#[Ffi\Library]` decorative. Now the bindings that name a library are what
 * pulls it in.
 *
 * Anything else resolves through `pkg-config`, then `<name>-config`, then a
 * bare `-l<name>`. `$already` is a link-flag string the caller has ALREADY
 * placed on the line — the manifest's `extensions[].link` — whose `-l<name>`
 * tokens are skipped here, so an extension declaring both `"link": ["z"]` and
 * `#[Library('z')]` yields one `-lz` rather than a duplicate-library warning.
 *
 * @param string[] $libs
 */
/**
 * Linker flags for `$libs`, served from an on-disk cache of earlier probes.
 *
 * The probes (`pkg-config`, `pcre2-config`, Homebrew lookups) cost ~50 ms of
 * shell processes per compile and answer the same thing until the host changes.
 * The key covers what decides the answer (compiler binary, OS, PATH,
 * PKG_CONFIG_PATH, the library list); a host change it does not cover shows up
 * as a failed link, after which the caller forgets the entry, probes again and
 * links once more ({@see link_flags_forget}).
 *
 * @param string[] $libs
 */
function ffi_link_flags(array $libs, string $already = ""): string
{
    CompileArgs::$linkFlagsCachePath = '';
    $path = link_flags_cache_path($libs, $already);
    if ($path !== '') {
        try {
            if (\file_exists($path)) {
                $c = read_file($path);
                if ($c !== null) {
                    CompileArgs::$linkFlagsCachePath = $path;
                    return $c;
                }
            }
        } catch (\Throwable $e) {
            // a miss
        }
    }
    $out = ffi_link_flags_probe($libs, $already);
    if ($path !== '') {
        try {
            $dir = \dirname($path);
            if (!\is_dir($dir)) {
                \mkdir($dir, 0777, true);
            }
            $tmp = $path . '.tmp' . (string)getpid();
            if (\file_put_contents($tmp, $out) === \strlen($out)) {
                \rename($tmp, $path);
            }
            side_cache_prune($dir);
        } catch (\Throwable $e) {
            // not cached; the next compile probes again
        }
    }
    return $out;
}

/** @param string[] $libs */
function link_flags_cache_path(array $libs, string $already): string
{
    $exe = self_exe_id();
    if ($exe === '') {
        return '';
    }
    $pathEnv = \getenv('PATH');
    $pkgEnv = \getenv('PKG_CONFIG_PATH');
    $key = \sha1($exe . "\0" . host_os() . "\0" . ($pathEnv === false ? '' : $pathEnv) . "\0"
        . ($pkgEnv === false ? '' : $pkgEnv) . "\0" . \implode(',', $libs) . "\0" . $already);
    return \dirname(obj_cache_dir()) . '/link/' . $key . '.txt';
}

/**
 * Drop the cached flags the last {@see ffi_link_flags} served. True when there
 * was one: the caller then probes again and retries its link once.
 */
function link_flags_forget(): bool
{
    $p = CompileArgs::$linkFlagsCachePath;
    if ($p === '') {
        return false;
    }
    CompileArgs::$linkFlagsCachePath = '';
    try {
        \unlink($p);
    } catch (\Throwable $e) {
        // gone already
    }
    return true;
}

/** @param string[] $libs */
function ffi_link_flags_probe(array $libs, string $already = ""): string
{
    $seen = [];
    foreach (\explode(" ", $already) as $tok) {
        $t = \trim($tok);
        if (\strlen($t) > 2 && \substr($t, 0, 2) === "-l") {
            $seen[\substr($t, 2)] = true;
        }
    }
    $out = "";
    foreach ($libs as $lib) {
        $name = (string)$lib;
        // libc/libSystem is always linked; naming it is documentation.
        if ($name === "" || $name === "c") {
            continue;
        }
        if (isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;
        if ($name === "ssl" || $name === "crypto") {
            $flags = openssl_link_flags();   // one probe covers both
            if (isset($seen["\0openssl"])) {
                continue;
            }
            $seen["\0openssl"] = true;
        } elseif ($name === "pcre2-8") {
            $flags = pcre2_link_flags();
        } elseif ($name === "iconv") {
            // NOT a probe: glibc implements iconv inside libc, so `-liconv`
            // there fails to resolve even though the symbols are present. The
            // answer is a property of the C library, not of what is installed.
            $flags = iconv_link_flags();
        } elseif (is_icu_library($name)) {
            $flags = icu_link_flags($name);
        } else {
            $flags = generic_link_flags($name);
        }
        if ($flags !== "") {
            $out = $out . " " . $flags;
        }
    }
    return $out;
}

/**
 * Link flags for a library with no special-cased probe: `pkg-config`, then
 * `<name>-config --libs`, then a bare `-l<name>`. The fallback is what makes an
 * ordinary system library (`-lz`, `-lm`) work with no configuration at all.
 */
function generic_link_flags(string $name): string
{
    $listPath = "/tmp/manticore_lib_" . $name . "_" . (string)getpid() . ".txt";
    $rc = system("pkg-config --libs " . $name . " > " . $listPath . " 2>/dev/null");
    $c = read_file_once($listPath);
    if ($rc === 0 && $c !== null) {
        $t = \trim($c);
        if ($t !== "") {
            return $t;
        }
    }
    $rc = system($name . "-config --libs > " . $listPath . " 2>/dev/null");
    $c = read_file_once($listPath);
    if ($rc === 0 && $c !== null) {
        $t = \trim($c);
        if ($t !== "") {
            return $t;
        }
    }
    return "-l" . $name;
}

/**
 * A program exports nothing but its entry point. ld64 otherwise exports every
 * linkonce_odr definition as a WEAK EXTERNAL (31k of them in php-cs-fixer), and a
 * call to an exported weak symbol binds through a dyld stub — an indirect call
 * on every runtime helper (__mir_cell_retain, __manticore_tagged_compare, …),
 * 9% of php-cs-fixer's samples. Unexported, the coalesced definition is called
 * directly. GNU ld exports nothing from an executable without -rdynamic.
 */
function darwin_export_flags(): string
{
    return " -Wl,-exported_symbol,_main";
}

/**
 * Darwin's allowance for weak-undefined symbols, derived from what the module
 * actually declared `extern_weak` rather than hand-maintained beside the
 * bindings. ld64 errors on a weak-undefined unless `-U <sym>` permits it; the
 * Mach-O leading underscore is added here. GNU ld auto-binds weak-undefined to
 * 0, so this is Darwin-only and the Linux arm passes an empty set.
 *
 * A `-U` for a symbol that IS present is accepted silently (verified on
 * ld-1267), so the derived set never needs filtering against the host.
 *
 * @param string[] $syms
 */
function weak_undef_flags(array $syms): string
{
    $out = "";
    $seen = [];
    foreach ($syms as $s) {
        $name = (string)$s;
        if ($name === "" || isset($seen[$name])) {
            continue;
        }
        $seen[$name] = true;
        $out = $out . " -Wl,-U,_" . $name;
    }
    return $out;
}

/**
 * The link requirements the prebuilt stdlib `.sig` records — the libraries its
 * FFI wrappers call, and the symbols it declared extern_weak.
 *
 * These must reach the FINAL link of a program that never names them: the
 * pcre2/openssl/signalfd wrappers live inside `lib/manticore_stdlib.o`, and a
 * user module that calls `preg_match` has no `#[Ffi\Library]` of its own.
 *
 * ⚠ The `$fallback` is load-bearing, not defensive. A `.sig` built before these
 * keys existed has neither, and that is exactly the state during the first
 * rebuild after this change — returning the old unconditional set reproduces
 * the previous behaviour byte for byte instead of silently linking nothing.
 *
 * @param string[] $fallback
 * @return string[]
 */
function stdlib_sig_list(string $key, array $fallback): array
{
    $sigPath = find_stdlib_sig();
    if ($sigPath === "") {
        return $fallback;
    }
    $sigJson = read_file($sigPath);
    if ($sigJson === null) {
        return $fallback;
    }
    $got = $key === "libs" ? Sig::libsFromJson($sigJson) : Sig::weakFromJson($sigJson);
    if ($got === null) {
        return $fallback;
    }
    return $got;
}

/**
 * Parse the bundled stdlib sources and collect every GLOBAL-namespace
 * function declaration, for signature-only extern injection (so user code
 * can call `str_starts_with`, `ctype_*`, `file_get_contents`, … with the
 * definition supplied by the linked `stdlib.o`).
 *
 * Namespaced declarations (the `Runtime\Libc\*` FFI bindings) are skipped —
 * they're internal to stdlib.o and user code never names them. Parse errors
 * on a single file are non-fatal (skip it).
 *
 * @return \Parser\Ast\FunctionDecl[]
 */
/**
 * How many `clang` processes to assemble with. `-j` wins; otherwise the host's
 * core count, capped — past ~8 the parts get small enough that process startup
 * and the duplicated file-local definitions eat the gain.
 */
function assemble_jobs(): int
{
    if (CompileArgs::$jobs !== 0) {
        return CompileArgs::$jobs;
    }
    return host_jobs();
}

/** The host's core count less one, capped at 8 — what may run at once. */
function host_jobs(): int
{
    $n = 0;
    $probe = is_darwin() ? "sysctl -n hw.ncpu 2>/dev/null" : "nproc 2>/dev/null";
    $out = \shell_exec($probe);
    if ($out !== null && $out !== false) {
        $n = (int)\trim((string)$out);
    }
    if ($n < 1) {
        return 1;
    }
    $n = $n - 1;
    if ($n < 1) {
        return 1;
    }
    if ($n > 8) {
        return 8;
    }
    return $n;
}

/**
 * Assemble `$ir` into one or more objects and return their paths, or `[]` on
 * failure (the caller reports; the staged files are left for inspection).
 *
 * With more than one job the module is split ({@see \Compile\Mir\SplitModule})
 * and the parts are handed to concurrent `clang` processes. The concurrency is
 * the SHELL's, one `system()` with `&` and a `wait`: the compiler must run this
 * identically under the Zend cold seed and natively, and `wait`'s exit status
 * only reports the last job, so success is decided by checking that every
 * expected object exists rather than by the shell's status.
 *
 * @return string[]
 */
/**
 * Give every function in a module a frame record, when `MANTICORE_FRAME_POINTERS=1`.
 *
 * Profilers on this compiler can name the ALLOCATING or SAMPLED function but not
 * its PHP caller: leaf routines are compiled without a frame record, so 20 498 of
 * 26 682 `__mir_str_eq` samples had no caller in the file at all and
 * `malloc_history` folded onto `__mir_realloc_tagged` instead of onto a pass.
 * That is what makes "who holds the string-keyed maps" unanswerable.
 *
 * `clang -fno-omit-frame-pointer` does NOT help here (measured): the frame
 * pointer is a per-function IR attribute and the driver flag does not synthesise
 * one for `-x ir` input. So the attribute is spliced into the IR TEXT — which
 * also covers {@see \Compile\Mir\RuntimeLibrary}'s hand-written bodies, unlike a
 * change at the dozens of `"\ndefine …"` emission sites.
 *
 * With the flag off only the attribute group is appended (probe-stack, see
 * {@see \Compile\Debug::bodyAttrGroup}); the per-line tagging below runs only when
 * it is on. Every `define` this compiler
 * emits is one line ending in `") {"` (4 107 checked across 40 programs) and no
 * module carries an attribute group of its own, so `#0` is free; a define that
 * ever stops matching is simply left alone rather than mangled.
 */
function with_frame_pointers(string $ir): string
{
    if (!\Compile\Debug::$framePointers && !\Compile\Debug::$asan) {
        // The bodies already carry `#0` ({@see \Compile\Mir\HoistAllocas::withFrameRecord});
        // only the group is missing.
        return $ir . "\n" . \Compile\Debug::bodyAttrGroup() . "\n";
    }
    $lines = \explode("\n", $ir);
    $total = \count($lines);
    $n = 0;
    foreach ($lines as $i => $l) {
        if (\substr($l, 0, 7) !== "define ") {
            continue;
        }
        if (\substr($l, -3) !== ") {") {
            continue;
        }
        // ASan: the 870k-line dispatchers (`__mir_dyninl_*`, `__mc_static_callable`) overflow clang's
        // own stack in the instrumentation pass; they get the frame pointer only (`#1`).
        $group = '#0';
        if (\Compile\Debug::$asan) {
            $j = $i + 1;
            while ($j < $total && $j - $i <= 30000 && $lines[$j] !== '}') { $j++; }
            if ($j - $i > 30000) { $group = '#1'; }
        }
        $lines[$i] = \substr($l, 0, -2) . $group . " {";
        $n++;
    }
    return \implode("\n", $lines) . "\n" . \Compile\Debug::bodyAttrGroup() . "\n";
}

/**
 * Content-addressed object cache — `MANTICORE_OBJ_CACHE=1`.
 *
 * `clang` is ~72% of a build and it is handed IR this compiler emits
 * deterministically: the same source produces byte-identical text, which is what
 * the fixpoint gate proves every time it reports two identical generations. So
 * an object is a pure function of (IR text, clang flags, clang build), and an
 * edit that leaves a part's text untouched has no business re-running clang over
 * it. Measured on the compiler's own module: a one-method edit moves 24 of 6924
 * definitions — 0.35% of them, 0.91% of the bytes ({@see tools/prof/irdiff.php}).
 *
 * Keyed on the CONTENT, never on a path or an mtime: a hit can only be a file
 * clang already produced from exactly these bytes with exactly these flags. That
 * is what makes it safe to leave on across branches and worktrees.
 *
 * ON by default for a SPLIT assembly — the parts of a large module — and off
 * for a single translation unit unless asked (`MANTICORE_OBJ_CACHE=1`), so the
 * thousands of tiny one-unit compiles of a test run do not churn it; `=0` turns
 * it off everywhere. It pays in proportion to how STABLE the parts are
 * ({@see \Compile\Mir\SplitModule::$stable}): literals are content-named and a
 * backtrace line is relative to its function, so a one-line edit to the
 * compiler's own source recompiles 5 of 17 parts. Bounded by
 * {@see obj_cache_prune}.
 */
function obj_cache_enabled(bool $split = false): bool
{
    $e = \getenv('MANTICORE_OBJ_CACHE');
    if ($e === false || $e === '') {
        return $split;
    }
    return $e !== '0' && $e !== 'off';
}

/**
 * Drop the least recently used objects until the cache fits its budget,
 * `MANTICORE_OBJ_CACHE_MAX_MB` (default 2048) — a hit touches its object, so
 * age is last USE, not creation. One `ls -lt` + `rm` per build, after the
 * objects were stored: disk is the scarce resource here, not time.
 */
function obj_cache_prune(): void
{
    $dir = obj_cache_dir();
    if (!\is_dir($dir)) {
        return;
    }
    $e = \getenv('MANTICORE_OBJ_CACHE_MAX_MB');
    $mb = ($e === false || $e === '') ? 2048 : (int)$e;
    if ($mb < 1) {
        $mb = 1;
    }
    $cap = $mb * 1048576;
    // The program parts live in `prog/` ({@see assemble_shared}) and age on
    // their own budget, so the shared bodies are never pushed out by them.
    foreach ([$dir, $dir . '/prog'] as $d) {
        if (!\is_dir($d)) {
            continue;
        }
        // Detached: the listing of a multi-GB cache sat between clang and the link.
        system(
            '(cd ' . \escapeshellarg($d) . ' && ls -lt | awk -v cap=' . (string)$cap
            . " 'NR>1 && \$9 ~ /\\.o\$/ { s += \$5; if (s > cap) print \$9 }' | xargs rm -f) >/dev/null 2>&1 &"
        );
    }
}

/**
 * Drop entries of a side cache (analyzer index, link flags, prelude gates)
 * that nothing has written for two weeks. Their keys carry the compiler's
 * identity, so every rebuild leaves the previous set unread for good; a live
 * entry that ages out is simply recomputed once. Runs when a new entry is
 * stored, at most once per directory per day, in a detached `find`: the
 * directory holds hundreds of thousands of entries after a few weeks of
 * rebuilds, and a synchronous scan cost seconds per compile. Errors are ignored.
 */
function side_cache_prune(string $dir): void
{
    static $done = [];
    if (isset($done[$dir])) {
        return;
    }
    $done[$dir] = true;
    try {
        $stamp = $dir . '/.pruned';
        if (\file_exists($stamp) && \filemtime($stamp) > \time() - 86400) {
            return;
        }
        \touch($stamp);
        system(
            'find ' . \escapeshellarg($dir) . " -maxdepth 1 -type f -mtime +14"
            . " \\( -name '*.json' -o -name '*.txt' -o -name '*.tmp*' \\) -delete >/dev/null 2>&1 &"
        );
    } catch (\Throwable $e) {
        // best effort
    }
}

/** `-o dir/name` and a manifest `output` may name a directory that is not there yet (a fresh clone has no bin/). */
function ensure_output_dir(string $output): void
{
    $dir = \dirname($output);
    if (!\is_dir($dir)) { @\mkdir($dir, 0777, true); }
}

function obj_cache_dir(): string
{
    $e = \getenv('MANTICORE_OBJ_CACHE_DIR');
    if ($e !== false && $e !== '') {
        return $e;
    }
    $home = \getenv('MANTICORE_HOME');
    if ($home === false || $home === '') {
        $h = \getenv('HOME');
        $home = ($h === false || $h === '' ? '.' : $h) . '/.manticore';
    }
    return $home . '/cache/obj';
}

/** The toolchain's identity. A different clang is a different object. */
function clang_id(): string
{
    // Asked once per process: every part's cache key needs it, and a fork per
    // part sat on the compile path, hits included.
    if (CompileArgs::$clangId !== '') {
        return CompileArgs::$clangId;
    }
    $v = \shell_exec('clang --version 2>/dev/null | head -1');
    CompileArgs::$clangId = ($v === null || $v === false) ? 'clang?' : \trim((string)$v);
    return CompileArgs::$clangId;
}

function obj_cache_key(string $llPath, string $flags): string
{
    // A digest of 8 MB chunk digests: sha1_file() reads the whole part into one
    // string, 65 parts of up to 170 MB that the compiler then holds while clang runs.
    $f = \fopen($llPath, 'rb');
    if ($f === false) {
        return '';
    }
    $h = '';
    while (!\feof($f)) {
        $chunk = \fread($f, 8388608);
        if ($chunk === false) {
            \fclose($f);
            return '';
        }
        $h .= \sha1($chunk, true);
    }
    \fclose($f);
    return \sha1($flags . '|' . clang_id() . '|' . \sha1($h));
}

/** True when the cached object was placed at `$dest`. */
function obj_cache_get(string $key, string $dest): bool
{
    if ($key === '') {
        return false;
    }
    $p = obj_cache_dir() . '/' . $key . '.o';
    if (!\file_exists($p)) {
        return false;
    }
    // Last use is what the pruner ages by.
    \touch($p);
    return \copy($p, $dest);
}

/** Store through a temp name: a reader must never see a half-written object. */
function obj_cache_put(string $key, string $src): void
{
    if ($key === '' || !\file_exists($src)) {
        return;
    }
    $final = obj_cache_dir() . '/' . $key . '.o';
    // A key may name a subdirectory (`prog/<sha>`, {@see assemble_shared}).
    $dir = \dirname($final);
    if (!\is_dir($dir)) {
        system('mkdir -p ' . $dir);
    }
    if (\file_exists($final)) {
        return;
    }
    // Unique per writer: with the cache shared across programs, parallel builds
    // put the SAME key at the same moment, and two writers on one temp name
    // would truncate each other's object. A short copy (a full disk) is never
    // renamed into place, where every later program would link it.
    $tmp = $final . '.tmp' . (string)getpid() . '_' . \str_replace('.', '', (string)\microtime(true))
        . '_' . (string)\mt_rand();
    $size = \filesize($src);
    if ($size === false || !\copy($src, $tmp) || \filesize($tmp) !== $size || !\rename($tmp, $final)) {
        if (\file_exists($tmp)) {
            \unlink($tmp);
        }
    }
}

function clang_opt_level(): string
{
    $e = \getenv('MANTICORE_LLVM_OPT_LEVEL');
    if ($e !== false && \in_array($e, ['0', '1', '2', '3', 's', 'z'], true)) {
        return $e;
    }
    return CompileArgs::$optLevel;
}

function clang_tuning_flags(): string
{
    // The MachineOutliner is a MODULE pass at the end of codegen, so every
    // MachineFunction of the module stays alive until it runs: one Laravel part
    // (193 MB bitcode) peaked at 13.7 GB RSS with it, 4.65 GB without, for a
    // 1.5% bigger object. arm64 schedules it by default.
    $f = ' -mllvm -enable-machine-outliner=never';
    if (\Compile\Debug::$asan) {
        return $f . ' -fsanitize=address -mllvm -asan-stack=0 -mllvm -asan-globals=0';
    }
    $f .= pgo_compile_flags();
    $e = \getenv("MANTICORE_FAT_FUNCTION_SPLIT");
    if ($e !== false && $e !== "" && $e !== "0" && $e !== "off") {
        return $f . " -mllvm -enable-split-machine-functions";
    }
    return $f;
}

/**
 * Profile-guided optimisation of the program being built. `MANTICORE_PGO_GEN=1`
 * instruments it (IR-level `-fprofile-generate`: the input is LLVM IR, which
 * front-end `-fprofile-instr-generate` leaves alone; runs write `LLVM_PROFILE_FILE`),
 * `MANTICORE_PGO_USE=<merged.profdata>` optimises with the profile, which reaches
 * clang under its content hash ({@see pgo_profile_path}), so a regenerated
 * profile is a new object-cache key. `bin/build --pgo` does all of it for the
 * compiler; docs/pgo.md covers a user program.
 */
function pgo_compile_flags(): string
{
    $g = \getenv('MANTICORE_PGO_GEN');
    if ($g !== false && $g !== '' && $g !== '0') { return ' -fprofile-generate'; }
    $u = \getenv('MANTICORE_PGO_USE');
    if ($u !== false && $u !== '') {
        return ' -fprofile-use=' . \escapeshellarg(pgo_profile_path($u))
            . ' -Wno-profile-instr-unprofiled -Wno-profile-instr-out-of-date -Wno-backend-plugin';
    }
    return '';
}

/**
 * The profile under a CONTENT-addressed name in the object cache: the flags are
 * every object's cache key, so a profile regenerated at the same path would
 * otherwise hand back objects optimised with the old one. Copied once per process.
 */
function pgo_profile_path(string $u): string
{
    static $resolved = [];
    if (isset($resolved[$u])) { return $resolved[$u]; }
    $h = \is_file($u) ? \sha1_file($u) : false;
    if (!\is_string($h) || $h === '') { $resolved[$u] = $u; return $u; }
    $dir = obj_cache_dir();
    if (!\is_dir($dir)) { @\mkdir($dir, 0777, true); }
    $dst = $dir . '/pgo-' . $h . '.profdata';
    if (!\is_file($dst) && !\copy($u, $dst)) { $dst = $u; }
    $resolved[$u] = $dst;
    return $dst;
}

/** The link half of {@see pgo_compile_flags}: an instrumented program links the profile runtime. */
function pgo_link_flags(): string
{
    $g = \getenv('MANTICORE_PGO_GEN');
    return ($g !== false && $g !== '' && $g !== '0') ? ' -fprofile-generate' : '';
}

/**
 * How many parts an APPLICATION's staged module is split into when nothing
 * asked for a split, or 0 for the single serial `clang -O2`.
 *
 * One clang over a large module does not finish: php-cs-fixer's 230 MB ran
 * past 18 minutes and 5 GB (and still 5 GB with inlining switched off — the
 * module alone is ~20x its text in clang). Split, it is ~2 minutes at 2.2 GB,
 * and {@see \Compile\Mir\SplitModule}'s `available_externally` copies keep the
 * inlining a part boundary used to cost (the compiler built in 8 parts: +6.6%
 * instead of +53%; measured again on the whole run, 2026-10-28: +4.5%). `bin/build` splits the
 * compiler's own ~200 MB module the same way (`MANTICORE_AUTO_SPLIT=0 bin/build` keeps it one
 * unit); a library never gets here — its `.o` is one unit.
 */
function auto_split_parts(int $irBytes): int
{
    if ($irBytes < CompileArgs::AUTO_SPLIT_MIN_BYTES) {
        return 0;
    }
    $parts = \intdiv($irBytes + CompileArgs::AUTO_SPLIT_PART_BYTES - 1, CompileArgs::AUTO_SPLIT_PART_BYTES);
    $hj = host_jobs();
    if ($parts < $hj) {
        $parts = $hj;
    }
    if ($parts > 64) {
        $parts = 64;
    }
    return $parts;
}

/**
 * Run `$cmds` concurrently like `( c1 & c2 ; wait )`, but without blocking the
 * parent, so the clang n/N counter can follow the jobs. Each job drops
 * `<obj>.done` when clang exits 0; a trailing `.all.done` says the subshell has
 * waited for them all. Job stdout/stderr are NOT redirected: clang diagnostics
 * stay visible exactly as in the blocking path (the marker plumbing writes
 * nothing). Success is still decided by the caller from the objects, never
 * from the markers; the markers are removed before returning.
 *
 * @param string[] $cmds one clang command per job
 * @param string[] $objs the object each command writes (same index)
 * @param int $doneBefore parts already finished (cache hits, earlier batches)
 * @return int how many of the jobs finished OK
 */
function clang_run_counted(array $cmds, array $objs, int $doneBefore, int $total): int
{
    $all = $objs[0] . '.all.done';
    foreach ($objs as $o) {
        sys_unlink($o . '.done');
    }
    sys_unlink($all);
    $job = '';
    foreach ($cmds as $i => $c) {
        if ($job !== '') {
            $job = $job . ' & ';
        }
        $job = $job . $c . ' && : > ' . $objs[$i] . '.done';
    }
    $pidFile = $objs[0] . '.pid';
    sys_unlink($pidFile);
    // Ctrl-C limit: a job started with `&` by a non-interactive sh ignores SIGINT, so
    // interrupting the compiler leaves its clang jobs to finish on their own (and
    // their stale markers are swept by the next run's start). No portable fix
    // without setsid (absent on macOS).
    system('( ' . $job . ' ; wait ; : > ' . $all . ' ) & echo $! > ' . $pidFile);
    $pid = '';
    $pidRaw = read_file($pidFile);
    if ($pidRaw !== null) {
        $pid = \trim($pidRaw);
    }
    $last = -1;
    $finished = false;
    $tick = 0;
    while (true) {
        // every ~2 s: a subshell that died (SIGKILL, OOM) without writing the
        // all-done flag must not keep us polling forever. Checked BEFORE the flag
        // read, so a flag-less dead subshell really died.
        $dead = false;
        $tick = $tick + 1;
        if ($pid !== '' && $tick % 20 === 0 && system('kill -0 ' . $pid . ' 2>/dev/null') !== 0) {
            $dead = true;
        }
        // read the all-done flag BEFORE counting: the count below is then final
        $finished = \file_exists($all) || $dead;
        $n = 0;
        foreach ($objs as $o) {
            if (\file_exists($o . '.done')) {
                $n = $n + 1;
            }
        }
        if ($n !== $last) {
            $last = $n;
            \Compile\Progress::counter('clang', $doneBefore + $n, $total);
        }
        if ($finished) {
            break;
        }
        sys_usleep(100000);
    }
    foreach ($objs as $o) {
        sys_unlink($o . '.done');
    }
    sys_unlink($all);
    sys_unlink($pidFile);
    return $last;
}

/** @return string[] the object files to link */
function assemble_ir(string $ir, string $base, string $cflags, bool $autoSplit = false): array
{
    $llPath = $base . ".ll";
    $objPath = $base . ".o";
    $stagedPrefix = "\x1eMANTICORE_STAGED_IR\n";
    if (\substr($ir, 0, \strlen($stagedPrefix)) === $stagedPrefix) {
        $payload = \substr($ir, \strlen($stagedPrefix));
        $cut = \strrpos($payload, "\n");
        if ($cut === false) {
            dprint('assemble: malformed staged IR marker');
            return [];
        }
        // The staged branch used to be unconditionally serial, which made
        // MANTICORE_SPLIT_JOBS a silent no-op for every manifest build (the only
        // builds that stage). Decide the job count HERE, on the same rule the
        // in-memory path uses, and let the file splitter honour it.
        $forcedSplit = \getenv('MANTICORE_SPLIT_JOBS');
        $forcedJobs = $forcedSplit === false ? 0 : (int)$forcedSplit;
        if ($forcedJobs > 64) {
            $forcedJobs = 64;
        }
        $stagedJobs = $forcedJobs >= 2 ? $forcedJobs : assemble_jobs();
        $stagedBytes = (int)\substr($payload, $cut + 1);
        if ($autoSplit && $forcedSplit === false && CompileArgs::$jobs === 1 && \getenv("MANTICORE_AUTO_SPLIT") !== "0") {
            $autoParts = auto_split_parts($stagedBytes);
            if ($autoParts >= 2) {
                $stagedJobs = $autoParts;
                \Compile\Stats::line(
                    '  assembly: auto split ' . (string)$autoParts
                    . ' parts (' . (string)$stagedBytes . ' bytes)'
                );
            }
        }
        $stagedPath = \substr($payload, 0, $cut);
        // Every `build` stages, small apps included: shared generics apply here
        // too, the program part keeping the split decided above.
        if (shared_generics_enabled() && $stagedBytes <= share_staged_max_bytes()) {
            $whole = read_file($stagedPath);
            if ($whole !== null) {
                $objs = assemble_shared($whole, $base, $cflags, true, $stagedJobs);
                unset($whole);
                if ($objs !== []) {
                    return $objs;
                }
            }
        }
        return assemble_ir_file(
            $stagedPath,
            $base,
            $cflags,
            $stagedBytes,
            $stagedJobs
        );
    }
    $irBytes = \strlen($ir);
    $largeModule = $irBytes > 536870912;
    if ($largeModule) {
        \Compile\Stats::line('  assembly: large module, serial IR path (' . (string)$irBytes . ' bytes)');
    }
    $forcedSplit = \getenv('MANTICORE_SPLIT_JOBS');
    $forcedJobs = $forcedSplit === false ? 0 : (int)$forcedSplit;
    if ($forcedJobs > 64) {
        $forcedJobs = 64;
    }
    $jobs = $forcedJobs >= 2
        ? $forcedJobs : ($largeModule ? 1 : ($irBytes < 262144 ? 1 : assemble_jobs()));
    if ($largeModule && $forcedJobs >= 2) {
        \Compile\Stats::line('  assembly: forced split jobs=' . (string)$jobs);
    }
    if ($jobs < 2 && shared_generics_enabled()) {
        $objs = assemble_shared($ir, $base, $cflags);
        if ($objs !== []) {
            return $objs;
        }
    }
    if ($jobs < 2) {
        // Below a few hundred KB the split cannot pay for itself.
        if (!write_file($llPath, with_frame_pointers($ir))) {
            dprint("assemble: cannot write " . $llPath);
            return [];
        }
        $flags = "-O" . clang_opt_level() . clang_tuning_flags() . " " . $cflags;
        $key = obj_cache_enabled() ? obj_cache_key($llPath, $flags) : '';
        if ($key !== '' && obj_cache_get($key, $objPath)) {
            \Compile\Stats::line('  obj cache: hit (whole module)');
            return [$objPath];
        }
        $stage = '  clang -O' . clang_opt_level() . ' -c whole module';
        $statT = \Compile\Stats::begin($stage);
        $rc = system("clang " . $flags . " -c -x ir " . $llPath . " -o " . $objPath . " -Wno-override-module");
        \Compile\Stats::step($stage, $statT, -1, -1);
        if ($rc !== 0) {
            dprint("assemble: clang -c failed (rc=" . (string)$rc . "); IR at " . $llPath);
            return [];
        }
        if ($key !== '') {
            obj_cache_put($key, $objPath);
        }
        return [$objPath];
    }
    $stage = '  split module (' . (string)$jobs . ' parts)';
    $statT = \Compile\Stats::begin($stage);
    $splitter = new \Compile\Mir\SplitModule();
    // A cache over a load-balanced split hits nothing: one body growing moves
    // every part. Turn the cache on and the partition becomes hash-stable.
    $splitter->stable = obj_cache_enabled(true) || \getenv("MANTICORE_SPLIT_STABLE") === "1";
    $parts = $splitter->run($ir, $jobs);
    \Compile\Stats::step(
        $stage,
        $statT,
        $splitter->sharedDefs,
        $splitter->internalDefs
    );
    $objs = [];
    $cmd = '';
    $hits = 0;
    /** @var array<int, string> part index => cache key to store after the batch */
    $putKeys = [];
    foreach ($parts as $i => $partIr) {
        $pll = $base . ".p" . (string)$i . ".ll";
        $pobj = $base . ".p" . (string)$i . ".o";
        // Per PART, never before the split: the attribute group must sit in the
        // same file as the `#0` references, and a split would leave every other
        // part naming an undefined group.
        if (!write_file($pll, with_frame_pointers($partIr))) {
            dprint("assemble: cannot write " . $pll);
            return [];
        }
        $objs[] = $pobj;
        $flags = "-O" . clang_opt_level() . clang_tuning_flags() . " " . $cflags;
        $key = obj_cache_enabled(true) ? obj_cache_key($pll, $flags) : '';
        // The stale-object sweep below cannot run over a part restored from the
        // cache, so a hit is placed AFTER it — see the loop that follows.
        if ($key !== '') {
            $putKeys[$i] = $key;
        }
        if ($cmd !== '') {
            $cmd = $cmd . ' & ';
        }
        $cmd = $cmd . "clang " . $flags
            . " -c -x ir " . $pll . " -o " . $pobj . " -Wno-override-module";
    }
    // Remove stale objects first: existence is what decides success below, so a
    // leftover from an earlier run must not read as a part that built.
    foreach ($objs as $o) {
        sys_unlink($o);
    }
    // Now serve what the cache already has, and rebuild the command from the
    // misses only. Order matters: the sweep above would delete a served object.
    if ($putKeys !== []) {
        $cmd = '';
        foreach ($objs as $i => $pobj) {
            $pll = $base . ".p" . (string)$i . ".ll";
            $key = $putKeys[$i] ?? '';
            if ($key !== '' && obj_cache_get($key, $pobj)) {
                $hits = $hits + 1;
                continue;
            }
            if ($cmd !== '') {
                $cmd = $cmd . ' & ';
            }
            $cmd = $cmd . "clang -O" . clang_opt_level() . clang_tuning_flags() . " " . $cflags
                . " -c -x ir " . $pll . " -o " . $pobj . " -Wno-override-module";
        }
        \Compile\Stats::line('  obj cache: ' . (string)$hits . '/' . (string)\count($objs) . ' parts hit');
    }
    $stage = '  clang -O' . clang_opt_level() . ' -c x' . (string)(\count($parts) - $hits);
    $statT = \Compile\Stats::begin($stage);
    // `wait` must be INSIDE the subshell: the background jobs are ITS children,
    // so an outer `wait` has nothing to wait for and returns at once — the
    // existence check below then ran before clang had written anything and
    // reported "part 0 failed to build" on a build that was merely still going.
    if ($cmd !== '' && \Compile\Progress::active()) {
        // Same commands, run through a non-blocking subshell so the parent can
        // count finished parts. A part already on disk here is a cache hit.
        /** @var string[] */
        $jobCmds = [];
        /** @var string[] */
        $jobObjs = [];
        foreach ($objs as $i => $pobj) {
            if (\file_exists($pobj)) {
                continue;
            }
            $jobCmds[] = "clang -O" . clang_opt_level() . clang_tuning_flags() . " " . $cflags
                . " -c -x ir " . $base . ".p" . (string)$i . ".ll -o " . $pobj . " -Wno-override-module";
            $jobObjs[] = $pobj;
        }
        clang_run_counted($jobCmds, $jobObjs, $hits, \count($objs));
    } elseif ($cmd !== '') {
        system("( " . $cmd . " ; wait )");
    } elseif (\Compile\Progress::active()) {
        \Compile\Progress::counter('clang', $hits, \count($objs));
    }
    \Compile\Stats::step(
        $stage,
        $statT,
        -1,
        -1
    );
    foreach ($putKeys as $i => $key) {
        $pobj = $base . ".p" . (string)$i . ".o";
        obj_cache_put($key, $pobj);
    }
    if ($putKeys !== []) {
        obj_cache_prune();
    }
    foreach ($objs as $i => $o) {
        if (!\file_exists($o)) {
            dprint("assemble: part " . (string)$i . " failed to build; IR at " . $base . ".p" . (string)$i . ".ll");
            return [];
        }
    }
    return $objs;
}

/**
 * Shared generics: each large prelude/runtime body is compiled once per VARIANT
 * and reused from the object cache by every program that emits the same text
 * ({@see \Compile\Mir\ShareSplit}). Default on for an executable's module;
 * `MANTICORE_SHARED_GENERICS=0` compiles the whole module as one unit (A/B
 * measurement). A library shares its link with the app, so it stays one unit.
 */
function shared_generics_enabled(): bool
{
    if (CompileArgs::$emitLibrary) {
        return false;
    }
    $e = \getenv('MANTICORE_SHARED_GENERICS');
    return $e === false || $e === '' || ($e !== '0' && $e !== 'off');
}

/**
 * Largest staged module (MB) that {@see assemble_shared} reads into memory
 * (`MANTICORE_SHARE_MAX_MB`, default 512); a larger one keeps the file-based
 * split. The split holds ~3x the module while it runs.
 */
function share_staged_max_bytes(): int
{
    $e = \getenv('MANTICORE_SHARE_MAX_MB');
    $mb = ($e === false || $e === '') ? 512 : (int)$e;
    return $mb * 1048576;
}

/**
 * The executable's module as a program part plus one part per large shareable
 * body, every part through the object cache.
 *
 * `$staged`: the IR came from a staged file, which already carries its attribute
 * group (in-memory IR gets it per part). `$progParts` >= 2: the program part is
 * itself big enough to split and goes through the hash-stable split of
 * {@see assemble_ir_file_split}, its parts cached like any other.
 *
 * @return string[] the objects, or [] when the module has nothing to share or
 *                  a part failed (the caller then assembles the module as before)
 */
function assemble_shared(string $ir, string $base, string $cflags, bool $staged = false, int $progParts = 1): array
{
    $statT = \Compile\Stats::begin('  shared split');
    $splitter = new \Compile\Mir\ShareSplit();
    // Tuning knobs for measurement; the defaults are the measured choice.
    $em = \getenv('MANTICORE_SHARE_MIN');
    if ($em !== false && $em !== '') { $splitter->minBytes = (int)$em; }
    $ea = \getenv('MANTICORE_SHARE_AVAIL');
    if ($ea !== false && $ea !== '') { $splitter->availMaxBytes = (int)$ea; }
    $ed = \getenv('MANTICORE_SHARE_DEPTH');
    if ($ed !== false && $ed !== '') { $splitter->availDepth = (int)$ed; }
    $texts = $splitter->run($ir);
    $bodies = $splitter->bodies;
    unset($splitter);
    if (\count($texts) < 2) {
        return [];
    }
    $flags = '-O' . clang_opt_level() . clang_tuning_flags() . ' ' . $cflags;
    /** @var string[] */
    $paths = [];
    $progPath = '';
    $progBytes = 0;
    foreach ($texts as $i => $t) {
        // Per part, as for any split: the attribute group must sit in the file
        // that names `#0`. A staged module already carries it.
        $text = $staged ? $t : with_frame_pointers($t);
        if ($i === 0 && $progParts >= 2) {
            $progPath = $base . '.prog.ll';
            $progBytes = \strlen($text);
            if (!write_file($progPath, $text)) {
                dprint('assemble: cannot write ' . $progPath);
                return [];
            }
            continue;
        }
        // Numbered by POSITION in $paths: compile_parts_cached names part n's
        // object `<base>.s<n>.o`, and a grouped clang names it after its input.
        $p = $base . '.s' . (string)\count($paths) . '.ll';
        if (!write_file($p, $text)) {
            dprint('assemble: cannot write ' . $p);
            return [];
        }
        $paths[] = $p;
    }
    unset($texts);
    \Compile\Stats::step('  shared split (' . (string)$bodies . ' bodies)', $statT, -1, -1);
    /** @var string[] */
    $objs = [];
    if ($progPath !== '') {
        $objs = assemble_ir_file_split($progPath, $base . '.prog', $cflags, $progBytes, $progParts);
        if ($objs === []) {
            dprint('assemble: shared split: the program part failed; assembling the module as before');
            shared_drop_objects($base);
            return [];
        }
    }
    $bodyObjs = compile_parts_cached(
        $paths,
        $base,
        $flags,
        '.s',
        false,
        true,
        // The program part is this program alone; it is kept apart so a cache
        // shipped between machines (CI) can carry only the shared bodies.
        $progPath === '' ? 'prog/' : ''
    );
    if ($bodyObjs === []) {
        dprint('assemble: shared split failed; assembling the module as before');
        shared_drop_objects($base);
        return [];
    }
    foreach ($bodyObjs as $o) {
        $objs[] = $o;
    }
    return $objs;
}

/** The part objects a failed shared assembly built: the fallback links none of them. */
function shared_drop_objects(string $base): void
{
    system('rm -f ' . $base . '.s*.o ' . $base . '.prog.p*.o');
}

/** Assemble already-staged large IR without reading it back into PHP. @return string[] the object files to link */
function assemble_ir_file(
    string $llPath,
    string $base,
    string $cflags,
    int $irBytes,
    int $jobs = 1
): array {
    $objPath = $base . '.o';
    if ($jobs >= 2) {
        $objs = assemble_ir_file_split($llPath, $base, $cflags, $irBytes, $jobs);
        if ($objs !== []) {
            return $objs;
        }
        dprint('assemble: staged split failed; falling back to the serial path');
    }
    \Compile\Stats::line('  assembly: staged large module, serial IR path (' . (string)$irBytes . ' bytes)');
    $statT = \Compile\Stats::begin('  clang -O' . clang_opt_level() . ' -c staged IR');
    $flags = '-O' . clang_opt_level() . clang_tuning_flags() . ' ' . $cflags;
    $key = obj_cache_enabled() ? obj_cache_key($llPath, $flags) : '';
    if ($key !== '' && obj_cache_get($key, $objPath)) {
        \Compile\Stats::step('  obj cache: hit (staged module)', $statT, -1, -1);
        return [$objPath];
    }
    $rc = system('clang ' . $flags . ' -c -x ir ' . $llPath . ' -o ' . $objPath . ' -Wno-override-module');
    \Compile\Stats::step('  clang -O' . clang_opt_level() . ' -c staged IR', $statT, -1, -1);
    if ($rc !== 0) {
        dprint('assemble: clang -c staged IR failed (rc=' . (string)$rc . '); IR at ' . $llPath);
        return [];
    }
    if ($key !== '') {
        obj_cache_put($key, $objPath);
    }
    return [$objPath];
}

/**
 * Split a staged module into $jobs part files and assemble them concurrently.
 *
 * ⚠ A part boundary is an INLINING boundary: the compiler built as 8 plain parts
 * runs ~69% slower, which then makes every later build slower. That is what
 * `-flto=thin` is for — it defers the cross-module inlining to the link and
 * measured +3.4% instead. Without it, the `available_externally` copies of small
 * cross-part callees keep most of the inlining ({@see auto_split_parts}).
 *
 * @return string[] the part objects, or [] so the caller can fall back
 */
function assemble_ir_file_split(
    string $llPath,
    string $base,
    string $cflags,
    int $irBytes,
    int $jobs
): array {
    $statT = \Compile\Stats::begin('  split staged module');
    $splitter = new \Compile\Mir\SplitModule();
    $splitter->stable = obj_cache_enabled(true) || \getenv('MANTICORE_SPLIT_STABLE') === '1';
    $parts = $splitter->runFile($llPath, $jobs, $base);
    if ($parts === []) {
        dprint('assemble: staged split produced no parts');
        return [];
    }
    \Compile\Stats::step(
        '  split staged module (' . (string)\count($parts) . ' parts, '
        . (string)$irBytes . ' bytes)',
        $statT,
        $splitter->sharedDefs,
        $splitter->internalDefs
    );
    // Its module index would otherwise stay resident beside every clang.
    unset($splitter);
    $lto = thinlto_flags();
    return compile_parts_cached(
        $parts,
        $base,
        '-O' . clang_opt_level() . clang_tuning_flags() . $lto . ' ' . $cflags,
        '.p',
        $lto !== ''
    );
}

/**
 * Compile part files to `<base><tag><i>.o` through the object cache: hits are
 * copied, misses run in batches of what the machine can take ({@see host_jobs},
 * `MANTICORE_SPLIT_BATCH`), and a miss that built is stored for the next build.
 *
 * @param string[] $parts the part `.ll` files
 * @return string[] the objects in part order, or [] when any part failed
 */
function compile_parts_cached(array $parts, string $base, string $flags, string $tag, bool $lto, bool $group = false, string $firstKeyPrefix = ''): array
{
    $objs = [];
    /** @var string[] */
    $cmds = [];
    /** @var array<int, string> part index => cache key to store after the batch */
    $putKeys = [];
    $hits = 0;
    foreach ($parts as $i => $partPath) {
        $pobj = $base . $tag . (string)$i . '.o';
        $objs[] = $pobj;
        if (obj_cache_enabled(true)) {
            $k = obj_cache_key($partPath, $flags);
            if ($k !== '') {
                $putKeys[$i] = ($i === 0 ? $firstKeyPrefix : '') . $k;
            }
        }
        $cmds[$i] = 'clang ' . $flags . ' -c -x ir ' . $partPath . ' -o ' . $pobj
            . ' -Wno-override-module';
    }
    // Existence is what decides success below, so a leftover from an earlier run
    // must not read as a part that built.
    foreach ($objs as $o) {
        sys_unlink($o);
    }
    // Serve the hits AFTER that sweep, and drop their commands: a part restored
    // from the cache is a part clang never has to see again.
    foreach ($putKeys as $i => $k) {
        if (obj_cache_get($k, $objs[$i])) {
            unset($cmds[$i]);
            unset($putKeys[$i]);
            $hits = $hits + 1;
        }
    }
    if (obj_cache_enabled(true)) {
        \Compile\Stats::line('  obj cache: ' . (string)$hits . '/' . (string)\count($objs) . ' parts hit');
    }
    /** @var int[] */
    $missIdx = \array_keys($cmds);
    $cmds = \array_values($cmds);
    $stage = '  clang -O' . clang_opt_level() . ' -c x' . (string)\count($cmds)
        . ($lto ? ' (thinlto)' : '');
    $statT = \Compile\Stats::begin($stage);
    // ⚠ PARTS and CONCURRENCY are two different numbers, and conflating them is
    // what makes a big module unbuildable. clang's peak is roughly proportional
    // to the bytes it is handed — measured at ~15x the `.ll` on this module — so
    // splitting into N parts and running all N at once costs the SAME memory as
    // the one whole module: the product is constant. symfony-demo T5 took a
    // 32 GB machine to the OOM killer either way.
    //
    // More parts is what shrinks the peak, and only if fewer of them run at a
    // time. `MANTICORE_SPLIT_BATCH` is that second number, and the batch
    // DEFAULTS to what the machine can run — {@see assemble_jobs}, the same
    // count every other parallel step uses — not to ALL.
    //
    // ALL is not a neutral default once the split is worth doing: 24 parts of
    // symfony-demo T5 at clang's ~1.5-2 GB each is 36-48 GB, so anyone who
    // sets MANTICORE_SPLIT_JOBS high and nothing else gets the OOM killer.
    // The measured curve on a 10-core box, same staged module, same output
    // byte for byte:
    //
    //   batch 4   clang 1400 s   whole build 41 m 31 s   peak 6.01 GiB
    //   batch 8   clang  877 s   whole build 32 m 32 s   peak 5.65 GiB
    //
    // Memory did not rise with the concurrency, because the peak belongs to
    // the COMPILER, which is still resident through the whole assembly.
    $batch = \count($cmds);
    // ⚠ Not assemble_jobs(): that is `-j`, which DEFAULTS TO 1, so a split
    // asked for through MANTICORE_SPLIT_JOBS alone ran its parts one at a time
    // (php-cs-fixer: 23 parts 31 s serial, 6.4 s in parallel).
    $auto = CompileArgs::$jobs >= 2 ? CompileArgs::$jobs : host_jobs();
    if ($auto >= 1 && $auto < $batch) {
        $batch = $auto;
    }
    $envBatch = \getenv('MANTICORE_SPLIT_BATCH');
    if ($envBatch !== false && $envBatch !== '') {
        $b = (int)$envBatch;
        if ($b >= 1 && $b < $batch) {
            $batch = $b;
        }
    }
    if ($group && \count($missIdx) > $batch) {
        // ONE clang per group of misses, the groups side by side. Starting clang
        // costs ~40 ms before it reads a byte, which is most of what a small part
        // costs; one driver over many inputs pays it once (24 body parts: 1048 ms
        // as 24 runs, 516 ms as one). clang names each object after its input,
        // so from the parts' own directory `<base>.s<i>.ll` lands on `<base>.s<i>.o`.
        $dir = \dirname($base);
        /** @var array<int, string> */
        $groups = [];
        // Part 0 is the largest by far (the program part); it runs alone.
        $j = 0;
        foreach ($missIdx as $pi) {
            if ($pi === 0 && $batch >= 2) {
                $groups[0] = ' ' . \basename($parts[0]);
                continue;
            }
            $g = $batch >= 2 && isset($groups[0]) && $groups[0] === ' ' . \basename($parts[0])
                ? 1 + $j % ($batch - 1) : $j % $batch;
            $groups[$g] = ($groups[$g] ?? '') . ' ' . \basename($parts[$pi]);
            $j = $j + 1;
        }
        $cmds = [];
        foreach ($groups as $files) {
            $cmds[] = 'cd ' . $dir . ' && clang ' . $flags . ' -c -x ir' . $files . ' -Wno-override-module';
        }
    }
    // `wait` must be INSIDE the subshell: the background jobs are ITS children.
    $i = 0;
    $n = \count($cmds);
    if (\Compile\Progress::active() && $n === 0) {
        \Compile\Progress::counter('clang', $hits, \count($objs));
    }
    if (\Compile\Progress::active() && $n > 0 && $n === \count($missIdx)) {
        // Progress-aware twin of the loop below: same batches, same commands,
        // but the parent polls the finished parts instead of blocking.
        /** @var string[] */
        $missObjs = [];
        foreach ($objs as $o) {
            if (!\file_exists($o)) {
                $missObjs[] = $o;
            }
        }
        $total = \count($objs);
        $doneSoFar = $hits;
        while ($i < $n) {
            $bc = [];
            $bo = [];
            $k = 0;
            while ($k < $batch && $i < $n) {
                $bc[] = $cmds[$i];
                $bo[] = $missObjs[$i];
                $i = $i + 1;
                $k = $k + 1;
            }
            $doneSoFar = $doneSoFar + clang_run_counted($bc, $bo, $doneSoFar, $total);
        }
    }
    while ($i < $n) {
        $cmd = '';
        $k = 0;
        while ($k < $batch && $i < $n) {
            if ($cmd !== '') {
                $cmd = $cmd . ' & ';
            }
            $cmd = $cmd . $cmds[$i];
            $i = $i + 1;
            $k = $k + 1;
        }
        system('( ' . $cmd . ' ; wait )');
    }
    \Compile\Stats::step(
        $stage,
        $statT,
        -1,
        -1
    );
    foreach ($putKeys as $i => $k) {
        obj_cache_put($k, $objs[$i]);
    }
    if ($putKeys !== []) {
        obj_cache_prune();
    }
    // Count the objects. A "parallel build" that finished suspiciously fast has
    // simply failed to build most of its parts.
    foreach ($objs as $i => $o) {
        if (!\file_exists($o)) {
            dprint(
                'assemble: part ' . (string)$i . ' failed to build; IR at '
                . $parts[$i]
            );
            return [];
        }
    }
    return $objs;
}

/**
 * `-flto=thin` for the split assembly, off unless asked.
 *
 * ThinLTO recovers the inlining a part boundary costs (measured: a plain 8-way
 * split made the compiler 69% slower, ThinLTO 3.4%), but its link is parallel
 * and CPU-hungry — 20 s wall for 142 s of CPU on a 10-core box. On a small
 * runner that trade can invert, so it is measured per platform before it can
 * become a default.
 */
function thinlto_flags(): string
{
    $e = \getenv('MANTICORE_THINLTO');
    if ($e === false || $e === '' || $e === '0' || $e === 'off') {
        return '';
    }
    return ' -flto=thin';
}

/**
 * Link-side ThinLTO flags.
 *
 * `-flto=thin` MUST be on the link too, not only on the part compiles: with it
 * only on the compiles, ld64 still consumed the bitcode but did a lesser job —
 * link 28.6 s and the produced compiler 4.3% slower than a serial build. With it
 * on both, the link is 13.5 s and the compiler is at PARITY (0.91 vs 0.92 user
 * CPU). The whole cost of a part boundary is recovered at the link, but only if
 * the link is told what it is linking.
 *
 * ── The cache directory is ON by default, for a reason that is NOT caching ──
 * Naming a cache path makes the LINK ITSELF cheaper on a COLD cache, which no
 * amount of reasoning about cache hits predicts. Controlled A/B, one compiler,
 * cache wiped before every run, interleaved 2x2:
 *
 *   no cache dir   wall 47.83 / 48.09 s   link 25 987 / 26 128 ms   CPU 190 s
 *   cache dir      wall 35.36 / 35.04 s   link 13 297 / 13 182 ms   CPU 110 s
 *
 * Part compilation is unchanged (1674-1701 ms either way), and USER CPU drops
 * 42% — so this is less total work, not more parallelism. Mechanism unconfirmed;
 * the likely one is that a cache path makes ld64 spill each backend's output to
 * disk instead of holding the whole link in memory.
 *
 * Its value as an actual CACHE is separately measured and near zero: parts are
 * balanced by size, so one new function shifts the assignment and every module
 * key misses (cold 35.86 s, one real change 34.95 s, identical source 22.07 s).
 * It pays only for re-linking unchanged source. Capped regardless — it grew
 * 23 MB per distinct build, and this repo has run its disk to zero twice.
 */
function thinlto_link_flags(): string
{
    if (thinlto_flags() === '') {
        return '';
    }
    $dir = \getenv('MANTICORE_THINLTO_CACHE');
    if ($dir === '0' || $dir === 'off') {
        return ' -flto=thin';
    }
    if ($dir === false || $dir === '') {
        $dir = '/tmp/manticore_thinlto_cache';
    }
    if (is_darwin()) {
        // Prune on every link, drop entries a day old, and never exceed 5% of
        // the volume — an uncapped cache is how a build eats a disk.
        return ' -flto=thin -Wl,-cache_path_lto,' . $dir
            . ' -Wl,-prune_interval_lto,0 -Wl,-prune_after_lto,86400'
            . ' -Wl,-max_relative_cache_size_lto,5';
    }
    // GNU ld cannot read bitcode without the LLVMgold plugin, and the cache
    // flag below is lld's own spelling anyway.
    return ' -flto=thin -fuse-ld=lld -Wl,--thinlto-cache-dir=' . $dir
        . ' -Wl,--thinlto-cache-policy=prune_after=24h:cache_size=5%';
}

/**
 * `$withTypes`: also import the classes the stdlib exports into
 * {@see CompileArgs::$externClassDecls} / `$externClassMeta` — for a PROGRAM
 * only, never for a build of the stdlib itself, which declares them.
 */
/**
 * Append the bundled stdlib's function declarations to
 * {@see CompileArgs::$externDecls} — the one place both build routes (the
 * manifest's {@see build_compile_module} and the CLI's `compile`) decide it.
 * Every target declares them, a LIBRARY included: its `.o` is resolved at the
 * final link, where the stdlib is linked too, but an undeclared stdlib call
 * would compile into a `Call to undefined function` trap instead of an extern
 * reference. Only the stdlib itself (`$runtime`) declares nothing. Types are
 * imported for an application only (a library exports its own).
 * False when the `.sig` was refused (the reason is already printed).
 */
function import_stdlib_decls(bool $emitLibrary, bool $runtime): bool
{
    CompileArgs::$stdlibDynf = [];
    if ($runtime) { return true; }
    foreach (collect_stdlib_extern_decls(!$emitLibrary) as $d) { CompileArgs::$externDecls[] = $d; }
    if (CompileArgs::$sigError !== '') {
        dprint(CompileArgs::$sigError);
        return false;
    }
    return true;
}

/** @return \Parser\Ast\FunctionDecl[] */
function collect_stdlib_extern_decls(bool $withTypes = false): array
{
    /** @var \Parser\Ast\FunctionDecl[] $decls */
    $decls = [];
    // Preferred: read the bundled interface `.sig` next to the binary. A
    // distributed compiler ships bin/ + lib/ only (no src/Runtime sources), and
    // the .sig carries the full exported table (incl namespaced/FFI bindings),
    // so this is both portable and richer than re-parsing.
    $sigPath = find_stdlib_sig();
    if ($sigPath !== "") {
        $sigJson = read_file($sigPath);
        if ($sigJson !== null) {
            $bad = Sig::validateImport($sigJson, $sigPath);
            if ($bad !== "") {
                CompileArgs::$sigError = $bad;
                return $decls;
            }
            if ($withTypes) {
                import_stdlib_types($sigJson);
            }
            CompileArgs::$stdlibDynf = Sig::dynfFromJson($sigJson);
            return Sig::declsFromJson($sigJson);
        }
    }
    // Dev-tree fallback: no built .sig yet → re-parse the stdlib sources. Reads
    // via the libc fopen binding (a throwing stub under the Zend bootstrap), so
    // guard — collection is a no-op there (the bootstrap defines stdlib itself).
    $files = [];
    try {
        $files = discover_stdlib_files();
    } catch (\Throwable $e) {
        return $decls;
    }
    foreach ($files as $src) {
        try {
            $program = Parser::parseSource($src);
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($program->statements as $stmt) {
            if ($stmt->kind !== 'Function') {
                continue;
            }
            // Global namespace only: a `\` in the name marks a namespaced
            // FFI binding (Runtime\Libc\…) — internal to stdlib.o.
            if (\strpos($stmt->decl->name, '\\') !== false) {
                continue;
            }
            $decls[] = $stmt->decl;
        }
    }
    return $decls;
}

/**
 * Append the stdlib `.sig`'s exported classes to the program's class imports,
 * next to whatever user libraries the manifest already imported.
 */
function import_stdlib_types(string $sigJson): void
{
    /** @var array<string, bool> $taken */
    $taken = [];
    foreach (Sig::classMetaFromJson($sigJson) as $mname => $meta) {
        if (isset(CompileArgs::$externClassMeta[$mname])) {
            continue;
        }
        CompileArgs::$externClassMeta[$mname] = $meta;
        $taken[$meta->name] = true;
        CompileArgs::$runtimeClassNames[\ltrim($meta->name, '\\')] = true;
    }
    foreach (Sig::classDeclsFromJson($sigJson) as $cdecl) {
        if (isset($taken[$cdecl->name])) {
            CompileArgs::$externClassDecls[] = $cdecl;
        }
    }
}

/**
 * Directory of the RUNNING compiler, symlinks resolved — the anchor every
 * bundled asset (stdlib.o, its .sig, the prelude) is found relative to.
 *
 * Not argv[0] as it arrives: argv[0] is what the caller TYPED. Reached through
 * $PATH it is a bare "manticore" with no slash in it at all, and the finders
 * below used to give up on that — which is why the dev tree's `bin/manticore`
 * worked while an INSTALLED compiler (the container image, a release tarball on
 * $PATH) lost its prelude and its stdlib and died with "prelude not found".
 *   1. argv[0] with a slash → realpath, so a symlinked install
 *      (/usr/local/bin/manticore → …/lib/manticore/bin/manticore) anchors at
 *      the REAL directory rather than at the symlink's.
 *   2. /proc/self/exe — the kernel's own answer, immune to argv games.
 *   3. a $PATH walk for a bare name — macOS has no /proc.
 * "" when nothing resolves; every caller keeps its env override.
 */
function self_dir(): string
{
    // Resolved once: argv[0] may be relative, and `build` changes directory to the
    // manifest's before anything else asks where the compiler lives.
    if (CompileArgs::$selfDirKnown) {
        return CompileArgs::$selfDirCache;
    }
    CompileArgs::$selfDirCache = self_dir_resolve();
    CompileArgs::$selfDirKnown = true;
    return CompileArgs::$selfDirCache;
}

/** The running compiler's own path (symlinks resolved), or ''. */
function self_exe_resolve(): string
{
    // GUARDED: the libc `argv` binding and `cstr_to_str` are throwing stubs
    // under the Zend cold-seed, where the env overrides are the resolution path.
    $self = "";
    try {
        $self = \cstr_to_str(argv(0));
    } catch (\Throwable $e) {
        $self = "";
    }

    if ($self !== "" && \strpos($self, "/") !== false) {
        $real = \realpath($self);
        if (\is_string($real) && $real !== "") {
            $self = $real;
        }
    } elseif (file_exists("/proc/self/exe")) {
        $exe = \readlink("/proc/self/exe");
        if (\is_string($exe) && $exe !== "") {
            $self = $exe;
        }
    } elseif ($self !== "") {
        $self = path_lookup($self);
    }
    return $self;
}

function self_dir_resolve(): string
{
    $self = self_exe_resolve();
    if ($self === "") {
        return "";
    }
    $slashAt = \strrpos($self, "/");
    if ($slashAt === false || $slashAt < 0) {
        return "";
    }
    return \substr($self, 0, $slashAt);
}

/**
 * Which compiler binary is running, as `size:mtime` of its file: a rebuilt
 * compiler is a different one even at the same version. '' when unknown.
 */
function self_exe_id(): string
{
    static $id = null;
    if ($id !== null) {
        return $id;
    }
    $id = '';
    $exe = self_exe_resolve();
    if ($exe === '') {
        return $id;
    }
    $size = \filesize($exe);
    $mtime = \filemtime($exe);
    if ($size !== false && $mtime !== false) {
        $id = (string)$size . ':' . (string)$mtime;
    }
    return $id;
}

/**
 * First executable named `$name` on $PATH, symlinks resolved; the name itself
 * when $PATH holds no such file. `is_executable` and not `file_exists`: an
 * earlier directory holding a same-named data file must not win over the real
 * program.
 */
function path_lookup(string $name): string
{
    $path = \getenv("PATH");
    if (!\is_string($path) || $path === "") {
        return $name;
    }
    foreach (\explode(":", $path) as $dir) {
        if ($dir === "") {
            continue;
        }
        $cand = $dir . "/" . $name;
        if (\is_executable($cand)) {
            $real = \realpath($cand);
            if (\is_string($real) && $real !== "") {
                return $real;
            }
            return $cand;
        }
    }
    return $name;
}

/**
 * Locate the prebuilt `stdlib.o` relative to the compiler (one file → robust):
 *   - MANTICORE_STDLIB_O env override
 *   - <argv0_dir>/../lib/manticore_stdlib.o   (dev tree: bin/manticore)
 *   - <argv0_dir>/lib/manticore_stdlib.o      (installed)
 *   - <argv0_dir>/manticore_stdlib.o          (flat install)
 * Returns the path or "" when absent (caller links without it).
 */
function find_stdlib_object(): string
{
    $envPath = \getenv("MANTICORE_STDLIB_O");
    if (\is_string($envPath) && $envPath !== "" && file_exists($envPath)) {
        return $envPath;
    }
    $selfDir = self_dir();
    if ($selfDir === "") {
        return "";
    }
    $c1 = $selfDir . "/../lib/manticore_stdlib.o";
    if (file_exists($c1)) {
        return $c1;
    }
    $c2 = $selfDir . "/lib/manticore_stdlib.o";
    if (file_exists($c2)) {
        return $c2;
    }
    $c3 = $selfDir . "/manticore_stdlib.o";
    if (file_exists($c3)) {
        return $c3;
    }
    return "";
}

/**
 * Locate the bundled stdlib interface next to the binary (mirrors
 * find_stdlib_object): MANTICORE_STDLIB_SIG env, then <argv0_dir>/../lib, /lib,
 * /. The manifest build writes `<output>.sig` → `manticore_stdlib.o.sig`; the
 * legacy `manticore_stdlib.sig` (old dump-sig step) is checked as a fallback.
 * Lets a DISTRIBUTED compiler (bin/ + lib/, no sources) type + resolve
 * bundled-stdlib calls. Returns "" if absent.
 */
function find_stdlib_sig(): string
{
    $envPath = \getenv("MANTICORE_STDLIB_SIG");
    if (\is_string($envPath) && $envPath !== "" && file_exists($envPath)) {
        return $envPath;
    }
    $selfDir = self_dir();
    if ($selfDir === "") {
        return "";
    }
    // Preferred: the manifest's `<output>.sig` (manticore_stdlib.o.sig).
    $p1 = $selfDir . "/../lib/manticore_stdlib.o.sig";
    if (file_exists($p1)) {
        return $p1;
    }
    $p2 = $selfDir . "/lib/manticore_stdlib.o.sig";
    if (file_exists($p2)) {
        return $p2;
    }
    $p3 = $selfDir . "/manticore_stdlib.o.sig";
    if (file_exists($p3)) {
        return $p3;
    }
    // Legacy fallback: the old dump-sig name.
    $c1 = $selfDir . "/../lib/manticore_stdlib.sig";
    if (file_exists($c1)) {
        return $c1;
    }
    $c2 = $selfDir . "/lib/manticore_stdlib.sig";
    if (file_exists($c2)) {
        return $c2;
    }
    $c3 = $selfDir . "/manticore_stdlib.sig";
    if (file_exists($c3)) {
        return $c3;
    }
    return "";
}

/**
 * Read a prelude PHP file (`prelude/<file>`) relative to argv[0] and return
 * its class source with the leading `<?php` header stripped, ready to append
 * to the parsed prelude (which already opens with `<?php`). Mirrors
 * find_stdlib_object's argv0-relative search:
 *   - MANTICORE_PRELUDE env override (a directory)
 *   - <argv0_dir>/../prelude/<file>   (dev tree: bin/manticore → repo/prelude)
 *   - <argv0_dir>/prelude/<file>      (flat install next to the binary)
 *   - <argv0_dir>/../lib/prelude/<file>, <argv0_dir>/lib/prelude/<file>  (shipped under lib)
 * Returns "" when absent / unreadable — the prelude is REQUIRED (there is no
 * embedded copy any more), so lower_module turns that into a clean compile error,
 * exactly as a missing `lib/manticore_stdlib.o` already does.
 */
/**
 * {@see find_prelude_src}, but never throws: the libc `argv`/`fopen` bindings are
 * throwing stubs under the Zend cold-seed. "" means the prelude module provides
 * nothing, so nothing demands it.
 */
function prelude_src_or_empty(string $file): string
{
    try {
        return find_prelude_src($file);
    } catch (\Throwable $e) {
        return "";
    }
}

/**
 * Where {@see find_prelude_src} looks for `$file`, in order.
 *
 * @return string[]
 */
function prelude_candidates(string $file): array
{
    /** @var string[] $cands */
    $cands = [];
    $envDir = \getenv("MANTICORE_PRELUDE");
    if (\is_string($envDir) && $envDir !== "") {
        $cands[] = $envDir . "/" . $file;
    }
    // Compiler-relative candidates. self_dir() swallows the cold-seed throw (the
    // libc `argv` binding + `cstr_to_str` are absent under Zend) and answers ""
    // there, so MANTICORE_PRELUDE above stays the seed's resolution path.
    $selfDir = self_dir();
    if ($selfDir !== "") {
        $cands[] = $selfDir . "/../prelude/" . $file;
        $cands[] = $selfDir . "/prelude/" . $file;
        $cands[] = $selfDir . "/../lib/prelude/" . $file;
        $cands[] = $selfDir . "/lib/prelude/" . $file;
    }
    return $cands;
}

/** The prelude file the compiler reads for `$file` (the first readable candidate), or "". */
function find_prelude_path(string $file): string
{
    try {
        foreach (prelude_candidates($file) as $path) {
            if (\is_file($path)) {
                return $path;
            }
        }
    } catch (\Throwable $e) {
        return "";
    }
    return "";
}

function find_prelude_src(string $file): string
{
    foreach (prelude_candidates($file) as $path) {
        // `\file_get_contents` (global) works in BOTH worlds: PHP's builtin
        // under the Zend cold-seed (where the libc `read_file`/`file_exists`
        // bindings are empty stubs), and the stdlib implementation in the native
        // binary. Using the libc path here left the seed without any prelude fn
        // the compiler itself calls (explode) → `@manticore_explode` undefined.
        // ⚠ `@`, and it is load-bearing under the ZEND COLD SEED. A prelude file
        // that does not exist is normal — this loop probes four candidate
        // directories and `prelude_src_or_empty` treats "absent" as "not
        // demanded" — but php's file_get_contents WARNS on a missing path, and
        // php CLI warnings go to STDOUT, which here is the generated seed .ll.
        // clang then died on `2:1: error: expected top-level entity` pointing at
        // the warning text. The native build never saw it: its own
        // file_get_contents returns false silently.
        $src = @\file_get_contents($path);
        if ($src === false) {
            continue;
        }
        // Drop everything up to and including the opening `<?php` tag so the
        // remaining class source appends cleanly after the prelude's own header.
        $tag = \strpos($src, "<?php");
        if ($tag !== false) {
            $src = \substr($src, $tag + 5, \strlen($src) - ($tag + 5));
        }
        return $src;
    }
    return "";
}


/**
 * Write `$bytes` to `$path` via libc fopen/fwrite/fclose. Returns
 * true on success, false on any failure (open or write). Used to
 * stage IR for clang and the .o for cc.
 */
function write_file(string $path, string $bytes): bool
{
    $fp = fopen($path, "wb");
    if ($fp === null) {
        return false;
    }
    $n = \strlen($bytes);
    $w = fwrite($bytes, 1, $n, $fp);
    fclose($fp);
    return $w === $n;
}

/** Append one already-materialized chunk without reopening the whole output. */
function append_file_bytes(string $path, string $bytes): bool
{
    $fp = fopen($path, "ab");
    if ($fp === null) {
        return false;
    }
    $n = \strlen($bytes);
    $w = fwrite($bytes, 1, $n, $fp);
    fclose($fp);
    return $w === $n;
}

/** Copy a staged file in bounded chunks; never materialize the source file. */
function append_file_path(string $src, string $dst): bool
{
    // Never use file_get_contents here. In staged Emit the source is the complete
    // `.bodies` file and can be hundreds of MiB; the old FFI branch materialized
    // it as one headered compiler string exactly at the late-Emit peak. Use the
    // same raw libc buffer path in every mode, so the source is never resident as
    // a second PHP/Manticore string.
    $in = fopen($src, "rb");
    if ($in === null) {
        return false;
    }
    $out = fopen($dst, "ab");
    if ($out === null) {
        fclose($in);
        return false;
    }
    $buf = malloc(1048576);
    if ($buf === null) {
        fclose($in);
        fclose($out);
        return false;
    }
    $ok = true;
    while (true) {
        $n = fread($buf, 1, 1048576, $in);
        if ($n <= 0) {
            break;
        }
        if (fwrite_buf($buf, 1, $n, $out) !== $n) {
            $ok = false;
            break;
        }
    }
    free($buf);
    fclose($in);
    fclose($out);
    return $ok;
}

/**
 * `MANTICORE_DUMP_SOURCES=<path>` — write the compile unit's RESOLVED file list
 * and stop being the only thing that knows it.
 *
 * The manifest builder is what turns a manifest into a set of files: composer's
 * psr-4/psr-0/classmap roots, minus the manifest's excludes, minus composer's
 * own, minus the scripts that declare nothing, plus the entry. Nothing else can
 * reproduce that, which is exactly the problem when the build CRASHES: the one
 * tool that would name the site is the Zend front end
 * (`tools/compile_files_mir.php`, where a null against a typed parameter is a
 * TypeError with a stack trace instead of a SIGSEGV) and it takes a FILE LIST.
 * Reconstructing that list from the build log does NOT reproduce the build — it
 * misses the skips and the demand-loaded marking, so it fails on errors the real
 * build never sees.
 *
 * A demand-loaded path (declarations kept, top-level side effects dropped) is
 * written with a `D ` prefix so the driver can mark it the same way.
 *
 * @param string[] $paths
 */
function dump_resolved_sources(array $paths): void
{
    $out = \getenv("MANTICORE_DUMP_SOURCES");
    if ($out === false || $out === "") {
        return;
    }
    $buf = "";
    foreach ($paths as $p) {
        $norm = \rtrim($p, "/");
        $buf .= (isset(CompileArgs::$demandLoadedPaths[$norm]) ? "D " : "  ") . $p . "\n";
    }
    if (!write_file($out, $buf)) {
        dprint("build: could not write MANTICORE_DUMP_SOURCES to " . $out);
        return;
    }
    dprint("build: resolved " . (string)\count($paths) . " source file(s) -> " . $out);
}

/**
 * `MANTICORE_DUMP_TRAPS=<path>` — write the undefined-function trap names, one
 * per line, and stop being the only thing that knows them.
 *
 * The trap list IS the honest remaining-work list of a large build: every name
 * here compiled into a runtime throw instead of a link error, so the build looks
 * clean and the program dies on the first guarded call. Today it exists only as
 * one comma-joined line inside a build log nobody parses — symfony tier 4 printed
 * 83 names and the list survived exactly as long as the log did.
 *
 * @param string[] $names sorted trap names
 */
/**
 * Report the calls nothing defines — compiled into a runtime throw rather than
 * a link error ({@see \Compile\Mir\Passes\EmitLlvmCalls::emitCall}) — and refuse
 * a LIBRARY that carries one: its `.o` outlives this build and is linked by
 * every later program. Shared by the manifest build and the CLI `compile`.
 * False when the target must not be written.
 * @param string[] $traps
 */
function undefined_traps_ok(array $traps, bool $emitLibrary, string $output): bool
{
    if (\count($traps) === 0) { return true; }
    \sort($traps);
    dprint("build: undefined-function traps (" . (string)\count($traps) . "): " . \implode(", ", $traps));
    dump_undefined_traps($traps);
    if ($emitLibrary && !CompileArgs::$allowUndefinedTraps) {
        dprint("build: refusing to write " . $output
            . " with undefined-function traps (pass --allow-undefined-traps to override)");
        return false;
    }
    return true;
}

/** @param string[] $names */
function dump_undefined_traps(array $names): void
{
    $out = \getenv("MANTICORE_DUMP_TRAPS");
    if ($out === false || $out === "") {
        return;
    }
    $buf = "";
    foreach ($names as $n) {
        $buf .= $n . "\n";
    }
    if (!write_file($out, $buf)) {
        dprint("build: could not write MANTICORE_DUMP_TRAPS to " . $out);
        return;
    }
    dprint("build: wrote " . (string)\count($names) . " undefined-function trap name(s) -> " . $out);
}

/**
 * Heterogeneous return values across `assoc<string, mixed>` get
 * flattened to i64 by the self-host compiler today, so we stash the
 * parsed argv into typed static class properties instead of building
 * a return struct. Ugly but unambiguous.
 */
final class CompileArgs
{
    public static string $output = 'a.out';

    /** `--strict=shapes`: a declared array shape is closed (extra key = error). */
    public static bool $strictShapes = false;

    /** `--check`: stop after the front end, report every error, write nothing. */
    public static bool $checkOnly = false;

    /** `--all`: list undeclared names no reachable code uses (notes) too. */
    public static bool $showAllDiagnostics = false;

    /** `--strict=analyze` (alias `--analyze-strict`): analyzer errors fail the compile. */
    public static bool $strictAnalyze = false;

    /** @var string[] */
    public static array $files = [];

    /**
     * Memory mode from `--memory=<rc|arena|hybrid>`. Empty string means
     * the flag wasn't passed; the compiler falls back to env-var or
     * the `rc` default in {@see \Compile\Debug}.
     */
    public static string $memory = '';

    /**
     * Backend selection. Empty (default) and `mir` route through the
     * MIR pipeline + EmitLlvm — now the reference path. `ast` selects
     * the legacy AST Compiler, kept as a fallback.
     */
    public static string $backend = '';

    /** `--emit-asm`: the native backend writes text assembly for cc instead of its own object. */
    public static bool $emitAsm = false;

    /** `--os`: native backend target OS (linux|darwin); empty = the host. */
    public static string $targetOs = '';
    /** `--arch`: native backend target architecture (arm64|x86_64); empty = the host. */
    public static string $targetArch = '';

    /**
     * `dump-mir --prelude` includes the built-in Throwable / Exception
     * hierarchy in the dump. Off by default so golden snapshots stay
     * focused on user code.
     */
    public static bool $dumpPrelude = false;

    /**
     * `dump-mir --effects` annotates each op with its inferred memory
     * effect set and prints the per-function aggregate.
     */
    public static bool $dumpEffects = false;

    /**
     * clang optimization level for the emitted binary, set by `-O<level>`
     * (`0 1 2 3 s z`). Default `2` — optimized output. Use `-O0` for
     * readable/debuggable codegen (faster compile, no inlining/reordering).
     */
    public static string $optLevel = '2';

    /**
     * `--keep-ir` — write the intermediate `.ll`/`.o` next to the target
     * (`<output>.dbg.ll` / `<output>.dbg.o`) and leave them there instead of
     * staging them under a pid-derived /tmp path and deleting them. The one
     * way to read the IR of a manifest build; pairs with `-O0` for a binary
     * lldb can actually walk.
     */
    public static bool $keepIr = false;

    /** `-g` (native backend): full DWARF — subprograms and inlined frames; macOS runs dsymutil after the link. */
    public static bool $debugInfo = false;

    /** `--strip` (native backend): the linker drops local symbols and debug sections. */
    public static bool $strip = false;
    public static string $selfDirCache = "";
    public static bool $selfDirKnown = false;

    /**
     * `lower_module` returns right after SpillFreshBases — the MIR an ownership
     * analysis sees, before InsertMemoryOps. Set by `tools/ownflow_dump.php`.
     */
    public static bool $stopBeforeMemoryOps = false;

    /**
     * `-j<n>` — assemble the module as `n` independent objects through that many
     * concurrent `clang` processes ({@see \Compile\Mir\SplitModule}). `-j0`
     * picks from the host's core count. Unset means 1: ONE object, exactly what
     * every build did before.
     *
     * ⚠ OPT-IN ON PURPOSE, and the default must stay 1. `clang -O2` is the
     * largest single term in a build (64% of a user compile, ~49% of
     * `bin/build`) and is single threaded, so splitting is a large BUILD-TIME
     * win — examples/http/hello.php 4.6 s -> 2.0 s. But a part boundary is an
     * inlining boundary, and that costs the PRODUCED program: the compiler
     * built as 8 parts runs 43% slower than the same source built as one object
     * (hello_world 260 ms -> 372 ms), which then makes every later build slower
     * in turn. A microbenchmark misses this — fib.php measured 111.7 vs 110.5 ms
     * — because its hot loop is self-contained; a large program lives on
     * cross-module inlining.
     *
     * So: use it while iterating on a program you are about to run once, never
     * for an artifact whose own speed matters. `bin/build` deliberately does
     * not pass it.
     */
    public static int $jobs = 1;

    /** Below this much staged IR an application assembles as ONE translation unit. */
    public const AUTO_SPLIT_MIN_BYTES = 33554432;

    /** Staged IR per part when the split is automatic: clang peaks at ~15x its input. */
    public const AUTO_SPLIT_PART_BYTES = 10485760;

    /**
     * `--emit-library` — build a standalone library `.o` (no `@main`, no
     * stdlib linking; it declares the stdlib and is resolved at the final
     * link). With `--runtime` it is the bundled stdlib itself.
     */
    public static bool $emitLibrary = false;
    /** The cache file the last ffi_link_flags() answer came from ('' = probed). */
    public static string $linkFlagsCachePath = '';
    /** `clang --version`, asked once ({@see clang_id}). */
    public static string $clangId = '';

    /**
     * `--allow-undefined-traps` — permit a LIBRARY target to ship calls the
     * emitter compiled into a "Call to undefined function" throw
     * ({@see \Compile\Mir\Passes\EmitLlvm::$undefinedCalls}). Refused by
     * default: a prebuilt `.o` outlives the build that made it, so a throw stub
     * baked into `lib/manticore_stdlib.o` keeps failing long after the source is
     * fixed — the exact way a missed cold seed used to hide for a generation.
     *
     * The opt-out exists for the legitimate case: a library whose call sits
     * behind an `extension_loaded()` guard that never runs.
     */
    public static bool $allowUndefinedTraps = false;

    /**
     * Set by {@see compile_via_mir} when at least one bundled-stdlib extern
     * was injected into the module → CompileCommand links the prebuilt
     * `stdlib.o` at the cc step. Stays false for self-contained programs
     * (the compiler's own source defines the stdlib) so no duplicate symbols.
     */
    public static bool $linkStdlib = false;

    /** @var array<string, bool> classes imported from the RUNTIME library's
     *  `.sig` ({@see import_stdlib_types}) — php's own for reflection. */
    public static array $runtimeClassNames = [];

    /**
     * Native libraries this module's `#[Ffi\Library]` bindings need, captured
     * from {@see \Compile\Mir\Passes\EmitLlvm::$ffiLibs} right after emission
     * and resolved to `cc` tokens by {@see ffi_link_flags} at the link step.
     * Mirrors how `$linkStdlib` rides from the front end to the linker.
     * @var string[]
     */
    public static array $ffiLibs = [];

    /**
     * C symbols this module declared `extern_weak`, captured from
     * {@see \Compile\Mir\Passes\EmitLlvm::$weakSyms}. Drives Darwin's
     * `-Wl,-U,_<sym>` allowance so it cannot drift from the bindings.
     * @var string[]
     */
    public static array $weakSyms = [];

    /**
     * The stdlib `.sig`'s exported dynamic-call thunks (function => shape mask),
     * read with its declarations and handed to {@see \Compile\Mir\Passes\EmitLlvm::$stdlibDynf}.
     * @var array<string, int>
     */
    public static array $stdlibDynf = [];

    /**
     * The stdlib build's {@see \Compile\Mir\Passes\EmitLlvm::$dynfExports},
     * captured after emission for its `.sig`.
     * @var array<string, int>
     */
    public static array $dynfExports = [];

    /**
     * Bundled-stdlib signatures for declare-only extern injection, collected
     * by {@see \Cli\Commands\CompileCommand} (native path, where the libc file bindings work)
     * and consumed by {@see compile_via_mir}. NOT collected inside
     * compile_via_mir: that path also runs under the Zend bootstrap build
     * (`tools/compile_files_mir.php`), where `fopen` is a typed stub that
     * throws — so collection must stay on the native CLI path only.
     * @var \Parser\Ast\FunctionDecl[]
     */
    public static array $externDecls = [];

    /**
     * The refusal from the last `.sig` compatibility check, or "" when every
     * imported interface was accepted. {@see Sig::validateImport} has no error
     * channel of its own because its callers ({@see collect_stdlib_extern_decls},
     * the `build` library loop) return decl LISTS — and an empty list from a
     * rejected stdlib interface would read as "no stdlib", silently producing a
     * program that cannot resolve `strlen`. The build tail checks this instead.
     */
    public static string $sigError = '';

    /**
     * Type declarations imported from dependency `.sig`s, hydrated into
     * synthetic AST and handed to the lowering exactly as {@see $externDecls}
     * is for functions.
     * @var \Parser\Ast\ClassDecl[]
     */
    public static array $externClassDecls = [];

    /** @var array<string, \Compile\Mir\ExternClassMeta> */
    public static array $externClassMeta = [];

    /**
     * Paths composer autoloads ON DEMAND (psr-4 / psr-0 / classmap) rather than
     * `require`ing at bootstrap. php reads such a file only when a class lookup
     * resolves to it, so its top-level SIDE EFFECTS run then — or, for a class
     * nothing ever names, never at all.
     *
     * The eager whole-program model has no "then": {@see lower_module} flattens
     * every file's top level into one `__main`, which runs the lot at startup.
     * Only DECLARATIONS are hoisted from a path in this set ({@see
     * __mc_stmt_declares}); pure side effects are dropped.
     *
     * @var array<string,bool>
     */
    public static array $demandLoadedPaths = [];

    /** A `composer: true` build: `vendor/autoload.php` and composer's generated files are built in ({@see \Parser\IncludePath::isComposerGenerated}). */
    public static bool $composerBuild = false;

    /**
     * Files of an entry-mode application's own `src` roots. Their top-level
     * side effects run when the program `require`s them, not at startup:
     * a Laravel `routes/web.php` calls `Route::get()` on a facade nothing has
     * set yet when the eager model runs it ahead of the entry.
     *
     * @var array<string,bool>
     */
    public static array $lazyUnitPaths = [];

    /**
     * Manifest `allowUndefined`: glob patterns (`*`, case-insensitive) of undefined.* names that never
     * escalate past a warning. Set per application by `build`.
     *
     * @var string[]
     */
    public static array $allowUndefined = [];

    /** @var array<string, \Parser\Ast\Expr> */
    public static array $externConstants = [];

    /**
     * Whether the library being built exports ALL its types, the way a user
     * library does. False for a `runtime: true` library — the bundled stdlib.
     *
     * Most of the stdlib's classes are internal (`Runtime\Json\Parser`,
     * `Runtime\AsyncHook`) or compiler-owned (`stdClass`, which every module
     * registers for itself); exporting those would hand each program a second
     * definition of a class it already holds. The php classes it defines
     * (`HashContext`, `DeflateContext`, `InflateContext`) are exported alone
     * ({@see \Compile\Mir\Passes\LowerFromAst::$exportRuntimeTypes}) and every
     * program imports them ({@see collect_stdlib_extern_decls}).
     */
    public static bool $exportTypes = true;

    /** `--runtime` (CLI) — the library being built is the bundled stdlib. */
    public static bool $runtimeLibrary = false;
}

/**
 * `compile` / `build` without `--backend` use the native backend; `--backend=llvm` selects LLVM. A library
 * (`--emit-library`) is LLVM's by default until the native backend compiles modules separately. The `dump-*` commands keep
 * the LLVM front end.
 */
function apply_default_backend(): void
{
    // `compile --emit-library` alone stays LLVM: it cannot fall back once the native backend refused what it cannot hold
    if (CompileArgs::$backend === '' && !CompileArgs::$emitLibrary) {
        CompileArgs::$backend = 'native';
    }
}

/**
 * Copy a parsed compile option set (-o, -O, --memory, --backend, ...) onto
 * {@see CompileArgs}. Returns false (after a diagnostic) on a bad -O or --memory value.
 */
function apply_compile_args(\Cli\ParsedArgs $p): bool
{
    $optLevel = $p->value("O", "2");
    if ($optLevel !== "0" && $optLevel !== "1" && $optLevel !== "2" && $optLevel !== "3"
        && $optLevel !== "s" && $optLevel !== "z") {
        dprint("unknown -O level: " . $optLevel . " (expected 0|1|2|3|s|z)");
        return false;
    }
    $memory = $p->value("memory", "");
    // The self-host launcher selects the compiler's host allocation policy via
    // MANTICORE_MEMORY. A CLI flag remains an explicit per-build override; when
    // absent, propagate the environment selector into ApplyMemoryMode instead
    // of silently falling back to HYBRID. This is compiler policy only: the
    // target ABI and PHP COW semantics are unchanged.
    if ($memory === "") {
        $envMemory = \getenv('MANTICORE_MEMORY');
        if ($envMemory !== false && $envMemory !== '') {
            $memory = $envMemory;
        }
    }
    CompileArgs::$strictAnalyze = $p->flag("analyze-strict");
    foreach (\explode(",", $p->value("strict", "")) as $cat) {
        if ($cat === "") { continue; }
        if ($cat === "shapes") { CompileArgs::$strictShapes = true; }
        elseif ($cat === "analyze") { CompileArgs::$strictAnalyze = true; }
        else {
            dprint("unknown --strict category: " . $cat . " (expected shapes|analyze)");
            return false;
        }
    }
    CompileArgs::$output = $p->value("o", "a.out");
    CompileArgs::$files = $p->positional;
    CompileArgs::$memory = $memory;
    CompileArgs::$backend = $p->value("backend", "");
    CompileArgs::$emitAsm = $p->flag("emit-asm");
    CompileArgs::$targetOs = $p->value("os", "");
    CompileArgs::$targetArch = $p->value("arch", "");
    CompileArgs::$optLevel = $optLevel;
    CompileArgs::$dumpPrelude = $p->flag("prelude");
    CompileArgs::$dumpEffects = $p->flag("effects");
    if ($p->flag("emit-library")) { CompileArgs::$emitLibrary = true; }
    // `--runtime` with `--emit-library`: this library IS the bundled stdlib —
    // the manifest's `"runtime": true` — so it imports no stdlib declarations
    // and exports no types ({@see import_stdlib_decls}).
    if ($p->flag("runtime")) { CompileArgs::$runtimeLibrary = true; CompileArgs::$exportTypes = false; }
    if ($p->flag("allow-undefined-traps")) { CompileArgs::$allowUndefinedTraps = true; }
    if ($p->flag("keep-ir")) { CompileArgs::$keepIr = true; }
    CompileArgs::$debugInfo = $p->flag("g");
    CompileArgs::$strip = $p->flag("strip");
    if ($p->flag("check")) { CompileArgs::$checkOnly = true; }
    if ($p->flag("all")) { CompileArgs::$showAllDiagnostics = true; }
    $jobs = $p->value("j", "");
    if ($jobs !== "") {
        $jn = (int)$jobs;
        if ($jn < 0) {
            dprint("-j must be >= 0 (got " . $jobs . "); 0 = one job per core");
            return false;
        }
        CompileArgs::$jobs = $jn;
    }
    if (\strlen($memory) > 0) {
        if (!\Compile\Debug::applyMemoryMode($memory)) {
            dprint("unknown --memory value: " . $memory . " (expected rc|arena|hybrid)");
            return false;
        }
    }
    return true;
}

/**
 * Resolve the source list for a `compile` / `dump-llvm` invocation:
 *
 *   - explicit files on argv → read each from disk in order
 *   - a directory arg → recursive `*.php` scan of it
 *   - otherwise → read stdin
 *
 * Returns the source list (one entry per file, plus discovered
 * directory files) or null on IO error.
 *
 * @param string[] $files
 * @return string[]|null
 */
function resolve_sources(array $files): ?array
{
    if (\count($files) > 0) {
        /** @var string[] $out */
        $out = [];
        foreach ($files as $path) {
            // Directory arg → recursive *.php scan (the simple
            // `manticore compile src/` ergonomics). Multi-target
            // projects use the `manticore.json` manifest via `build`.
            if (is_directory($path)) {
                // Inline the recursive enumeration — going through
                // `directory_php_files()` loses the `string[]` element
                // type across the call boundary in self-host
                // pre-scan, surfacing as `fopen failed: P` (the first
                // byte of the path is read as a single-char string).
                $listPath = "/tmp/manticore_files_" . (string)getpid() . ".txt";
                system("find " . $path . " -name '*.php' -type f 2>/dev/null | sort > " . $listPath);
                $listContents = read_file_once($listPath);
                if ($listContents !== null) {
                    foreach (\explode("\n", $listContents) as $file) {
                        if (\strlen($file) === 0) {
                            continue;
                        }
                        $fileSrc = read_file($file);
                        if ($fileSrc === null) {
                            return null;
                        }
                        $out[] = $fileSrc;
                    }
                }
                continue;
            }
            $src = read_file($path);
            if ($src === null) {
                return null;
            }
            $out[] = $src;
        }
        return $out;
    }
    $stdin = read_stdin_source();
    if (\strlen($stdin) === 0) {
        dprint("no input: pass file(s) or a directory, or pipe to stdin");
        return null;
    }
    return [$stdin];
}

/**
 * Like {@see resolve_sources}, but keeps each file's PATH alongside its
 * contents so a diagnostic can point at the file the user actually named.
 * Returns a `SourceFile[]` (a typed-field object per file — an
 * `array<path,contents>` loses its element types across the self-host
 * boundary, same reason `resolve_sources` returns a flat `string[]`). null on
 * an IO error, `[]` when nothing was read.
 *
 * @param string[] $files
 * @return \Analyze\SourceFile[]|null
 */
function resolve_source_files(array $files): ?array
{
    /** @var \Analyze\SourceFile[] $out */
    $out = [];
    if (\count($files) > 0) {
        foreach ($files as $path) {
            if (is_directory($path)) {
                $listPath = "/tmp/manticore_afiles_" . (string)getpid() . ".txt";
                system("find " . $path . " -name '*.php' -type f 2>/dev/null | sort > " . $listPath);
                $listContents = read_file_once($listPath);
                if ($listContents !== null) {
                    foreach (\explode("\n", $listContents) as $file) {
                        if (\strlen($file) === 0) {
                            continue;
                        }
                        $fileSrc = read_file($file);
                        if ($fileSrc === null) {
                            return null;
                        }
                        $out[] = new \Analyze\SourceFile($file, $fileSrc);
                    }
                }
                continue;
            }
            $src = read_file($path);
            if ($src === null) {
                return null;
            }
            $out[] = new \Analyze\SourceFile($path, $src);
        }
        return $out;
    }
    $stdin = read_stdin_source();
    if (\strlen($stdin) === 0) {
        dprint("no input: pass file(s) or a directory, or pipe to stdin");
        return null;
    }
    $out[] = new \Analyze\SourceFile("<stdin>", $stdin);
    return $out;
}

/**
 * Front-end entry: parse + lower + emit via the MIR pipeline. The sole
 * backend (the legacy AST Compiler was removed — MIR is self-hosting).
 *
 * @param string[] $sources
 * @param string[] $paths parallel to $sources; used for diagnostics only
 */
function compile_with_backend(array $sources, array $paths = []): ?string
{
    return compile_via_mir($sources, $paths);
}

/**
 * Host OS sysname ("Darwin" / "Linux").
 *
 * Goes through `php_uname()`, the ONE primitive that exists in BOTH worlds: php's
 * own builtin while the compiler runs under the Zend cold seed, and the stdlib's
 * uname(2) wrapper in a native build. The calloc+uname FFI pair this used to call
 * is a STUB under Zend (an empty body with a `: \Ffi\Ptr` return type), so any
 * emitter reaching it killed `bin/compile` with
 * "Manticore\calloc(): Return value must be of type Ffi\Ptr, none returned".
 *
 * That stopped being hypothetical when the compiler's own source began demanding
 * fibers: `src/Runtime/AsyncHook.php` mentions `\Fiber`, so the demand gate turns
 * fibers on for the compiler itself, and the fiber preamble needs the host arch.
 * Routing through php_uname removes the hazard class — and with it the old
 * "never call host_os() from an emitter" rule.
 */
function host_os(): string
{
    return \php_uname('s');
}

/**
 * Host CPU arch, normalized to the codegen names ("arm64" / "x86_64").
 *
 * Same both-worlds reasoning as {@see host_os()} — and this one mattered more: it
 * hand-walked utsname with an OS-divergent field stride (Darwin's _SYS_NAMELEN 256
 * vs glibc/musl's _UTSNAME_LENGTH 65) to reach `machine`. php_uname('m') answers
 * that directly, under Zend and natively.
 *
 * The compile-time host==target assumption stands: the arch the compiler runs on IS
 * the arch it emits for (no cross-compile yet).
 */
function host_arch(): string
{
    $machine = \php_uname('m');
    if ($machine === 'arm64' || $machine === 'aarch64') {
        return 'arm64';
    }
    if ($machine === 'x86_64' || $machine === 'amd64') {
        return 'x86_64';
    }
    return $machine;
}

/**
 * Compile-time target OS family, one of "Darwin" / "Linux" (else the raw
 * sysname). The single source emitters branch on instead of re-deriving it
 * from host_os() at each site. Same host==target assumption as host_os().
 */
/**
 * The OS family a compile-time constant resolves for: the `--os` target of a cross compile (the native backend's
 * `--os linux` on macOS), else the build host. PHP_OS / PHP_OS_FAMILY and the host-divergent constants (FNM_*,
 * signals, sockets, errno) fold through it, so a cross-compiled binary carries its target's values.
 */
function compile_os_family(): string
{
    // the native backend's cross compile only: the LLVM path keeps the build host
    $t = CompileArgs::$backend === 'native' ? CompileArgs::$targetOs : '';
    return $t === 'linux' ? 'Linux' : ($t === 'darwin' ? 'Darwin' : target_os_family());
}

function target_os_family(): string
{
    $os = host_os();
    return \substr($os, 0, 6) === 'Darwin' ? 'Darwin'
        : (\substr($os, 0, 5) === 'Linux' ? 'Linux' : $os);
}

/**
 * Link flags of the measurement builds, appended at both link sites: the ASan
 * runtime (MANTICORE_ASAN=1), and on Darwin `-no_compact_unwind` for ASan /
 * MANTICORE_REF_QUARANTINE backtraces. Exceptions need nothing from the
 * linker: they never unwind ({@see \Compile\Runtime\ExceptionRuntime}).
 */
function debug_link_flags(): string
{
    return (\Compile\Debug::$asan ? " -fsanitize=address" : "") . ((\Compile\Debug::$asan || \Compile\Debug::$refQuarantine) && is_darwin() ? " -Wl,-no_compact_unwind" : "");
}

/** True when the compile target is Darwin/macOS. */
function is_darwin(): bool
{
    return \substr(host_os(), 0, 6) === 'Darwin';
}

// ── manticore.json manifest build (cargo-like targets) ────────────────────

/**
 * Recursively collect `*.php` under `$dir`, skipping any path that begins
 * with one of `$excludes`. Returns the file CONTENTS (compile order: find +
 * sort, so a `zzz_*` entry file lands last). IO errors on a single file drop
 * it.
 *
 * @param string[] $excludes
 * @return string[]
 */
/**
 * Prefix-match `$path` against a manifest `exclude` entry, with a leading `./`
 * meaning nothing on either side.
 *
 * The normalisation is the whole point. A VENDOR package's autoload root
 * arrives as `./vendor/name/src` — its base is `./vendor/name` — but the
 * PROJECT's own root arrives as bare `src`, because {@see composer_path_join}
 * drops a `.` base entirely. So `"exclude": ["./src"]` silently matched nothing
 * while the identical spelling worked for every vendor package, and a directory
 * the manifest plainly excluded was compiled anyway.
 */
function exclude_matches(string $path, string $ex): bool
{
    if (\strlen($ex) === 0) {
        return false;
    }
    $p = \str_starts_with($path, "./") ? \substr($path, 2) : $path;
    $e = \str_starts_with($ex, "./") ? \substr($ex, 2) : $ex;
    if (\strlen($e) === 0) {
        return false;
    }
    return \str_starts_with($p, $e);
}

/**
 * @param string[] $excludes
 * @return string[]
 */
function collect_php_sources(string $dir, array $excludes): array
{
    /** @var string[] $out */
    $out = [];
    $listPath = "/tmp/manticore_build_" . (string)getpid() . ".txt";
    system("find " . $dir . " -name '*.php' -type f 2>/dev/null | sort > " . $listPath);
    $contents = read_file_once($listPath);
    if ($contents === null) {
        return $out;
    }
    foreach (\explode("\n", $contents) as $path) {
        if (\strlen($path) === 0) {
            continue;
        }
        $skip = false;
        foreach ($excludes as $ex) {
            if (exclude_matches($path, $ex)) {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }
        $src = read_file($path);
        if ($src !== null) {
            $out[] = $src;
        }
    }
    return $out;
}

/**
 * Same as {@see collect_php_sources}, but returns each file's PATH alongside
 * its contents so a diagnostic (`parse failed` at line/col) can name the real
 * file. Kept parallel rather than replacing the plain-`string[]` version
 * because the self-host boundary loses the element types across a mixed
 * `array<path,contents>` shape — hence a typed `SourceFile[]`.
 *
 * @param string[] $excludes
 * @return \Analyze\SourceFile[]
 */
function collect_php_source_files(string $dir, array $excludes): array
{
    /** @var \Analyze\SourceFile[] $out */
    $out = [];
    $listPath = "/tmp/manticore_buildf_" . (string)getpid() . ".txt";
    system("find " . $dir . " -name '*.php' -type f 2>/dev/null | sort > " . $listPath);
    $contents = read_file_once($listPath);
    if ($contents === null) {
        return $out;
    }
    foreach (\explode("\n", $contents) as $path) {
        if (\strlen($path) === 0) {
            continue;
        }
        $skip = false;
        foreach ($excludes as $ex) {
            if (exclude_matches($path, $ex)) {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }
        $src = read_file($path);
        if ($src !== null) {
            $out[] = new \Analyze\SourceFile($path, $src);
        }
    }
    return $out;
}

/**
 * Join a composer base dir and a relative autoload path into a scan dir.
 * A "." / "" base collapses to the relative path; trailing slashes trimmed.
 */
function composer_path_join(string $base, string $rel): string
{
    $b = \rtrim($base, "/");
    $r = \rtrim($rel, "/");
    if ($b === "" || $b === ".") {
        return $r === "" ? "." : $r;
    }
    if ($r === "") {
        return $b;
    }
    return $b . "/" . $r;
}

/**
 * The sources named by one composer `autoload` block — psr-4 / psr-0 roots,
 * classmap entries, and `files` entries — each prefixed with `$base`.
 *
 * `files` entries used to be skipped, on the reasoning that their side effects
 * have no analogue in a compiled program. That reasoning missed what they are
 * mostly FOR: a `files` entry typically exists to DECLARE something that has no
 * class to autoload. symfony/deprecation-contracts is exactly one function in
 * exactly one `files` entry, and skipping it left every
 * `trigger_deprecation(...)` call in the dependency tree undefined at link time.
 * Whole-program AOT needs the declaration, so the file is compiled like any
 * other source.
 *
 * A returned path may be a FILE rather than a directory; collect_php_sources
 * handles both (its `find` accepts either).
 *
 * @param array<string,mixed> $autoload
 * @return string[]
 */
function composer_autoload_dirs(array $autoload, string $base): array
{
    /** @var string[] $out */
    $out = [];
    foreach (["psr-4", "psr-0"] as $key) {
        $map = isset($autoload[$key]) ? $autoload[$key] : [];
        foreach ($map as $paths) {
            if (\is_array($paths)) {
                foreach ($paths as $p) {
                    $out[] = composer_path_join($base, (string)$p);
                }
            } else {
                $out[] = composer_path_join($base, (string)$paths);
            }
        }
    }
    $cm = isset($autoload["classmap"]) ? $autoload["classmap"] : [];
    foreach ($cm as $p) {
        $out[] = composer_path_join($base, (string)$p);
    }
    $fl = isset($autoload["files"]) ? $autoload["files"] : [];
    foreach ($fl as $p) {
        $out[] = composer_path_join($base, (string)$p);
    }
    return $out;
}

/** @param string[] $allow */
function composer_package_selected(array $allow, string $name): bool
{
    if ($allow === []) {
        return true;
    }
    foreach ($allow as $wanted) {
        if ((string)$wanted === $name) {
            return true;
        }
    }
    return false;
}

/**
 * The `autoload.files` entries of a composer project, as a path set. These are
 * composer's BOOTSTRAP files: it `require`s each one on every request, so their
 * top-level statements genuinely run at program start.
 *
 * Every other autoload mechanism is DEMAND-driven — psr-4/psr-0 map a class
 * NAME to a file and classmap maps a declared symbol to one, so such a file is
 * read only when a class lookup resolves to it, and never otherwise.
 *
 * @param string[] $packageAllow
 * @return array<string,bool>
 */
function composer_autoload_file_entries(string $projRoot, bool $withVendor, array $packageAllow = []): array
{
    /** @var array<string,bool> $out */
    $out = [];
    $add = function (array $autoload, string $base) use (&$out): void {
        $fl = isset($autoload["files"]) ? $autoload["files"] : [];
        if (!\is_array($fl)) {
            return;
        }
        foreach ($fl as $p) {
            $out[\rtrim(composer_path_join($base, (string)$p), "/")] = true;
        }
    };
    $cjPath = $projRoot . "/composer.json";
    $cjSrc = file_exists($cjPath) ? read_file($cjPath) : null;
    if ($cjSrc !== null) {
        $cj = json_decode($cjSrc, true);
        if (\is_array($cj) && isset($cj["autoload"]) && \is_array($cj["autoload"])) {
            $add($cj["autoload"], $projRoot);
        }
    }
    if ($withVendor) {
        $lockPath = $projRoot . "/composer.lock";
        $lockSrc = file_exists($lockPath) ? read_file($lockPath) : null;
        if ($lockSrc !== null) {
            $lock = json_decode($lockSrc, true);
            $pkgs = (\is_array($lock) && isset($lock["packages"])) ? $lock["packages"] : [];
            foreach ($pkgs as $pkg) {
                if (!\is_array($pkg) || !isset($pkg["name"])) {
                    continue;
                }
                if (!composer_package_selected($packageAllow, (string)$pkg["name"])) {
                    continue;
                }
                if (isset($pkg["autoload"]) && \is_array($pkg["autoload"])) {
                    $add($pkg["autoload"], $projRoot . "/vendor/" . (string)$pkg["name"]);
                }
            }
        }
    }
    return $out;
}

/**
 * Could `$src` ever be reached by a DEMAND-driven autoload rule? Only if it
 * declares something a lookup can name. A file under a psr-4 root that declares
 * nothing at all is dead weight under php — composer resolves a class name to a
 * path, finds no such class, and nothing else ever reads the file.
 *
 * Compiling one is not merely wasteful, it is WRONG: `lower_module` flattens
 * every file's top level into `__main`, so a standalone script shipped inside a
 * package root RUNS AT STARTUP. symfony/expression-language ships
 * `Resources/bin/generate_operator_regex.php` under a psr-4 root mapped to `""`
 * — a CLI script ending in `echo '/'.implode('|', $regex).'/A';`. It executed
 * before the program's own entry, and its `$operator[$len - 1]` was the SIGSEGV
 * that stopped tier 2.
 *
 * Deliberately CONSERVATIVE: any occurrence of a declaration keyword anywhere in
 * the file — even in a comment or a closure — keeps the file. A false "keeps it"
 * costs a little compile time; a false "drops it" would lose a declaration, and
 * a version-guarded `if (…) { class X {} }` must never be mistaken for a script.
 */
/** Return SourceFile::path through a concrete typed receiver for self-host. */
function __mc_source_path(\Analyze\SourceFile $sf): string
{
    return $sf->path;
}

/** Return SourceFile::contents through a concrete typed receiver for self-host. */
function __mc_source_contents(\Analyze\SourceFile $sf): string
{
    return $sf->contents;
}

function __mc_source_may_declare(string $src): bool
{
    // A conservative literal scan is deliberately used here instead of the
    // regex engine. This function runs in the native self-host driver while it
    // is deciding which Composer files become input units; a false negative
    // silently erases a valid class, whereas a false positive only retains a
    // harmless extra declaration/script candidate. PHP declaration syntax always
    // contains one of these keyword-plus-space tokens, including final/abstract
    // classes and namespaced traits.
    return \str_contains($src, 'class ')
        || \str_contains($src, 'interface ')
        || \str_contains($src, 'trait ')
        || \str_contains($src, 'enum ')
        || \str_contains($src, 'function ');
}

/**
 * Composer library variant of the declaration filter. It parses the source so
 * words such as `class` inside SVG/HTML/template strings cannot keep a file
 * whose top-level `$this` would otherwise be flattened into `__main`. Any
 * parser ambiguity is conservative: retain the source rather than risk
 * dropping a declaration.
 */
function __mc_library_source_may_declare(string $src): bool
{
    try {
        $program = \Parser\Parser::parseSource($src);
        foreach ($program->statements as $stmt) {
            if (__mc_stmt_declares($stmt)) {
                return true;
            }
        }
        return false;
    } catch (\Throwable $e) {
        return true;
    }
}

/**
 * {@see __mc_stmt_declares} without `define()`: what a LAZY include unit hoists
 * to the top level. A class or function is declared for the whole program, but
 * a `define()` runs when its file does — hoisted, WordPress's xmlrpc.php
 * `define('XMLRPC_REQUEST', true)` ran in every request of a binary that never
 * includes it, and `wp_die()` answered in XML.
 */
function __mc_stmt_declares_code(\Parser\Ast\Stmt $s): bool
{
    $k = $s->kind;
    if ($k === 'Class' || $k === 'Function' || $k === 'UseDecl'
        || $k === 'Namespace' || $k === 'StaticLocal' || $k === 'Label') {
        return true;
    }
    if ($k === 'Expression') { return false; }
    foreach (__mc_stmt_children($s) as $c) {
        if (__mc_stmt_declares_code($c)) {
            return true;
        }
    }
    return false;
}

/**
 * Does this top-level statement DECLARE something, at any depth?
 *
 * The keep/drop test for a demand-loaded file ({@see CompileArgs::$demandLoadedPaths}).
 * Declarations must survive — the whole point of compiling the file — while a
 * pure side effect must not, because php would only ever run it at the moment
 * a class lookup pulled the file in.
 *
 * ★ The recursion is what makes this safe. A version guard wrapping a class
 * (`if (\PHP_VERSION_ID < 80000) { class Foo {} }`) is an `if`, and dropping
 * `if`s wholesale would silently delete the class — so the test is "contains a
 * declaration", never "is a declaration". The shape this DOES drop is the
 * dependency guard symfony writes at the top of a class file:
 *
 *     if (!interface_exists(LocaleAwareInterface::class)) { throw new \LogicException(…); }
 *
 * Seven files in the pinned corpus carry one. Compiled eagerly they threw
 * before the program's own entry ran — symfony/string's AsciiSlugger is what
 * stopped tier 2 once the SIGSEGV ahead of it was fixed.
 *
 * ⚠ A top-level `class_alias()` in a psr-4 file is a side effect and IS
 * dropped. Recorded rather than special-cased: the alias would have to become a
 * compile-time class synonym, which is its own piece of work.
 */
function __mc_stmt_declares(\Parser\Ast\Stmt $s): bool
{
    $k = $s->kind;
    if ($k === 'Expression' && $s instanceof \Parser\Ast\ExpressionStmt
        && $s->expr instanceof \Parser\Ast\CallExpr) {
        $fn = $s->expr->function;
        $p = \strrpos($fn, '\\');
        $bare = $p === false ? $fn : \substr($fn, $p + 1);
        if (\strtolower($bare) === 'define') {
            return true;
        }
    }
    if ($k === 'Class' || $k === 'Function' || $k === 'UseDecl'
        || $k === 'Namespace' || $k === 'StaticLocal' || $k === 'Label') {
        return true;
    }
    // A `const X = …;` at file scope is a declaration too. The parser models it
    // as an ExpressionStmt only for `define()`, which is a CALL — and a call is
    // exactly the side effect this drops, matching php: an unloaded file's
    // define() never runs either.
    foreach (__mc_stmt_children($s) as $c) {
        if (__mc_stmt_declares($c)) {
            return true;
        }
    }
    return false;
}

/**
 * Nested STATEMENTS of `$s` (not expressions) — enough for {@see
 * __mc_stmt_declares} to find a declaration wrapped in any control flow.
 *
 * @return \Parser\Ast\Stmt[]
 */
function __mc_stmt_children(\Parser\Ast\Stmt $s): array
{
    /** @var \Parser\Ast\Stmt[] $out */
    $out = [];
    $k = $s->kind;
    // ⚠ Every arm goes through the `__mc_as_*` accessors and never reads a
    // subclass field off the base `Stmt`: doing that SEGFAULTS the native
    // self-build while Zend compiles the same program fine (the trap the
    // top-level-return work already paid for). Bodies are `Block`s — their
    // statements live under `->statements` — except a SwitchArm's, which is a
    // plain array.
    if ($k === 'If') {
        $n = __mc_as_if($s);
        foreach ($n->then->statements as $x) {
            $out[] = $x;
        }
        foreach ($n->elseifs as $ei) {
            foreach ($ei->body->statements as $x) {
                $out[] = $x;
            }
        }
        if ($n->else !== null) {
            foreach ($n->else->statements as $x) {
                $out[] = $x;
            }
        }
    } elseif ($k === 'While') {
        foreach (__mc_as_while($s)->body->statements as $x) {
            $out[] = $x;
        }
    } elseif ($k === 'DoWhile') {
        foreach (__mc_as_dowhile($s)->body->statements as $x) {
            $out[] = $x;
        }
    } elseif ($k === 'For') {
        foreach (__mc_as_for($s)->body->statements as $x) {
            $out[] = $x;
        }
    } elseif ($k === 'Foreach') {
        foreach (__mc_as_foreach($s)->body->statements as $x) {
            $out[] = $x;
        }
    } elseif ($k === 'TryCatch') {
        $n = __mc_as_trycatch($s);
        foreach ($n->try->statements as $x) {
            $out[] = $x;
        }
        foreach ($n->catches as $c) {
            foreach ($c->body->statements as $x) {
                $out[] = $x;
            }
        }
        if ($n->finally !== null) {
            foreach ($n->finally->statements as $x) {
                $out[] = $x;
            }
        }
    } elseif ($k === 'Switch') {
        foreach (__mc_as_switch($s)->cases as $a) {
            foreach ($a->body as $x) {
                $out[] = $x;
            }
        }
    } elseif ($k === 'Namespace') {
        $n = __mc_as_namespace($s);
        if ($n->body !== null) {
            foreach ($n->body->statements as $x) {
                $out[] = $x;
            }
        }
    }
    return $out;
}

/**
 * Source directories of a composer project rooted at `$projRoot`: its own
 * `autoload` (composer.json) and — when `$withVendor` — every installed
 * package's `autoload` (composer.lock, rooted at `vendor/<name>/`). Whole-program
 * AOT needs every reachable declaration up front, so this eagerly unions the
 * autoload roots; the result feeds straight into {@see collect_php_sources}.
 * Deduplicated by path, order preserved.
 *
 * @param string[] $packageAllow
 * @return string[]
 */
function composer_source_dirs(string $projRoot, bool $withVendor, array $packageAllow = []): array
{
    /** @var string[] $dirs */
    $dirs = [];
    $cjPath = $projRoot . "/composer.json";
    $cjSrc = file_exists($cjPath) ? read_file($cjPath) : null;
    if ($cjSrc !== null) {
        $cj = json_decode($cjSrc, true);
        if (\is_array($cj) && isset($cj["autoload"]) && \is_array($cj["autoload"])) {
            foreach (composer_autoload_dirs($cj["autoload"], $projRoot) as $d) {
                $dirs[] = $d;
            }
        }
    }
    if ($withVendor) {
        $lockPath = $projRoot . "/composer.lock";
        $lockSrc = file_exists($lockPath) ? read_file($lockPath) : null;
        if ($lockSrc !== null) {
            $lock = json_decode($lockSrc, true);
            $pkgs = (\is_array($lock) && isset($lock["packages"])) ? $lock["packages"] : [];
            foreach ($pkgs as $pkg) {
                if (!\is_array($pkg) || !isset($pkg["name"])) {
                    continue;
                }
                if (!composer_package_selected($packageAllow, (string)$pkg["name"])) {
                    continue;
                }
                $pkgRoot = $projRoot . "/vendor/" . (string)$pkg["name"];
                if (isset($pkg["autoload"]) && \is_array($pkg["autoload"])) {
                    foreach (composer_autoload_dirs($pkg["autoload"], $pkgRoot) as $d) {
                        $dirs[] = $d;
                    }
                }
            }
        }
    }
    /** @var string[] $out */
    $out = [];
    /** @var array<string,bool> $seen */
    $seen = [];
    foreach ($dirs as $d) {
        if (!isset($seen[$d])) {
            $seen[$d] = true;
            $out[] = $d;
        }
    }
    return $out;
}

/**
 * The paths composer's own `autoload.exclude-from-classmap` takes OUT of each
 * package — the package author's statement that this code is not part of what
 * the package ships. 51 of the 99 packages in the symfony-demo corpus declare
 * it, almost always `/Test/` or `/Tests/`.
 *
 * Honouring it is not tidiness. A shipped-but-excluded `Test/` directory holds
 * PHPUnit test-case base classes, and PHPUnit is a DEV dependency that
 * `--no-dev` does not install — so whole-program AOT compiled
 * `ServiceLocatorTestCase extends TestCase` and the module failed on an
 * undefined `assertFalse`. Composer never loads those files; neither should we.
 *
 * Each pattern is scoped to the package that declared it (prefixed with its
 * root) rather than applied globally — one package saying `/Test/` says nothing
 * about another's, and over-EXCLUSION is a regression exactly as
 * over-inclusion is.
 *
 * @param string[] $packageAllow
 * @return string[]
 */
function composer_classmap_excludes(string $projRoot, bool $withVendor, array $packageAllow = []): array
{
    /** @var string[] $out */
    $out = [];
    $cjPath = $projRoot . "/composer.json";
    $cjSrc = file_exists($cjPath) ? read_file($cjPath) : null;
    if ($cjSrc !== null) {
        $cj = json_decode($cjSrc, true);
        if (\is_array($cj) && isset($cj["autoload"]) && \is_array($cj["autoload"])) {
            foreach (classmap_exclude_paths($cj["autoload"], $projRoot) as $p) {
                $out[] = $p;
            }
        }
    }
    if ($withVendor) {
        $lockPath = $projRoot . "/composer.lock";
        $lockSrc = file_exists($lockPath) ? read_file($lockPath) : null;
        if ($lockSrc !== null) {
            $lock = json_decode($lockSrc, true);
            $pkgs = (\is_array($lock) && isset($lock["packages"])) ? $lock["packages"] : [];
            foreach ($pkgs as $pkg) {
                if (!\is_array($pkg) || !isset($pkg["name"])) {
                    continue;
                }
                if (!composer_package_selected($packageAllow, (string)$pkg["name"])) {
                    continue;
                }
                $pkgRoot = $projRoot . "/vendor/" . (string)$pkg["name"];
                if (isset($pkg["autoload"]) && \is_array($pkg["autoload"])) {
                    foreach (classmap_exclude_paths($pkg["autoload"], $pkgRoot) as $p) {
                        $out[] = $p;
                    }
                }
            }
        }
    }
    return $out;
}

/**
 * One autoload block's `exclude-from-classmap` entries, each joined to the
 * package root. Composer writes them with surrounding slashes (`"/Test/"`), so
 * the separators are normalised to exactly one on each side.
 *
 * @param array<string,mixed> $autoload
 * @return string[]
 */
function classmap_exclude_paths(array $autoload, string $base): array
{
    /** @var string[] $out */
    $out = [];
    if (!isset($autoload["exclude-from-classmap"])) {
        return $out;
    }
    $ents = $autoload["exclude-from-classmap"];
    if (!\is_array($ents)) {
        return $out;
    }
    foreach ($ents as $ent) {
        $rel = \trim((string)$ent, "/");
        if ($rel === "") {
            continue;
        }
        $out[] = composer_path_join($base, $rel);
    }
    return $out;
}

/**
 * Parse every global-namespace function declaration under `$dir` (minus
 * `$excludes`) — the exported API of a library target, offered to dependent
 * applications as declare-only externs. Mirrors collect_stdlib_extern_decls
 * but scoped to a manifest library's source root.
 *
 * @param string[] $excludes
 * @return \Parser\Ast\FunctionDecl[]
 */
function collect_extern_decls_from_dir(string $dir, array $excludes): array
{
    /** @var \Parser\Ast\FunctionDecl[] $decls */
    $decls = [];
    foreach (collect_php_sources($dir, $excludes) as $src) {
        try {
            $program = Parser::parseSource($src);
        } catch (\Throwable $e) {
            continue;
        }
        foreach ($program->statements as $stmt) {
            if ($stmt->kind !== 'Function') {
                continue;
            }
            if (\strpos($stmt->decl->name, '\\') !== false) {
                continue;
            }
            $decls[] = $stmt->decl;
        }
    }
    return $decls;
}

/**
 * Compile a ready source list to `$output`. `$emitLibrary` true → assemble a
 * standalone `.o` (no @main, no link). Otherwise → object + link, appending
 * every path in `$linkObjs` (the dependency libraries' `.o`). Externs/typing
 * come from {@see CompileArgs::$externDecls}, set by the caller.
 *
 * `$linkFlags` carries extra `cc` link tokens (e.g. `-lz` from an extension's
 * native library); appended after the objects. `$withStdlib` true → the bundled
 * stdlib is the always-on runtime: its externs are injected (so any stdlib call
 * types + resolves) and `manticore_stdlib.o` is linked when actually used —
 * read from the INSTALLED lib/ via the argv0-relative finders, so a user
 * manifest gets the stdlib without listing it. Mirrors {@see \Cli\Commands\CompileCommand}.
 *
 * `$sigOnly` (a library with `--backend=native`): the front end and the `.sig`, no object; the native backend
 * does not compile a library's code yet.
 *
 * @param string[] $sources
 * @param string[] $linkObjs
 * @param string[] $paths
 */
function build_compile_module(
    array &$sources,
    string $output,
    bool $emitLibrary,
    array $linkObjs,
    string $linkFlags = '',
    bool $withStdlib = false,
    array $paths = [],
    bool $sigOnly = false
): int {
    CompileArgs::$emitLibrary = $emitLibrary;
    if ($emitLibrary) { CompileArgs::$backend = ''; }
    \Compile\Progress::counter('files', \count($sources), \count($sources));
    // Ensure the output directory exists — a fresh checkout has no `lib/` (it is
    // a build artifact), and clang/cc cannot create the parent on write. Covers
    // any manifest target dir, not just the stdlib's `lib/`.
    system("mkdir -p \"$(dirname \"" . $output . "\")\"");
    // Always-on stdlib runtime: merge its externs alongside any user-library
    // externs the caller already set — for an application AND for a library
    // target (every one but the stdlib itself, which passes $withStdlib false).
    // A library's `.o` is deliberately left unresolved and linked into the app
    // together with the stdlib, but an unresolved call is only an EXTERN
    // reference when it is declared: undeclared, the emitter compiled every
    // stdlib call a library's prelude bodies make (`__mir_str_offset_form` →
    // strcmp) into a `Call to undefined function` trap, and the trap preflight
    // below refused every library that touched one. The declarations carry no
    // bodies, so nothing is specialised from them; the strong stdlib symbol
    // still wins over any `linkonce_odr` prelude copy at link time.
    $splitLibrary = $emitLibrary && (int)(\getenv("MANTICORE_SPLIT_JOBS") ?: "0") >= 2;
    if (!import_stdlib_decls($emitLibrary, !($withStdlib || $splitLibrary))) { return 65; }
    $keep = CompileArgs::$keepIr;
    if (!$keep) {
        // A build killed mid-way (SIGTERM, a crash) leaves its staged IR and parts behind — 4 GB for
        // Laravel, 50 GB across a day of aborted runs. Every dir is named by its builder's pid, so one
        // whose pid is gone is nobody's: sweep them before staging ours. A live builder keeps its own,
        // and only entries owned by this user are touched.
        system('for f in /tmp/manticore_buildobj_*; do [ -e "$f" ] && [ -O "$f" ] || continue; p=${f#/tmp/manticore_buildobj_}; p=${p%%[.-]*}; kill -0 "$p" 2>/dev/null || rm -rf "$f"; done');
    }
    $base = $keep ? ($output . ".dbg") : ("/tmp/manticore_buildobj_" . (string)getpid());
    $llPath = $base . ".ll";
    // Stream function bodies by default. Keeping the complete module in one PHP
    // string made large Symfony/Doctrine modules retain every body and every
    // transient concatenation until clang started; g36 measured a 106.8 GiB
    // physical-footprint peak (91 GiB swapped) on the bounded 1,170-file target.
    // `MANTICORE_STREAM_IR=0|off` remains an explicit opt-out for small-module
    // debugging and preserves the old in-memory path when deliberately requested.
    $streamMode = \getenv('MANTICORE_STREAM_IR');
    $streamIr = $streamMode === false || ($streamMode !== ''
            && $streamMode !== '0' && $streamMode !== 'off');
    $module = lower_module($sources, null, $paths);
    if ($module === null) {
        dprint("build: front-end returned null for " . $output);
        return 65;
    }
    if (CompileArgs::$checkOnly) {
        return 0;
    }
    if ($sigOnly) {
        /** @var array<string, bool> $libs */
        $libs = [];
        /** @var array<string, bool> $weak */
        $weak = [];
        foreach ($module->functions as $fn) {
            if ($fn->ffiSymbol === null) { continue; }
            if ($fn->ffiLibrary !== '' && $fn->ffiLibrary !== 'c') { $libs[$fn->ffiLibrary] = true; }
            if ($fn->ffiWeak) { $weak[$fn->ffiSymbol] = true; }
        }
        if (!write_file($output . ".sig", Sig::emitModule($module, \array_keys($libs), \array_keys($weak)))) {
            dprint("build: cannot write " . $output . ".sig");
            return 73;
        }
        // an object of an earlier LLVM build does not belong to this interface (its layouts may differ)
        if (file_exists($output)) { @\unlink($output); }
        dprint("build: wrote " . $output . ".sig only: native programs compile the stdlib from source");
        return 0;
    }
    /** @var string[] $undefTraps */
    $undefTraps = [];
    try {
        $statT = \Compile\Stats::begin('EmitLlvm');
        $emit = new \Compile\Mir\Passes\EmitLlvm();
        $emit->emitLibrary = $emitLibrary;
        $emit->emitFiberAsm = $emitLibrary && \basename($output) === "manticore_stdlib.o";
        // A manifest build clears the source file, so without a name every library shared one helper token
        // and two libraries' hidden helpers (`__mc_spread_badkey_m<token>`) collided at link time.
        $emit->libIdentity = \basename($output);
        // The stdlib (a library that imports no stdlib) exports the dynamic-call
        // thunks every program used to build for itself; anything else uses them.
        $emit->exportDynf = $emitLibrary && !$withStdlib;
        $emit->stdlibDynf = CompileArgs::$stdlibDynf;
        if ($streamIr) {
            $emit->streamIrPath = $llPath;
        }
        // A library's `.sig` is written from $module AFTER emission, but emission
        // DRAINS $module->functions to release each body as it is emitted. Without
        // this snapshot Sig walks an empty table and the library ships a 155-byte
        // `.sig` with ZERO functions and zero classes (classes too: Sig decides what
        // to export by walking functions first). Dependents then import nothing and
        // link_stubs quietly stubs every call to 0 — a green-looking build that
        // reds the suite. Bodies are cleared in place; the signatures Sig reads
        // survive in the FunctionDef objects, so this keeps no body text alive.
        $sigFunctions = $emitLibrary ? $module->functions : [];
        $ir = $emit->emit($module);
        if ($emitLibrary) {
            $module->functions = $sigFunctions;
        }
        $cgErrors = $emit->cellGuardErrors();
        if (\count($cgErrors) > 0) {
            foreach ($cgErrors as $ce) {
                dprint($ce);
            }
            dprint(
                'manticore: MANTICORE_CELLGUARD=strict: ' . (string)\count($cgErrors)
                . ' raw word(s) stored into a cell channel — refusing to write the object'
            );
            return 70;
        }
        CompileArgs::$ffiLibs = \array_keys($emit->ffiLibs);
        CompileArgs::$weakSyms = \array_keys($emit->weakSyms);
        CompileArgs::$dynfExports = $emit->dynfExports;
        $undefTraps = \array_keys($emit->undefinedCalls);
        \Compile\Stats::step('EmitLlvm', $statT, \count($module->functions), -1);
        \Compile\Stats::line('IR: ' . (string)\strlen($ir) . ' bytes');
    } catch (\Throwable $e) {
        dprint("build: emit failed for " . $output . ": " . $e->getMessage());
        return 65;
    }
    if (\strlen($ir) === 0) {
        dprint("build: empty IR for " . $output);
        return 65;
    }
    // The streamed IR marker/file is now the complete application input for
    // clang. Keeping the typed Module and emitter alive across clang makes every
    // lowered class, signature cache and empty FunctionDef shell coexist with
    // the large LLVM translation unit. Release that compiler-only graph before
    // assembly/link. Libraries retain Module until their .sig is written below.
    if (!$emitLibrary) {
        $emit = null;
        $module = null;
        unset($sources, $paths);
    }
    // A call nothing defines compiled into a runtime throw rather than a link
    // error ({@see \Compile\Mir\Passes\EmitLlvmCalls::emitCall}). That is right
    // for a guarded `apcu_add`, and it is also exactly what a compiler ONE
    // GENERATION BEHIND its source produces for a name it does not know yet —
    // silently, which is why "this needed a cold seed" used to be discovered by
    // a crash instead of by the build. Name it, in a line a driver can parse.
    if (!undefined_traps_ok($undefTraps, $emitLibrary, $output)) { return 65; }
    // The staging path was selected before lowering/emission so streamed LLVM
    // can be written directly to the final .ll path. Under --keep-ir it sits next
    // to the target; otherwise it is pid-derived and removed after a successful
    // link. Staged files are deliberately left behind on failure.
    // Libraries keep one public `.o`/`.sig` pair. By default this remains the
    // historical single clang translation unit. When MANTICORE_SPLIT_JOBS is
    // explicitly set, split the IR into relocatable parts and merge them with
    // clang -r. This preserves the library artifact contract while avoiding
    // Clang's source-location ceiling on large vendor modules.
    if ($emitLibrary) {
        if ($keep && !$streamIr && !write_file($llPath, with_frame_pointers($ir))) {
            dprint("build: cannot write " . $llPath);
            return 73;
        }
        if ($keep) {
            dprint("build: kept IR " . $llPath);
        }
        $objs = assemble_ir($ir, $base, "");
        if (\count($objs) === 0) {
            dprint("build: clang -c (library) failed for " . $output);
            return 75;
        }
        if (\count($objs) === 1) {
            $rc = system("mv -f " . $objs[0] . " " . $output);
        } else {
            $objList = \implode(" ", $objs);
            $rc = system("clang -r " . $objList . " -o " . $output);
            \Compile\Stats::line(
                "  library: merged " . (string)\count($objs)
                . " relocatable objects"
            );
        }
        if ($rc !== 0) {
            dprint("build: library object merge failed for " . $output);
            return 75;
        }
        if (!$keep) {
            system(
                "rm -f " . $llPath . " " . $base . ".p*.ll " . $base . ".s*.ll " . $base . ".s*.o "
                . $base . ".p*.o " . $base . ".o"
            );
        }
        // Emit the module-interface .sig next to the object so dependents
        // import this library's exported symbols without re-parsing it.
        // The .sig carries this library's LINK requirements alongside its
        // symbols: a dependent's own module has no `#[Ffi\Library]` for a
        // wrapper that lives in here, so without them the library it calls is
        // simply never linked and link_stubs.sh quietly stubs the symbol to 0.
        if (!write_file(
            $output . ".sig",
            Sig::emitModule(
                $module,
                CompileArgs::$ffiLibs,
                CompileArgs::$weakSyms,
                CompileArgs::$dynfExports
            )
        )) {
            dprint("build: cannot write " . $output . ".sig");
            return 73;
        }
        return 0;
    }
    $objPath = $base . ".o";
    $objs = assemble_ir($ir, $base, "-ffunction-sections -fdata-sections", true);
    if ($objs === []) {
        dprint("build: assemble failed for " . $output);
        return 75;
    }
    $objList = \implode(" ", $objs);
    $linkExtra = "";
    foreach ($linkObjs as $obj) {
        $linkExtra = $linkExtra . " " . $obj;
    }
    if ($linkFlags !== "") {
        $linkExtra = $linkExtra . " " . $linkFlags;
    }
    $libs = CompileArgs::$ffiLibs;
    $weak = CompileArgs::$weakSyms;
    // Every dependency object contributes the libraries ITS bindings call and
    // the symbols it declared weak — they are emitted in that object, so this
    // module never names them.
    foreach ($linkObjs as $obj) {
        $depSig = read_file($obj . ".sig");
        if ($depSig === null) {
            continue;
        }
        $dl = Sig::libsFromJson($depSig);
        if ($dl !== null) {
            foreach ($dl as $l) {
                $libs[] = $l;
            }
        }
        $dw = Sig::weakFromJson($depSig);
        if ($dw !== null) {
            foreach ($dw as $w) {
                $weak[] = $w;
            }
        }
    }
    // Link the bundled stdlib.o when a stdlib function was actually referenced
    // (lower_module sets linkStdlib from the injected externs) — a program that
    // touches no stdlib function links nothing extra.
    // A linked library may reference the stdlib where this program does not
    // ({@see $withStdlib} above), so a program with library dependencies links
    // it too.
    if ($withStdlib && (CompileArgs::$linkStdlib || \count($linkObjs) > 0)) {
        $stdObj = find_stdlib_object();
        if ($stdObj !== "") {
            $linkExtra = $linkExtra . " " . $stdObj;
        }
        // Same requirements the single-file `compile` path picks up, from the
        // same place: the stdlib's own `.sig`.
        foreach (
            stdlib_sig_list(
                "libs",
                ["pcre2-8", "ssl", "crypto", "iconv"]
            ) as $l
        ) {
            $libs[] = $l;
        }
        foreach (
            stdlib_sig_list(
                "weak",
                [
                    "__errno_location",
                    "epoll_create1",
                    "epoll_ctl",
                    "epoll_wait",
                    "signalfd",
                ]
            ) as $w
        ) {
            $weak[] = $w;
        }
    }
    $preLib = $linkExtra;
    $tail = '';
    // Darwin's weak-undefined allowance, derived exactly as in CompileCommand.
    // This path carried NO -U flags at all before, which is a divergence that
    // only stayed invisible because link_stubs.sh defines what ld would reject.
    if (is_darwin()) {
        $tail = $tail . weak_undef_flags($weak) . darwin_export_flags();
    }
    // Drop what nothing reaches, as CompileCommand does. A split module pins its
    // linkonce_odr bodies per part (@llvm.compiler.used) and inlines copies of
    // them across parts, so without this the originals all stayed: the compiler
    // built in 8 parts came out 20.5 MB against 14.3 MB for one unit.
    // -lm as cmd_compile does: libm is separate on glibc/musl, and a manifest application that calls
    // floor/fmod/pow/... (Symfony's) fails to link without it. Darwin folds libm into libSystem.
    $tail = $tail . (is_darwin() ? " -Wl,-dead_strip" : " -Wl,--gc-sections -lm");
    // Under ThinLTO the -O2 work moves INTO the link, so the link is where the
    // cache pays: between self-host generations most modules are unchanged and
    // their backend output can be reused wholesale.
    $tail = $tail . thinlto_link_flags() . debug_link_flags() . pgo_link_flags();
    // Probed, not cached: a failed link here is usually the program's own
    // (an undefined symbol), and a retry would rerun the whole ThinLTO link.
    $linkExtra = $preLib . ffi_link_flags_probe($libs, $linkFlags) . $tail;
    // Link via the stub-generating tail: the bootstrap leaves native
    // FFI-boundary primitives (`manticore_rt_*`) undefined; they link-stub to
    // 0. Falls back to a plain cc when the helper isn't found.
    $stubs = find_link_stubs_script();
    $statT = \Compile\Stats::begin('link');
    $rc2 = build_link($stubs, $output, $objList, $linkExtra);
    \Compile\Stats::step('link', $statT, -1, -1);
    \Compile\Stats::dumpCounters();
    if ($rc2 !== 0) {
        dprint("build: link failed for " . $output);
        return 76;
    }
    if (!$keep) {
        system("rm -f " . $llPath . " " . $objPath . " " . $objList . " " . $base . ".p*.ll " . $base . ".s*.ll");
    }
    return 0;
}

function build_link(string $stubs, string $output, string $objList, string $linkExtra): int
{
    if ($stubs !== "") {
        return system("bash " . $stubs . " " . $output . " " . $objList . $linkExtra);
    }
    return system("cc " . $objList . $linkExtra . " -o " . $output);
}

/**
 * Locate tools/link_stubs.sh relative to argv[0] (or cwd). Returns "" when
 * absent (caller falls back to a plain link).
 */
function find_link_stubs_script(): string
{
    $rawSelf = argv(0);
    $self = \cstr_to_str($rawSelf);
    $slashAt = \strrpos($self, "/");
    if ($slashAt !== false && $slashAt >= 0) {
        $selfDir = \substr($self, 0, $slashAt);
        $c1 = $selfDir . "/../tools/link_stubs.sh";
        if (file_exists($c1)) {
            return $c1;
        }
        $c2 = $selfDir . "/tools/link_stubs.sh";
        if (file_exists($c2)) {
            return $c2;
        }
    }
    if (file_exists("tools/link_stubs.sh")) {
        return "tools/link_stubs.sh";
    }
    return "";
}

/**
 * Front-end for `--backend=mir`. Parse every source, merge their
 * top-level statements into one Program (module files first, entry
 * last — the order resolve_sources hands us), then run the
 * MIR pipeline once. Class / function decls from all files register in
 * the pre-pass; the entry's top-level code lowers into `__main` last.
 *
 * @param string[] $sources
 */
/**
 * Parse + run the full MIR pipeline (everything before EmitLlvm) over a
 * merged source list, returning the typed Module (or null on error). Shared
 * by compile_via_mir (→ LLVM IR) and DumpSigCommand (→ .sig). Externs/typing
 * come from {@see CompileArgs::$externDecls}.
 *
 * `$paths` is optional but STRONGLY recommended: it names each source so a
 * `parse failed` diagnostic points at the real file rather than swallowing
 * the location (a compile-time UX regression that hits hardest when the caller
 * passes `manticore.json` by mistake or one file in a 20-file manifest breaks).
 *
 * @param string[] $sources
 * @param string[] $paths parallel to $sources; used only for diagnostics
 */
/**
 * Absolute path for a source file, for `__FILE__`/`__DIR__`. php reports the
 * resolved path, so symlinks and `./` segments are collapsed; an unresolvable or
 * empty path stays as it came (the constants then read '', matching php for sources
 * with no file).
 */
function __mc_abs_source_path(string $path): string
{
    if ($path === '') {
        return '';
    }
    $real = \realpath($path);
    return $real === false ? $path : $real;
}

/**
 * The global slot name holding what `require`/`include` of `$path` evaluates
 * to. Keyed on the RESOLVED path so the two spellings a program reaches one
 * file by (`__DIR__ . '/x.php'` and `./x.php`) name the same slot — the same
 * normalisation `__FILE__` already gets. '' for a source with no path, which
 * simply has no slot.
 */
function __mc_include_slot(string $path, int $index): string
{
    $abs = __mc_abs_source_path($path);
    if ($abs === '') {
        return '';
    }
    // Derived from the source INDEX plus a sanitised tail of the path — no hash.
    //
    // This used to be substr(sha1($abs), 0, 16), which is correct everywhere
    // except the one place that matters: sha1() routes through OpenSSL's EVP,
    // and tools/link_stubs.sh stubs EVP_sha1 to `return 0` when linking the
    // SELF-HOSTED compiler. Inside that compiler every path hashed to the same
    // string, so every file shared one slot and the include case SEGFAULTED —
    // and only under self-host, which is why the normal suite stayed green and
    // the fixpoint gate caught it.
    //
    // The index makes it unique by construction (one compile, one list), so
    // there is no collision to reason about; the tail is only there to keep the
    // emitted IR readable.
    $tail = '';
    $n = \strlen($abs);
    $from = $n > 40 ? $n - 40 : 0;
    for ($i = $from; $i < $n; $i = $i + 1) {
        $c = $abs[$i];
        $ok = ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z')
            || ($c >= '0' && $c <= '9');
        $tail = $tail . ($ok ? $c : '_');
    }
    return '__mc_incl_' . (string)$index . '_' . $tail;
}

/**
 * What a non-entry file's top-level `return`s look like, as an int so no
 * nullable scalar is involved: 0 none, 1 only valueless, 2 at least one with a
 * value. Control flow is descended; a FUNCTION or CLASS declaration is NOT —
 * a `return` in there belongs to its own frame, not to the file.
 *
 * @param \Parser\Ast\Stmt[] $stmts
 */
function __mc_file_return_kind(array $stmts): int
{
    $kind = 0;
    foreach ($stmts as $s) {
        if ($s->kind === 'Return') {
            $here = __mc_as_return($s)->value === null ? 1 : 2;
            if ($here > $kind) {
                $kind = $here;
            }
            continue;
        }
        $sub = __mc_stmt_return_kind($s);
        if ($sub > $kind) {
            $kind = $sub;
        }
    }
    return $kind;
}

/**
 * {@see __mc_file_return_kind} for one statement's nested bodies.
 *
 * Recursion is direct rather than through a helper returning the child lists.
 * An `array` OF `Stmt[]` is a nested-element channel, and handing one back
 * across a call boundary erases the inner element type — the arrays came back
 * as values whose bits were read as a `Stmt`, which SIGBUS'd the Zend-seeded
 * compiler while the self-hosted build stayed green. Nothing here builds a
 * container it does not need.
 */
function __mc_stmt_return_kind(\Parser\Ast\Stmt $s): int
{
    $k = $s->kind;
    $kind = 0;
    if ($k === 'If') {
        $n = __mc_as_if($s);
        $kind = __mc_file_return_kind($n->then->statements);
        foreach ($n->elseifs as $arm) {
            $x = __mc_file_return_kind($arm->body->statements);
            if ($x > $kind) {
                $kind = $x;
            }
        }
        if ($n->else !== null) {
            $x = __mc_file_return_kind($n->else->statements);
            if ($x > $kind) {
                $kind = $x;
            }
        }
        return $kind;
    }
    if ($k === 'While') {
        return __mc_file_return_kind(__mc_as_while($s)->body->statements);
    }
    if ($k === 'DoWhile') {
        return __mc_file_return_kind(__mc_as_dowhile($s)->body->statements);
    }
    if ($k === 'For') {
        return __mc_file_return_kind(__mc_as_for($s)->body->statements);
    }
    if ($k === 'Foreach') {
        return __mc_file_return_kind(__mc_as_foreach($s)->body->statements);
    }
    if ($k === 'TryCatch') {
        $n = __mc_as_trycatch($s);
        $kind = __mc_file_return_kind($n->try->statements);
        foreach ($n->catches as $c) {
            $x = __mc_file_return_kind($c->body->statements);
            if ($x > $kind) {
                $kind = $x;
            }
        }
        if ($n->finally !== null) {
            $x = __mc_file_return_kind($n->finally->statements);
            if ($x > $kind) {
                $kind = $x;
            }
        }
        return $kind;
    }
    if ($k === 'Switch') {
        foreach (__mc_as_switch($s)->cases as $arm) {
            $x = __mc_file_return_kind($arm->body);
            if ($x > $kind) {
                $kind = $x;
            }
        }
        return $kind;
    }
    if ($k === 'Namespace') {
        $n = __mc_as_namespace($s);
        if ($n->body !== null) {
            return __mc_file_return_kind($n->body->statements);
        }
        return 0;
    }
    return 0;
}

function __mc_as_if(\Parser\Ast\IfStmt $s): \Parser\Ast\IfStmt
{
    return $s;
}

function __mc_as_while(\Parser\Ast\WhileStmt $s): \Parser\Ast\WhileStmt
{
    return $s;
}

function __mc_as_dowhile(\Parser\Ast\DoWhileStmt $s): \Parser\Ast\DoWhileStmt
{
    return $s;
}

function __mc_as_for(\Parser\Ast\ForStmt $s): \Parser\Ast\ForStmt
{
    return $s;
}

function __mc_as_foreach(\Parser\Ast\ForeachStmt $s): \Parser\Ast\ForeachStmt
{
    return $s;
}

function __mc_as_trycatch(\Parser\Ast\TryCatchStmt $s): \Parser\Ast\TryCatchStmt
{
    return $s;
}

function __mc_as_switch(\Parser\Ast\SwitchStmt $s): \Parser\Ast\SwitchStmt
{
    return $s;
}

function __mc_as_namespace(\Parser\Ast\NamespaceStmt $s): \Parser\Ast\NamespaceStmt
{
    return $s;
}

function __mc_as_return(\Parser\Ast\ReturnStmt $s): \Parser\Ast\ReturnStmt
{
    return $s;
}

function __mc_as_arraylit(\Parser\Ast\ArrayLit $e): \Parser\Ast\ArrayLit
{
    return $e;
}

/**
 * A pure DATA file: its whole top level is `return <literal>` — an array of
 * scalars, at any depth. Such a file declares nothing, so the demand-loaded
 * filter took it for a script and dropped it, yet code reaches it by `require`
 * for its value: symfony/polyfill-mbstring's `Resources/unidata/*.php` case
 * tables, where every `require` then answered false and mb_strtolower changed
 * nothing. Evaluating a literal has no side effect, so running it at startup
 * (the include-slot store) is indistinguishable from php's lazy require.
 */
function __mc_source_is_data_file(string $src): bool
{
    if (!\str_contains($src, 'return')) {
        return false;
    }
    try {
        $program = \Parser\Parser::parseSource($src);
    } catch (\Throwable $e) {
        return false;
    }
    $ret = null;
    foreach ($program->statements as $s) {
        if ($s instanceof \Parser\Ast\ReturnStmt && $ret === null) {
            $ret = $s;
        } elseif ($s->kind !== 'Namespace' && $s->kind !== 'UseDecl') {
            return false;
        }
    }
    return $ret !== null && __mc_stmt_is_pure_return($ret);
}

/** A top-level `return <pure expr>`: evaluating it at startup is unobservable. */
function __mc_stmt_is_pure_return(\Parser\Ast\Stmt $s): bool
{
    if (!($s instanceof \Parser\Ast\ReturnStmt)) {
        return false;
    }
    $v = __mc_as_return($s)->value;
    return $v instanceof \Parser\Ast\Expr && __mc_expr_is_pure($v);
}

/**
 * Evaluating `$e` has no side effect: literals, arrays of pure, `.`/arith of
 * pure, constants, `X::class` / `X::CONST`, magic constants, and closure /
 * arrow-fn literals WITHOUT a `use` clause (creating one is unobservable; a
 * `use ($x)` captures a variable, so it is not pure).
 */
function __mc_expr_is_pure(\Parser\Ast\Expr $e): bool
{
    $k = $e->kind;
    if ($k === 'StringLiteral' || $k === 'IntLiteral' || $k === 'FloatLiteral'
        || $k === 'BoolLiteral' || $k === 'NullLiteral' || $k === 'Identifier'
        || $k === 'MagicConstant' || $k === 'StaticAccess' || $k === 'ArrowFn') {
        return true;
    }
    if ($e instanceof \Parser\Ast\Closure) {
        return \count($e->uses) === 0;
    }
    if ($e instanceof \Parser\Ast\BinaryOp) {
        $op = $e->op;
        return ($op === '.' || $op === '+' || $op === '-' || $op === '*')
            && __mc_expr_is_pure($e->left) && __mc_expr_is_pure($e->right);
    }
    if ($k !== 'ArrayLit' || !($e instanceof \Parser\Ast\ArrayLit)) {
        return false;
    }
    foreach (__mc_as_arraylit($e)->elements as $el) {
        if ($el->byRef) {
            return false;
        }
        $key = $el->key;
        if ($key instanceof \Parser\Ast\Expr && !__mc_expr_is_pure($key)) {
            return false;
        }
        if (!__mc_expr_is_pure($el->value)) {
            return false;
        }
    }
    return true;
}

/**
 * The native backend's `require` / `include` value (EmitLlvm builds the same chain as IR: `biRequireValue`):
 * `__mc_incl_resolve($path, $required)` compares the resolved path with every compile unit — a unit with no
 * top-level return answers int(1), a lazy unit runs its function, a returning one reads its value slot — and hands
 * any other path to the run-time data-file reader. MirFixups points the parser's `__mc_require_value` at it.
 *
 * @param array<string, string> $slots resolved path → value-slot global ('' = no return)
 * @param array<string, string> $units resolved path → the function running that file on its first `require`
 */
function __mc_native_incl_resolve(array $slots, array $units): \Parser\Ast\Stmt
{
    $sp = new \Parser\Ast\Span(0, 0);
    $k = \Parser\Ast\Expr::variable('k', $sp);
    $s = \Parser\Ast\Expr::variable('s', $sp);
    $stmts = [
        \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign($s, \Parser\Ast\Expr::cast('string', \Parser\Ast\Expr::variable('p', $sp), $sp), $sp), $sp),
        \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign(\Parser\Ast\Expr::variable('r', $sp), \Parser\Ast\Expr::call('realpath', [$s], $sp, true), $sp), $sp),
        \Parser\Ast\Stmt::expression(\Parser\Ast\Expr::assign($k, \Parser\Ast\Expr::ternary(\Parser\Ast\Expr::binary('===', \Parser\Ast\Expr::variable('r', $sp),
            \Parser\Ast\Expr::bool(false, $sp), $sp), $s, \Parser\Ast\Expr::variable('r', $sp), $sp), $sp), $sp),
    ];
    // one flat `if ($k === '<path>') return …;` per slot: a ternary nested once per included file of the program (symfony-app's
    // thousands) recursed that deep in every pass and the lowering, and overflowed the native lowering's stack
    foreach ($slots as $abs => $slot) {
        $abs = (string)$abs;
        $hit = $slot === '' ? \Parser\Ast\Expr::call('__mir_to_cell', [\Parser\Ast\Expr::int(1, $sp)], $sp)
            : (isset($units[$abs]) ? \Parser\Ast\Expr::call($units[$abs], [], $sp, true)
                : \Parser\Ast\Expr::arrayAccess(\Parser\Ast\Expr::variable('GLOBALS', $sp), \Parser\Ast\Expr::string($slot, $sp), $sp));
        $stmts[] = \Parser\Ast\Stmt::if_(\Parser\Ast\Expr::binary('===', $k, \Parser\Ast\Expr::string($abs, $sp), $sp),
            new \Parser\Ast\Block([\Parser\Ast\Stmt::return_($hit, $sp)]), [], null, $sp);
    }
    $stmts[] = \Parser\Ast\Stmt::return_(\Parser\Ast\Expr::call('__mc_require_runtime', [$s, \Parser\Ast\Expr::variable('req', $sp)], $sp, true), $sp);
    $body = new \Parser\Ast\Block($stmts);
    $params = [
        new \Parser\Ast\Param('p', 'mixed', null, false, false, '', false, [], $sp),
        new \Parser\Ast\Param('req', 'int', null, false, false, '', false, [], $sp),
    ];
    return \Parser\Ast\Stmt::function_(new \Parser\Ast\FunctionDecl('__mc_incl_resolve', $params, 'mixed', $body, $sp), $sp);
}

/**
 * Rewrite every top-level `return` of a NON-ENTRY file into "store the value,
 * then jump past the rest of this file".
 *
 * php's `return` in an included file ends THAT FILE and hands a value back; the
 * including script carries on. Whole-program AOT flattens every file's
 * top-level statements into one `__main` with the entry last, so a surviving
 * `return` ends the PROGRAM instead — and the entry, which is last, never runs.
 * Dropping the statement (what this used to do for a bare top-level `return`)
 * is wrong in the other direction: the rest of the file then runs when php
 * would have skipped it.
 *
 * A jump to a label at the file's end is both. The statements stay in `__main`,
 * so top-level variables keep sharing one scope exactly as php's include does —
 * which is why this is a jump and not a synthetic per-file function.
 *
 * @param \Parser\Ast\Stmt[] $stmts
 * @return \Parser\Ast\Stmt[]
 */
function __mc_rewrite_file_returns(array $stmts, string $slot, string $label): array
{
    /** @var \Parser\Ast\Stmt[] $out */
    $out = [];
    foreach ($stmts as $s) {
        if ($s->kind === 'Return') {
            $ret = __mc_as_return($s);
            // A `return;` with NO value is not the same as never returning:
            // php's `require` of a file that RAN a bare `return` evaluates to
            // NULL, while a file that fell off its end gives int(1). Storing
            // NULL at the return site keeps both, because the store only
            // executes on the path that actually returned.
            $retVal = $ret->value === null
                ? \Parser\Ast\Expr::null($s->span)
                : $ret->value;
            if ($slot !== '') {
                $out[] = \Parser\Ast\Stmt::expression(
                    \Parser\Ast\Expr::assign(
                        \Parser\Ast\Expr::arrayAccess(
                            \Parser\Ast\Expr::variable('GLOBALS', $s->span),
                            \Parser\Ast\Expr::string($slot, $s->span),
                            $s->span,
                        ),
                        // Boxed on the way in for the same reason the reader is
                        // typed cell: the slot holds an array, a closure or a
                        // scalar interchangeably.
                        \Parser\Ast\Expr::call('__mir_to_cell', [$retVal], $s->span),
                        $s->span,
                    ),
                    $s->span,
                );
            }
            $out[] = new \Parser\Ast\GotoStmt($label, $s->span);
            continue;
        }
        $out[] = __mc_rewrite_stmt_returns($s, $slot, $label);
    }
    return $out;
}

/** One statement rebuilt with its nested statement lists rewritten. */
function __mc_rewrite_stmt_returns(\Parser\Ast\Stmt $s, string $slot, string $label): \Parser\Ast\Stmt
{
    // As in __mc_stmt_return_kind: every subclass field is read behind a
    // concrete parameter type, never off the base `Stmt`. Read off the base
    // (which declares only kind/span) a field resolves by the wrong offset
    // under the self-host and SEGFAULTS THE COMPILER, while Zend — where the
    // same access is dynamic — compiles the identical program without
    // complaint. Same rule, and the same reason, as foldGuard's typed dispatch.
    $k = $s->kind;
    if ($k === 'If') {
        $n = __mc_as_if($s);
        $elseifs = [];
        foreach ($n->elseifs as $arm) {
            $elseifs[] = new \Parser\Ast\ElseIfArm(
                $arm->condition,
                new \Parser\Ast\Block(__mc_rewrite_file_returns($arm->body->statements, $slot, $label)),
            );
        }
        $else = $n->else === null ? null
            : new \Parser\Ast\Block(__mc_rewrite_file_returns($n->else->statements, $slot, $label));
        return \Parser\Ast\Stmt::if_(
            $n->condition,
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->then->statements, $slot, $label)),
            $elseifs,
            $else,
            $s->span,
        );
    }
    if ($k === 'While') {
        $n = __mc_as_while($s);
        return \Parser\Ast\Stmt::while_(
            $n->condition,
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->body->statements, $slot, $label)),
            $s->span,
        );
    }
    if ($k === 'DoWhile') {
        $n = __mc_as_dowhile($s);
        return \Parser\Ast\Stmt::doWhile(
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->body->statements, $slot, $label)),
            $n->condition,
            $s->span,
        );
    }
    if ($k === 'For') {
        $n = __mc_as_for($s);
        return \Parser\Ast\Stmt::for_(
            $n->init,
            $n->condition,
            $n->update,
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->body->statements, $slot, $label)),
            $s->span,
        );
    }
    if ($k === 'Foreach') {
        $n = __mc_as_foreach($s);
        return \Parser\Ast\Stmt::foreach_(
            $n->expr,
            $n->key,
            $n->value,
            $n->valueByRef,
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->body->statements, $slot, $label)),
            $s->span,
        );
    }
    if ($k === 'TryCatch') {
        $n = __mc_as_trycatch($s);
        $catches = [];
        foreach ($n->catches as $c) {
            $catches[] = new \Parser\Ast\CatchClause(
                $c->types,
                $c->name,
                new \Parser\Ast\Block(__mc_rewrite_file_returns($c->body->statements, $slot, $label)),
            );
        }
        // The `finally` body is left ALONE: php forbids jumping out of one, so
        // a `return` there is not this transform's to move.
        return \Parser\Ast\Stmt::tryCatch(
            new \Parser\Ast\Block(__mc_rewrite_file_returns($n->try->statements, $slot, $label)),
            $catches,
            $n->finally,
            $s->span,
        );
    }
    if ($k === 'Switch') {
        $n = __mc_as_switch($s);
        $cases = [];
        foreach ($n->cases as $arm) {
            $cases[] = new \Parser\Ast\SwitchArm(
                $arm->value,
                __mc_rewrite_file_returns($arm->body, $slot, $label),
            );
        }
        return \Parser\Ast\Stmt::switch_($n->expr, $cases, $s->span);
    }
    if ($k === 'Namespace') {
        $n = __mc_as_namespace($s);
        $body = $n->body === null ? null
            : new \Parser\Ast\Block(__mc_rewrite_file_returns($n->body->statements, $slot, $label));
        return \Parser\Ast\Stmt::namespace_($n->name, $body, $s->span);
    }
    return $s;
}

/**
 * @param string[] $sources file contents, parallel to `$paths`
 * @param string[] $paths
 */
function lower_module(array &$sources, ?\Analyze\MirDiags $collect = null, array $paths = []): ?\Compile\Mir\Module
{
    $stmts = [];
    $diag = new \Compile\Diagnostics();
    $aliases = [];
    $docs = [];
    $statT = \Compile\Stats::now();
    $srcBytes = 0;
    foreach ($sources as $source) {
        $srcBytes = $srcBytes + \strlen($source);
    }
    \Compile\Stats::line(
        'input: ' . (string)\count($sources) . ' file(s), '
        . (string)$srcBytes . ' bytes'
    );
    // Every file's top-level statements are flattened into ONE `__main`, entry
    // last. A top-level `return` in any file BEFORE the entry is an
    // include-return — the value `require` hands back — and it must not
    // terminate the program. This is not an edge case: composer's
    // `vendor/autoload.php` returns the loader, and every `require`d DATA file
    // (symfony/string's width tables, polyfill-intl-normalizer's unidata) is
    // one `return [...]` of a few thousand entries. Flattened, the FIRST of
    // them ended the program before the entry ran a single statement, with its
    // truncated array pointer as the exit status.
    //
    // `require` is already a no-op here, so its value has no consumer: drop
    // these returns outright. The ENTRY's own `return` is kept — it ends the
    // script, which a mid-flatten one must not — but its VALUE is discarded too
    // ({@see \Compile\Mir\Passes\EmitLlvmModule::emitReturn}): php CLI does not
    // make a top-level return the exit status. Hence the test is "not the last
    // source": position decides whether the statement survives, not its value.
    $lastIdx = \count($sources) - 1;
    /** @var array<string, string> resolved path → value-slot global name */
    $includeSlots = [];
    /** @var array<string, string> $lazyUnitDone */
    $lazyUnitDone = [];
    /** @var array<string, string> resolved path → function that runs the file on its first `require` */
    $includeUnits = [];
    // Compute all source-wide lexical metadata before releasing raw source
    // strings during the parse loop. lower_module receives a copy-on-write
    // source array, so clearing an element releases its bytes here without
    // changing the build command's inputs or the build-cache key.
    $statT = \Compile\Stats::begin('prelude-demand (re-lex)');
    $demand = new \Compile\Mir\PreludeDemand($sources);
    \Compile\Stats::step('prelude-demand (re-lex)', $statT, -1, -1);
    $statT = \Compile\Stats::begin('parse');
    $ownFns = [];
    $walkerRoots = [];
    $walkerDynamic = false;
    $fetchObjectClass = false;
    $usesMysqli = $demand->mentionsPrefix('mysqli');
    foreach ($sources as $i => $source) {
        try {
            // The path travels with the source so `__FILE__`/`__DIR__` fold to it at
            // parse time — statements are flattened across every file right below,
            // which loses the per-file identity for good.
            $program = Parser::parseSource(
                $source,
                __mc_abs_source_path(isset($paths[$i]) ? $paths[$i] : ''),
                true,
            );
        } catch (\Throwable $e) {
            $where = __mc_abs_source_path(isset($paths[$i]) ? $paths[$i] : '');
            if ($where === '') {
                $where = "<source>";
            }
            $tolErrors = [];
            try {
                $tolErrors = Parser::parseTolerant($source, $where, false, false)->errors;
            } catch (\Throwable $te) {
            }
            foreach ($tolErrors as $pe) {
                $diag->add('error', 'parse.error', $pe->reason !== '' ? $pe->reason : $pe->getMessage(), $where, $pe->errLine, $pe->column);
            }
            if (\count($tolErrors) === 0) {
                $pl = $e instanceof \Parser\ParseError ? $e->errLine : 0;
                $pc = $e instanceof \Parser\ParseError ? $e->column : 0;
                $diag->add('error', 'parse.error', $e instanceof \Parser\ParseError && $e->reason !== '' ? $e->reason : $e->getMessage(), $where, $pl, $pc);
            }
            continue;
        }
        foreach (\Compile\Mir\PreludeDemand::definedFunctions($source) as $fn) {
            $ownFns[$fn] = true;
        }
        // Literal class-existence guards are compile-time facts once Composer
        // declarations are in the module. They must not disable the precise
        // walker reachability pass: Symfony’s generated tier roots contain many
        // such guards, while the genuinely open cases use a runtime name.
        // `$cls::make()` / `$cls::$m()` runs a static method of a class named at run time,
        // whose `new static` instantiates a class no literal names.
        if (preg_match("/\\bnew\\s+\\$/", $source)
            || preg_match("/\\$[A-Za-z_][A-Za-z0-9_]*::\\$?[A-Za-z_][A-Za-z0-9_]*\\s*\\(/", $source)
            || preg_match("/\\bunserialize\\s*\\(/", $source)
            || preg_match("/ReflectionClass|class_alias/", $source)
            // PDO's FETCH_CLASS / fetchObject instantiate the class named by a run-time string
            // (`new $cls` in the pdo prelude, which this scan never reads).
            || preg_match("/FETCH_CLASS|fetchObject/", $source)
            || preg_match("/(class_exists|interface_exists|trait_exists|enum_exists)\\s*\\(\\s*\\$/", $source)) {
            $walkerDynamic = true;
        }
        // mysqli's fetch_object allocates (without its constructor) an object of the class the program names: a literal class
        // roots just that class, no class argument needs nothing (stdClass), anything else leaves reachability open.
        // A program that never names mysqli has no fetch_object of its own to answer for.
        $nFo = $usesMysqli ? preg_match_all("/fetch_object\\s*\\(/i", $source) : 0;
        if ($nFo > 0) {
            preg_match_all("/(->|_)?fetch_object\\s*\\(([^()]*)\\)/i", $source, $fo);
            if ($nFo > count($fo[0])) { $walkerDynamic = true; $fetchObjectClass = true; }
            foreach ($fo[2] as $foi => $foText) {
                $foArgs = explode(',', $foText);
                $foArg = $fo[1][$foi] === '->' ? 0 : 1;
                $foCls = isset($foArgs[$foArg]) ? trim($foArgs[$foArg]) : '';
                if ($foCls === '') { continue; }
                if (preg_match("/^['\"]\\\\?([A-Za-z_][A-Za-z0-9_\\\\\\\\]*)['\"]$/", $foCls, $fm) || preg_match("/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)::class$/", $foCls, $fm)) {
                    $foName = str_replace('\\\\', '\\', $fm[1]);
                    if (strcasecmp($foName, 'stdClass') === 0) { continue; }
                    // self/static/parent::class and a name a `use` alias stands for name a class this scan cannot resolve
                    $foHead = strpos($foName, '\\') === false ? $foName : substr($foName, 0, (int)strpos($foName, '\\'));
                    $foAlias = false;
                    foreach ($program->useAliases as $foShort => $foFull) {
                        if (strcasecmp((string)$foShort, $foHead) === 0) { $foAlias = true; }
                    }
                    if ($foAlias || preg_match('/^(self|static|parent)$/i', $foName)) {
                        $walkerDynamic = true;
                        $fetchObjectClass = true;
                        continue;
                    }
                    $fetchObjectClass = true;
                    $walkerRoots[$foName] = true;
                    $foSeg = strrpos($foName, '\\');
                    if ($foSeg !== false) { $walkerRoots[substr($foName, $foSeg + 1)] = true; }
                } else {
                    $walkerDynamic = true;
                    $fetchObjectClass = true;
                }
            }
        }
        preg_match_all("/\\bnew\\s+\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)/", $source, $m1);
        preg_match_all("/\\binstanceof\\s+\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)/", $source, $m2);
        preg_match_all("/\\b([A-Za-z_][A-Za-z0-9_\\\\]*)::[A-Za-z_][A-Za-z0-9_]*/", $source, $m3);
        preg_match_all(
            '/\\b(class_exists|interface_exists|trait_exists|enum_exists)\\s*\\(\\s*[\'\"]([A-Za-z_][A-Za-z0-9_\\\\]*)[\'\"]/',
            $source,
            $m4
        );
        // A caught type: a builtin throws the object, so no `new` names it.
        preg_match_all("/\\bcatch\\s*\\(\\s*([A-Za-z_\\\\|\\s]+?)\\s*(?:\\$|\\))/", $source, $m5);
        foreach ($m5[1] as $caught) {
            foreach (explode("|", $caught) as $ct) {
                $walkerRoots[ltrim(trim($ct), "\\")] = true;
            }
        }
        foreach ([$m1[1], $m2[1], $m3[1], $m4[2]] as $group) {
            foreach ($group as $root) {
                $walkerRoots[$root] = true;
                // The name as written: also root its last segment (a relative
                // `new Sub\A`), and what a `use … as` alias stands for.
                $seg = \strrpos($root, "\\");
                if ($seg !== false) { $walkerRoots[\substr($root, $seg + 1)] = true; }
                $head = $seg === false ? $root : \substr($root, 0, (int)\strpos($root, "\\"));
                if (isset($program->useAliases[$head])) {
                    $full = \ltrim((string)$program->useAliases[$head], "\\");
                    $fs = \strrpos($full, "\\");
                    $walkerRoots[$fs === false ? $full : \substr($full, $fs + 1)] = true;
                }
            }
        }
        // The AST now owns everything needed from this raw source. Release the
        // string from this local copy before the merged AST grows further.
        $sources[$i] = '';
        $isEntry = $i === $lastIdx;
        $incSlot = __mc_include_slot(isset($paths[$i]) ? $paths[$i] : '', $i);
        $incAbs = __mc_abs_source_path(isset($paths[$i]) ? $paths[$i] : '');
        // A DEMAND-LOADED file (psr-4 / classmap) contributes its DECLARATIONS
        // only. php reads such a file when a class lookup resolves to it and
        // runs its top level THEN — for a class nothing names, never. The eager
        // model has no "then", so hoisting the side effects into `__main` runs
        // them at startup, ahead of the program's own entry.
        //
        // symfony/string's AsciiSlugger is the witness: a file-scope
        // `if (!interface_exists(LocaleAwareInterface::class)) { throw … }`
        // guarding a package that tier 2 deliberately excludes. Seven files in
        // the pinned corpus carry that shape. {@see __mc_stmt_declares} keeps a
        // version-guarded `if (…) { class Foo {} }`, which is why the test is
        // "contains a declaration" and not "is one".
        $srcPath = isset($paths[$i]) ? \rtrim($paths[$i], "/") : '';
        /** @var \Parser\Ast\Stmt[] $topStmts */
        $topStmts = $program->statements;
        if (!$isEntry && $srcPath !== '' && isset(CompileArgs::$demandLoadedPaths[$srcPath])) {
            $kept = [];
            foreach ($topStmts as $s) {
                if (__mc_stmt_declares($s) || __mc_stmt_is_pure_return($s)) {
                    $kept[] = $s;
                }
            }
            $topStmts = $kept;
        }
        // Every compiled file is registered, with an EMPTY slot until one of its
        // top-level `return`s claims it. That distinction is the difference
        // between php's three answers: a file that returned a value gives it, a
        // file that returned nothing gives int(1), and a path that is not a
        // compile unit at all gives false — which is what php's `include` of a
        // missing file gives. Without the full path set the last two collapse.
        if ($incAbs !== '' && !$isEntry && !isset($includeSlots[$incAbs])) {
            $includeSlots[$incAbs] = '';
        }
        // A non-entry file's top-level `return` — at ANY depth, not just as a
        // top-level statement — ends THAT FILE in php and hands its value back.
        // Flattened into one `__main` it would end the PROGRAM, and since the
        // entry is last, the entry would never run. Rewrite each one to "store
        // the value, jump past this file"; the label goes after its statements.
        //
        // This is not a corner: `vendor/autoload.php` returns the loader, and
        // every symfony polyfill bootstrap is a version-guarded `return
        // require …`. Nested in an `if`, those used to silently kill the whole
        // program — a composer application compiled and then did nothing.
        $retKind = $isEntry ? 0 : __mc_file_return_kind($topStmts);
        if (!$isEntry && $incSlot !== '' && $srcPath !== '' && isset(CompileArgs::$lazyUnitPaths[$srcPath])) {
            $effects = false;
            foreach ($topStmts as $s) {
                if (!__mc_stmt_declares_code($s) && !__mc_stmt_is_pure_return($s)) {
                    $effects = true;
                    break;
                }
                // A file of function declarations alone still gets a unit: its
                // done flag is what function_exists() asks before the file runs
                // ({@see \Compile\Mir\Passes\LowerFromAst::lazyFnDoneKey}).
                if ($s->kind === 'Function') {
                    $effects = true;
                    break;
                }
            }
            // A declaring statement that also holds a `return` (php-parser's `if (PHP_VERSION_ID >= 80000) { class T {} return; }`)
            // would go into `__main` whole, and its `return` would end the PROGRAM. Such a file takes the eager path below,
            // where each return becomes a jump past the file.
            foreach ($topStmts as $s) {
                if (__mc_stmt_declares_code($s) && __mc_file_return_kind([$s]) > 0) {
                    $effects = false;
                    break;
                }
            }
            if ($effects) {
                $unitName = '__mc_unit_' . (string)$i;
                $includeSlots[$incAbs] = $incSlot;
                $includeUnits[$incAbs] = $unitName;
                $lazyUnitDone[$incAbs] = $incSlot . '_d';
                $lazyUnitDone[$srcPath] = $incSlot . '_d';
                $span0 = $topStmts[0]->span;
                $doneKey = $incSlot . '_d';
                $slotRef = function (string $key) use ($span0): \Parser\Ast\Expr {
                    return \Parser\Ast\Expr::arrayAccess(
                        \Parser\Ast\Expr::variable('GLOBALS', $span0),
                        \Parser\Ast\Expr::string($key, $span0),
                        $span0,
                    );
                };
                /** @var \Parser\Ast\Stmt[] $body */
                $body = [];
                $body[] = \Parser\Ast\Stmt::if_(
                    $slotRef($doneKey),
                    new \Parser\Ast\Block([\Parser\Ast\Stmt::return_($slotRef($incSlot), $span0)]),
                    [],
                    null,
                    $span0,
                );
                $body[] = \Parser\Ast\Stmt::expression(
                    \Parser\Ast\Expr::assign($slotRef($doneKey), \Parser\Ast\Expr::call('__mir_to_cell', [\Parser\Ast\Expr::int(1, $span0)], $span0), $span0),
                    $span0,
                );
                $body[] = \Parser\Ast\Stmt::expression(
                    \Parser\Ast\Expr::assign($slotRef($incSlot), \Parser\Ast\Expr::call('__mir_to_cell', [\Parser\Ast\Expr::int(1, $span0)], $span0), $span0),
                    $span0,
                );
                $eofLabel = '__mc_eof_' . (string)$i;
                /** @var \Parser\Ast\Stmt[] $effectStmts */
                $effectStmts = [];
                foreach ($topStmts as $s) {
                    if (__mc_stmt_declares_code($s)) {
                        $stmts[] = $s;
                    } else {
                        $effectStmts[] = $s;
                    }
                }
                foreach (__mc_rewrite_file_returns($effectStmts, $incSlot, $eofLabel) as $s) {
                    $body[] = $s;
                }
                $body[] = new \Parser\Ast\LabelStmt($eofLabel, $span0);
                $body[] = \Parser\Ast\Stmt::return_($slotRef($incSlot), $span0);
                $stmts[] = \Parser\Ast\Stmt::function_(
                    new \Parser\Ast\FunctionDecl($unitName, [], null, new \Parser\Ast\Block($body), $span0),
                    $span0,
                );
                foreach ($program->useAliases as $short => $fqn) {
                    $aliases[$short] = $fqn;
                }
                foreach ($program->docComments as $d) {
                    $docs[] = $d;
                }
                continue;
            }
        }
        if ($retKind > 0) {
            // Any return claims the slot, valued or not — a bare `return`
            // stores NULL, which is what php's `require` of it evaluates to.
            $slotFor = $incSlot;
            $span0 = $topStmts[0]->span;
            if ($slotFor !== '') {
                $includeSlots[$incAbs] = $slotFor;
                // Seed the slot UNCONDITIONALLY, before the file's own
                // statements, with php's answer for a file that reaches its end
                // without returning: int(1). Two things depend on it.
                //
                // It is what the value must be when a CONDITIONAL return is not
                // taken — the store at the return site only runs on the path
                // that returned. And it is the only thing that guarantees the
                // `@g_<slot>` cell EXISTS: the cell is created by a write, and
                // every write inside a version-guarded `if` now folds away with
                // its branch, which left `require` loading an undefined global.
                $stmts[] = \Parser\Ast\Stmt::expression(
                    \Parser\Ast\Expr::assign(
                        \Parser\Ast\Expr::arrayAccess(
                            \Parser\Ast\Expr::variable('GLOBALS', $span0),
                            \Parser\Ast\Expr::string($slotFor, $span0),
                            $span0,
                        ),
                        \Parser\Ast\Expr::call(
                            '__mir_to_cell',
                            [\Parser\Ast\Expr::int(1, $span0)],
                            $span0,
                        ),
                        $span0,
                    ),
                    $span0,
                );
            }
            $eofLabel = '__mc_eof_' . (string)$i;
            foreach (__mc_rewrite_file_returns($topStmts, $slotFor, $eofLabel) as $s) {
                $stmts[] = $s;
            }
            $stmts[] = new \Parser\Ast\LabelStmt($eofLabel, $span0);
            foreach ($program->useAliases as $short => $fqn) {
                $aliases[$short] = $fqn;
            }
            foreach ($program->docComments as $d) {
                $docs[] = $d;
            }
            continue;
        }
        foreach ($topStmts as $s) {
            if (!$isEntry && $s->kind === 'Return') {
                // Its VALUE is what `require`/`include` of this file evaluates
                // to, and it used to be thrown away with the statement. Keep the
                // value in a per-file global instead: the statements around it
                // still run inline, in the same order, so nothing about when
                // this file executes changes — only that its result survives to
                // be read back. Written through $GLOBALS so a `require` inside
                // any FUNCTION can reach it, not just __main's own scope.
                if ($incSlot !== '' && $s->value !== null) {
                    $includeSlots[$incAbs] = $incSlot;
                    $stmts[] = \Parser\Ast\Stmt::expression(
                        \Parser\Ast\Expr::assign(
                            \Parser\Ast\Expr::arrayAccess(
                                \Parser\Ast\Expr::variable('GLOBALS', $s->span),
                                \Parser\Ast\Expr::string($incSlot, $s->span),
                                $s->span,
                            ),
                            // Boxed on the way in: the slot has to hold an
                            // array, a closure or a scalar interchangeably, and
                            // the reader (a `require` expression) is typed cell
                            // because nothing static covers that union. Stored
                            // raw, an array pointer read back as its own bits.
                            \Parser\Ast\Expr::call('__mir_to_cell', [$s->value], $s->span),
                            $s->span,
                        ),
                        $s->span,
                    );
                }
                continue;
            }
            $stmts[] = $s;
        }
        foreach ($program->useAliases as $short => $fqn) {
            $aliases[$short] = $fqn;
        }
        foreach ($program->docComments as $d) {
            $docs[] = $d;
        }
    }
    \Compile\Stats::step('parse', $statT, \count($stmts), -1);
    if ($diag->hasErrors()) {
        dprint($diag->render());
        return null;
    }

    // The on-disk prelude sources. Reading them goes through the libc fopen
    // binding (a throwing stub under the Zend cold-seed), so guard: an
    // unreadable file provides nothing, and LowerFromAst falls back to its
    // embedded copy for the classes the bootstrap cannot live without.
    $statT = \Compile\Stats::begin('prelude read (all files)');
    $arrayFnsSrc = prelude_src_or_empty("array_fns.php");
    $arrayFnsExtSrc = prelude_src_or_empty("array_fns_ext.php");
    $cliSrc = prelude_src_or_empty("cli.php");
    $printRSrc = prelude_src_or_empty("print_r.php");
    $arrayClassesSrc = prelude_src_or_empty("spl_arrays.php");
    $splIteratorsSrc = prelude_src_or_empty("spl_iterators.php");
    $reflectionSrc = prelude_src_or_empty("reflection.php");
    $attributesSrc = prelude_src_or_empty("attributes.php");
    $dateTimeSrc = prelude_src_or_empty("datetime.php");
    // Fiber (stackful coroutines) — DEMAND-GATED. Must NOT be unconditional:
    // the preamble emits arch-branched `module asm` under needsFibers, and
    // host_arch() is a libc-stub under the Zend cold seed, so a fiber-free
    // build (the compiler's own) must never pull \Fiber in.
    $fiberSrc = prelude_src_or_empty("fiber.php");
    // Io\Poll (PHP 8.6 fd-readiness multiplexer) — DEMAND-GATED, namespaced class
    // tree (braced namespaces isolate it in the prelude blob).
    $ioPollSrc = prelude_src_or_empty("io_poll.php");
    // PHP 8.6 stream error API — DEMAND-GATED.
    $streamErrorsSrc = prelude_src_or_empty("stream_errors.php");
    // Error / exception handlers + the shutdown queue. Gated on a CALL, like
    // array_fns: the handlers hold CALLABLES, so the file cannot live in the
    // stdlib .o, and a program that never touches them must not carry the
    // static registries (nor the atexit hook that drains them).
    $errorsSrc = prelude_src_or_empty("errors.php");
    // pack/unpack — prelude, not stdlib: `pack` is variadic and a variadic
    // cannot cross the stdlib.o boundary.
    $binarySrc = prelude_src_or_empty("binary.php");
    $sortDirectionSrc = prelude_src_or_empty("sort_direction.php");
    // ext/session — DEMAND-GATED. Interfaces + a handler OBJECT + user CALLABLES
    // + $_SESSION + serialize(): every one of those is a reason it cannot live in
    // the stdlib .o. Implies sapi (setcookie/headers_sent), serialize/unserialize
    // (the encoders) and errors (the end-of-request write-close).
    $sessionSrc = prelude_src_or_empty("session.php");
    // Response headers / cookies / the per-request context — DEMAND-GATED. Holds
    // ARRAYS (the header block, the parked superglobals), so the stdlib .o cannot
    // carry it; the one scalar it needs there is __mc_out_sent.
    $sapiSrc = prelude_src_or_empty("sapi.php");
    // Async\ (scheduler / tasks / channels / netpoller seam) — DEMAND-GATED,
    // braced-namespace tree. Built ON Fiber + Io\Poll, so it forces both on.
    $asyncSrc = prelude_src_or_empty("async.php");
    // ext/pcntl + posix process control — DEMAND-GATED, braced-namespace tree.
    $pcntlSrc = prelude_src_or_empty("pcntl.php");
    // Buffer\ (ByteBuffer + reader/writer) — DEMAND-GATED, braced-namespace tree.
    // Holds a mutable string + cursor as OBJECT fields, so no stdlib signature
    // could name it even if the parsing lived there.
    $bufferSrc = prelude_src_or_empty("buffer.php");
    // Http\ (server / request / response / the wire codec) — DEMAND-GATED,
    // braced-namespace tree. Wholly in the prelude, including the parts that
    // would fit the stdlib .o, because the .sig re-erases every array element
    // type that crosses it and cannot name a prelude class at all; one
    // compilation unit is what lets the parser hand real objects around.
    $httpSrc = prelude_src_or_empty("http.php");
    // Http\WebSocket — DEMAND-GATED on its own qualifier, so a program that
    // serves plain HTTP never carries the frame codec. Parsed after Http\,
    // whose header helpers and takeover hook it calls.
    $wsSrc = prelude_src_or_empty("websocket.php");
    // Ds\Map / Set live in ds_map.php, appended to the same unit (both are braced namespaces).
    $dsSrc = prelude_src_or_empty("ds.php");
    $filterSrc = prelude_src_or_empty("filter.php");
    $filterFnsSrc = prelude_src_or_empty("filter_fns.php");
    $dsMapSrc = prelude_src_or_empty("ds_map.php");
    // ext/random — Random\Randomizer + engines, braced namespaces, DEMAND-GATED on the `Random` qualifier.
    $randomSrc = prelude_src_or_empty("random.php");
    // ext/bcmath — BcMath\Number over the stdlib bc* functions, DEMAND-GATED on the `BcMath` qualifier.
    $bcmathSrc = prelude_src_or_empty("bcmath.php");
    // Manticore\Overloadable — operator-overloading interface, demand-gated on the qualifier (and by BcMath\Number).
    $overloadSrc = prelude_src_or_empty("overloadable.php");
    // PHP 8.6 Time\Duration — DEMAND-GATED on the `Time` qualifier.
    $timeSrc = prelude_src_or_empty("time.php");
    if ($dsSrc !== "" && $dsMapSrc !== "") {
        $dsSrc .= "\n" . $dsMapSrc;
    }
    // serialize / unserialize — DEMAND-GATED, and gated SEPARATELY (two files):
    // each one generates a per-class arm set from the class table, so a program
    // that only serializes must not pay for unserialize's rebuild arms.
    $serializeSrc = prelude_src_or_empty("serialize.php");
    $unserializeSrc = prelude_src_or_empty("unserialize.php");
    // var_export's recursive walk — DEMAND-GATED like var_dump, and in the
    // prelude for the same reason: its object arm is generated per class table,
    // and the stdlib .o cannot be handed an object.
    $varExportSrc = prelude_src_or_empty("var_export.php");
    // ob_* — DEMAND-GATED. In the prelude, not the stdlib .o, because an
    // ob_start() handler is a CALLABLE; the buffered BYTES live in the codegen
    // runtime instead, which is the only thing both objects can see.
    $obSrc = prelude_src_or_empty("ob.php");
    $autoloadSrc = prelude_src_or_empty("autoload.php");
    // ext/simplexml + ext/libxml + ext/dom — DEMAND-GATED, global namespace.
    // In the prelude and not the stdlib .o for the usual reason: the .sig
    // carries functions only, so a SimpleXMLElement declared there would be
    // invisible to the program holding one. The three files are one module —
    // xml_xpath rides xml unconditionally (SimpleXMLElement::xpath calls it),
    // and xml_dom is gated on its own so a SimpleXML-only program pays nothing
    // for the DOM class tree.
    $xmlSrc = prelude_src_or_empty("xml.php");
    $xmlXpathSrc = prelude_src_or_empty("xml_xpath.php");
    $xmlDomSrc = prelude_src_or_empty("xml_dom.php");
    // ext/curl — DEMAND-GATED, global namespace, prelude and not the stdlib for
    // the same reason as xml: curl_init() returns a CurlHandle. curl_multi.php
    // is gated apart so a program making one request at a time does not carry
    // the multi/share half.
    $curlSrc = prelude_src_or_empty("curl.php");
    $curlMultiSrc = prelude_src_or_empty("curl_multi.php");

    // ext/pdo — DEMAND-GATED, global namespace, prelude and not the stdlib for
    // the same reason as curl: `new PDO(...)` hands back an object and
    // PDO::FETCH_ASSOC is a class constant, neither of which a `.sig` carries.
    // pdo.php is the driver-agnostic facade; pdo_sqlite.php implements its
    // driver seam over libsqlite3 and is what puts -lsqlite3 on the link line.
    $pdoSrc = prelude_src_or_empty("pdo.php");
    $pdoSqliteSrc = prelude_src_or_empty("pdo_sqlite.php");
    $pdoSqlSrc = prelude_src_or_empty("pdo_sql.php");
    $pdoPgsqlSrc = prelude_src_or_empty("pdo_pgsql.php");
    $pdoMysqlSrc = prelude_src_or_empty("pdo_mysql.php");
    $pdoPgsqlOffSrc = prelude_src_or_empty("pdo_pgsql_off.php");
    $pdoMysqlOffSrc = prelude_src_or_empty("pdo_mysql_off.php");
    $pdoSqliteOffSrc = prelude_src_or_empty("pdo_sqlite_off.php");
    // ext/mysqli: classes + constants in one file, the procedural API in the other.
    $mysqliSrc = prelude_src_or_empty("mysqli.php");
    $mysqliFnSrc = prelude_src_or_empty("mysqli_fn.php");

    // ext/tokenizer, deliberately TWO files. tokenizer.php names nothing Zend
    // owns, so it stays require-able under `php` itself and tools/tokenizer_diff.php
    // can diff our scanner against the C tokenizer with no build in between;
    // tokenizer_api.php declares PhpToken/token_get_all/token_name and cannot.
    // Order is load-bearing — token_get_all() constructs __McTok.
    $tokenizerSrc = prelude_src_or_empty("tokenizer.php");
    $tokenizerApiSrc = prelude_src_or_empty("tokenizer_api.php");
    $opensslSrc = prelude_src_or_empty("openssl_x509.php");
    $opensslClassesSrc = prelude_src_or_empty("openssl_classes.php");
    $intlSrc = prelude_src_or_empty("intl.php");
    $weakSrc = prelude_src_or_empty("weak.php");
    \Compile\Stats::step('prelude read (all files)', $statT, -1, -1);
    $demandT = \Compile\Stats::begin('prelude demand');

    // array_fns gates on the functions the FILE defines (sort/usort/explode/…),
    // so adding one there needs no second edit here. These live in the prelude,
    // not the stdlib .o, so injecting the file cannot double-define anything.
    // A spread ahead of a variadic lowers to `array_slice` ({@see \Compile\Mir\Passes\LowerFns::spreadAheadOfPack}).
    $useArrayFns = $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($arrayFnsSrc))
        || $demand->usesEllipsis();
    // The EXTENDED array functions are a SEPARATE gate on purpose: array_fns is
    // injected into the compiler's own build (src/ calls array_map/sort), and a
    // prelude is injected WHOLE — so a miscompile in any function sharing that
    // file breaks generation 2 of the self-host. Nothing in src/ calls these.
    $useArrayFnsExt = $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($arrayFnsExtSrc));
    // Same definedFunctions gate: adding an ob_* function to prelude/ob.php
    // needs no second edit here.
    $useOb = $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($obSrc));
    // Same definedFunctions gate: adding a function to prelude/autoload.php
    // enrols it automatically, no second list to keep in step.
    $useAutoload = $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($autoloadSrc));
    // class_uses() is GENERATED from the class declarations, not read from a file.
    $useClassUses = $demand->callsAny(['class_uses']);
    // filter_var / filter_input & co. (entry points; validators live in the stdlib).
    $useFilterFns = $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($filterFnsSrc));
    // `array_multisort` is DESUGARED at the call site (LowerExprs) into
    // __mc_multisort_order + __mc_multisort_apply, so the user's source never
    // names either helper and the definedFunctions gate above cannot see the
    // demand. Gate on the name the program actually writes.
    if ($demand->callsAny(['array_multisort'])) {
        $useArrayFnsExt = true;
    }
    // SPL iterators, file-system iterators and data structures: one file, gated
    // on any of its names. AppendIterator::getArrayIterator() builds an
    // ArrayIterator, so it pulls the array classes in with it.
    $useSplIterators = $demand->mentionsAny([
            'OuterIterator',
            'RecursiveIterator',
            'SeekableIterator',
            'IteratorIterator',
            'FilterIterator',
            'CallbackFilterIterator',
            'RecursiveFilterIterator',
            'RecursiveCallbackFilterIterator',
            'AppendIterator',
            'LimitIterator',
            'CachingIterator',
            'RecursiveCachingIterator',
            'InfiniteIterator',
            'NoRewindIterator',
            'RegexIterator',
            'RecursiveRegexIterator',
            'RecursiveArrayIterator',
            'MultipleIterator',
            'ParentIterator',
            'GlobIterator',
            'SplObserver',
            'SplSubject',
            'EmptyIterator',
            'RecursiveIteratorIterator',
            'RecursiveTreeIterator',
            'SplFileInfo',
            'SplFileObject',
            'SplTempFileObject',
            'DirectoryIterator',
            'FilesystemIterator',
            'RecursiveDirectoryIterator',
            'SplFixedArray',
            'SplDoublyLinkedList',
            'SplQueue',
            'SplStack',
            'SplObjectStorage',
            'SplHeap',
            'SplMinHeap',
            'SplMaxHeap',
            'SplPriorityQueue',
        ]) || $demand->usesYieldFrom();
    // `class_exists($n)` / `new ReflectionClass($n)` with a computed name: any
    // built-in class may be asked for, so the gated families must exist (not in
    // a library build: the stdlib has its own `new $cls`, and no prelude classes).
    if (($demand->dynClassLookup() && !CompileArgs::$emitLibrary)) {
        $useSplIterators = true;
    }
    $useArrayClasses = $useSplIterators || $demand->mentionsAny(['ArrayIterator', 'ArrayObject'])
        // iterator_to_array / _count / _apply are plain FUNCTIONS in the same
        // file (they drain a Traversable, so they cannot live in the stdlib).
        // A program may call one without ever naming an SPL array class.
        || $demand->callsAny(['iterator_to_array', 'iterator_count', 'iterator_apply'])
        // `[...$traversable]` drains through __mc_spread_to_array, same file.
        || $demand->maySpreadTraversable();
    // `new Fiber(...)`, a `Fiber` hint, or `Fiber::suspend(...)` all mention it.
    $useFiber = $demand->mentionsAny(['Fiber']);
    // `new \Io\Poll\Context`, a `use Io\Poll\...`, or `new StreamPollHandle` all
    // mention one of these identifiers.
    $useIoPoll = $demand->mentionsAny(['StreamPollHandle', 'Poll', 'IoException']);
    // The `error_handler` context option alone names no class of the API.
    $useStreamErrors = $demand->mentionsAny(['StreamError', 'StreamException', 'StreamErrorMode', 'StreamErrorStore',
            'StreamErrorCode', 'stream_last_errors', 'stream_clear_errors'])
        || ($demand->mentions('error_handler:literal')
            && $demand->callsAny(['stream_context_create', 'stream_context_set_option', 'stream_context_set_options']));
    // The error/shutdown family. `trigger_error` is included even though the
    // lowering rewrites it to `__mc_trigger_error` — the gate reads the SOURCE,
    // which still spells the php name.
    $useBinary = $demand->callsAny(['pack', 'unpack']);
    $useErrors = $demand->callsAny([
        'set_error_handler',
        'restore_error_handler',
        'set_exception_handler',
        'restore_exception_handler',
        'register_shutdown_function',
        'trigger_error',
        'user_error',
        'error_reporting',
        'error_get_last',
    ]);
    // Async\: `use function Async\spawn`, `\Async\async(...)`, `use Async\TaskGroup`
    // — the Lexer emits the namespace qualifier as its own Identifier, so the
    // `Async` mention is the reliable gate. NOT gated on definedFunctions(): this
    // module provides read/write/close/select/connect, names any program may own.
    $useAsync = $demand->mentionsAny([
        'Async',
        'TaskGroup',
        'CancelledException',
        'DeadlockException',
    ]);
    // ext/pcntl gates on the `pcntl_*` / `posix_*` names the FILE defines — those
    // are prefixed, so no program owns them. The file ALSO defines a `Process\`
    // namespace whose members are fork/pid/workers/supervise; those are gated on
    // the `Process` qualifier instead, exactly as async.php is on `Async`,
    // because a program may very well own a function called `workers()`.
    // `getmypid` is php CORE, not ext/posix — it carries no prefix to gate on,
    // and a program that calls it and nothing else in this file got `Call to
    // undefined function getmypid()`.
    $pcntlFns = ['getmypid'];
    foreach (\Compile\Mir\PreludeDemand::definedFunctions($pcntlSrc) as $fn) {
        if (\str_starts_with($fn, 'pcntl_') || \str_starts_with($fn, 'posix_')) {
            $pcntlFns[] = $fn;
        }
    }
    $usePcntl = $demand->callsAny($pcntlFns) || $demand->mentions('Process');
    // header/setcookie/the request seam, gated on the functions the FILE defines.
    //
    // A program that DEFINES one of those names gets its own — php would fatal
    // ("Cannot redeclare function header()"), and injecting on top of it emits
    // two definitions of one symbol, which fails in clang with no useful
    // diagnostic. Bowing out is the readable answer.
    // `definedFunctions($sapiSrc)` only sees the php names left in the file's
    // global namespace (header()/setcookie()/…/move_uploaded_file()) — its
    // internals live in `Manticore\Sapi\`, so a program that calls
    // `\Manticore\Sapi\requestBegin(...)` directly without ever naming
    // `header()`/`setcookie()`/… also needs the gate. The Lexer
    // emits the qualifier as its own Identifier, exactly as `Async`/`Process`
    // gate one block up — `mentions('Sapi')` catches the direct seam callers.
    $sapiFns = \Compile\Mir\PreludeDemand::definedFunctions($sapiSrc);
    $sapiClash = false;
    foreach ($sapiFns as $fn) {
        if (isset($ownFns[$fn])) {
            $sapiClash = true;
        }
    }
    $useSapi = !$sapiClash && ($demand->callsAny($sapiFns) || $demand->mentions('Sapi'));
    // session_* + the handler interfaces a program may only MENTION (a class that
    // implements SessionHandlerInterface without calling a session_* function).
    $sessionFns = \Compile\Mir\PreludeDemand::definedFunctions($sessionSrc);
    $sessionClash = $sapiClash;
    foreach ($sessionFns as $fn) {
        if (isset($ownFns[$fn])) {
            $sessionClash = true;
        }
    }
    $useSession = !$sessionClash && ($demand->callsAny($sessionFns)
            || $demand->mentionsAny([
                'SessionHandler',
                'SessionHandlerInterface',
                'SessionIdInterface',
                'SessionUpdateTimestampHandlerInterface',
            ])
            || $demand->usesVar('_SESSION'));
    // Http\ gates on the QUALIFIER, exactly as Async\ and Process\ do one gate
    // up: Server, Request and Response are three of the most-owned class names
    // in PHP, and nobody reaches this namespace without writing `Http\`.
    // Buffer\ gates on the QUALIFIER, exactly as Async\, Process\ and Http\ do:
    // `ByteBuffer`, `Reader` and `Writer` are names a program may very well own,
    // and nobody reaches this namespace without writing `Buffer\`.
    $useBuffer = $demand->mentions('Buffer');
    $useHttp = $demand->mentions('Http');
    // Http\WebSocket — DEMAND-GATED on its own qualifier, so a program that
    // serves plain HTTP never carries the frame codec. Forced HERE, before
    // $useHttp is read by anything below.
    $useWs = $demand->mentions('WebSocket');
    // Manticore\Ds — typed fixed-width arrays. Gates on the QUALIFIER like the
    // trees above: nobody reaches `Int32Array` without writing `Ds\`.
    $useDs = $demand->mentions('Ds');
    $useRandom = $demand->mentions('Random');
    $useBcmath = $demand->mentions('BcMath');
    $useTime = ($demand->dynClassLookup() && !CompileArgs::$emitLibrary)
        || $demand->mentionsAny(['Duration', 'TimeException']);
    $useOpensslClasses = ($demand->dynClassLookup() && !CompileArgs::$emitLibrary) || $demand->mentions('Openssl');
    $useSortDirection = $demand->mentions('SortDirection');
    $useOverload = $useBcmath || $demand->mentions('Overloadable');
    // Filter\ exceptions are UNCONDITIONAL: the stdlib's filter_var() throws one by name
    // (`new $cls`) and the stdlib build cannot see a demand-gated prelude class.
    $useFilter = true;
    if ($useWs) {
        $useHttp = true;
        $useBuffer = true;
    }
    if ($useHttp && $sapiClash) {
        // The server runs every handler with the request seam live, so it cannot
        // bow out of sapi.php the way a plain program does — and injecting on top
        // of the program's own header() emits two definitions of one symbol.
        dprint(
            "compile failed: Http\\ needs the request seam (header/setcookie/"
            . "http_response_code), but this program defines those names itself"
        );
        return null;
    }
    if ($useHttp) {
        // The Server IS an Async\ accept loop, and every handler runs inside the
        // request seam: header()/setcookie()/http_response_code() are absorbed
        // into the Response it returns, and echo is funnelled through ob_start().
        // Forced HERE, before the $useAsync fan-out below and long before
        // $useCli, which reads $useSapi.
        $useBuffer = true;
        $useAsync = true;
        $useSapi = true;
        $useOb = true;
    }
    if ($useAsync) {
        // The engine IS a fiber loop over an Io\Poll reactor — it cannot compile
        // without either, whatever the program itself mentions. It also dispatches
        // signals every tick, so the pcntl layer has to be there too.
        $useFiber = true;
        $useIoPoll = true;
        $usePcntl = true;
    }
    // Context::wait() takes a Time\Duration.
    if ($useIoPoll) { $useTime = true; }
    if ($useSession) {
        // ext/session is built ON the request seam (setcookie, headers_sent,
        // Manticore\Sapi\Context::$empty) and on the shutdown queue (the implicit
        // end-of-request write-close). Forced HERE, before $useCli, which reads
        // $useSapi; the serialize tiers are forced below, after their own gates
        // have run — forcing them here would be overwritten.
        $useSapi = true;
        $useErrors = true;
    }
    // Reflection is gated on a MENTION, like the array classes: `new
    // ReflectionClass(...)` / a `ReflectionClass` hint / a catch of
    // ReflectionException. A program that never reflects carries none of it.
    // This gate decides whether the CLASSES exist; it cannot decide WHICH
    // classes get metadata — PreludeDemand deliberately ignores string
    // literals, so `new ReflectionClass('Foo')` hides Foo from it. That is a
    // separate analysis (ReflectAnalysis).
    $useReflectionConstant = $demand->mentionsAny(['ReflectionConstant']);
    $useReflection = $demand->mentionsAny([
            'ReflectionClass',
            'ReflectionObject',
            'ReflectionMethod',
            'ReflectionProperty',
            'ReflectionParameter',
            'ReflectionNamedType',
            'ReflectionAttribute',
            'ReflectionFunction',
            'ReflectionClassConstant',
            'ReflectionException',
        ])
        // get_declared_* are plain FUNCTIONS living in the same file — a program
        // may call one without ever naming a Reflection class, and would then
        // get an undefined symbol (which this toolchain stubs to `return 0`
        // rather than failing).
        || $demand->callsAny([
            'get_declared_classes',
            'get_declared_interfaces',
            'get_declared_traits',
            'class_implements',
            'class_parents',
            'get_mangled_object_vars',
            'get_class_vars',
            'get_defined_constants',
        ])
        // mysqli's fetch_object builds an object of the class the program names, through ReflectionClass in the prelude.
        || $fetchObjectClass;
    // The native backend answers `new $cls`, `instanceof $t`, is_a / class_exists of a run-time name from the class
    // registry: constructor trampolines and interface lists, none of the reflection API's per-member functions.
    $useClassRegistry = !$useReflection && CompileArgs::$backend === 'native' && ($demand->dynClassLookup() || $demand->dynInstanceof()) && !CompileArgs::$emitLibrary;
    // PHP's reserved attribute classes. Their SEMANTICS (#[Override] checking,
    // #[Deprecated] / #[NoDiscard] diagnostics, target validation) are entirely
    // compiler-side — the declarations matter only so reflection can hand back a
    // real instance. Hence the `$useReflection &&`: src/Ffi/*.php and
    // src/Manticore/Attr/*.php MENTION `Attribute` in code, so a bare mention
    // gate would inject 9 classes into the compiler's own build and shift every
    // stableClassId with them, for no runtime benefit.
    // SensitiveParameterValue is exempt — it is a plain value class a program can
    // construct without reflecting on anything.
    $useReflDocs = $demand->mentionsAny(['getDocComment', 'getStartLine', 'getEndLine', 'getTraits', 'getTraitNames', 'isReadOnly']);
    $useAttributes = ($useReflection
            && $demand->mentionsAny([
                'Attribute',
                'Deprecated',
                'NoDiscard',
                'Override',
                'SensitiveParameter',
                'ReturnTypeWillChange',
                'AllowDynamicProperties',
                'DelayedTargetValidation',
            ]))
        || $demand->mentions('SensitiveParameterValue');
    // The DateTime family gates on a MENTION, like the array and Reflection
    // classes. It can be gated at all only because NO stdlib signature names a
    // DateTime* class — the whole family talks to the stdlib through scalars —
    // so a program that only calls date()/strtotime() carries none of it.
    $useDateTime = ($demand->dynClassLookup() && !CompileArgs::$emitLibrary) || $demand->mentionsAny([
            'DateTime',
            'DateTimeImmutable',
            'DateTimeZone',
            'DateInterval',
            'DatePeriod',
            'DateTimeInterface',
            'DateError',
            'DateException',
            'DateMalformedStringException',
            'DateInvalidTimeZoneException',
        ])
        // The procedural aliases (date_create / date_diff / timezone_open / …)
        // live in the same file because they NAME those classes; a program may
        // call one without ever writing a class name.
        || $demand->callsAny([
            'date_create',
            'date_create_immutable',
            'date_create_from_format',
            'date_format',
            'date_timestamp_get',
            'date_timestamp_set',
            'date_offset_get',
            'date_timezone_get',
            'date_timezone_set',
            'date_modify',
            'date_add',
            'date_sub',
            'date_diff',
            'date_date_set',
            'date_time_set',
            'date_isodate_set',
            'date_interval_format',
            'date_interval_create_from_date_string',
            'timezone_open',
            'timezone_name_get',
            'timezone_offset_get',
            'timezone_transitions_get',
            'timezone_location_get',
            'date_parse',
            'date_parse_from_format',
        ]);
    // ext/simplexml gates on a MENTION of its classes / its LIBXML_* constants,
    // plus a CALL of the procedural entry points (a program may call
    // simplexml_load_string without ever naming the class). Constants need the
    // mention arm of their own: `$x | LIBXML_NOCDATA` names no class at all.
    $useXml = $demand->mentionsAny([
            'SimpleXMLElement',
            'SimpleXMLIterator',
            'LibXMLError',
            'LIBXML_NOCDATA',
            'LIBXML_NOBLANKS',
            'LIBXML_NOENT',
            'LIBXML_NOERROR',
            'LIBXML_NOWARNING',
            'LIBXML_COMPACT',
            'LIBXML_PARSEHUGE',
            'LIBXML_DTDVALID',
            'LIBXML_DTDLOAD',
            'LIBXML_NONET',
            'LIBXML_NOXMLDECL',
            'LIBXML_NOEMPTYTAG',
            'LIBXML_SCHEMA_CREATE',
            'LIBXML_VERSION',
            'LIBXML_ERR_WARNING',
            'LIBXML_ERR_ERROR',
            'LIBXML_ERR_FATAL',
        ])
        || $demand->callsAny([
            'simplexml_load_string',
            'simplexml_load_file',
            'simplexml_import_dom',
            'dom_import_simplexml',
            'libxml_use_internal_errors',
            'libxml_get_errors',
            'libxml_clear_errors',
            'libxml_get_last_error',
            'libxml_disable_entity_loader',
            'libxml_set_streams_context',
        ]);
    // ext/dom rides the SAME node table, so it forces xml on. Gated apart
    // because the DOM class tree is the larger half and most SimpleXML programs
    // never touch it.
    $useXmlDom = $demand->mentionsAny([
            'HTMLDocument',
            'Dom\\HTMLDocument',
            'DOMDocument',
            'DOMNode',
            'DOMElement',
            'DOMAttr',
            'DOMText',
            'DOMComment',
            'DOMCdataSection',
            'DOMNodeList',
            'DOMNamedNodeMap',
            'DOMXPath',
            'DOMDocumentFragment',
            'DOMException',
            'DOMCharacterData',
            'DOMProcessingInstruction',
        ])
        || $demand->callsAny(['dom_import_simplexml', 'simplexml_import_dom']);
    if ($useXmlDom) {
        $useXml = true;
    }
    // ext/curl gates on the `curl_*` names the FILE defines — a prefixed family,
    // so no program owns them. Same shape as the pcntl_/posix_ gate below.
    //
    // The MENTION arm is not optional: a program that only writes
    // `$opts[CURLOPT_URL] = $u` and hands the array to a helper in another file
    // CALLS nothing, and a constant reference names no function at all. The
    // class mention covers `function f(CurlHandle $ch)` in a file whose
    // curl_init() lives elsewhere in the same compile.
    $curlFns = [];
    foreach (\Compile\Mir\PreludeDemand::definedFunctions($curlSrc) as $fn) {
        if (\str_starts_with($fn, 'curl_')) {
            $curlFns[] = $fn;
        }
    }
    // Every `CURL*` constant the file defines is a mention too: a class constant
    // list such as monolog's `[CURLE_COULDNT_RESOLVE_HOST, …]` calls nothing.
    $curlNames = ['CurlHandle'];
    if (\preg_match_all('/^const (CURL\w+)\s*=/m', $curlSrc, $curlConsts) > 0) {
        foreach ($curlConsts[1] as $cc) { $curlNames[] = $cc; }
    }
    $useCurl = $demand->callsAny($curlFns) || $demand->mentionsAny($curlNames);
    // curl_multi_* / curl_share_* — same prefixed family, own gate, and it
    // forces curl.php on because it names __McCurl and CurlHandle.
    $curlMultiFns = [];
    foreach (\Compile\Mir\PreludeDemand::definedFunctions($curlMultiSrc) as $fn) {
        if (\str_starts_with($fn, 'curl_')) {
            $curlMultiFns[] = $fn;
        }
    }
    $useCurlMulti = $demand->callsAny($curlMultiFns)
        || $demand->mentionsAny([
            'CurlMultiHandle',
            'CurlShareHandle',
            'CURLM_OK',
            'CURLMSG_DONE',
            'CURLMOPT_MAXCONNECTS',
            'CURLSHOPT_SHARE',
            'CURL_LOCK_DATA_COOKIE',
            'CURL_LOCK_DATA_DNS',
        ]);
    if ($useCurlMulti) {
        $useCurl = true;
    }

    // ext/pdo gates on a MENTION and nothing else. PDO is a class family, not a
    // `pdo_*` function prefix, so there is no defined-function list to key on
    // the way curl and pcntl do — and a program that only writes
    // `function repo(PDO $db)` calls nothing at all.
    $usePdo = $demand->mentionsAny(['PDO', 'PDOStatement', 'PDOException', 'PDORow']);
    // The sqlite driver rides the facade unconditionally. The network drivers (pgsql, mysql) are a few
    // thousand lines each and cost ~40% of a small program's compile time, so they load only when the program can
    // open them: a DSN scheme is a runtime STRING, so the gate reads the construction sites (see
    // PreludeDemand::opensDriver). Every `new PDO('<driver>:..')` spelling its scheme as a literal narrows the set to
    // those drivers; any other site (a variable DSN, a call, `extends PDO`) or no site at all keeps every driver.
    // A driver left out is replaced by a stand-in that answers "could not find driver" and says why.
    $usePdoSqlite = $usePdo;
    // ext/mysqli gates on a MENTION of any `mysqli*` identifier in code: every Zend class, function and MYSQLI_* constant
    // starts with it, so no program owns one without meaning the extension.
    $useMysqli = $demand->mentionsPrefix('mysqli');
    $usePdoPgsql = $usePdo && $demand->opensDriver("pgsql");
    // mysqli rides the pdo_mysql wire (__McPdoMyWire), which throws PDOException and leans on __McPdo and the TLS layer:
    // a mysqli program links the PDO facade and the mysql driver, never sqlite (FFI, -lsqlite3): a stand-in answers its open.
    $usePdoMysql = ($usePdo && $demand->opensDriver("mysql")) || $useMysqli;
    $usePdoCore = $usePdo || $useMysqli;
    // PDO::ERRMODE_WARNING routes through trigger_error, which lives in
    // errors.php — and the demand gate cannot see a call made from the prelude
    // itself, only one made from user code.
    if ($usePdoCore) {
        $useErrors = true;
    }

    // No T_* arm here on purpose: the T_* constants are compile-time folds in
    // LowerPrelude, so a program can use T_STRING with no prelude at all. Only
    // the CALLS and the class need the source.
    // highlight_* live in tokenizer_api.php and CALL token_get_all, so they
    // demand the tokenizer as surely as a direct call does. Left out, the file
    // is not linked and highlight_string() answers a runtime trap.
    $useTokenizer = $demand->callsAny([
            'token_get_all',
            'token_name',
            'highlight_string',
            'highlight_file',
            'show_source',
        ])
        || $demand->mentionsAny(['PhpToken', '__McTok', '__McTokId']);
    // definedFunctions gate: adding a function to prelude/openssl_x509.php
    // enrols it automatically. The class arm matters because a program can take
    // an OpenSSLAsymmetricKey parameter without naming any of the functions.
    // pdo_mysql's caching_sha2_password full authentication RSA-encrypts the password from the prelude, which the
    // demand gate cannot see: a program that can open a network driver carries the openssl prelude (OpenSSL itself is linked into every binary).
    $useOpenssl = $usePdoPgsql || $usePdoMysql || $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($opensslSrc))
        || $demand->mentionsAny(['OpenSSLAsymmetricKey', 'OpenSSLCertificate', 'OpenSSLCertificateSigningRequest']);
    // ext/intl over the host ICU: gated on its functions and its classes, so a
    // program that uses neither never links libicu.
    // One gate per class family; each needs intl.php (UTF-16 helpers, the
    // intl error state), and the selected files ride ONE prelude blob.
    /** @var array<string, string[]> */
    $intlFamilies = [
        "intl_collator.php" => ['Collator', 'ULOC_ACTUAL_LOCALE', 'ULOC_VALID_LOCALE'],
        "intl_numfmt.php" => ['NumberFormatter'],
        "intl_numrange.php" => ['IntlNumberRangeFormatter'],
        "intl_translit.php" => ['Transliterator'],
        "intl_locale.php" => ['Locale'],
        "intl_char.php" => ['IntlChar'],
        "intl_timezone.php" => ['IntlTimeZone'],
        "intl_calendar.php" => ['IntlCalendar', 'IntlGregorianCalendar'],
        "intl_datefmt.php" => ['IntlDateFormatter', 'IntlDatePatternGenerator'],
        "intl_breakiter.php" => [
            'IntlBreakIterator',
            'IntlRuleBasedBreakIterator',
            'IntlCodePointBreakIterator',
            'IntlPartsIterator',
        ],
        "intl_spoof.php" => ['Spoofchecker'],
        "intl_ucnv.php" => ['UConverter'],
        "intl_rb.php" => ['ResourceBundle'],
        "intl_msgfmt.php" => ['MessageFormatter'],
        "intl_listfmt.php" => ['IntlListFormatter'],
        "intl_idn.php" => [
            'IDNA_DEFAULT',
            'IDNA_ALLOW_UNASSIGNED',
            'IDNA_USE_STD3_RULES',
            'IDNA_CHECK_BIDI',
            'IDNA_CHECK_CONTEXTJ',
            'IDNA_NONTRANSITIONAL_TO_ASCII',
            'IDNA_NONTRANSITIONAL_TO_UNICODE',
            'INTL_IDNA_VARIANT_UTS46',
            'IDNA_ERROR_EMPTY_LABEL',
            'IDNA_ERROR_LABEL_TOO_LONG',
            'IDNA_ERROR_DOMAIN_NAME_TOO_LONG',
            'IDNA_ERROR_LEADING_HYPHEN',
            'IDNA_ERROR_TRAILING_HYPHEN',
            'IDNA_ERROR_HYPHEN_3_4',
            'IDNA_ERROR_LEADING_COMBINING_MARK',
            'IDNA_ERROR_DISALLOWED',
            'IDNA_ERROR_PUNYCODE',
            'IDNA_ERROR_LABEL_HAS_DOT',
            'IDNA_ERROR_INVALID_ACE_LABEL',
            'IDNA_ERROR_BIDI',
            'IDNA_ERROR_CONTEXTJ',
        ],
    ];
    // A family another one is built on (picked with it, and listed before it above).
    /** @var array<string, string[]> */
    $intlFamilyNeeds = [
        "intl_calendar.php" => ["intl_timezone.php"],
        "intl_datefmt.php" => ["intl_calendar.php", "intl_timezone.php"],
        "intl_msgfmt.php" => ["intl_numfmt.php", "intl_datefmt.php", "intl_calendar.php", "intl_timezone.php"],
    ];
    // Families whose API takes or returns ext/date objects.
    $intlDateFamilies = ["intl_timezone.php" => true];
    /** @var array<string, string> */
    $intlFamilySrc = [];
    /** @var array<string, bool> */
    $intlChosen = [];
    foreach ($intlFamilies as $file => $names) {
        $intlFamilySrc[$file] = prelude_src_or_empty($file);
        if ($demand->callsAny(
                \Compile\Mir\PreludeDemand::definedFunctions($intlFamilySrc[$file])
            ) || $demand->mentionsAny($names)) {
            $intlChosen[$file] = true;
            foreach ($intlFamilyNeeds[$file] ?? [] as $need) {
                $intlChosen[$need] = true;
            }
        }
    }
    $intlPicked = "";
    foreach ($intlFamilies as $file => $names) {
        if (!isset($intlChosen[$file])) {
            continue;
        }
        $intlPicked .= $intlFamilySrc[$file];
        if (isset($intlDateFamilies[$file])) {
            $useDateTime = true;
        }
    }
    $useIntl = $intlPicked !== ""
        || $demand->callsAny(\Compile\Mir\PreludeDemand::definedFunctions($intlSrc))

        || $demand->mentionsAny(['Normalizer', 'IntlException', 'IntlIterator']);
    // WeakMap / WeakReference: two global class names php owns outright.
    \Compile\Debug::$lazyObjects = $demand->mentionsAny(['newLazyGhost']);
    \Compile\Debug::$btObjects = $demand->queriesBacktrace();
    $useWeak = \Compile\Debug::$lazyObjects || $demand->mentionsAny(['WeakMap', 'WeakReference']);
    // (the native printers, prelude/native/printers.php, call the prelude bodies by their own names)
    $useVarDump = $demand->callsAny(['var_dump', '__mir_var_dump']);
    $useVarExport = $demand->calls('var_export');
    $usePrintR = $demand->callsAny(['print_r', '__mir_print_r_str']);
    // Token-based, so the compiler's own `$fn === 'serialize'` string literals
    // (EmitLlvm::isTagConsumer, CheckTypeDefs::observesObject) demand nothing,
    // and `unserialize(` does not match `serialize`.
    $useSerialize = $demand->calls('serialize');
    $useUnserialize = $demand->calls('unserialize');
    if ($useSession) {
        // The session encoders ARE serialize/unserialize — the `php` handler is
        // `key|serialize(v)` runs, and decoding drives the unserialize prelude's
        // own cursor (__McUnSt) to find where one value ends and the next key
        // begins. A program that never spells either name still needs both.
        $useSerialize = true;
        $useUnserialize = true;
    }
    // CLI prelude (__mc_argv / getopt): $_SERVER and $_ENV are BUILT by it
    // (__mc_server / __mc_env), so they gate it too; the other superglobals seed
    // an empty array literal and need nothing.
    $useCli = $demand->usesVar('argv') || $demand->usesVar('argc')
        || $demand->usesVar('_SERVER') || $demand->usesVar('_ENV')
        || $demand->calls('getopt')
        // no-arg `getenv()` lowers to the $_ENV builder (__mc_env), which lives here.
        || $demand->calls('getenv')
        // sapi.php MENTIONS $_SERVER, and superglobal demand is module-wide: the
        // seed for it is __mc_server(), which lives in cli.php. Without this the
        // request seam would link against an undefined symbol.
        || $useSapi
        // filter_input() & co. read $_SERVER; its seed (__mc_server) lives in cli.php.
        || $useFilterFns;
    // Stack traces cost a frame push at EVERY call, so instrument only when the
    // program actually QUERIES a trace.
    $useBacktrace = $demand->queriesTrace();
    // PreludeDemand has scanned every input source and is no longer needed after
    // the gates above. Its release drops the token-derived maps and, critically,
    // the full source-array ownership it retained during the scan.
    $demand = null;

    // The Throwable hierarchy is unconditional, and it calls __mir_bt_frames —
    // supplied either by the real frame builder or by the stub, never both.
    $coreInterfacesSrc = prelude_src_or_empty("core_interfaces.php");
    $exceptionsSrc = prelude_src_or_empty("exceptions.php");
    // \Resource is unconditional, like the Throwable hierarchy, and for the same
    // reason: it must be REGISTERED IN EVERY MODULE. The stdlib .sig carries
    // functions only — no classes — so a class living in src/Runtime is invisible
    // to a user program: `$f instanceof Resource` read false while the stdlib's
    // own is_resource() read true, and STDOUT's properties came back as raw bits
    // (float(5.0E-324)). Exceptions already prove the prelude route works: a
    // RuntimeException thrown inside the stdlib is caught by user code.
    // Not PreludeDemand-gated — a resource can arrive from any stdlib call, and
    // a demand scan cannot see that.
    $resourceSrc = prelude_src_or_empty("resource.php");
    $backtraceSrc = prelude_src_or_empty($useBacktrace ? "backtrace.php" : "backtrace_stub.php");
    $varDumpSrc = $useVarDump ? prelude_src_or_empty("var_dump.php") : "";
    if ($useSerialize && $serializeSrc === "") {
        dprint("compile failed: prelude: cannot read serialize.php");
        return null;
    }
    if ($useUnserialize && $unserializeSrc === "") {
        dprint("compile failed: prelude: cannot read unserialize.php");
        return null;
    }
    if ($useVarExport && $varExportSrc === "") {
        dprint("compile failed: prelude: cannot read var_export.php");
        return null;
    }
    if ($useSapi && $sapiSrc === "") {
        dprint("compile failed: prelude: cannot read sapi.php");
        return null;
    }
    if ($useSession && $sessionSrc === "") {
        dprint("compile failed: prelude: cannot read session.php");
        return null;
    }
    if ($useBuffer && $bufferSrc === "") {
        dprint("compile failed: prelude: cannot read buffer.php");
        return null;
    }
    if ($useHttp && $httpSrc === "") {
        dprint("compile failed: prelude: cannot read http.php");
        return null;
    }
    if ($useDs && $dsSrc === "") {
        dprint("compile failed: prelude: cannot read ds.php");
        return null;
    }
    if ($useFilterFns && $filterFnsSrc === "") {
        dprint("compile failed: prelude: cannot read filter_fns.php");
        return null;
    }
    if ($useFilter && $filterSrc === "") {
        dprint("compile failed: prelude: cannot read filter.php");
        return null;
    }
    if ($useWs && $wsSrc === "") {
        dprint("compile failed: prelude: cannot read websocket.php");
        return null;
    }
    if ($useXml && ($xmlSrc === "" || $xmlXpathSrc === "")) {
        dprint("compile failed: prelude: cannot read xml.php / xml_xpath.php");
        return null;
    }
    if ($useXmlDom && $xmlDomSrc === "") {
        dprint("compile failed: prelude: cannot read xml_dom.php");
        return null;
    }
    if ($useCurl && $curlSrc === "") {
        dprint("compile failed: prelude: cannot read curl.php");
        return null;
    }
    if ($useCurlMulti && $curlMultiSrc === "") {
        dprint("compile failed: prelude: cannot read curl_multi.php");
        return null;
    }
    if ($usePdoCore && ($pdoSrc === "" || $pdoSqliteSrc === "" || $pdoSqliteOffSrc === "" || $pdoSqlSrc === "" || $pdoPgsqlSrc === "" || $pdoMysqlSrc === "" || $pdoPgsqlOffSrc === "" || $pdoMysqlOffSrc === "")) {
        dprint("compile failed: prelude: cannot read pdo.php / pdo_sqlite.php / pdo_sql.php / pdo_pgsql.php / pdo_mysql.php");
        return null;
    }
    if ($useMysqli && ($mysqliSrc === "" || $mysqliFnSrc === "")) {
        dprint("compile failed: prelude: cannot read mysqli.php / mysqli_fn.php");
        return null;
    }
    if ($useTokenizer && ($tokenizerSrc === "" || $tokenizerApiSrc === "")) {
        dprint("compile failed: prelude: cannot read tokenizer.php / tokenizer_api.php");
        return null;
    }
    if ($coreInterfacesSrc === "" || $exceptionsSrc === "" || $resourceSrc === "" || $backtraceSrc === "" || ($useVarDump && $varDumpSrc === "")) {
        dprint(
            "compile failed: prelude not found (looked in \$MANTICORE_PRELUDE, "
            . "<compiler>/../prelude and <compiler>/../lib/prelude)"
        );
        return null;
    }
    if ($useSplIterators && $splIteratorsSrc === "") {
        dprint("compile failed: prelude: cannot read spl_iterators.php");
        return null;
    }
    if ($useArrayClasses && $arrayClassesSrc === "") {
        dprint("compile failed: prelude: cannot read spl_arrays.php");
        return null;
    }
    if ($useDateTime && $dateTimeSrc === "") {
        dprint("compile failed: prelude: cannot read datetime.php");
        return null;
    }
    if (CompileArgs::$backend === 'native') {
        $stmts[] = __mc_native_incl_resolve($includeSlots, $includeUnits);
    }
    $program = new \Parser\Ast\Program($stmts, '', $aliases, $docs);
    // The pipeline throws RuntimeException on an unsupported construct.
    // Catch it so the compiler reports cleanly (and, in the self-hosted
    // binary, does NOT crash on an uncaught throw — the top-level uncaught
    // path longjmps on an unset handler jmp_buf → PAC fault → SIGSEGV).
    try {
        $module = new \Compile\Mir\Module();
        $module->needsBacktrace = $useBacktrace;
        $module->needsErrorHandlers = $useErrors;
        $module->needsOb = $useOb;
        $module->sourceFile = CompileArgs::$files[0] ?? '';
        $lower = new \Compile\Mir\Passes\LowerFromAst($program);
        $lower->walkerReachabilityKnown = true;
        if ($walkerDynamic) {
            $lower->walkerReachabilityKnown = false;
        } else {
            foreach ($walkerRoots as $root => $_) {
                $lower->walkerReachableClasses[$root] = true;
            }
        }
        $lower->includeVarDump = $useVarDump;
        $lower->nativePrinters = CompileArgs::$backend === 'native';
        $lower->includeVarExport = $useVarExport;
        $lower->varExportSrc = $useVarExport ? $varExportSrc : "";
        $lower->includePrintR = $usePrintR;
        $lower->includeSerialize = $useSerialize;
        $lower->serializeSrc = $serializeSrc;
        $lower->includeUnserialize = $useUnserialize;
        $lower->unserializeSrc = $unserializeSrc;
        $lower->nativeUnserTable = CompileArgs::$backend === 'native';
        $lower->includeArrayClasses = $useArrayClasses;
        $lower->includeClassUses = $useClassUses;
        $lower->includeReflection = $useReflection;
        $lower->includeReflectionConstant = $useReflectionConstant;
        $lower->includeClassRegistry = $useClassRegistry;
        $lower->includeDocFactories = $useReflection && $useReflDocs;
        $lower->includeAttributes = $useAttributes;
        $lower->includeDateTime = $useDateTime;
        $lower->includeArrayFns = $useArrayFns;
        $lower->includeArrayFnsExt = $useArrayFnsExt;
        $lower->includeCli = $useCli;
        // Library targets carry the extra bookkeeping their `.sig` exports.
        $lower->emitLibrary = CompileArgs::$emitLibrary && CompileArgs::$exportTypes;
        $lower->exportRuntimeTypes = CompileArgs::$emitLibrary && !CompileArgs::$exportTypes;
        $lower->externClassDecls = CompileArgs::$externClassDecls;
        $lower->runtimeClassNames = CompileArgs::$runtimeClassNames;
        $lower->externClassMeta = CompileArgs::$externClassMeta;
        $lower->externConstants = CompileArgs::$externConstants;
        $lower->exceptionsSrc = $coreInterfacesSrc . $exceptionsSrc;
        $lower->resourceSrc = $resourceSrc;
        // the native backend has its own \Fiber (prelude/native/fiber.php, from the stdlib unit by demand)
        $lower->fiberSrc = $useFiber && CompileArgs::$backend !== "native" ? $fiberSrc : "";
        $lower->ioPollSrc = $useIoPoll ? $ioPollSrc : "";
        $lower->streamErrorsSrc = $useStreamErrors ? $streamErrorsSrc : "";
        $lower->errorsSrc = $useErrors ? $errorsSrc : "";
        $lower->obSrc = $useOb ? $obSrc : "";
        $lower->autoloadSrc = $useAutoload ? $autoloadSrc : "";
        $lower->binarySrc = $useBinary ? $binarySrc : "";
        $lower->sapiSrc = $useSapi ? $sapiSrc : "";
        $lower->sessionSrc = $useSession ? $sessionSrc : "";
        $lower->asyncSrc = $useAsync ? $asyncSrc : "";
        $lower->pcntlSrc = $usePcntl ? $pcntlSrc : "";
        $lower->bufferSrc = $useBuffer ? $bufferSrc : "";
        $lower->httpSrc = $useHttp ? $httpSrc : "";
        $lower->wsSrc = $useWs ? $wsSrc : "";
        $lower->dsSrc = $useDs ? $dsSrc : "";
        $lower->timeSrc = $useTime ? $timeSrc : "";
        $lower->randomSrc = $useRandom ? $randomSrc : "";
        $lower->bcmathSrc = $useBcmath ? $bcmathSrc : "";
        $lower->sortDirectionSrc = $useSortDirection ? $sortDirectionSrc : "";
        $lower->overloadSrc = $useOverload ? $overloadSrc : "";
        $lower->filterSrc = $useFilter ? $filterSrc : "";
        $lower->filterFnsSrc = $useFilterFns ? $filterFnsSrc : "";
        $lower->xmlSrc = $useXml ? $xmlSrc : "";
        $lower->xmlXpathSrc = $useXml ? $xmlXpathSrc : "";
        $lower->xmlDomSrc = $useXmlDom ? $xmlDomSrc : "";
        $lower->curlSrc = $useCurl ? $curlSrc : "";
        $lower->curlMultiSrc = $useCurlMulti ? $curlMultiSrc : "";
        $lower->pdoSrc = $usePdoCore ? $pdoSrc : "";
        $lower->pdoSqliteSrc = $usePdoSqlite ? $pdoSqliteSrc : ($usePdoCore ? $pdoSqliteOffSrc : "");
        $lower->pdoSqlSrc = ($usePdoPgsql || $usePdoMysql) ? $pdoSqlSrc : "";
        $lower->pdoPgsqlSrc = $usePdoPgsql ? $pdoPgsqlSrc : ($usePdoCore ? $pdoPgsqlOffSrc : "");
        $lower->pdoMysqlSrc = $usePdoMysql ? $pdoMysqlSrc : ($usePdoCore ? $pdoMysqlOffSrc : "");
        $lower->mysqliSrc = $useMysqli ? $mysqliSrc . $mysqliFnSrc : "";
        $lower->tokenizerSrc = $useTokenizer ? $tokenizerSrc : "";
        $lower->tokenizerApiSrc = $useTokenizer ? $tokenizerApiSrc : "";
        $lower->opensslSrc = $useOpenssl ? $opensslSrc : "";
        $lower->opensslClassesSrc = $useOpensslClasses ? $opensslClassesSrc : "";
        $lower->intlSrc = ($useIntl ? $intlSrc : "") . $intlPicked;
        $lower->weakSrc = $useWeak ? $weakSrc : "";
        $lower->backtraceSrc = $backtraceSrc;
        $lower->varDumpSrc = $varDumpSrc;
        $lower->arrayClassesSrc = $arrayClassesSrc;
        $lower->splIteratorsSrc = $useSplIterators ? $splIteratorsSrc : "";
        $lower->reflectionSrc = $reflectionSrc;
        $lower->attributesSrc = $attributesSrc;
        $lower->dateTimeSrc = $dateTimeSrc;
        $lower->arrayFnsSrc = $arrayFnsSrc;
        $lower->arrayFnsExtSrc = $arrayFnsExtSrc;
        $lower->cliSrc = $cliSrc;
        $lower->printRSrc = $printRSrc;
        // Bundled-stdlib signatures (declare-only externs) so user calls
        // (str_starts_with / ctype_* / file_*) resolve + type, with the body
        // linked from stdlib.o. Collected by CompileCommand on the native path;
        // empty during the Zend bootstrap build and for --emit-library.
        $lower->externDecls = CompileArgs::$externDecls;
        /** @var array<string, bool> $dlAbs */
        $dlAbs = [];
        foreach (CompileArgs::$demandLoadedPaths as $dlPath => $_dl) {
            $dlAbs[__mc_abs_source_path((string)$dlPath)] = true;
        }
        $lower->demandLoadedFiles = $dlAbs;
        /** @var array<string, bool> $unitAbs */
        $unitAbs = [];
        foreach ($includeSlots as $unitPath => $_slot) {
            $unitAbs[(string)$unitPath] = true;
        }
        $entryAbs = __mc_abs_source_path(isset($paths[$lastIdx]) ? $paths[$lastIdx] : '');
        if ($entryAbs !== '') {
            $unitAbs[$entryAbs] = true;
        }
        $lower->compileUnitFiles = $unitAbs;
        $lower->lazyUnitDone = $lazyUnitDone;
        // User-facing lowering errors are recorded (and lowering carries on); the
        // gate after run() reports them all.
        $lower->diags = $diag;
        \Compile\Stats::step('prelude demand', $demandT, -1, -1);
        $statT = \Compile\Stats::begin('LowerFromAst');
        $module = $lower->run($module);
        if ($collect === null) {
            /** @var string[] $extNames */
            $extNames = [];
            foreach (CompileArgs::$externDecls as $extDecl) { $extNames[] = \strtolower($extDecl->name); }
            /** @var array<string, bool> $userAbs */
            $userAbs = [];
            foreach ($paths as $up) { $userAbs[__mc_abs_source_path((string)$up)] = true; }
            \Compile\Mir\UndefinedFunctionScan::run($module, $diag, $extNames, $userAbs, $lower->userCallNames, $lower->userCallFiles, $lower->userCallLines, $lower->userCallFns, $lower->userCallGuards);
        }
        $diag->resolveSiteFns();
        $reach = null;
        if ($collect === null) {
            /** @var array<string, array<string, bool>> $classRefs */
            $classRefs = [];
            foreach ($lower->staticClassRefs as $rc => $rfns) {
                foreach ($rfns as $rfn => $_r) { $classRefs[(string)$rc][$diag->resolveFn((string)$rfn)] = true; }
            }
            $reachT = \Compile\Stats::begin('Reachability');
            /** @var array<string, array<string, bool>> $dynRefs */
            $dynRefs = [];
            foreach ($lower->dynClassRefs as $rc => $rfns) {
                foreach ($rfns as $rfn => $_r) { $dynRefs[(string)$rc][$diag->resolveFn((string)$rfn)] = true; }
            }
            $reach = \Compile\Mir\Reachability::compute($module, $classRefs, $dynRefs, CompileArgs::$emitLibrary);
            $reach->closureDisplay = $lower->closureDisplay;
            \Compile\Stats::step('Reachability', $reachT, \count($module->functions), \count($module->classes));
            $reachDump = (string)\getenv('MANTICORE_REACH_DUMP');
            if ($reachDump === '1' || $reachDump === '2') {
                $rd = $reach->dump($reachDump === '2');
                foreach ($diag->useSites as $sk => $sites) {
                    foreach ($sites as $site) {
                        foreach ($site['fns'] as $sfnv) {
                            $sfn = (string)$sfnv;
                            $rd .= 'site: ' . (string)$sk . ' line=' . (string)$site['line'] . ' fn=' . $sfn
                                . ' reach=' . ($reach->reaches($sfn) ? '1' : '0') . ' maybe=' . ($reach->maybeReaches($sfn) ? '1' : '0') . "\n";
                        }
                    }
                }
                dprint(\rtrim($rd, "\n"));
            }
            $diag->applyReachability($reach, CompileArgs::$allowUndefinedTraps, $lower->sawDynConstant, CompileArgs::$allowUndefined);
        }
        if ($collect !== null) {
            foreach ($diag->items as $it) {
                if ($it->severity === 'error') {
                    $collect->lines[] = 'line ' . (string)$it->line . ': error: ' . $it->message;
                }
            }
        }
        if ($collect === null) {
            if ($diag->hasErrors()) {
                dprint($diag->render(CompileArgs::$showAllDiagnostics));
                return null;
            }
            if (\count($diag->items) > 0) {
                dprint($diag->render(CompileArgs::$showAllDiagnostics));
            }
        }
        if (CompileArgs::$checkOnly) {
            return $module;
        }
        // Path → value-slot map for `require`/`include`. Set after lowering
        // because that is when the Module exists; the map itself was built at
        // parse-merge time, the only point that still knows which file each
        // top-level statement came from.
        $module->includeSlots = $includeSlots;
        $module->includeUnits = $includeUnits;
        \Compile\Stats::step('LowerFromAst', $statT, \count($module->functions), \count($module->classes));
        if (CompileArgs::$backend === 'native') {
            \Compile\Native\Lower::nullArrayRefParams($module);
            \Compile\Native\NativeLib::openParams($module);
            \Compile\Native\NativeLib::unionReturns($module);
            \Compile\Native\NativeLib::redeclaredArrays($module);
        }
        // `if (is_int($x))` reads an unboxed copy of a cell $x ({@see NarrowScalarGuards}).
        $module = (new \Compile\Mir\Passes\NarrowScalarGuards())->run($module);
        CompileArgs::$linkStdlib = $lower->externInjected;
        $analysisContext = null;
        $worklistMode = \getenv('MANTICORE_WORKLIST');
        if ($worklistMode === 'collect' || $worklistMode === 'verify' || $worklistMode === 'on') {
            $analysisContext = new \Compile\Mir\AnalysisContext($module);
        }
        // The AST is DEAD from here: lowering produced the module and the two
        // fields read just above were the last of it. Nothing below this line
        // touches $lower / $program / $stmts — but they kept the whole tree
        // reachable for the rest of the compile, INCLUDING the clang run, which
        // is 12 of the 13 seconds on a 510 KB input. Measured: the AST for that
        // input is 86 MB (~170x the source), and a 2 MB input carries 1.5 M live
        // 64-byte nodes. Dropping the references here is the only thing that
        // frees them — the runtime is refcounted and an AST is a tree, so the
        // release is immediate and complete.
        $stmts = [];
        $program = null;
        $lower = null;
        \Manticore\Allocator::release('after-lower');
        $statT = \Compile\Stats::begin('ConstFold');
        $fold = new \Compile\Mir\Passes\ConstFold();
        $module = $fold->run($module);
        \Compile\Stats::step('ConstFold', $statT, \count($module->functions), -1);
        // ConstFold keeps per-function work state; no result is needed after run.
        $fold = null;
        \Manticore\Allocator::release('after-constfold');
        $statT = \Compile\Stats::begin('DeadStore');
        $dse = new \Compile\Mir\Passes\DeadStore();
        $module = $dse->run($module);
        \Compile\Stats::step('DeadStore', $statT, \count($module->functions), -1);
        // DeadStore's used-local map is only needed during this pass.
        $dse = null;
        \Manticore\Allocator::release('after-deadstore');
        $statT = \Compile\Stats::begin('InferTypes #1');
        $infer = new \Compile\Mir\Passes\InferTypes(null, $analysisContext);
        $module = $infer->run($module);
        \Compile\Stats::step('InferTypes #1', $statT, \count($module->functions), -1);
        // InferTypes owns several module-wide maps; retain only annotations on Module.
        $infer = null;
        \Manticore\Allocator::release('after-infer-1');
        // Define the locals whose only definition is a by-ref ARGUMENT position
        // (php's out-parameter spelling). Runs here because a MethodCall_
        // receiver has no class before inference, and because InferTypes #2
        // below types the inits it plants. Must follow DeadStore — a store
        // inserted earlier would be a DSE candidate.
        $statT = \Compile\Stats::begin('VivifyRefArgs');
        $module = (new \Compile\Mir\Passes\VivifyRefArgs())->run($module);
        \Compile\Stats::step('VivifyRefArgs', $statT, \count($module->functions), -1);
        // A `$recv->m(...)` whose receiver lowering could not type gets the
        // method's parameters now that inference has; InferTypes #2 below types
        // the rebuilt body.
        $module = (new \Compile\Mir\Passes\ResolveMethodFcc())->run($module);
        // Narrow CONCRETE, param-independent bare-`array` returns now (a literal
        // `mk(){ return ["x"=>1]; }` → assoc[string,int]) so a call-site
        // `array_filter(mk(), …)` fuses on a concrete element and its result is
        // typed for the consumer (an erased vec[unknown] would read raw elements
        // as cells across a boxing boundary). Erased-param helpers (whose return
        // Monomorphize re-shapes) are skipped → the full post-Mono NarrowReturns
        // handles them.
        $statT = \Compile\Stats::begin('NarrowReturns (concreteOnly)');
        $narrowConcrete = new \Compile\Mir\Passes\NarrowReturns(true, $analysisContext, $worklistMode === 'on');
        $module = $narrowConcrete->run($module);
        \Compile\Stats::step('NarrowReturns (concreteOnly)', $statT, \count($module->functions), -1);
        // A narrowing pass that ran a full inference leaves nothing for a second
        // one to type: InferTypes #3 re-infers after InlineClosures anyway.
        if (!$narrowConcrete->moduleTyped) {
            $statT = \Compile\Stats::begin('InferTypes #2');
            $infer2 = new \Compile\Mir\Passes\InferTypes(
                ($analysisContext !== null && $worklistMode === 'on')
                    ? $analysisContext->scope() : null,
                $analysisContext
            );
            $module = $infer2->run($module);
            \Compile\Stats::step('InferTypes #2', $statT, \count($module->functions), -1);
            $infer2 = null;
        }
        $narrowConcrete = null;
        \Manticore\Allocator::release('after-infer-2');
        // Eliminate the boxed-cell closure ABI where it's avoidable: inline
        // captureless single-expr arrow closures at known invoke sites, and
        // fuse array_map/array_filter/array_reduce over a concrete array with a
        // literal closure into a native typed loop. Re-infer so the spliced /
        // fused expressions type from their (now concrete) operands.
        $statT = \Compile\Stats::begin('InlineClosures');
        $inlineCl = new \Compile\Mir\Passes\InlineClosures();
        $module = $inlineCl->run($module);
        \Compile\Stats::step('InlineClosures', $statT, \count($module->functions), -1);
        $inlineCl = null;
        \Manticore\Allocator::release('after-inline-closures');
        // `#[Overload]`: argument types are known by now, and the InferTypes run
        // below re-derives each retargeted call's type from its overload.
        $module = (new \Compile\Mir\Passes\ResolveOverloads())->run($module);
        $statT = \Compile\Stats::begin('InferTypes #3');
        $infer3 = new \Compile\Mir\Passes\InferTypes(null, $analysisContext);
        $module = $infer3->run($module);
        \Compile\Stats::step('InferTypes #3', $statT, \count($module->functions), -1);
        // Specialize erased-array / polymorphic functions per call-site
        // argument shape (runs after InferTypes so call-arg types are known;
        // re-runs InferTypes internally when it specializes anything).
        $statT = \Compile\Stats::begin('Monomorphize');
        $mono = new \Compile\Mir\Passes\Monomorphize($analysisContext, $infer3);
        $infer3 = null;
        $module = $mono->run($module);
        \Compile\Stats::step('Monomorphize', $statT, \count($module->functions), -1);
        $monoLight = $mono->lightRoundRan;
        $mono = null;
        \Manticore\Allocator::release('after-monomorphize');
        // The last full inference's instance, kept across FuseSplitJoin and TypeCheck: a dropped docblock claim
        // re-infers only what it touches through it, and NarrowReturns closes on a full run.
        $lastInfer = null;
        // Native: a parameter left `unknown` is a cell there (the LLVM path reads it as a raw word); type it so
        // before the last inference so what flows from it — returns, joins, call nodes — agrees, and the memory
        // passes see the cell.
        if (CompileArgs::$backend === 'native' && \Compile\Native\Lower::eraseUnknownParams($module)) {
            $statT = \Compile\Stats::begin('InferTypes native');
            $lastInfer = new \Compile\Mir\Passes\InferTypes(null, $analysisContext);
            $module = $lastInfer->run($module);
            if ($analysisContext !== null) { $lastInfer = null; }
            \Compile\Stats::step('InferTypes native', $statT, \count($module->functions), -1);
        }
        if (\getenv('MANTICORE_INFER_LIGHT') === '0') { $lastInfer = null; }
        // Fuse implode(explode()) split-join round-trips into one native
        // str_replace (zero intermediate array/segment allocs). After Mono so
        // types + explode arg-counts are settled; before InferEffects so the
        // analysis sees the fused form.
        $statT = \Compile\Stats::begin('FuseSplitJoin');
        $module = (new \Compile\Mir\Passes\FuseSplitJoin())->run($module);
        \Compile\Stats::step('FuseSplitJoin', $statT, \count($module->functions), -1);
        // Compile-time type checker. ON by default (`MANTICORE_TYPECHECK=0`
        // turns it off) — the last step of the value-channel epic
        // ({@see docs/design/value-channels.md}). It emits `line N: error: …`
        // diagnostics (string arithmetic, array-ness arg / return mismatches,
        // genuinely-incompatible array↔scalar / object↔scalar uses) and any one
        // of them is fatal: a clean diagnostic beats a downstream clang failure
        // or wrong codegen. It was gated off for a year because the self-host
        // corpus leaned on patterns it flagged; those are gone (the channel
        // producers were the last of them), and the compiler, the stdlib and
        // the whole AOT corpus report zero.
        // ANALYSIS MODE ($collect set): run the checker unconditionally and
        // COLLECT its findings for the `analyze` command instead of aborting.
        // The array-REPRESENTATION conflict check ({@see TypeCheck::$reprOnly})
        // is the one rule here that flags a MISCOMPILE rather than a style
        // opinion: it mirrors the codegen's own key/element reader choice, so a
        // hit means the callee walks the buffer at the wrong type — the silent
        // SIGSEGV that `array<string,V>` fed an int-keyed array produces.
        //
        // It is therefore FATAL BY DEFAULT — the one rule here that is. The
        // self-host source was made honest first: the `name => Type` maps and
        // the set-shaped params now carry `array<string, …>` docblocks instead
        // of a bare `array` that inference guessed `vec` for. Compiler and all
        // 573 AOT cases report zero hits, so a NEW conflict is a compile error
        // instead of a SIGSEGV at run time.
        $tcFlag = \getenv("MANTICORE_TYPECHECK");
        // Unset (getenv answers false) is ON; only an explicit "0" / "" is off.
        $tcOn = $collect !== null || !\is_string($tcFlag)
            || ($tcFlag !== "" && $tcFlag !== "0");
        {
            $statT = \Compile\Stats::begin('TypeCheck');
            $tc = new \Compile\Mir\Passes\TypeCheck();
            $claimLight = false;
            $tc->reprOnly = !$tcOn;
            $tc->strictShapes = CompileArgs::$strictShapes || \getenv("MANTICORE_TYPECHECK_STRICT") === "1";
            // A provable argument mismatch in a user program is a run-time
            // TypeError at the site, as in php; bin/build (the tree compiling
            // itself) sets MANTICORE_TYPECHECK_STRICT and keeps it a build error.
            $tc->demoteArgMismatch = $collect === null && \getenv("MANTICORE_TYPECHECK_STRICT") !== "1";
            $module = $tc->run($module);
            // A docblock key claim an argument contradicted was dropped: the callee's body was typed by the claim, so
            // infer again and check over the real types (bounded: each round only ever moves a key to the cell channel).
            for ($redo = 0; $redo < 3 && $tc->claimsDropped; $redo++) {
                $redoT = \Compile\Stats::begin('  TypeCheck InferTypes redo');
                if ($lastInfer !== null) {
                    $lastInfer->reinferAfterClaimDrop($module, $tc->droppedFns);
                    $claimLight = true;
                } else {
                    $module = (new \Compile\Mir\Passes\InferTypes(null, $analysisContext))->run($module);
                }
                \Compile\Stats::step('  TypeCheck InferTypes redo', $redoT, \count($module->functions), -1);
                $tc2 = new \Compile\Mir\Passes\TypeCheck();
                $tc2->reprOnly = $tc->reprOnly;
                $tc2->strictShapes = $tc->strictShapes;
                $tc2->demoteArgMismatch = $tc->demoteArgMismatch;
                $tc = $tc2;
                $module = $tc->run($module);
            }
            \Compile\Stats::step('TypeCheck', $statT, \count($module->functions), -1);
            foreach (\array_merge($module->docWarnings, $tc->warnings) as $tw) {
                if ($collect !== null) {
                    $collect->lines[] = $tw;
                } else {
                    dprint($tw);
                }
            }
            $module->docWarnings = [];
            if ($collect !== null) {
                foreach ($tc->errors as $te) {
                    $collect->lines[] = $te;
                }
            } elseif (\count($tc->errors) > 0) {
                foreach ($tc->errors as $te) {
                    dprint($te);
                }
                $tc = null;
                \Manticore\Allocator::release('typecheck-error');
                return null;
            }
            $tc = null;
        }
        \Manticore\Allocator::release('after-typecheck');
        $statT = \Compile\Stats::begin('NarrowReturns (full)');
        $narrow = new \Compile\Mir\Passes\NarrowReturns(false, $analysisContext, $worklistMode === 'on');
        // a light claim-drop round left the module for a full inference to close
        $narrow->needsFullInfer = $monoLight || $claimLight;
        $lastInfer = null;
        $module = $narrow->run($module);
        \Compile\Stats::step('NarrowReturns (full)', $statT, \count($module->functions), -1);
        // a `@return` the full narrowing found contradicted ({@see \Compile\Mir\Module::docMismatch})
        foreach ($module->docWarnings as $dw) {
            if ($collect !== null) {
                $collect->lines[] = $dw;
            } else {
                dprint($dw);
            }
        }
        $module->docWarnings = [];
        // The report's last `deps run` line must move nothing: the pass above has to
        // leave a true fixpoint, or a property stays narrower than what is stored in it.
        if (\Compile\Mir\ShadowDeps::enabled()) { $module = (new \Compile\Mir\Passes\InferTypes(null, $analysisContext))->run($module); }
        $narrow = null;
        // NarrowReturns sharpened erased call results to objects: a string param they
        // reach needs its `__toString` cast, which the first check could not see.
        $tcCast = new \Compile\Mir\Passes\TypeCheck();
        $tcCast->reprOnly = true;
        $tcCast->castOnly = true;
        $module = $tcCast->run($module);
        // A `string[]` claim an argument NarrowReturns sharpened to objects contradicts was dropped: the callee's body was
        // typed by the claim, so infer again over the real element type.
        if ($tcCast->claimsDropped) {
            $module = (new \Compile\Mir\Passes\InferTypes(null, $analysisContext))->run($module);
            foreach ($module->docWarnings as $dw) {
                if ($collect !== null) {
                    $collect->lines[] = $dw;
                } else {
                    dprint($dw);
                }
            }
            $module->docWarnings = [];
        }
        $tcCast = null;
        $digestPath = \getenv('MANTICORE_TYPE_DIGEST');
        if (\is_string($digestPath) && $digestPath !== '') {
            // debug: one line per function — its signature and a crc of every node type — then stop; two compiles diff
            $dumper = new \Compile\Mir\Passes\InferTypes(null, null);
            $dl = '';
            foreach ($module->functions as $dfn) {
                $sig = $dfn->returnType->toString();
                foreach ($dfn->params as $dp) { $sig .= ',' . $dp->type->toString(); }
                $dl .= $dfn->name . ' ' . $sig . ' ' . (string)\crc32(\implode("\n", $dumper->typeDump($dfn))) . "\n";
                $only = (string)\getenv('MANTICORE_TYPE_DIGEST_FN');
                if ($only !== '' && \preg_match('/' . $only . '/', $dfn->name) === 1) { $dl .= \implode("\n", $dumper->typeDump($dfn)) . "\n"; }
            }
            foreach ($module->classes as $dcn => $dcd) {
                foreach ($dcd->propertyTypes as $dpn => $dpt) { $dl .= (string)$dcn . '::$' . (string)$dpn . ' ' . $dpt->toString() . "\n"; }
            }
            \file_put_contents($digestPath, $dl);
            exit(0);
        }
        \Manticore\Allocator::release('after-narrow');
        // The `#[TypeDef]` soundness gate: an erased value must never reach a
        // site that would observe it AS AN OBJECT (`===`, instanceof, var_dump, a
        // `mixed` slot). Runs once types are final and before any memory pass —
        // a boxed cell downstream has already lost the marker. Throws; the catch
        // below turns it into a compile error.
        $statT = \Compile\Stats::begin('CheckTypeDefs');
        $checkTypeDefs = new \Compile\Mir\Passes\CheckTypeDefs();
        if ($collect !== null) {
            $checkTypeDefs->collectMode = true;
        }
        $module = $checkTypeDefs->run($module);
        \Compile\Stats::step('CheckTypeDefs', $statT, \count($module->functions), -1);
        if ($collect !== null) {
            foreach ($checkTypeDefs->errors as $te) {
                $collect->lines[] = $te;
            }
            $checkTypeDefs = null;
            // Analysis needs nothing past the type checks; the memory passes are
            // codegen-only and can crash on the very unsoundness just collected.
            return $module;
        }
        $checkTypeDefs = null;
        // `$s[$i]` mints a fresh 1-char string — a malloc per character read.
        // Where the character is only ever compared to a one-char literal or
        // passed to ord(), read the byte instead. Before the memory passes, so rc
        // never sees the strings that are no longer created.
        $statT = \Compile\Stats::begin('ReflectAnalysis');
        $refl = new \Compile\Mir\Passes\ReflectAnalysis();
        $refl->run($module);
        \Compile\Stats::step('ReflectAnalysis', $statT, -1, \count($module->classes));
        $module->reflectAll = $refl->all;
        $module->reflectNames = $refl->names;
        $module->hasClassAlias = $refl->sawAlias;
        if (\Compile\Debug::$reflectReport) {
            // Built with an explicit loop, NOT
            //   $rnames = $refl->all ? ['<ALL>'] : \array_keys($refl->names);
            // That ternary unions two array sources; its elements then read back
            // as raw pointers under the native self-build and implode() SIGSEGVs
            // the compiler. Green under Zend. See [[reflection-epic]].
            /** @var string[] $rnames */
            $rnames = [];
            if ($refl->all) {
                $rnames[] = '<ALL — an unresolved name escaped>';
            } else {
                foreach ($refl->names as $rn => $rv) {
                    $rnames[] = $rn;
                }
            }
            dprint(
                'reflect: ' . (string)\count($rnames) . ' class(es) carry metadata: '
                . \implode(', ', $rnames)
            );
        }
        $refl = null;
        \Manticore\Allocator::release('after-reflect-analysis');
        $statT = \Compile\Stats::begin('DemoteCharLocals');
        $module = (new \Compile\Mir\Passes\DemoteCharLocals())->run($module);
        \Compile\Stats::step('DemoteCharLocals', $statT, -1, -1);
        $statT = \Compile\Stats::begin('InferEffects');
        $effects = new \Compile\Mir\Passes\InferEffects();
        $module = $effects->run($module);
        \Compile\Stats::step('InferEffects', $statT, -1, -1);
        $effects = null;
        \Manticore\Allocator::release('after-infer-effects');
        $statT = \Compile\Stats::begin('InferAllocKind');
        $allocKind = new \Compile\Mir\Passes\InferAllocKind();
        $module = $allocKind->run($module);
        \Compile\Stats::step('InferAllocKind', $statT, -1, -1);
        $allocKind = null;
        \Manticore\Allocator::release('after-infer-alloc-kind');
        $statT = \Compile\Stats::begin('ApplyMemoryMode');
        $memMode = new \Compile\Mir\Passes\ApplyMemoryMode(CompileArgs::$memory);
        $module = $memMode->run($module);
        \Compile\Stats::step('ApplyMemoryMode', $statT, -1, -1);
        $memMode = null;
        \Manticore\Allocator::release('after-memory-mode');
        $statT = \Compile\Stats::begin('SpillFreshBases');
        $module = (new \Compile\Mir\Passes\SpillFreshBases())->run($module);
        \Compile\Stats::step('SpillFreshBases', $statT, -1, -1);
        if (CompileArgs::$stopBeforeMemoryOps) { return $module; }
        $statT = \Compile\Stats::begin('MaterializeBoxes');
        $module = (new \Compile\Mir\Passes\MaterializeBoxes())->run($module);
        \Compile\Stats::step('MaterializeBoxes', $statT, -1, -1);
        $statT = \Compile\Stats::begin('InsertMemoryOps');
        $module = (new \Compile\Mir\Passes\InsertMemoryOps())->run($module);
        \Compile\Stats::step('InsertMemoryOps', $statT, -1, -1);
        $statT = \Compile\Stats::begin('OwnershipFlow');
        $module = (new \Compile\Mir\Passes\OwnershipFlow())->run($module);
        \Compile\Stats::step('OwnershipFlow', $statT, -1, -1);
        \Manticore\Allocator::release('after-memory-ops');
        $statT = \Compile\Stats::begin('Verify');
        $verify = new \Compile\Mir\Passes\Verify();
        $module = $verify->run($module);
        \Compile\Stats::step('Verify', $statT, \count($module->functions), \count($module->classes));
        $verify = null;
        if (\Compile\Stats::reporting()) { \Compile\Stats::line(\Compile\Mir\PrecisionCensus::line($module)); }
        $fpOut = \getenv('MANTICORE_FN_FP');
        if ($fpOut !== false && $fpOut !== '') {
            $fh = \fopen($fpOut, 'w');
            foreach ($module->functions as $fpFn) {
                $acc = 0;
                $fpStack = [$fpFn->body];
                while ($fpStack !== []) {
                    $fpN = \array_pop($fpStack);
                    $acc = (($acc * 31) + \crc32($fpN->type->exactString())) & 0x7fffffff;
                    foreach (\Compile\Mir\Walk::children($fpN) as $fpC) { $fpStack[] = $fpC; }
                }
                \fwrite($fh, $fpFn->name . "\t" . $fpFn->file . "\t" . (string)$acc . "\t" . $fpFn->returnType->exactString() . "\n");
            }
            \fclose($fh);
        }
        \Manticore\Allocator::release('before-emit');
        if ($analysisContext !== null) {
            $finalScope = $analysisContext->scope();
            \Compile\Stats::line(
                'deps-final: changes=' . (string)\count($analysisContext->changes->functions)
                . ' returns=' . (string)\count($analysisContext->changes->returns)
                . ' scope=' . $finalScope->mode
                . ' invalidated=' . (string)\count($finalScope->functions)
            );
        }
        return $module;
    } catch (\Throwable $e) {
        // Under analysis a front-end error IS the finding: printed to stderr
        // only, the report below it said "No errors found".
        if ($collect !== null) {
            $collect->lines[] = $e->getMessage();
            return null;
        }
        if (\Compile\Native\NativeLib::$again) {
            return null;
        }
        if (\count($diag->items) > 0) {
            dprint($diag->render());
        }
        dprint("compile failed: " . $e->getMessage()
            . (\getenv('MANTICORE_FE_TRACE') === '1' ? "\n" . $e->getTraceAsString() : ''));
        return null;
    }
}

/**
 * @param string[] $sources file contents, parallel to `$paths`
 * @param string[] $paths
 */
function compile_via_mir(array $sources, array $paths = []): ?string
{
    $module = lower_module($sources, null, $paths);
    if ($module === null) {
        return null;
    }
    $worklistMode = \getenv('MANTICORE_WORKLIST');
    if ($worklistMode === 'collect' || $worklistMode === 'verify' || $worklistMode === 'on') {
        $analysis = new \Compile\Mir\AnalysisContext($module);
        $deps = $analysis->dependencies;
        $scope = $analysis->scope();
        $invalidated = $scope->functions;
        \Compile\Stats::line(
            'deps: fns=' . (string)$deps->functionCount()
            . ' edges=' . (string)$deps->edgeCount()
            . ' dynamic=' . (string)$deps->dynamicCallerCount()
            . ' invalidated=' . (string)\count($invalidated)
            . ' barriers=' . (string)$analysis->barriers->reasonCount()
            . ' barrier_nodes=' . (string)$analysis->barriers->nodeCount()
            . ' scope=' . $scope->mode
            . ' unknown=' . ($analysis->isConservativeFallback() ? '1' : '0')
        );
        if ($analysis->isConservativeFallback()) {
            \Compile\Stats::line('deps: conservative fallback=full-module');
        }
    }
    try {
        $statT = \Compile\Stats::begin('EmitLlvm');
        $emit = new \Compile\Mir\Passes\EmitLlvm();
        $emit->emitLibrary = CompileArgs::$emitLibrary;
        $emit->stdlibDynf = CompileArgs::$stdlibDynf;
        $ir = $emit->emit($module);
        \Compile\Stats::step('EmitLlvm', $statT, -1, -1);
        $cgErrors = $emit->cellGuardErrors();
        if (\count($cgErrors) > 0) {
            foreach ($cgErrors as $ce) {
                dprint($ce);
            }
            dprint(
                'manticore: MANTICORE_CELLGUARD=strict: ' . (string)\count($cgErrors)
                . ' raw word(s) stored into a cell channel — refusing to write the object'
            );
            $emit = null;
            return null;
        }
        // The module's link requirements, captured before $emit goes out of
        // scope — the cc step below runs long after emission.
        CompileArgs::$ffiLibs = \array_keys($emit->ffiLibs);
        CompileArgs::$weakSyms = \array_keys($emit->weakSyms);
        // The CLI route's library gets the manifest route's preflight.
        if (!undefined_traps_ok(\array_keys($emit->undefinedCalls), CompileArgs::$emitLibrary, CompileArgs::$output)) {
            $emit = null;
            return null;
        }
        // The MIR and the emitter are SPENT: `$ir` is either the whole module's
        // text or, for a staged build, the marker naming the file it was written
        // to. Everything below this line is clang, and clang is where the peak
        // is measured — a front end left reachable across it is pure resident
        // weight. Measured on a self-compile: the front end ends at 340 MB, and
        // the process sat at 593 MB for the ~160 s clang ran.
        //
        // Dropping the names is what frees them: a scope-exit release would come
        // too late, after the assemble the CALLER runs with the string this
        // returns. Both are plain owned object locals, so the store releases the
        // old value ({@see Passes\InsertMemoryOps} — the same idiom `lower_module`
        // uses for the AST).
        $emit = null;
        $module = null;
        return $ir;
    } catch (\Throwable $e) {
        dprint("compile failed (emit): " . $e->getMessage() . " ({$e->getFile()}:{$e->getLine()})"
            . (\getenv('MANTICORE_FE_TRACE') === '1' ? "\n" . $e->getTraceAsString() : ''));
        return null;
    }
}

/**
 * Static analysis: parse the source set, run the analyzer's rule battery, and
 * print `path:line:col: severity: message` diagnostics. Read-only — no lowering,
 * no codegen, and NOT wired into the compile pipeline, so it can never perturb
 * the self-host build (the reason a strict analyzer lives here as its own
 * command rather than an on-by-default pass).
 *
 * Exit: 0 when clean, 1 when any error-severity diagnostic is reported, 64 on
 * bad args, 66 when no input is read. A parse failure becomes a diagnostic
 * (collected across every file) rather than aborting the run.
 *
 * @param string[] $args
 */
/**
 * The prelude, as its declaration stubs ({@see \Semantic\LibrarySymbols::sections}), for the
 * analyzer's symbol universe: its built-in classes (the Throwable/Exception/Error hierarchy,
 * Resource, Reflection) and functions are KNOWN — otherwise the closed-world undefined-symbol
 * rules would flag every `catch (Exception)` / `new RuntimeException`. Best-effort: a missing
 * or unparseable prelude file is skipped, not fatal.
 *
 * @return array<string, string> library label => stub source
 */
function analyze_prelude_sources(): array
{
    return \Semantic\LibrarySymbols::librarySources();
}

/**
 * The prelude files of {@see analyze_prelude_sources}, parsed.
 *
 * @param array<string, string> $sources file name => contents
 * @return \Analyze\ParsedFile[]
 */
function analyze_prelude_files(array $sources): array
{
    /** @var \Analyze\ParsedFile[] $out */
    $out = [];
    foreach ($sources as $name => $src) {
        try {
            $program = \Parser\Parser::parseSource($src);
            $out[] = new \Analyze\ParsedFile((string)$name, $program);
        } catch (\Throwable $e) {
            // A prelude file that does not parse standalone is simply skipped.
        }
    }
    return $out;
}

/**
 * Map one raw MIR-pass finding (`line N: error: …` from TypeCheck, or a
 * `#[TypeDef] …` from CheckTypeDefs) to an analyzer diagnostic. MIR carries only
 * a line, so the column is 0 and the file is the caller-supplied label.
 */
function mir_line_to_diag(string $line, string $fileLabel): \Analyze\Diagnostic
{
    $ln = 0;
    if (\str_starts_with($line, "line ")) {
        $rest = \substr($line, 5, \strlen($line) - 5);
        $colon = \strpos($rest, ":");
        if ($colon !== false) {
            $ln = (int)\substr($rest, 0, $colon);
        }
    }
    $msg = $line;
    $wp = \strpos($line, "warning: ");
    if ($wp !== false && $wp < 16) {
        $wmsg = \substr($line, $wp + 9, \strlen($line) - ($wp + 9));
        return \Analyze\Diagnostic::warning($fileLabel, $ln, 0, "repr.shape", $wmsg);
    }
    $ep = \strpos($line, "error: ");
    if ($ep !== false) {
        $msg = \substr($line, $ep + 7, \strlen($line) - ($ep + 7));
    }
    $code = \str_starts_with($line, "#[TypeDef]") ? "repr.typedef" : "repr.type";
    // Reserved-attribute findings, keyed off the message Zend itself prints.
    if (\str_contains($msg, "#[\\Override] attribute")) {
        $code = "attr.override";
    } elseif (\str_contains($msg, "must not be repeated")) {
        $code = "attr.repeat";
    } elseif (\str_contains($msg, "cannot target")) {
        $code = "attr.target";
    } elseif (\str_starts_with($msg, "Cannot apply #[\\Deprecated]")) {
        $code = "attr.deprecated";
    }
    return \Analyze\Diagnostic::error($fileLabel, $ln, 0, $code, $msg);
}

/**
 * Stdlib function names from the bundled `.o.sig`, lowercased — the analyzer's
 * known-callable set for its undefined-function rule.
 *
 * Global declarations are taken as-is. Namespaced ones are NOT simply dropped:
 * `LowerFromAst::lowerProgram` (LowerFromAst.php:822-841) registers a bare-name
 * alias for every namespaced extern whose bare name is unique, and
 * `resolveCallName` (:1826) resolves an unqualified call through it. So an
 * unqualified `strncmp()` really does bind to `Runtime\Libc\strncmp`, and the
 * analyzer must model that or it reports a call that compiles and runs.
 *
 * The alias set is deliberately the SAME shape the lowering computes, including
 * the collision rule (two namespaced decls sharing a bare name cancel each
 * other out and no alias is registered).
 *
 * ⚠ Modelling this here makes the analyzer quiet about those names. Whether a
 * given capture is CORRECT is a separate question — `tools/audit/alias_scan.php`
 * answers it, and reports the ones that bind a raw C function under a PHP name.
 *
 * @return string[]
 */
function analyze_stdlib_fn_names(): array
{
    return \Semantic\LibrarySymbols::load()->stdlibFunctionNames();
}

/**
 * Run the analyzer over a resolved source-file set and return the sorted
 * diagnostics. Shared by the `analyze` command and `compile --analyze`.
 *
 * @param \Analyze\SourceFile[] $files
 * @param string[] $argPaths the original CLI paths (to detect directory input)
 * @return \Analyze\Diagnostic[]
 */
function perform_analysis(array $files, array $argPaths, bool $deep): array
{
    // Undefined-symbol rules are closed-world: only sound when the whole project
    // is present. Enable for a directory argument or a multi-file run, not for a
    // single file (whose cross-file references would be mis-flagged).
    $checkUndefined = \count($files) > 1;
    foreach ($argPaths as $argPath) {
        if (is_directory($argPath)) {
            $checkUndefined = true;
        }
    }

    /** @var \Analyze\Diagnostic[] $diags */
    $diags = [];
    /** @var \Analyze\ParsedFile[] $parsed */
    $parsed = [];
    // Tolerant parse reports EVERY syntax error of a file. A file with errors is not
    // handed to the Analyzer: its walkers are not Error-node aware yet.
    foreach ($files as $sf) {
        try {
            $r = \Parser\Parser::parseTolerant(__mc_source_contents($sf), __mc_source_path($sf), false, false);
            if (\count($r->errors) === 0) {
                $parsed[] = new \Analyze\ParsedFile(__mc_source_path($sf), $r->program);
            }
            foreach (\Analyze\ParseDiagnostics::of(__mc_source_path($sf), $r) as $pd) {
                $diags[] = $pd;
            }
        } catch (\Throwable $e) {
            $diags[] = \Analyze\Diagnostic::error(__mc_source_path($sf), 0, 0, 'parse.error', $e->getMessage());
        }
    }

    /** @var \Analyze\ParsedFile[] $libFiles prelude — known symbols, never reported */
    // The prelude's symbol table, cached between compiles: parsing every prelude
    // file to rebuild it was most of the analyzer's cost ({@see \Analyze\PreludeIndex}).
    $statT = \Compile\Stats::begin('analyze: prelude');
    $preludeSrc = analyze_prelude_sources();
    $piKey = \Analyze\PreludeIndex::key($preludeSrc, self_exe_id());
    $libIndex = \Analyze\PreludeIndex::load($piKey);
    if ($libIndex !== null) {
        \Compile\Stats::line('analyze: prelude index (cached)');
    } else {
        $libIndex = \Analyze\Index::build(analyze_prelude_files($preludeSrc));
        \Analyze\PreludeIndex::store($piKey, $libIndex);
        \Compile\Stats::line('analyze: prelude files (parsed)');
    }
    \Compile\Stats::step('analyze: prelude', $statT, \count($libIndex->functions), -1);
    unset($preludeSrc);
    $stdlibFns = $checkUndefined ? analyze_stdlib_fn_names() : [];
    $statT = \Compile\Stats::begin('analyze: rules');
    $analyzer = new \Analyze\Analyzer();
    foreach ($analyzer->run($parsed, [], $checkUndefined, $stdlibFns, $libIndex) as $d) {
        $diags[] = $d;
    }
    \Compile\Stats::step('analyze: rules', $statT, \count($parsed), -1);

    // Deep pass: drive the compiler's OWN MIR type checks (no duplicated logic).
    if ($deep) {
        /** @var string[] $raw */
        $raw = [];
        foreach ($files as $sf) {
            $raw[] = __mc_source_contents($sf);
        }
        $collect = new \Analyze\MirDiags();
        lower_module($raw, $collect);
        $fileLabel = \count($files) === 1 ? $files[0]->path : "(project)";
        foreach ($collect->lines as $mline) {
            $diags[] = mir_line_to_diag($mline, $fileLabel);
        }
    }

    return \Analyze\Report::sortDiags($diags);
}

function main_driver(): int
{
    \Compile\Debug::initFromEnvironment();
    $cli = new \Cli\Cli('manticore', 'PHP-to-native AOT compiler (self-hosted)');
    $cli->add(new \Cli\Commands\CompileCommand());
    $cli->add(new \Cli\Commands\BuildCommand());
    $cli->add(new \Cli\Commands\DumpLlvmCommand());
    $cli->add(new \Cli\Commands\DumpAstCommand());
    $cli->add(new \Cli\Commands\AnalyzeCommand());
    $cli->add(new \Cli\Commands\DumpMirCommand());
    $cli->add(new \Cli\Commands\DumpLlvmMirCommand());
    $cli->add(new \Cli\Commands\SplitIrCommand());
    $cli->add(new \Cli\Commands\DumpSigCommand());
    $cli->add(new \Cli\Commands\VersionCommand());
    $cli->add(new \Cli\Commands\LspCommand());
    $cli->add(new \Cli\Commands\StubsCommand());
    $cli->add(new \Cli\Commands\UpgradeCommand());
    $cli->add(new \Cli\Commands\DoctorCommand());
    $cli->add(new \Cli\Commands\CacheCommand());
    $cli->add(new \Cli\Commands\CompletionsCommand($cli));
    return $cli->run(collect_argv());
}

/**
 * Optional build artifact cache. Disabled unless MANTICORE_BUILD_CACHE is set.
 * The cache is deliberately whole-target, not a semantic partial-module cache:
 * a hit is therefore exact and cannot weaken conservative invalidation.
 */
function build_cache_dir(): string
{
    $raw = \getenv('MANTICORE_BUILD_CACHE');
    if (!\is_string($raw) || $raw === '' || $raw === '0' || $raw === 'off') {
        return '';
    }
    if ($raw === '1' || $raw === 'on' || $raw === 'true') {
        return '.manticore-cache';
    }
    return $raw;
}

function build_cache_file_stamp(string $path): string
{
    if ($path === '' || !file_exists($path)) {
        return 'missing:' . $path;
    }
    $size = \filesize($path);
    $mtime = \filemtime($path);
    return $path . ':' . (string)$size . ':' . (string)$mtime;
}

/**
 * @param string[] $sources file contents, parallel to `$paths`
 * @param string[] $paths
 * @param string[] $linkObjs
 */
function build_cache_key(
    array $sources,
    array $paths,
    string $output,
    bool $emitLibrary,
    array $linkObjs,
    string $linkFlags,
    bool $withStdlib
): string {
    $parts = [
        'manticore-build-cache-v2',
        'target=' . $output,
        'library=' . ($emitLibrary ? '1' : '0'),
        'stdlib=' . ($withStdlib ? '1' : '0'),
        'link=' . $linkFlags,
        'opt=' . clang_opt_level() . clang_tuning_flags(),
        'backend=' . CompileArgs::$backend . ' ' . CompileArgs::$targetOs . '-' . CompileArgs::$targetArch,
        'strip=' . (CompileArgs::$strip ? '1' : '0') . ' g=' . (CompileArgs::$debugInfo ? '1' : '0'),
        'split=' . (string)(\getenv('MANTICORE_SPLIT_JOBS') ?: ''),
        'prune=' . (string)(\getenv('MANTICORE_PRUNE_IR') ?: ''),
        'memory=' . (string)(\getenv('MANTICORE_MEMORY') ?: ''),
        'compiler=' . build_cache_file_stamp(\cstr_to_str(argv(0))),
    ];
    $std = \Compile\Native\PrebuiltStdlib::path();
    if ($std !== '') {
        $parts[] = 'nstdlib=' . build_cache_file_stamp($std);
    }
    foreach ($sources as $i => $source) {
        $path = isset($paths[$i]) ? (string)$paths[$i] : ('<source-' . (string)$i . '>');
        $parts[] = 'src:' . $path . ':' . \hash('sha256', $source);
    }
    foreach ($linkObjs as $obj) {
        $objPath = (string)$obj;
        $parts[] = 'dep:' . build_cache_file_stamp($objPath);
        $sig = $objPath . '.sig';
        if (file_exists($sig)) {
            $sigBytes = read_file($sig);
            $parts[] = 'sig:' . $sig . ':' . ($sigBytes === null ? 'unreadable' : \hash('sha256', $sigBytes));
        }
    }
    $prelude = (string)(\getenv('MANTICORE_PRELUDE') ?: '');
    $parts[] = 'prelude=' . $prelude;
    // A target that imports the stdlib's declarations ({@see import_stdlib_decls})
    // compiles them into its `.o`: a changed stdlib signature must miss.
    if ($withStdlib) {
        $stdSig = find_stdlib_sig();
        $stdBytes = $stdSig === '' ? null : read_file($stdSig);
        $parts[] = 'stdlib-sig:' . ($stdBytes === null ? 'none' : \hash('sha256', $stdBytes));
    }
    return \hash('sha256', \implode("\n", $parts));
}

function build_cache_stamp_path(string $output): string
{
    $dir = build_cache_dir();
    if ($dir === '') {
        return '';
    }
    return \rtrim($dir, '/') . '/' . \hash('sha256', $output) . '.stamp';
}

/**
 * @param string[] $sources file contents, parallel to `$paths`
 * @param string[] $paths
 * @param string[] $linkObjs
 */
function build_cache_hit(
    array $sources,
    array $paths,
    string $output,
    bool $emitLibrary,
    array $linkObjs,
    string $linkFlags,
    bool $withStdlib
): bool {
    if (build_cache_dir() === '' || !file_exists($output)) {
        return false;
    }
    if ($emitLibrary && !file_exists($output . '.sig')) {
        return false;
    }
    $stampPath = build_cache_stamp_path($output);
    $stamp = read_file($stampPath);
    if ($stamp === null) { return false; }
    return $stamp === build_cache_key($sources, $paths, $output, $emitLibrary,
        $linkObjs, $linkFlags, $withStdlib) . "\n" . build_cache_artifact_stamp($output, $emitLibrary);
}

/**
 * The artifact the cached build wrote, as it stood right AFTER that build. Kept
 * out of {@see build_cache_key}: the key is computed BEFORE the build (lower_module
 * consumes the sources), when the artifact is still the previous one or absent,
 * so a key that carried it could never match the next run — the cache never hit.
 */
function build_cache_artifact_stamp(string $output, bool $emitLibrary): string
{
    return build_cache_file_stamp($output) . '|' . ($emitLibrary ? build_cache_file_stamp($output . '.sig') : '');
}

/**
 * @param string[] $sources file contents, parallel to `$paths`
 * @param string[] $paths
 * @param string[] $linkObjs
 */
function build_cache_store(
    array $sources,
    array $paths,
    string $output,
    bool $emitLibrary,
    array $linkObjs,
    string $linkFlags,
    bool $withStdlib,
    string $precomputedKey = ''
): void {
    $dir = build_cache_dir();
    if ($dir === '') {
        return;
    }
    if (!file_exists($dir)) {
        @mkdir($dir, 0777, true);
    }
    $stampPath = build_cache_stamp_path($output);
    write_file($stampPath, ($precomputedKey !== '' ? $precomputedKey
        : build_cache_key($sources, $paths, $output, $emitLibrary,
            $linkObjs, $linkFlags, $withStdlib)) . "\n" . build_cache_artifact_stamp($output, $emitLibrary));
}
