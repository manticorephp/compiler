# Native backend: async (M8a part 2, as built)

Branch `spike/native-async`, 2026-11-19. Plan row: `gaps.md` M8a. Part 1 (fibers): `fibers.md`.

The async engine is PHP — `prelude/async.php` (the scheduler over `\Fiber`), `prelude/io_poll.php` (kqueue / epoll /
poll through FFI), `prelude/pcntl.php` and the stdlib's stream, socket, offload and signal code. The native backend
compiles all of it from source like any program (`stdlib.md`); nothing in the engine is native-specific. This part is
the set of builtins, FFI forms and lowering gaps that stood between those sources and a native binary.

## 1. Demand: the prelude's braced namespaces

`StdlibSource::index` cut units at brace depth 0, so a `namespace Async { … }` file (async.php, io_poll.php,
pcntl.php, http.php, ds.php, …) was one anonymous block: its functions and classes had no units and contributed no
dependencies, and every stdlib helper the scheduler reaches cost an extra front-end round (and failed `NBE_ROUNDS=1`).
The indexer now treats a braced namespace's own braces as transparent (units at depth 1 inside it); index cache key
`nsi4`. Routes additions: `getenv` / `putenv`, `pow` / `**` (`StarStar`, `StarStarEquals` tokens), `intval`,
`microtime` / `hrtime` (InlineClosures' `__mc_microtime_f` / `__mc_hrtime_i`), `STDIN` / `STDOUT` / `STDERR`
(`__mc_std_res`), `$argv` (`__mc_argv`). The reachable walk adds `Routes::REACH` of every builtin call (a builtin's
prelude/native worker: `pow` → `__nat_ipow` / `__nat_pow`, `intval` → `__nat_intval_base`).

## 2. Builtins

| name | native lowering |
|---|---|
| `getenv($name)` / `putenv($s)` | routed to `prelude/native/env.php`: libc `getenv` / `setenv` / `unsetenv` (the environ itself, no shadow table — a child process and a later `getenv` see a `putenv`). `getenv()` with no argument never reaches it (the front end reads `$_ENV`) |
| `__mc_errno()` | `Target::errnoFn()` — `__errno_location` (glibc, musl) / `__error` (Darwin) — then the `int` read bytewise (`peekNarrow`; LIR has no 32-bit load). errno is per thread, so per fiber where it matters: no switch sits between a failing call and its read |
| `__mir_stdin/stdout/stderr()` | libc's own `FILE *`: `Target::stdioSyms()` (`stdin` … / `__stdinp` …) as three relocated pointer words (`nrt_stdio_p`, ptrData + relocs to the undefined libc data symbols), read by `StdRuntime::STDIO`, which flushes the echo buffer and makes stdout / stderr unbuffered once |
| stdio writes | every FFI call to `fwrite` / `fputs` / `fflush` flushes the echo buffer first (`LowerBuiltins::ffiCall`): with the stream unbuffered, `echo`, `fwrite(STDOUT)` and a `php://stdout` handle kept in a variable come out in program order, as php writes both straight to fd 1 |
| `print` (call form), `__mir_out_write_str`, `flush` | the echo path / `Runtime::FLUSH` |
| `__mir_clock_ns($logical)` | `StdRuntime::CLOCK_NS`: `clock_gettime` with `Target::clockMonotonic()` (1 Linux, 6 Darwin) or 0, into a 16-byte bss timespec |
| `pow` / `**` | a float result: libm `pow` (`#[Library('m')]`); `int ** int` typed int: `__nat_ipow` (square and multiply); numeric cells: `__nat_pow` (exact while the libm result fits an int, else the float) |
| `intval($v, $base)` | base 10: the cast; else `__nat_intval_base` (php's blanks, sign, `0x` / `0b` prefixes; digits by libc `strtol`, which saturates) |
| `is_a($x, 'Lit')` | `instanceof` (a literal class, no class-string subject) |
| `__mir_argc` / `__mir_argv_at` | `main` calls `StdRuntime::START(argc, argv)` before `__main` (its registers are untouched by the stub's prologue): the two words go to bss `nrt_argc` / `nrt_argv` |
| `__mc_pool_start($sub, $done)` | `OffloadRuntime::START` (§4) |
| `__mir_env_count` / `__mir_env_at` | libc `environ` (`getenv()` with no argument, `$_ENV`): Darwin `*_NSGetEnviron()`, Linux the relocated `environ` word (`StdRuntime::ENVIRON`) |

`StdRuntime::START` also runs `signal(SIGPIPE, SIG_IGN)` as php's CLI does (a write to a closed peer is an error
return, not a kill) and then the crash handler when it is on.

## 3. FFI

- **C variadics** (`#[Variadic(n)]`: `open`, `fcntl`): the call carries `imm = n`, `hasImm` (Darwin arm64 passes the
  variadic ints in stack slots). A variadic `double` is refused (x86_64 SysV counts vector registers in `al`).
- **Cell arguments** into a scalar parameter of a binding (`fwrite($data)` with `$data` a `string|array` cell): php's
  coercion at the boundary (`cellArg`), then the typed word.
- **`#[Ffi\Weak]` bindings the target lacks** (`Target::lacks`: epoll*, signalfd, sendfile64, `__errno_location` on
  Darwin; kqueue, kevent, `__error` on Linux): the call is a `trap`. Their callers test `PHP_OS_FAMILY` first (io_poll's
  backends, the scheduler's signal watch), so the trap is never reached — the LLVM path's null `extern_weak`.
- **`Ffi\Ptr` and null**: `$p === null` compares the address with 0; `return null` (or a null ternary arm) from a
  `?Ffi\Ptr` function (`MirFixups`), null into a `?Ffi\Ptr` property slot or an int-typed local are address 0.
- **Cell operands of `peek_*` / `poke_*` / `ptr_offset` / `int_to_ptr`**: their int value (`intVal`).

## 4. The blocking-offload thread

`OffloadRuntime` is the LLVM path's `EmitLlvmModule::offloadRuntime` as LIR: `__mc_pool_start(submitFd, doneFd)`
starts one detached pthread (512 KB stack, born with every signal blocked: `Target`-specific `SIG_BLOCK` /
`SIG_SETMASK` / `PTHREAD_CREATE_DETACHED`). The worker clears the pending-exception register (it is machine code on a
thread of its own), blocks every signal, then loops: read a job pointer from the submit pipe, clear errno, run the libc
call `MemoryAbi::OFFLOAD_OP_*` names (fopen fread fwrite fflush fclose fsync stat lstat opendir readdir closedir unlink
rename mkdir rmdir getaddrinfo open, plus `readdir_name` / `scandir` helpers with Darwin's / glibc's `d_name` offset
21 / 19), store the widened result and errno into the job, write the pointer to the done pipe (EINTR retried on both
pipes). It touches no PHP value. With the stdlib twin (`return -1`) every job ran inline: correct, but a FIFO open or
a slow `stat` blocked the whole loop (`async_offload_fifo`, `async_offload_cancel`).

## 5. Lowering gaps closed on the way

- **OS constants of a cross compile**: `PHP_OS` / `PHP_OS_FAMILY` and the host-divergent constants (FNM_*, signals,
  socket options, errno) folded against the build host, so `--os linux` on macOS produced a binary that took io_poll's
  kqueue branch and Darwin's signal numbers. `\Manticore\compile_os_family()` answers the native backend's `--os`
  target; the LLVM path keeps the host.
- `MirFixups` (new, before `Lower`): a boxed spread forwarded to a variadic (`f(...$args)` packed as
  `[box(spread $args)]`) is the spread; a closure-typed static property store is a cell slot; a foreach value the body
  also stores as a cell is bound to a fresh local and stored into the cell local (which takes over the binding's
  ownership ops); null into an array-typed local is the empty literal; a closure typed `null` returns a cell and its
  invokes are cells.
- Locals typed string or object at some stores and cell at others are cell locals (string / object stores boxed,
  typed reads the payload, `str` / `obj` ownership flavors as cell ops) — the int / float rule extended.
- A cell into a typed int / float property (php's coercion, "Cannot assign … to property C::$p of type int"); a cell
  string offset; null into string / int locals; `gettype` of a Resource (`resource`, `resource (closed)`).
- `array === null`: the buffer word against 0 (null reaches an array slot as the null buffer); `$r = null` into a local
  other stores type as an array takes that type (the empty literal); null into an int-class local is 0.
- **Cell receivers**: `$s->p[$k] = v` with `$s` a cell (an object read from an erased `T|null` list — Async\Channel's
  queues) dispatches on the class id, one arm per class with the property, each the typed element write on the
  narrowed payload (`LowerCellObjects::cellRecvStoreElement`); a cell stored into a typed object / array / string slot
  is its payload (an owned cell hands its count over, a borrowed one is co-owned).
- A scalar element of a call's array result (`Async\stats()['fires']`) is copied out and the temp released.
- A scalar reference read as a cell (an argument of a dynamic call that may bind it by reference) is boxed.
- `is_a($x, 'C')` narrows like `instanceof` when the program declares C (`InferNarrow`, shared: `Async\Pool::with`
  reads `$e->sqlstate` behind it); of an undeclared class its `&&` arm is left out (`MirFixups`).
- A Monomorphize clone's impossible `is_*` arm: TypeCheck no longer reports its return (shared — the LLVM path refused
  the same program with "return vec[string] incompatible with declared string"); natively the arm is dropped
  (`MirFixups`), and a foreach over a local typed as a scalar iterates nothing.
- A string offset write on a cell local: through the payload when it holds a string at run time (`STR_SET`, re-boxed),
  else the array write.
- `MANTICORE_FIBER_GUARD=0` skips the stack's PROT_NONE page (fibers.md listed it as a ceiling).

## 6. Tests

`tests/native/cases`: `env_stdio_builtins` (php oracle, plus five hand-written `Ffi\Ptr` lines), `env_array`,
`argv_basic`, `mixed_locals`, `cell_recv_writes` (php oracle),
`async_timer_order`, `async_loopback` (TCP server and client tasks on the reactor), `async_offload_fifo`, `leak_async`
(200k spawn / await with values, exceptions and timers, then 2k `async()` runs: flat; the LLVM path grows ~27 MB on
the same program — issue #769). The async cases are superset (no php oracle): their expected output is written by hand
and equals the LLVM path's. `// @nbe-openssl` marks a case whose reach links OpenSSL (any stream or socket write):
`--arch x86_64` on macOS skips it (no x86_64 libssl under Rosetta); the Linux VM needs `libssl-dev`.

## 7. Ceilings

- `new stdClass` (a dynamic property bag) is the objects track (`async_offload_close_race`, `async_signal_reactor`).
- Output buffering (`ob_start` …), element writes through `$_SERVER`-style cells and `NBE_ROUNDS=1` literal names: done in `spike/native-stdx` (stdlib.md §11).
- A function whose only value return is its own recursive call is typed `cell` by the front end (`InferNodes::inferReturn`); `fiber_backtrace_depth` now compiles but its trace is longer than php's (the prelude fiber frames show). A recursion inside an expression (`return f($n-1) + 1`) or mutual recursion stays `unknown` and is refused.
- By-reference arguments the front end left `unknown` (`socket_create_pair(…, $pair)`, `sort($got)` on an erased list).
- `HashContext` reached without its class unit (`async_fork_pull_queue`, "extern function").
- `[] === null` is true natively (one word for both); a nullable array representation distinct from `[]` lifts it.
- `--arch x86_64` on macOS cannot link a program that reaches OpenSSL (`@nbe-openssl` cases skip there).
- Programs reaching OpenSSL link `-lssl -lcrypto` even when they only write files (the stdlib's stream write has a
  TLS branch): the LLVM path's design too.

## 8. Refusal tallies (tests/aot cases, `tools/native_refusals.sh -k K --run`, macOS arm64)

| filter | cases | pass before | pass after | residue after |
|---|---|---|---|---|
| async | 73 | 0 (+1 pass after the first builtins) | 69 | stdClass 2, `load_local : unknown` 1, extern HashContext 1 |
| fiber | 14 | 10 | 12 | recursive `unknown` return 1, `fiber_guard_off` (its expected output is Linux-only: /proc; passes in the VM) |
| stream | 28 | 0 | 23 | output buffering 4, `$_SERVER`-style cell element write 1 |
| socket | 22 | 0 | 21 | `unknown` by-ref argument 1 |
| signal | 6 | 0 | 5 | stdClass 1 |

**IO residue round (2026-11-20, `spike/native-obj5`)**, over `-k async -k stream -k socket -k fiber -k generator`
(183 cases): 164 → 175 pass. Closed: libm math builtins (`fmod`, trig, hyperbolic, `exp`, `log10`, `log($x[, $b])`:
`HashContext`'s unit reaches `fmod` / `log`), enum methods through a cell receiver (`Method::tryFrom($m)?->allowsBody()`:
the whole `Http\Server` path), `$o::class`, a void call used as a value (`fn() => $w->close()`), a cell into an int
list, `return null` from `?array`, `$this->p ?? new C()`, a cell string index (`$head[$pos]` after `strpos`), `$n ===
false` on an int-typed local, one local bound by loops over differently typed elements / stored arrays and cells,
an `Ffi\Ptr` slot from a cell; the HTTP streaming cases (`http_loopback_stream`, `http_multipart_stream`,
`http_stream_no_leak`, `doc_http_stream`) and `async_fork_pull_queue` pass. Per filter after: async 72/73, stream
28/28, socket 21/22, fiber 14/16, generator 51/55.

Residue: `async_offload_readdir_shared` (`sort($got)` on an `unknown` list) and `socket_pair` (`socket_create_pair(…,
$pair)`): the by-ref-`unknown` floor (owned elsewhere); `generators_yield_mixed` (`array_pop` of the cell
`iterator_to_array` answers: return-type inference); `generators_method` (an `unknown` foreach subject);
`ownflow_join_generator_in_iterator_slot` (foreach over a `Traversable` an `IteratorAggregate` also implements: no
`getIterator` unwrap at run time); `generator_try_backtrace_slot` (`debug_backtrace`); `fiber_backtrace_depth` (a
frame short after `resume()` from a deeper caller: the fiber's entries index from its start-time depth);
`fiber_guard_off` (Linux-only expected output).

**IO residue round 2 (2026-11-20, `spike/native-io2`)**: `generators_method` (a `yield` in a folded-away `if (false)`
arm left the function typed `unknown`: the lowering now keeps it a generator), `ownflow_join_generator_in_iterator_slot`
(a `Traversable` subject takes the cell walk's run-time Iterator / IteratorAggregate switch) and
`generator_try_backtrace_slot` (native `debug_backtrace()`) pass, and `json_encode_flags_matrix` in full. Left: `fiber_backtrace_depth` (objects.md "IO residue
round 2" ceilings), the by-ref-`unknown` pair, `generators_yield_mixed`, `fiber_guard_off`.

Before (from the start of part 2): async 53 × getenv, 12 × `__mc_errno`, 3 × `__mir_stdout`, Ptr === null, putenv,
print, flush, `__mir_stderr`; stream / socket / signal led by `__mc_errno`, `__mir_out_write_str`, `__mir_argc`,
`__mir_stdin`, `__mir_clock_ns`, Ptr === null.
