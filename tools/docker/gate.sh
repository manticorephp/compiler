#!/usr/bin/env bash
#
# THE Linux gate, as run inside a container. One definition, two consumers:
# tools/docker/run_tests.sh (local, Docker Desktop) and .github/workflows/*.yml
# (scheduled). Never inline these steps into a workflow — a second copy is how a
# CI green and a local green stop meaning the same thing.
#
# Expects: the repo mounted READ-ONLY at /repo (or $MC_REPO) and a writable
# scratch dir (/build, or $MC_WORK). The tree is COPIED out of the mount because
# the build writes bin/manticore + lib/ into it, and the host checkout is
# usually macOS — a rw mount would drop Mach-O binaries into a Linux build or
# ELF ones onto the host.
#
# Env:
#   MC_GATE=0|1      0 (default) = self-hosted cache (or the pinned release) + full
#                    AOT suite (bin/build from the cache, the pinned release otherwise).
#                    1 = + difftest (php parity) + selfhost_fixpoint
#                        (fixpoint, MIR golden, rebuild stability).
#                    It is a shorthand for MC_DIFFTEST=1 MC_FIXPOINT=1; either
#                    one can be asked for on its own instead. The fixpoint is
#                    hours and answers a question that only a bootstrap or an
#                    ABI change can re-open, so CI asks for difftest alone.
#   MC_DIFFTEST=0|1  run tools/difftest.sh (default: MC_GATE)
#   MC_FIXPOINT=0|1  run tools/selfhost_fixpoint.sh (default: MC_GATE)
#   MC_JOBS=<n>      forwarded to tests/aot/run.sh (0 = one case per core).
#                    Default 0 here: a gate machine is idle otherwise.
#   MC_FILTER=<sub>  narrow the suite step to matching case names (`-k`), for
#                    chasing ONE Linux-only failure. Never with MC_GATE=1.
#   MC_GENERATIONS=<n> bin/build runs (default 2: the second one is the tree built by its own
#                    compiler, the one the suite should judge). 1 is enough to answer "does
#                    the pinned release build this tree" — what bootstrap-from-pin asks.
#   MC_STABILITY_N   rebuild-stability rounds (default 2 — a container build
#                    is minutes, and the local default of 5 is a different budget).
#   MC_REPO          read-only source mount (default /repo)
#   MC_WORK          writable scratch (default /build)
#   MC_LOGDIR        where the stage logs land (default $MC_WORK)
#   MC_SEED_DIR      a directory holding a PUBLISHED compiler (bin/ + lib/), used
#                    when the cache misses and before the pinned release. Validated by
#                    running it, not by an id — it came from another machine.
#   MC_COMPILER_CACHE writable directory holding a compatible self-hosted
#                    compiler (optional; unset means build from the published seed or the pin)
#   MC_COLD=0|1      ignore the cache and the published seed: build from the
#                    pinned release (BOOTSTRAP_VERSION, fetched — needs network)
#   MC_RUNNER=sh|native  which harness runs the suite: tests/aot/run.sh (the
#                    gate), or the EXPERIMENTAL native runner tests/aot/runner —
#                    built here by the compiler under test and streamed LIVE, so
#                    a CI row can compare the two for speed and readability.
#   MC_SUITE=0|1     0 = build and install_smoke only, no AOT suite. What the
#                    release asks for: CI has already run the suite against that
#                    commit, and a second run is a slower release, not new news.
#   MC_SMOKES=0|1    0 = skip the install/CLI smokes (default 1). CI runs them in the
#                    build job once, not in every suite shard.
#   MC_SHARD=<i>/<n> run only slice i of n of the suite (--shard of run.sh and of the native runner);
#                    CI splits a row across n jobs. Unset = the whole suite.
#   MC_XFAIL=0|1|strict  run tests/aot/xfail.sh (known-bug repros) after the suite.
#                    1 (default) REPORTS: an XPASS — a tracked bug that no longer
#                    reproduces here — is printed and lands in the summary, but
#                    does not fail the job, because a bug can be platform-specific
#                    and a red row also withholds the published seed. `strict`
#                    makes an XPASS fail the gate (run locally with `--gate`).
#
# Exit 0 only if every stage it ran passed.
set -uo pipefail

