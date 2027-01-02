# Native backend: debugging

Hand-writing guide, part 5 of 5 ([backend.md](backend.md) index); the "debug build modes in one place" deliverable of `gaps.md` M16 item 6. This lists what **exists in the code today**
(every `getenv(` and `NBE_` in `src/Compile/Native`, `src/Cli`, plus the tools); planned-but-absent knobs are named at the end. Cited `file:line` refer to `src/`.

All `NBE_*` variables are read by the compiler process (`bin/manticore compile --backend=native`), not by the compiled program. The test runners pass the environment through, so
`NBE_EH_ASSERT=1 bash tests/native/run.sh` instruments every case.

## 1. Environment knobs

| knob | value | read at | effect | when to use |
|---|---|---|---|---|
| `NBE_EH_ASSERT` | `1` | `Compile/Native/Program.php:80` | After **every** call judged *nothrow* that has no `chkexc` (a call to a program function with `EhVerify::leaves` = false; libc and target-less `calli` are exempt), test the pending-exception register; if set, write `EH ASSERT: exception set after nothrow call to <callee>` to fd 2 and trap (`brk` / `ud2`). Also forces `__nrt_uncaught` and the guarded `main` stub into the program. Helpers `EhVerify::tolerate` already made tolerant are skipped (`Program.php:120-125`, `EhVerify::assertNothrow`, `EhVerify.php:151-199`) | Code **keeps running after a `throw`** (a line printed past the throw, a catch skipped): some call was judged nothrow and threw. The message names the callee. Run it on a failing case first. The LLVM path's twin is `MANTICORE_EH_ASSERT` |
| `NBE_POOL_POISON` | `1` | `Program.php:28` (sets `ObjectRuntime::$poison`) | Freed arrays (hash and vec blocks: `0xDE` fill, never reused or freed, so an early release or a stale pointer meets a poisoned count) and freed pooled objects are filled with `0xDE` and parked in a 1024-entry quarantine ring (`__nrt_pool_quar`) instead of going back on the free list; large (libc) objects get their 24-byte header poisoned before `free`. The block a new entry **evicts** is re-checked: any byte not `0xDE` prints `NBE POOL POISON: write to a freed object` and traps. A read through a dangling pointer meets a `0xDEDE...` descriptor or count and faults at the use | A use-after-free or a write to a freed object (a crash inside `__nrt_obj_release`, a wrong `spl_object_id`, corrupted properties). The runtime is rebuilt for this mode only (`ObjectRuntime::freeBlock`, `ObjectRuntime.php:315`); costs speed and memory, so never for timing |
| `NBE_OBJ_POOL` | `0` | `Program.php` (`ObjectRuntime::$pool`) | Every object is its own libc block instead of a slot of a pool chunk | A leak hunt with macOS `leaks` / `malloc_history` (`MallocStackLogging=1`): a chunk is always reachable, so a leaked pooled object, and all it holds, is not reported |
| `NBE_CHECK` | `1` | `Program.php` (`Program::$check`) | Runtime asserts compiled into the helpers (and, in the lowering, a trap "null object pointer boxed into an object cell" at every `boxPayload` of an object that is not null-fixed after; Darwin links with `-no_compact_unwind`): **rc underflow** (object / string / array release), **double free** (an object block freed twice: its tag word holds `FREED`; a string released while in the 4096-entry quarantine ring), **use of a freed object** (retain / release of an object whose tag word is not the live magic — `FREED`, or `0xDE…` under `NBE_POOL_POISON`; a string retained while in the ring), **out-of-bounds element index** (`foreach` re-checks the index against the array's live length before every element load), **an array helper handed a non-array** (`__nrt_a_retain` / `__nrt_a_release` / `__nrt_a_live_len` of a non-null word whose `ptr-8` holds neither array tag: a freed block under `NBE_POOL_POISON`, a string or a stack address taken for an array), **a reference box read, written or freed as another kind** (`reference box of another kind (read as i)`: the box's header names a kind the access's value class does not take, [references.md](references.md) §2.2). A failure prints `NBE CHECK: <check>`, the frames above it (the crash trace's walker) and aborts (SIGABRT, exit 134). A case with a `// @nbe-check` line is compiled with it by `run.sh` | A crash or a corruption that `NBE_POOL_POISON` does not name; a count gone wrong. The LLVM path's twin is `MANTICORE_ASAN` (it instruments every access; this checks the runtime's own invariants). Costs a little speed, never for timing. Details and ceilings: [debuginfo.md](debuginfo.md) §8 |
| `NBE_CELL_VERIFY` | `1` | `Program.php` (`CellVerify::check`) | The cell soundness net after each lowered function: a vreg marked as a cell defined by an op that is not a cell producer fails the compile (cells.md §2.5). Off in normal compiles; `tests/native/run.sh` and `tools/native_refusals.sh` set it | A wrong tag read from a cell; a new lowering path that marks a vreg as a cell |
| `NBE_CC_TRACE` | `1` | `LowerCycles::ccCyclic` | One stderr line per cycle-collector node: `cc: <class or #closure id> -> [nodes its edge rows reach, * = any object]` and `cyclic` when it lies on a cycle | Two compilers disagreeing on a class's `nrt_cct_*` edge table (the native self-host round, stdlib.md §39) |
| `MANTICORE_FE_TRACE` | `1` | `Manticore\lower_module` | A front-end failure (`compile failed: …`) prints its exception's trace | Which pass threw, in a native-built compiler (frames name the host file of a trait method) |
| `NBE_MIR_EFFECTS` | `1` | `Program.php` (with `NBE_MIR`) | The `NBE_MIR` dump carries each node's effects and allocation kind (`alloc=Arena / RcHeap`) | Whether a literal is arena-allocated |
| `NBE_OFF` | comma list: `slotpromote cfg local cse strength dce gcse sink retarget licm fuse inline leaf` | `Cli/Commands/CompileCommand.php:320` | Disables optimizer passes, for bisecting. `Optimize::$off` (`Optimize.php:13-47`) gates each pass; `cfg` and `dce` gate **both** runs of the pass; `cse` and `strength` are switches inside `local`; `inline` skips the inliner (`Program.php:128`); `leaf` gives every function the full call frame (`Isel::$noLeaf`). An unknown name is accepted silently. Not read by `tools/native_dev.php` | A wrong answer or a crash that goes away with a pass off names the pass: try `inline`, then `gcse,sink,retarget,licm`, then `local`, then `slotpromote`. `leaf` separates frame bugs from register-allocation bugs |
| `NBE_TIME` | `1` | `Program.php` (`link`) | One stderr line after selection: `native time (us): lower=N park=N inline=N opt=N regalloc=N isel=N cache=N unpark=N o.<pass>=N ranges=N loop wall=N user=N lib=N rt=N` (Lower, of it `park` the parking of lowered bodies; `unpark` (decode + strip at a body's turn) is inside `inline`, `o.<pass>` splits `opt`, `ranges` (Ranges::compute) is inside `regalloc`; inliner + optimizer and range scan + selection summed over functions — `isel` is wall time of the workers under `-j`; key / read / decode of the compile cache; the backend time split by the program's own functions, stdlib / prelude / other compiled PHP, generated runtime helpers), and the cache's `native cache: H hits, M misses, …` line | Compile-time regressions in the backend proper; `Compile\Stats` ("native backend" / "native emit" steps) times the whole of `Program::build`; [cache.md](cache.md) §1 |
| `NBE_COUNT` | `1` | `Program.php` (`countCalls`, `link`) | Before each runtime-helper call of a compiled PHP function, adds one to a data word `nbe_cnt$<function>$<helper>`. Read the words from the running process (`nm` for the addresses, `vmmap` for the load base, `lldb memory read`) before and after N requests. Counts lowered operations (a helper the inliner copies in still counts); calls made inside runtime helpers are not counted. A measurement build only | Which functions perform how many retains, releases, lookups and compares |
| `NBE_PROFILE` | `<file>` | `Program.php` (`step`, `absorb`) | Writes one line per function after selection: symbol, lowered size, final size, inline+opt µs, select µs, its `Inline::deps` (comma list) — under `-j` the workers' times. Feeds a critical-path / scheduling estimate (stdlib.md §30) |
| `NBE_PAR_MIN` | int (lowered ops) | `Program.php` (`parallelWorth`, `lowerWorth`) | Threshold above which `-j N` runs the parallel inline loop (default 200000) and forks the lowering (reachable functions × 500 against the same threshold); `0` forces both on any program — how the tests exercise them (parallel.md) |
| `NBE_MEM_TRACE` | `1` | `Compile/Native/MemTrace.php` (marks in `Program.php`) | A `memtrace pid=… t=…ms <phase> rss=… peak=… live=… blocks=… zone=…` line on stderr at each sub-phase boundary of the native backend (reachable, lowering workers, merge, link start, EH leaves / strip, inline graph, worker ends, objects written), plus a census of the program's bodies (ops by family: user / closure / ndyn / cellp / rt; blocks; parked bytes) at `lowered` and `link start`. `rss` is the resident size now, `peak` the maximum; on Darwin `live` is what malloc holds (`malloc_zone_statistics`), `zone` what it took from the OS. `live` near `rss` is data that is referenced; `live` far under `rss` would be memory freed and kept. `NBE_MEM_TRACE_STOP=<phase>` exits at that phase (a dev run that needs the front end and the first half of the backend only) | Memory or time of a big build: which phase grows, whether it is live data or fragmentation, in which process (workers print theirs). Costs a `ps` per mark |
| `NBE_LOWER_PAR` | `0` | `Program.php` (`build`) | `0` keeps the lowering in process under `-j N` (the inline loop still forks): the serial reference for byte comparisons and timings (parallel.md §8) |
| `NBE_DUMP_LIR` | `<symbol>=<file>` | `Program.php` (`select`) | Writes that function's optimized LIR (`PartCache::encodeLir`) as range scan + selection receive it, for `NBE_RA_BENCH` |
| `NBE_DUMP_PRE` | `<prefix>` | `Program.php` (`step`) | Appends one function in eight (by symbol hash), as Optimize receives it (after inlining), to `<prefix>.<pid>` — every worker its own file: the corpus for `NBE_OPT_BENCH` |
| `NBE_OPT_BENCH` | `<prefix>` (an `NBE_DUMP_PRE` corpus) | `Program.php` (`optBench`) | Any native compile (a hello world) times, over the corpus, the codec (decode, encode), parking (encode, skeleton), each Optimize pass, ranges, the range scan and arm64 selection, prints ms and ns per op and an md5 digest of every optimized body and its instructions, then exits: two compilers that print the same digest select the same code for those bodies (compact-ir.md §6) |
| `NBE_RA_BENCH` | `<file>` (an `NBE_DUMP_LIR` dump) | `Program.php` (`raBench`) | Any native compile times exact ranges, hulls (and how many differ), and the range scan of the dumped body, prints its long-lived vregs by defining op, then exits: the bench for a giant body's register allocation (stdlib.md §30) |
| `NBE_CACHE_TRACE` | `<dir>` | `Program.php` (`step`) | Writes each compile-cache miss's key input — the LIR text the inliner receives and the callee state (`Inline::calleeState`) — to `<dir>/<symbol>`. Compile twice into two directories and `diff` a function's files: the first differing line names why it missed | An edit that misses more functions than it touched (an order-dependent name in the LIR, a moved source line); [module-cache.md](module-cache.md) §2. A self-compile also writes `backend-id`, the symbols the backend id covers and their digests (cache.md §10): `diff` two to see why a rebuild opened a new cache |
| `NBE_CACHE` | `0` | `Cli/Commands/CompileCommand.php` (`runNative`) | Same as `--no-cache`: the compile cache ([cache.md](cache.md)) is neither read nor written, the stdlib rounds hint included | A suspected stale entry (the key covers every input, so this should never change the output: compare with `cmp`) |
| `NBE_CACHE_MAX_MB` | int (default 2048) | `Compile/Native/PartCache.php` (`pruneSize`) | Size past which one compile-cache directory drops its least recently used entries, checked at most once an hour | A small disk ([cache.md](cache.md) §5) |
| `NBE_INLINE` | `always,loopMax,single,growPct,growAdd` (ints; later fields optional) | `Program.php` (`build`) | Overrides `Inline::$always` (default 8), `$loopMax` (48), `$single` (120), and the per-caller budget `$growPct` (40) / `$growAdd` (100: a caller grows by at most 40 % of its size + 100 ops, parallel.md §2). **The second field is the loop cap `loopMax`, not the per-depth rate `loopPer` (16), which has no knob.** `inliner.md` §4 writes the knob as `<always>,<loop>,<single>` | Tuning and A/B measurement only |
| `NBE_INLINE_TRACE` | `1` | `Program.php:69` | One stderr line per **considered hot call site** of a final callee: `inline: <caller> <- <callee> depth D size S refs R candidate` (or `no`) (`Inline.php:380-383`). `candidate` means it passed the size tiers; the caller / module caps may still refuse it | Why a helper was or was not inlined |
| `NBE_MIR` | a substring (`a\|b` for several) | `Program.php` (`build`) | Prints the final MIR (`Compile\Mir\Dump::fn`) of every reachable function whose name contains one of them, after `eraseCallables`, to stderr | What Lower is actually handed (thunks, Monomorphize clones, erased callables) |
| `NBE_REJECT_TRACE` | `1` | `Lower::reject` | A PHP backtrace on stderr at each refusal | Which lowering refused a node, when the message alone does not say |
| `NBE_WALK_TRACE` | `1` / `all` | `Lower::walk` | The last 40 functions (`all`: every one, in walk order) the reachability walk took, on stderr, before an "extern function (no PHP body)" failure | What reached a `.sig`-only body (a class factory, a stdlib function the walk should not take) |
| `NBE_WALK_WHY` | a substring | `Lower::walk` (end of the final walk) | For each reached function whose name contains it, one stderr line `walk: f <- caller <- … <- __main` (or `(callable round)`: a thunk / named internal the dynamic-call analysis added) | Why a function the program never calls is compiled at all (a printer arm, a stdlib helper behind a string literal) |
| `MANTICORE_REFSTORE_TRACE` | `1` | `Passes\VivifyRefArgs` | One stderr line per function whose by-ref parameter keeps a reference (`refstore: f 1,2`): the keepers that make a dynamic call's arguments at those positions ref cells (shared front end, both backends) | A local unexpectedly a cell / REF cell around a `$f($x)` |
| `NBE_REFUSE_ALL` | `1` / `all` / `stub` (`all` and `stub` also list every refused function with its message; `stub` then links, each refused function a trapping stub) | `Lower::refused` (walk, `callableRound`), `Program::build` (per-function lowering) | Collect-all refusals: each function's **first** refusal is recorded and the next function is lowered (a refused extern still gets plain calls from its callers, so they do not cascade); at the end a histogram goes to stderr — key = the message without the function, `$names` and the ` : type` tail, with three example functions each, then the 60 most frequent exact messages — and the compile fails (`N functions refused`). Default behaviour (the first refusal ends the compile) is unchanged | Sizing a big program's gap at once (the self-compile of `src/`, gaps.md M15) instead of one refusal per 70 s front end |
| `NBE_ROUNDS` | `1` | `Compile/Native/StdlibSource.php` (`frontEnd`) | A second stdlib demand round is a compile error naming the helpers `Compile\Native\Routes` failed to demand up front (the rounds hint is ignored). `tests/native/run.sh` sets it by default. `MANTICORE_PHASE_TRACE=1` prints `native stdlib rounds: N` otherwise | A new lowering route / front-end rewrite reaching a stdlib or prelude helper: add it to `Routes` |
| `NBE_STDLIB_DUMP` | a file path | `Compile/Native/StdlibSource.php:466` | Writes the stdlib / prelude PHP **unit** the front end is handed, once per demand round (up to 8; the file is overwritten, the last round wins) | The native stdlib is compiled from source (`stdlib.md`); read what exactly was pulled in when a stdlib function misbehaves natively |
| `MANTICORE_STDLIB` | a directory | `StdlibSource.php:62`, `Manticore/Main.php:408` | Overrides the stdlib source directory (default `src/Runtime` beside the compiler) | Testing an edited stdlib without `bin/build` |
| `MANTICORE_PRELUDE` | a directory | `Manticore/Main.php` (`find_prelude_path`); `tools/native_dev.php:21` defaults it to this checkout's `prelude/` | Overrides the prelude directory (the native-only PHP bodies live in `prelude/native/`) | Same, for `prelude/` |
| `MANTICORE_STATS` / `MANTICORE_PHASE_TRACE` | `1` | `Compile/Stats.php` | `stats:` lines on stderr with elapsed ms and RSS per step (`native stdlib index`, `native stdlib round N`, `native backend`, `native emit`, `link`); `PHASE_TRACE` = the timeline only | Where compile time goes; `--timings` prints the same stages as a table |

Read by the **compiled program**, not the compiler: `MANTICORE_BACKTRACE=0` turns the crash trace off (the handler is not installed; [debuginfo.md](debuginfo.md) §5).

(The many other `MANTICORE_*` variables in `Manticore/Main.php` belong to the LLVM path: object cache, split jobs, PGO, ...; none of them affect the native backend.)

## 2. Compiler flags

| flag | effect on `--backend=native` |
|---|---|
| `--backend=native` | the native path (`CompileCommand::runNative`). A refusal or a `RuntimeException` anywhere in it prints `compile: native backend: <message>` and exits **65**; a `LogicException` (Isel "unknown LIR op", an encoder range check, "no array helper X") prints `compile: internal compiler error: <message> (in function `f`)` (the message names the op) and exits **70** |
| `--emit-asm` | write `Target::asm` text to `<out>.native.s` and let `cc` assemble and link it (cross-checks the encoder; `encoding.md` §8) |
| `--keep-ir` | keep `<out>.native.s` (with `--emit-asm`) or `<out>.native.o` and print `compile: kept assembly\|object <path>`. On macOS the kept object is where lldb finds the DWARF through the binary's debug map |
| `-g` | full DWARF: one `DW_TAG_subprogram` per function and the inlined frames; macOS runs `dsymutil <out>` after the link (`<out>.dSYM`). Symbols, unwind tables and the crash trace are on without it, line tables too (on macOS they live in the object: kept by `--keep-ir`, copied by `-g`; [debuginfo.md](debuginfo.md) §6) |
| `--strip` | link with `-Wl,-S -Wl,-x`: no local symbols (every function but `main`), no debug sections; unwind tables and the crash trace stay |
| `--no-cache` | no compile cache ([cache.md](cache.md)): every function optimized and selected again; nothing written |
| `-j N` | select the functions without a cache hit in N forked processes (`0` = cores − 1, max 8); byte-identical output for any N ([cache.md](cache.md) §4) |
| `--os linux\|darwin` | target OS; default the host. A foreign OS writes the **object** (ELF or Mach-O) at `-o` and does not link: the way to get a native `.o` to inspect |
| `--arch arm64\|x86_64` | target architecture; default the host. Darwin links either (`cc -arch x86_64`, runs under Rosetta); a foreign arch on Linux writes the object only |
| `--quiet`, `--timings`, `--progress` | progress / stage-time output |
| `--no-analyze` | skip the analyzer (what `tools/native_refusals.sh` passes) |
| `-o <path>` | output |

Symbols: functions are named by their PHP names (`foo`, `Class::method`, `{closure}#N`, `{main}`; helpers `__nrt_*`), local except `main`; `nm` shows them with Mach-O's `_` prefix. `--emit-asm` text keeps the mangled `php_<name>` globals.

Inline markers: the `.s` carries `// inlined <callee>` (arm64) / `# inlined <callee>` (x86_64) at the start of each inlined body (`LirFunc::$inlined`).

## 3. Reading a crash or a wrong answer

1. **Reproduce small**, then try the modes of one case against php's output: default, `--asm` (text through `cc`), `--arch x86_64`, `NBE_OFF=inline`, `NBE_EH_ASSERT=1`, `NBE_POOL_POISON=1` (section 7).
2. **Read the crash trace first.** A SIGSEGV / SIGBUS / SIGILL / SIGTRAP / SIGFPE prints `PHP native crash: <signal>` and one `#n name at file:line` per frame (inlined frames included) on stderr before the process dies by the signal. Under a debugger: `lldb` reads the line tables through the debug map when the object is kept (`--keep-ir`) or from the dSYM (`-g`); `bt` shows PHP names, file:line and (with `-g`) inlined frames; `gdb` the same on Linux.
3. **A trap** (`brk #1` SIGTRAP on arm64, `ud2` SIGILL on x86_64) is a jump to the function's shared trap label (one `.L<n>` at the end of the function): a `trap` op (an internal invariant), an `imm 0` `div` / `mod` / `fdiv` / `shl` / `sar` check, a nothrow violation under `NBE_EH_ASSERT`, a missing `Lower::$dead`
   function, `__nrt_arena_enter` past 4096 levels, `__nrt_pool_quar` poisoning. PHP-visible errors (`DivisionByZeroError`, ...) are raised **before** these checks, so a trap on user input is a Lower bug.
4. **Code after a throw** -> `NBE_EH_ASSERT=1`. **A crash in `__nrt_obj_release*` / `__nrt_a_dtor`** or corrupted objects -> `NBE_POOL_POISON=1`. **A stale count** (a leak): the `leak_*` cases measure `memory_get_peak_usage()` (`ru_maxrss`).
5. **Wrong register / spill / frame**: `NBE_OFF=leaf` then compare `--emit-asm` output of the function; check the frame table in [abi.md](abi.md) §2.
6. **A pass is the culprit**: `NBE_OFF=<pass>`; then the randomised differential tools (section 6) exercise `Gcse`, `Sink`, `Licm`, `Inline`, `SlotPromote` on random LIR and print the failing seed.
7. **Compile fails with `native: EhVerify: F calls G, which can return with an exception pending, without a chkexc`**: LIR you produced calls a function that may leave an exception without the check ([lir.md](lir.md) invariant 5).
8. **Compile fails with `native: <fn>: unsupported <what> [ : <type>]`**: a refusal from `Lower::reject` (`Lower.php:613`); it names the node kind and type. `tools/native_refusals.sh` tallies them over the corpus.

## 4. Tools

### 4.1 `tools/native_dev.php`: the Zend-hosted fast loop

`php -d error_reporting=0 tools/native_dev.php <file.php> <out> [--keep-o] [--x86_64] [--asm]`. Runs the compiler's own sources under Zend (`lower_module` + `Program::build` + the Mach-O writer, then `cc`):
about 0.7 s per edit with no `bin/build`. It keeps `<out>.native.o` only with `--keep-o`, and `--asm` goes through `AsmText` and `cc`.

Not a substitute for the real compiler:

- **Not byte-identical** to `bin/manticore compile --backend=native` (about 1% more instructions, extra register moves, on the cases compared; the doc comment says so); equivalent code, same case output. Build with `bin/build` before any gate or timing.
- Mach-O only: **no `--os linux` / ELF**; `--x86_64` / `--asm` only. It does not read `NBE_OFF` (the variable is applied in `CompileCommand`); `NBE_EH_ASSERT`, `NBE_POOL_POISON`, `NBE_INLINE*`, `NBE_TIME` work (they are read in `Program`).
- The stdlib `.sig` (`lib/manticore_stdlib.o.sig`) is read only when built; `MANTICORE_PRELUDE` defaults to this checkout's `prelude/`.
- `AGENTS.md`: `src/` must parse under Zend but need not *run* under it; the tool works only while the code it reaches happens to run under Zend.

### 4.2 `tests/native/run.sh`: the case suite

`[MC=<compiler>] bash tests/native/run.sh [--asm] [--linux] [--arch arm64|x86_64] [-k substr]`. Compiles every `tests/native/cases/*.php` (141 today) with `--backend=native`, runs it, and diffs **stdout alone** against
`expected/<name>.out` (php's output). Optional sidecars: `expected/<name>.rc` (exit code, default 0, 11 cases) and `expected/<name>.err` (the binary's stderr, verbatim, 11 cases).

| mode | what it exercises |
|---|---|
| default | our encoder + Mach-O writer, natively linked and run |
| `--asm` | `Target::asm` text assembled by `cc`: cross-checks the encoder |
| `--arch x86_64` | the x86_64 backend; macOS links with `cc -arch x86_64` and runs under Rosetta 2 |
| `--linux` | cross-compile every case to a Linux **arm64** object (ELF writer, or GNU as text with `--asm`), then link and run the batch in the lima VM (`$LIMA_VM`, default `docker`; needs `limactl`, `cc` in the VM, and the repo mounted at the same path) in one `limactl shell` call |
| `--arch x86_64 --linux` | the VM links with `$X64_CC` (default `x86_64-linux-gnu-gcc`) and runs each binary through `$X64_RUN` (default `qemu-x86_64 -L /usr/x86_64-linux-gnu`), 180 s timeout per binary |
| `-k <substr>` | filter by case name |
| env | `NBE_*` pass through; `MC` picks the compiler |

The four modes a change to codegen should pass: default, `--asm`, `NBE_EH_ASSERT=1`, `NBE_OFF=inline` (plus `NBE_POOL_POISON=1` for anything touching objects, `--arch x86_64` / `--linux` for Isel, ABI or writers).
**Never run the whole suite without asking** (project rule); use `-k`.

Case conventions: names prefixed `leak_*` allocate in a loop and check peak RSS; `exc_*` exercise exceptions (`.err` sidecars carry the uncaught-exception line); `ref_*`, `cell_*`, `obj_*`, `arr_*`, `inl_*` (inlining), `opt_*` (optimizer).

### 4.3 `tests/native/bench/`

`bash tests/native/bench/run.sh [-n 5] [--o2 <llvm compiler>] [--arch x86_64] [-k substr]`. For each of `acc concat dispatch fib list mandel vec` (`bench/*.php`): native compile, output compared with `php`, best-of-N wall time, binary size; with
`--o2` also built with that compiler's `compile -O2`. The rows of the tables in `inliner.md` and `objects.md`; quote the machine's load average with any number (`bench/README.md`). x86_64 under Rosetta measures Rosetta's translation, not x86 hardware.

### 4.4 `tools/native_refusals.sh`: why does a case not compile natively?

`bash tools/native_refusals.sh [-k substr]... [-n max] [--run] [-v]` (env `MC`, `TOP`). Compiles `tests/aot/cases/*.php` with `--backend=native --quiet --no-analyze` (60 s timeout each) and tallies the refusal reason with the function name dropped
(`front-end` for a front-end failure, `compiled` for success; with `--run`, `pass` / `wrong` against `tests/aot/expected/`). `-v` prints `case: key` lines. It is the driver of the roadmap order (`gaps.md` §9): fix the most frequent key first. It runs a
(large) part of the AOT corpus: **ask before running it unfiltered**.

### 4.5 `tools/native_*_test.php`: Zend-hosted unit tools

Run as `php -d xdebug.mode=off tools/<tool>`. None needs the compiler binary; several need arm64 macOS and `cc`.

| tool | checks | needs |
|---|---|---|
| `native_lir_test.php` | `LocalOpt` on hand-built LIR through a tiny LIR interpreter: div / mod / mul by constants (powers of two, +-, magic, `INT_MIN` neighbourhood) against `intdiv` / `%` / GMP wrap | php (gmp) |
| `native_magic_test.php` | `MagicDiv`: `smulh` against GMP, magic constants against `intdiv` | php gmp |
| `native_gcse_test.php [seeds]` | randomised differential test of `Gcse`, `Sink`, the `Optimize` pipeline minus `LocalOpt`, and `Licm` hoisting out of a loop headed by the entry block: random multi-block int LIR with multi-def locals, loops and the exception ops over a model x28, interpreted before and after; results, final x28 and step counts must match | php |
| `native_inline_test.php [seeds]` | randomised differential test of `Inline`, `SlotPromote` and `Optimize`: random multi-function programs (by-ref params through `fslot`, calls checked by `chkexc`, throws, landings with `takeexc`, an extern whose calls are the trace, one self-recursive function) interpreted before and after `EhVerify` strip / check, inline, optimize; result, final x28 and trace must match. Half the seeds force inlining of every site | php |
| `native_eh_test.php` | exception plumbing: hand-built LIR with `setexc` / `takeexc` / `chkexc` linked through `Program::link`, assembled by both emitters (our Mach-O writer and `cc` over `AsmText`), run, compared on stdout / stderr / exit code; `EhVerify` `leaves` / `check` / assert mode on the same shapes | arm64 macOS, `cc` |
| `native_cell_abi_test.php` | cell header constants and the numeric-cell atom sets of `MemoryAbi` / `Type` agree (`cellHeader(tag)` against the named constants) | php |
| `native_imm_test.php [--x86_64]` | hand-written LIR with huge immediates, offsets and negative `adr` addends run through both emitters (object and `.s`) and compared with PHP arithmetic; out-of-range shifts must be refused | arm64 macOS + `cc` (x86_64: Rosetta) |
| `native_probe_encoder_test.php` | arm64 `Encoder` + `MachO\ObjectWriter` against the system assembler (`encoding.md` §8) | arm64 macOS, `cc`, `otool` |
| `native_debuginfo_test.php [--linux]` | M16 end to end through `bin/manticore` (`MC`): `nm` names and `--strip`, lldb `bt` through the debug map (object kept) and through the dSYM (`-g`), `dwarfdump --verify`, compact unwind plans, on arm64 and x86_64; with `--linux` the ELF objects linked in the lima VM: `readelf --debug-dump=line,info,frames` clean, gdb `bt` with inlined frames, the x86_64 binary under qemu | macOS, `cc`, lldb, dwarfdump, dsymutil (`--linux`: limactl, gdb in the VM) |
| `native_x64_encoder_test.php` | x86_64 `Encoder` + writer against the system assembler, run under Rosetta (`encoding.md` §8) | macOS, `cc`, `otool`, Rosetta |

A mutation of a pass (the inliner's ret target, the param rename, `SlotPromote`'s store, the multi-site split) turns the inline test red; that is how it was validated (`inliner.md`). The two encoder tools write to a hard-coded
scratch directory (`encoding.md` §8).

## 5. Recipes

| symptom | first move |
|---|---|
| "wrong output only with optimization" | `NBE_OFF=inline`, then `gcse,sink,retarget,licm`, then `local`; confirm with the differential tools |
| "line printed after a throw" / "catch skipped" | `NBE_EH_ASSERT=1` (the message names the callee judged nothrow) |
| "object corrupted / crash in release / odd `spl_object_id`" | `NBE_POOL_POISON=1` |
| "leak" | a `leak_*` case compares `memory_get_peak_usage()`; `NBE_POOL_POISON=1` hides nothing about leaks (an object that is never freed is never poisoned) |
| "stdlib function wrong natively" | `NBE_STDLIB_DUMP=/tmp/unit.php` and read the unit; `MANTICORE_STDLIB` to test an edit |
| "why is X not inlined / why is the binary big" | `NBE_INLINE_TRACE=1`; `.s` with `--emit-asm --keep-ir` and look for `inlined` markers |
| "encoder bytes differ from the assembler" | `--emit-asm` vs default; the encoder test tools; `encoding.md` §9 |
| "Linux-only failure" | build the Linux object on the Mac (`--os linux`), `run.sh --linux` in the VM; the Linux gate is mandatory for runtime / syscall changes (project rule) |
| "compile is slow" | `--timings`, `NBE_TIME=1`, `MANTICORE_STATS=1` |

## 6. Debug info, unwind, crash trace

All of M16 exists ([debuginfo.md](debuginfo.md)): PHP symbol names, DWARF 5 line tables (always) and subprograms / inlined frames (`-g`), `.eh_frame` (ELF) and compact unwind (Mach-O) for every function, the crash backtrace handler (`MANTICORE_BACKTRACE=0` turns it off), `--strip`, `NBE_CHECK`, frames of any size. `tools/native_debuginfo_test.php [--linux]` checks names, lldb / gdb backtraces, `dwarfdump --verify`, `readelf`, unwind plans and `--strip` end to end. Not there: variables and types in DWARF, a native `addr2line`-style tool.