MC_GATE="${MC_GATE:-0}"
MC_DIFFTEST="${MC_DIFFTEST:-$MC_GATE}"
MC_FIXPOINT="${MC_FIXPOINT:-$MC_GATE}"
MC_JOBS="${MC_JOBS:-0}"
MC_STABILITY_N="${MC_STABILITY_N:-2}"
MC_GENERATIONS="${MC_GENERATIONS:-2}"
case "$MC_GENERATIONS" in ''|*[!0-9]*|0) echo "MC_GENERATIONS must be a positive integer (got '$MC_GENERATIONS')" >&2; exit 2 ;; esac
MC_REPO="${MC_REPO:-/repo}"
MC_WORK="${MC_WORK:-/build}"
MC_LOGDIR="${MC_LOGDIR:-$MC_WORK}"
MC_COMPILER_CACHE="${MC_COMPILER_CACHE:-}"
MC_COLD="${MC_COLD:-0}"
MC_SUITE="${MC_SUITE:-1}"
MC_RUNNER="${MC_RUNNER:-sh}"
MC_XFAIL="${MC_XFAIL:-1}"

mkdir -p "$MC_WORK" "$MC_LOGDIR"

# /etc/os-release is Linux-only, and this script now also runs bare on a macOS
# CI runner, where the same steps need the same definition.
if [ -r /etc/os-release ]; then
    MC_OS="$(. /etc/os-release; echo "$PRETTY_NAME")"
else
    MC_OS="$(sw_vers -productName 2>/dev/null) $(sw_vers -productVersion 2>/dev/null)"
fi
echo "=== host:  $(uname -m) / $MC_OS"
echo "=== php:   $(php -r 'echo PHP_VERSION;' 2>/dev/null || echo none)"
echo "=== clang: $(clang --version | head -1)"
# MC_COMMIT is what CI passes in: the image carries no git, and a bind-mounted
# checkout is a different owner than the container user, which `git` refuses.
echo "=== commit:${MC_COMMIT:-$(git -C "$MC_REPO" rev-parse --short HEAD 2>/dev/null || echo unknown)}"
echo "=== gate:  difftest=$MC_DIFFTEST fixpoint=$MC_FIXPOINT MC_JOBS=$MC_JOBS MC_STABILITY_N=$MC_STABILITY_N opt=-O2 (default)"
if [[ -r /proc/meminfo ]]; then
    mem="$(awk '/MemTotal/ {t=$2} /MemAvailable/ {a=$2} END {printf "%d MiB, %d MiB free", t/1024, a/1024}' /proc/meminfo)"
else
    mem="$(($(sysctl -n hw.memsize) / 1048576)) MiB"
fi
echo "=== runner: $(getconf _NPROCESSORS_ONLN) cpus, $mem"

# bin/build with every output line stamped "HH:MM:SS +elapsed": the stage markers it prints then double as a timing table.
timed_build() {
    local t0=$SECONDS l
    bin/build 2>&1 | while IFS= read -r l; do printf '%s +%ss %s\n' "$(date +%H:%M:%S)" "$((SECONDS - t0))" "$l"; done
    return "${PIPESTATUS[0]}"
}

TREE="$MC_WORK/src-tree"
rm -rf "$TREE"
cp -RP "$MC_REPO" "$TREE"
cd "$TREE" || exit 1
# A stale macOS bin/manticore + lib/*.o from the host tree would fake a pass (or
# link Mach-O into an ELF build). Start from a clean slate.
rm -rf bin/manticore bin/.manticore.prev bin/manticore.fast lib/ tests/aot/tmp 2>/dev/null || true

# libc belongs in here with the rest: a glibc compiler does not run under musl
# and the loader's refusal is not a diagnosis. `ldd --version` names the
# implementation on both (glibc prints its version, musl prints its own banner
# on stderr and exits 1, which is why the output is merged and the exit ignored).
cache_id() {
    local libc
    if command -v ldd > /dev/null 2>&1; then
        libc="$( (ldd --version 2>&1 || true) | head -1 )"
    else
        # macOS has no ldd, and this script runs bare on a macOS runner too.
        libc="$(uname -s)"
    fi
    printf 'arch=%s\nlibc=%s\nclang=%s\nphp=%s\n' \
        "$(uname -m)" "$libc" \
        "$(clang --version | head -1)" \
        "$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo none)"
}

# Content hash of a list of tree paths (sorted, so the walk order cannot move
# it). macOS has shasum, not sha256sum.
tree_sha() {
    local sum=sha256sum
    command -v sha256sum > /dev/null 2>&1 || sum="shasum -a 256"
    find "$@" -type f | LC_ALL=C sort | xargs $sum | $sum | cut -d' ' -f1
}

# What the COMPILER binary is a function of: its source, the manifest and the
# script that drive its build, and the toolchain that compiles it. Not of the
# library stubs bin/build embeds (src/Manticore/EmbeddedStubs.php, generated and
# untracked): a fresh checkout has none, and the stubs are checked against the
# prelude on disk when they are read.
src_sha() {
    local sum=sha256sum
    command -v sha256sum > /dev/null 2>&1 || sum="shasum -a 256"
    { find src manticore.json bin/build -type f ! -path src/Manticore/EmbeddedStubs.php | LC_ALL=C sort | xargs $sum | $sum | cut -d' ' -f1; cache_id; } | tree_sha_stdin
}
tree_sha_stdin() {
    local sum=sha256sum
    command -v sha256sum > /dev/null 2>&1 || sum="shasum -a 256"
    $sum | cut -d' ' -f1
}
prelude_sha() { tree_sha prelude; }

# The id is a NOTE, not a gate. It used to be one, and that cost a cold seed for
# every difference it could name — including the run that ADDED `libc` to it,
# where a cached compiler was thrown away because the id it was stored with
# predated the field. The same reasoning that applies to a published seed applies
# here: what matters is not whether this compiler was built by the same toolchain
# but whether it RUNS here and can build the tree. It only ever acts as a builder
# — bin/build compiles the new compiler from source with the CURRENT clang — so a
# toolchain difference does not reach the output, while a libc it cannot run
# under shows up immediately as a failed `version`.
restore_compiler_cache() {
    [ "$MC_COLD" != "1" ] || return 1
    [ -n "$MC_COMPILER_CACHE" ] || return 1
    [ -x "$MC_COMPILER_CACHE/bin/manticore" ] || return 1
    [ -f "$MC_COMPILER_CACHE/lib/manticore_stdlib.o" ] || return 1

    if [ -f "$MC_COMPILER_CACHE/id" ] && ! cache_id | cmp -s - "$MC_COMPILER_CACHE/id"; then
        echo "cache: stored under a different toolchain — trying it anyway"
        diff <(cache_id) "$MC_COMPILER_CACHE/id" | sed 's/^/       /' | head -8
    fi

    mkdir -p bin lib
    cp "$MC_COMPILER_CACHE/bin/manticore" bin/manticore
    cp -RP "$MC_COMPILER_CACHE/lib/." lib/
    chmod u+x bin/manticore
    if ! bin/manticore version >/dev/null 2>&1; then
        echo "cache: holds a compiler that does not run here — ignoring it"
        rm -rf bin/manticore lib
        return 1
    fi
    return 0
}

# The PUBLISHED compiler, as a second warm source between the cache and the pin.
#
# The cache is the fast path and a fragile one: its key carries the Dockerfile
# hash, GitHub evicts an entry after a week idle, and a branch cannot see another
# branch's. A published image does not evict, so `MC_SEED_DIR` — a directory the
# caller extracted one into — keeps a compiler NEWER than the pin in reach.
#
# Validated by BEHAVIOUR, not by an id file: it comes from another machine and
# possibly another image, so the question is not "was it built here" but "does it
# run here and can it build". If it cannot, bin/build fails and the pin follows.
restore_published_seed() {
    [ "$MC_COLD" != "1" ] || return 1
    [ -n "${MC_SEED_DIR:-}" ] || return 1
    [ -x "$MC_SEED_DIR/bin/manticore" ] || return 1
    [ -f "$MC_SEED_DIR/lib/manticore_stdlib.o" ] || return 1

    mkdir -p bin lib
    cp "$MC_SEED_DIR/bin/manticore" bin/manticore
    cp -RP "$MC_SEED_DIR/lib/." lib/
    chmod u+x bin/manticore
    if ! bin/manticore version >/dev/null 2>&1; then
        echo "seed: $MC_SEED_DIR holds a compiler that does not run here — ignoring it"
        rm -rf bin/manticore lib
        return 1
    fi
    return 0
}

# The PINNED release (BOOTSTRAP_VERSION): the floor, and the only source a
# release or a runner with nothing cached has. Fetched here, not by the caller,
# so every consumer of this script reaches it the same way.
restore_bootstrap() {
    local dir="$MC_WORK/stage0"
    rm -rf "$dir"
    bash tools/fetch_bootstrap.sh "$dir" || return 1
    mkdir -p bin lib
    cp "$dir/bin/manticore" bin/manticore
    cp -RP "$dir/lib/." lib/
    rm -rf "$dir"
}

# SAYS whether it worked, and that is the point. The cache directory is a host
# mount shared by two different users: on CI the files restored by actions/cache
# belong to the runner, while this container is uid 1000 — and unlinking an entry
# needs write permission on its DIRECTORY, not on the file — so a restored tree
# is unremovable from in here unless the workflow chmods it recursively. When
# that step is missing the copy fails, every message is an `rm: Permission
# denied` nobody reads, the job still passes, and the cache silently never
# updates: every run starts over from the pin for ever. A cache that cannot be
# written is not fatal, but it must not be quiet.
save_compiler_cache() {
    [ -n "$MC_COMPILER_CACHE" ] || return 0
    [ -x bin/manticore ] || return 0
    [ -f lib/manticore_stdlib.o ] || return 0

    tmp="$MC_COMPILER_CACHE/.next.$$"
    if ! { rm -rf "$tmp" && mkdir -p "$tmp/bin" "$tmp/lib"; } 2>/dev/null; then
        echo "cache: $MC_COMPILER_CACHE is not writable by uid $(id -u) — NOT saved"
        return 0
    fi
    cp bin/manticore "$tmp/bin/manticore"
    cp -RP lib/. "$tmp/lib/"
    cache_id > "$tmp/id"
    src_sha > "$tmp/src.sha"
    prelude_sha > "$tmp/prelude.sha"

    if rm -rf "$MC_COMPILER_CACHE/bin" "$MC_COMPILER_CACHE/lib" "$MC_COMPILER_CACHE/id" \
              "$MC_COMPILER_CACHE/src.sha" "$MC_COMPILER_CACHE/prelude.sha" 2>/dev/null \
            && mv "$tmp/bin" "$tmp/lib" "$tmp/id" "$tmp/src.sha" "$tmp/prelude.sha" "$MC_COMPILER_CACHE/" 2>/dev/null; then
        rmdir "$tmp" 2>/dev/null
        echo "cache: saved ($(du -sh "$MC_COMPILER_CACHE" 2>/dev/null | cut -f1))"
    else
        rm -rf "$tmp" 2>/dev/null
        echo "cache: the existing entry belongs to another user and cannot be replaced" \
             "from uid $(id -u) — NOT saved, the next run will start from the pin again"
    fi
}

echo
# Three warm sources, in falling order of cheapness: the cache this runner wrote,
# the compiler `main` publishes, and the pinned release. Each one that restores
# gets a full build; one that cannot build the tree hands over to the next. The
# pin is the floor — a tree it cannot build uses a feature newer than the pin,
# and that is a red build with a name.
BUILT=""
for source in cache "published seed" "pinned release"; do
    case "$source" in
        cache)            restore_compiler_cache || continue ;;
        "published seed") restore_published_seed || continue ;;
        *)                restore_bootstrap || continue ;;
    esac

    # A cached compiler built from THIS src/ is already the self-built compiler
    # of this tree — rebuilding it (twice) buys nothing. Only a change under src/
    # (or the manifest / bin/build that drive the build) makes a new compiler; a
    # change confined to prelude/ or tests/ does not. prelude/ is read from the
    # tree by the compiler in a checkout, but the stdlib object carries linkonce
    # copies of the prelude functions it calls, so a prelude change still
    # rebuilds lib/ — with the cached compiler, in one pass.
    if [ "$source" = cache ] && [ -f "$MC_COMPILER_CACHE/src.sha" ] \
            && [ "$(cat "$MC_COMPILER_CACHE/src.sha")" = "$(src_sha)" ]; then
        echo "=== compiler: src/ unchanged since the cached build — reused, not rebuilt ==="
        reuse=1
        if [ "$(cat "$MC_COMPILER_CACHE/prelude.sha" 2>/dev/null)" != "$(prelude_sha)" ]; then
            echo "prelude/ changed — rebuilding lib/ with the cached compiler"
            if MANTICORE_PRELUDE="$PWD/prelude" MANTICORE_CELLGUARD=strict \
                    bin/manticore build --libs-only manticore.json > "$MC_LOGDIR/compile.log" 2>&1; then
                echo "lib/: OK"
            else
                echo "lib/: FAILED — falling back to the full self-build"
                tail -20 "$MC_LOGDIR/compile.log"
                reuse=0
            fi
        fi
        if [ "$reuse" = "1" ]; then
            rm -rf lib/prelude lib/stdlib
            cp -R prelude lib/prelude
            cp -R src/Runtime lib/stdlib
            BUILT="$source"
            break
        fi
    fi

    # bin/build, not a bare `manticore build`: it preflights src/ against the
    # warm (older) compiler, builds to a temp path, smoke tests, swaps, and only
    # THEN lets the NEW binary build lib/. A one-pass build would leave the
    # stdlib a generation behind and overwrite the running executable.
    #
    # Then a SECOND generation. The first one is this tree compiled by an older
    # compiler, so it carries every miscompile that compiler had — the tree's
    # fixes are only in its source, not in its code. A v0.11.0 seed built a
    # compiler that SIGSEGV'd compiling any http program on amd64 while the same
    # tree rebuilt by itself was clean. The suite must judge the self-built one.
    # The output is streamed, timestamped, into the job log (and tee'd to compile.log):
    # a build that dies or times out must leave its progress behind, not a bare tail.
    echo "=== bin/build (self-hosted from the $source, then by itself) ==="
    : > "$MC_LOGDIR/compile.log"
    rc=0
    for gen in $(seq 1 "$MC_GENERATIONS"); do
        echo "--- generation $gen: start"
        gen_t0=$SECONDS
        timed_build 2>&1 | tee -a "$MC_LOGDIR/compile.log"
        rc=${PIPESTATUS[0]}
        echo "--- generation $gen: rc=$rc, $((SECONDS - gen_t0))s"
        [ "$rc" = 0 ] || break
    done
    if [ "$rc" = 0 ]; then
        echo "bin/build: OK ($MC_GENERATIONS generation(s))"
        BUILT="$source"
        break
    fi
    echo "bin/build: FAILED from the $source (exit $rc)"
    rm -rf bin/manticore bin/.manticore.prev lib/
done


if [ -z "$BUILT" ]; then
    echo
    echo "=== RESULT: bootstrap gap — no compiler could build this tree, suite not run ==="
    echo "The pinned release (BOOTSTRAP_VERSION=$(tr -d '[:space:]' < BOOTSTRAP_VERSION)) is the floor."
    echo "If it failed above, src/ uses a feature newer than the pin: ship the feature,"
    echo "release it, raise BOOTSTRAP_VERSION, and only then use it in src/."
    exit 1
fi
save_compiler_cache

# The network PDO drivers against live servers (started by the caller, reachable on
# 127.0.0.1): MC_PDO_NET=<mysql|mariadb> runs ONLY tests/pdo_net and stops here.
if [ -n "${MC_PDO_NET:-}" ]; then
    echo
    echo "=== tests/pdo_net/run.sh --server $MC_PDO_NET ==="
    # the runner's checkout is mounted world-readable; the private key must be 0600 and OURS (this tree is a copy owned by the container user),
    # or the key-permission check rejects it and every client-certificate line passes vacuously
    chmod 600 tests/pdo_net/.certs/client.key 2>/dev/null
    # the pgsql cases do not depend on the mysql-protocol server: only the mysql row runs them
    MC_PDO_STRICT=1 bash tests/pdo_net/run.sh --server "$MC_PDO_NET" ${MC_PDO_NET_ARGS:-} > "$MC_LOGDIR/pdo_net.log" 2>&1
    pdo_rc=$?
    tail -40 "$MC_LOGDIR/pdo_net.log"
    exit "$pdo_rc"
fi

# mysqli against the same live servers: MC_MYSQLI_NET=<mysql|mariadb> runs ONLY tests/mysqli_net and stops here.
if [ -n "${MC_MYSQLI_NET:-}" ]; then
    echo
    echo "=== tests/mysqli_net/run.sh --server $MC_MYSQLI_NET ==="
    MC_PDO_STRICT=1 bash tests/mysqli_net/run.sh --server "$MC_MYSQLI_NET" ${MC_MYSQLI_NET_ARGS:-} > "$MC_LOGDIR/mysqli_net.log" 2>&1
    my_rc=$?
    tail -40 "$MC_LOGDIR/mysqli_net.log"
    exit "$my_rc"
fi

if [ "${MC_SMOKES:-1}" = "1" ]; then
# Before the suite, because it is seconds and it covers what the suite cannot:
# the suite always calls `bin/manticore` by path, so it never notices a compiler
# that cannot find its own prelude when it is reached the way an installed one is.
echo
echo "=== tools/install_smoke.sh (an installed layout finds its own lib/) ==="
bash tools/install_smoke.sh > "$MC_LOGDIR/install_smoke.log" 2>&1
install_rc=$?
tail -5 "$MC_LOGDIR/install_smoke.log"

# A library and the application linking it share every superglobal slot: one
# representation in both modules, every overwrite released once.
echo
echo "=== tools/libsuperglobal_smoke.sh (a superglobal shared by a library and its app) ==="
bash tools/libsuperglobal_smoke.sh > "$MC_LOGDIR/libsuperglobal.log" 2>&1
lib_rc=$?
tail -5 "$MC_LOGDIR/libsuperglobal.log"

# A library's by-ref variadic pack reaches the application through its .sig:
# the caller must pack references or every write the library makes is lost.
echo
echo "=== tools/librefpack_smoke.sh (a by-ref variadic pack across a module boundary) ==="
bash tools/librefpack_smoke.sh > "$MC_LOGDIR/librefpack.log" 2>&1
refpack_rc=$?
tail -5 "$MC_LOGDIR/librefpack.log"

# A library's classes, static cells, property layout and defaults as its application sees them.
echo
echo "=== tools/libclass_smoke.sh (classes across a module boundary) ==="
bash tools/libclass_smoke.sh > "$MC_LOGDIR/libclass.log" 2>&1
class_rc=$?
tail -5 "$MC_LOGDIR/libclass.log"

# A functions-only library built without LLVM: its object holds its own code, the program linking it the runtime.
echo
echo "=== tools/libfn_smoke.sh (native library objects) ==="
bash tools/libfn_smoke.sh > "$MC_LOGDIR/libfn.log" 2>&1 || class_rc=1
tail -5 "$MC_LOGDIR/libfn.log"
echo "=== tools/libopen_smoke.sh (native library classes the program extends) ==="
bash tools/libopen_smoke.sh > "$MC_LOGDIR/libopen.log" 2>&1 || class_rc=1
tail -5 "$MC_LOGDIR/libopen.log"
echo "=== tools/libsplit.sh (AOT cases with their declarations in a native library) ==="
bash tools/libsplit.sh > "$MC_LOGDIR/libsplit.log" 2>&1 || class_rc=1
tail -5 "$MC_LOGDIR/libsplit.log"
echo "=== tools/libstd_smoke.sh (AOT cases against the stdlib as a native library) ==="
bash tools/libstd_smoke.sh > "$MC_LOGDIR/libstd.log" 2>&1 || class_rc=1
tail -12 "$MC_LOGDIR/libstd.log"

# An entry app's own src files run at their require (lazy units), in the global scope.
echo
echo "=== tools/liblazyunits_smoke.sh (lazy compile units vs php) ==="
bash tools/liblazyunits_smoke.sh > "$MC_LOGDIR/liblazyunits.log" 2>&1
lazy_rc=$?
tail -5 "$MC_LOGDIR/liblazyunits.log"

# The stdlib twins compiled into a stdlib:false program (the compiler's own shape): builtins still shadow them.
echo
echo "=== tools/libbuiltintwins_smoke.sh (builtins shadow in-program stdlib twins) ==="
bash tools/libbuiltintwins_smoke.sh > "$MC_LOGDIR/libbuiltintwins.log" 2>&1
twins_rc=$?
tail -5 "$MC_LOGDIR/libbuiltintwins.log"

# The CLI surface (wiring, options, exit codes, help, progress formats). Its
# golden holds no codegen-dependent value, so it only goes red on a CLI change.
echo
echo "=== tests/cli/run.sh (CLI golden) ==="
bash tests/cli/run.sh > "$MC_LOGDIR/cli.log" 2>&1
cli_rc=$?
tail -5 "$MC_LOGDIR/cli.log"

# The tolerant parser: error recovery, ranges, name table, stress inputs. No codegen involved.
echo
echo "=== tests/parser/run.sh (tolerant parser) ==="
bash tests/parser/run.sh > "$MC_LOGDIR/parser.log" 2>&1
parser_rc=$?
tail -5 "$MC_LOGDIR/parser.log"

# The analyzer library (Semantic\Workspace and friends), compiled natively with bin/manticore.
echo
echo "=== tests/semantic/run.sh (analyzer library, native) ==="
bash tests/semantic/run.sh > "$MC_LOGDIR/semantic.log" 2>&1
semantic_rc=$?
tail -5 "$MC_LOGDIR/semantic.log"

# Every array in src/ names its element type (a bare `array` erases it); known exceptions are baselined.
echo
echo "=== src/ array element types (analyze --only array.no-value-type) ==="
bin/manticore analyze src --only array.no-value-type --baseline tests/analyze/src-array-types.baseline
arraytypes_rc=$?

else
    echo "=== smokes skipped (MC_SMOKES=0) — the build job ran them ==="
    install_rc=0; lib_rc=0; class_rc=0; refpack_rc=0; lazy_rc=0; twins_rc=0; cli_rc=0; parser_rc=0; semantic_rc=0; arraytypes_rc=0
fi
echo
suite_rc=0
if [ "$MC_SUITE" != "1" ]; then
    # The release asks for this: it builds a compiler from a commit CI has
    # already run the suite against, and running it a second time buys a slower
    # release and no new information. install_smoke above still runs, because it
    # asks about the artifact being shipped rather than about the tree.
    echo "=== suite skipped (MC_SUITE=0) — this build is not a verdict on the tree ==="
    SUITE_LABEL=skipped
elif [ "$MC_RUNNER" = "native" ]; then
    # Compiled by the compiler it is about to judge — a broken compiler can break
    # the verdict itself, which is why this is not the gate. Streamed, not
    # buffered: seeing it run is half of what the experiment is about.
    echo "=== tests/aot/runner (EXPERIMENTAL native runner${MC_FILTER:+, -k $MC_FILTER}) ==="
    if bin/manticore build tests/aot/runner/manticore.json > "$MC_LOGDIR/runner-build.log" 2>&1; then
        rargs=()
        [ -n "${MC_FILTER:-}" ] && rargs=(-k "$MC_FILTER")
        [ "$MC_JOBS" != "0" ] && rargs+=(-j "$MC_JOBS")
        [ -n "${MC_SHARD:-}" ] && rargs+=(--shard "$MC_SHARD")
        t0=$SECONDS
        tests/aot/runner/bin/runner ${rargs[@]+"${rargs[@]}"} 2>&1 | tee "$MC_LOGDIR/suite.log"
        suite_rc=${PIPESTATUS[0]}
        echo "suite time: $((SECONDS - t0))s (native runner)"
    else
        echo "runner: build FAILED"
        tail -20 "$MC_LOGDIR/runner-build.log"
        suite_rc=1
    fi
elif [ -n "${MC_FILTER:-}" ]; then
    echo "=== tests/aot/run.sh (-k $MC_FILTER, -j $MC_JOBS) — NOT the gate ==="
    MC_JOBS="$MC_JOBS" bash tests/aot/run.sh -v -k "$MC_FILTER" > "$MC_LOGDIR/suite.log" 2>&1
    suite_rc=$?
    head -c 400000 "$MC_LOGDIR/suite.log"
else
    echo "=== tests/aot/run.sh (full suite, -j $MC_JOBS) ==="
    t0=$SECONDS
    MC_JOBS="$MC_JOBS" bash tests/aot/run.sh ${MC_SHARD:+--shard "$MC_SHARD"} > "$MC_LOGDIR/suite.log" 2>&1
    suite_rc=$?
    tail -15 "$MC_LOGDIR/suite.log"
    echo "suite time: $((SECONDS - t0))s (run.sh)"
fi

# The known-bug repros, AFTER the suite and never part of its verdict: every one
# of them is expected to be red. What is worth reading is the opposite — an XPASS
# is a tracked bug this commit fixed, and its issue is still open.
xfail_rc=0
XFAIL_LABEL=skipped
if [ "$MC_XFAIL" != "0" ]; then
    echo
    echo "=== tests/aot/xfail.sh (known-bug repros, -j $MC_JOBS) ==="
    # stderr is the workers' live progress — the same verdict lines a second time.
    MC_JOBS="$MC_JOBS" bash tests/aot/xfail.sh > "$MC_LOGDIR/xfail.log" 2>/dev/null
    xfail_rc=$?
    grep -E '^(XPASS|fixed, promote)' "$MC_LOGDIR/xfail.log" | head -40
    XFAIL_LABEL="$(grep -E '^xfail:' "$MC_LOGDIR/xfail.log" | tail -1)"
    [ -n "$XFAIL_LABEL" ] || XFAIL_LABEL="rc=$xfail_rc"
    echo "$XFAIL_LABEL"
    if [ "$MC_XFAIL" != "strict" ]; then
        [ "$xfail_rc" = "0" ] || echo "xfail: an XPASS is REPORTED here, not a failure (MC_XFAIL=strict makes it one)"
        xfail_rc=0
    fi
fi

if [ "$MC_DIFFTEST" != "1" ] && [ "$MC_FIXPOINT" != "1" ]; then
    echo
    echo "=== RESULT: suite=${SUITE_LABEL:-$suite_rc} install_smoke=$install_rc libsuperglobal=$lib_rc libclass=$class_rc librefpack=$refpack_rc liblazyunits=$lazy_rc libbuiltintwins=$twins_rc cli=$cli_rc parser=$parser_rc semantic=$semantic_rc arraytypes=$arraytypes_rc known-bugs=[$XFAIL_LABEL] ==="
    [ "$suite_rc" = "0" ] && [ "$install_rc" = "0" ] && [ "$lib_rc" = "0" ] && [ "$class_rc" = "0" ] && [ "$refpack_rc" = "0" ] && [ "$lazy_rc" = "0" ] && [ "$twins_rc" = "0" ] && [ "$cli_rc" = "0" ] && [ "$parser_rc" = "0" ] && [ "$semantic_rc" = "0" ] && [ "$arraytypes_rc" = "0" ] && [ "$xfail_rc" = "0" ] || exit 1
    exit 0
fi

diff_rc=0
if [ "$MC_DIFFTEST" = "1" ]; then
    echo
    echo "=== tools/difftest.sh (php parity) ==="
    bash tools/difftest.sh > "$MC_LOGDIR/difftest.log" 2>&1
    diff_rc=$?
    tail -8 "$MC_LOGDIR/difftest.log"
fi

# ⚠ This one REPLACES bin/manticore with a stage binary while it runs. Harmless
# here — the tree is a scratch copy — but never point it at a working checkout.
fix_rc=0
if [ "$MC_FIXPOINT" = "1" ]; then
    echo
    echo "=== tools/selfhost_fixpoint.sh (fixpoint + MIR golden + stability) ==="
    MC_STABILITY_N="$MC_STABILITY_N" bash tools/selfhost_fixpoint.sh > "$MC_LOGDIR/fixpoint.log" 2>&1
    fix_rc=$?
    tail -12 "$MC_LOGDIR/fixpoint.log"
fi

echo
echo "=== RESULT (gate): suite=${SUITE_LABEL:-$suite_rc} install_smoke=$install_rc libsuperglobal=$lib_rc libclass=$class_rc librefpack=$refpack_rc liblazyunits=$lazy_rc libbuiltintwins=$twins_rc cli=$cli_rc parser=$parser_rc semantic=$semantic_rc arraytypes=$arraytypes_rc difftest=$diff_rc fixpoint=$fix_rc known-bugs=[$XFAIL_LABEL] ==="
[ "$suite_rc" = "0" ] && [ "$install_rc" = "0" ] && [ "$lib_rc" = "0" ] && [ "$class_rc" = "0" ] && [ "$refpack_rc" = "0" ] && [ "$lazy_rc" = "0" ] && [ "$twins_rc" = "0" ] && [ "$cli_rc" = "0" ] && [ "$parser_rc" = "0" ] && [ "$semantic_rc" = "0" ] && [ "$arraytypes_rc" = "0" ] && [ "$xfail_rc" = "0" ] && [ "$diff_rc" = "0" ] && [ "$fix_rc" = "0" ] || exit 1
exit 0
