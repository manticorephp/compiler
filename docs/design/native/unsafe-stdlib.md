# The stdlib written once, in PHP, on an unsafe surface (#821)

Status: round 3 as built, 2026-11-25, branch `spike/native-unsafe3` (round 2: `spike/native-unsafe2`, round 1: `spike/native-unsafe`).
Plan row: `gaps.md` §8 item 7b. Numbers: `stdlib.md` §38 (round 1), §40 (round 2), §41 (round 3). Inventory of the LLVM emitters: [unsafe-inventory.md](unsafe-inventory.md).

## 1. Problem

LLVM carries ~180 hand-written `bi*` IR emitters (`EmitLlvmBuiltins.php`, plus the IR runtime helpers they call in
`EmitLlvmRuntime.php` / `UnifiedArrayRuntime.php`). Native has none of them: it compiles the stdlib PHP bodies (or a
native runtime helper, `Runtime.php` / `StdRuntime.php`). Where the PHP body is slow, native is slow: `bench/cases`
2.1× geomean, `explode` 12–15×, `strops` 9–19×. The end state is native primary and LLVM removed (`gaps.md` item 8), so
porting the emitters to native would mean writing them twice. Instead each function is written once, in PHP, fast
enough on native, and the emitter is deleted when the PHP body reaches it.

Round 1 found that the slow bodies were slow for a reason the surface below fixes directly: `strpos`'s body allocated
a `substr` per haystack position (`memcmp(substr($h, $i, $n), …)`), and `explode`, `str_replace`, `substr_count` all
sat on `strpos`. The rest was runtime (string allocation without a free list) and front-end typing (a union-typed
parameter turns every use into cell helpers).

## 2. The unsafe surface

`src/Runtime/Unsafe.php`, namespace `Runtime\Unsafe`. Since round 2 an address is an `Ffi\Ptr` (§2.1) and an access is
base + offset; the table below is the round 1 int form, the round 2 signatures are in §2.1.

| op | meaning | LLVM lowering | native lowering |
|---|---|---|---|
| `addr(string $s): int` | address of `$s`'s first byte (a borrow) | `str_bytes`: ptr → i64 | `str_bytes`: identity (refused on a fresh temp) |
| `load_u8(int $p): int` | byte at `$p` | `peek_u8`: gep + load i8 + zext | `ldb` |
| `store_u8(int $p, int $v): void` | low byte of `$v` at `$p` | `poke_i8`: trunc + store | `stb` |
| `load_i64` / `store_i64` | 8-byte word | `peek_i64` / `poke_i64` | `ld` / `st` |
| `find_byte(int $p, int $n, int $byte): int` | offset of the first `$byte` in `[p, p+n)`, -1 | libc `memchr` (FFI) | a loop over `find16`, `memchr` past 64 bytes (§2.2) |
| `find(int $p, int $n, int $q, int $m): int` | offset of the first `[q, q+m)` in `[p, p+n)`, -1; `m` = 1 → `find_byte` | libc `memmem` | libc `memmem` |
| `copy(int $dst, int $src, int $n): void` | `memcpy` (`n` ≤ 0: nothing) | libc `memcpy` | libc `memcpy` |
| `str_from(int $p, int $n): string` | fresh string, copy of `[p, p+n)` | `str_from_buffer` → `__mir_str_new` | `str_from_buffer` → `__nrt_x_str_from` |
| `str_alloc(int $len): string` | fresh unshared string of `$len` unspecified bytes, NUL at `[len]`, to fill through `addr()` | builtin `__unsafe_str_alloc` → pooled `__mir_str_alloc(len+1)` + NUL store | builtin → `__nrt_str_alloc` (pooled, see §8) |
| `utf8_flags(string $s): int` | what the header remembers of the bytes: 0 nothing, 2 well-formed UTF-8, 3 and ASCII only | builtin `__unsafe_utf8_flags` → `__mir_str_utf8` | builtin: a load and a shift |
| `utf8_mark(string $s, int $flags): void` | remember it, after a scan of ALL the bytes; a literal is baked with it | builtin `__unsafe_utf8_mark` → `__mir_str_utf8_mark` | builtin → `__nrt_str_mark` |

A checked build (§4) scans the string whenever a flag is read or set, and fails when the header lies
(`UNSAFE CHECK: the header of a N-byte string says …`). What forgets the flags: `docs/design/memory-abi.md` §2.

Every op except `str_alloc` is a one-line PHP body over a raw-memory builtin that both backends **and the pinned
release** already lower (`str_bytes`, `peek_*` / `poke_*`, `int_to_ptr` / `ptr_to_int`, `str_from_buffer`; the FFI
`Ptr` is an i64 at run time on both) or a libc binding in `src/Runtime/Libc.php` (`memmem` added). Natively the inliner
flattens them into the caller; on LLVM they are ordinary stdlib functions (see §7 for what that costs).

Added when a function needs them, not before (each is the same one-liner pattern): `fill` (memset), `compare`
(memcmp over addresses: today's `Libc\memcmp` takes strings), `load_u16` / `load_u32` and stores, raw `alloc` / `free`
(`Libc\malloc` / `free`, for scratch tables), and the builder ops of §6.

### 2.1 Typed addresses, views, references (decision)

Raw `int` addresses are what round 1 shipped. The typed surface replaces them; requirement: zero cost, i.e. a
compiler-known value in registers, no heap object, no refcount.

- **`Ffi\Ptr` as the address type: done in round 2** (`stdlib.md` §40; native lowers a one-byte `peek` / `poke` at a run-time
  offset as an indexed `ldrb` / `strb`). It is already an i64 at run time on both backends (LLVM:
  `emitFfiPtrArg` strips a cell and `inttoptr`s; native: an int-class word, `ptrBuiltin` reads it with `intVal`), the
  pinned compiler knows it, and `peek_*` / `poke_*` / `ptr_offset` / `str_from_buffer` already take it. An address can
  then not be mixed up with a length or an index. Signatures become `addr(string): Ptr`, `load_u8(Ptr $p, int $off = 0)`,
  `store_u8(Ptr $p, int $off, int $v)`, `find_byte(Ptr $p, int $n, int $byte): int`, `find(Ptr, int, Ptr, int): int`,
  `copy(Ptr $dst, Ptr $src, int $n)`, `str_from(Ptr, int)`, plus `offset(Ptr, int): Ptr` (`ptr_offset`) and
  `diff(Ptr, Ptr): int`; no `+` on a `Ptr`. The base + index form (`load_u8($p, $i)`) is also the better shape for both
  backends (the add folds into the addressing mode). Measured, a byte loop over `peek_u8(Ptr, $i)` natively: 0.34 s
  against 0.38 s with int addresses (§38), so it is not slower. Two rules keep it free: a `Ptr` never crosses a cell
  (`Ptr|false` boxes it as an object cell on LLVM: use the null `Ptr` / -1 sentinels), and it lives in locals only (a
  `Ptr` property drags the foreign-handle rc exclusions in; §6 already forbids storing addresses). Migration: mechanical,
  over the five functions round 1 wrote, at the start of round 2.
- **A byte view `Bytes(ptr, len)`: designed, not built until it can be free.** Neither backend has a multi-word value
  type in registers today (`#[Struct]` is a headerless heap object, still allocated and counted). A `#[Value] final
  readonly class Bytes { Ptr $p; int $n; }` becomes free with one front-end pass both backends share: scalar
  replacement of a value-class local or parameter into its fields (a parameter becomes two parameters, a return two
  registers or an out-pair), after inlining natively (the same pass `ByteCursor` / `StringBuilder` need, §6). With
  it, scanning code takes views, the checked build tests `$i < $n` on every access from the view itself, and a view is
  the concrete carrier of `#[Borrowed]` (a view borrows its string; it may not outlive it or escape a call that may
  release it). Until then the convention is the pair: `(Ptr $p, int $n)` parameters, which is what `find` / `find_byte`
  take. The pinned compiler sees a `#[Value]` class as an ordinary readonly object: correct (readonly sharing is value
  semantics), only slower, so the two-step rule binds only the speed, not correctness.
- **`Ref<T>`: not needed.** Out-parameters are by-ref parameters (`int &$count`, `#[RefOut]`), which both backends lower
  without a box for a local; no pilot needed more.

### 2.2 Block ops (2026-12-23)

Kernels over bytes are PHP loops over ops of 16 bytes; `StdRuntime` has no hand-written byte loop any more. Each op has a
scalar PHP body (LLVM, the checked build) and lowers natively to one LIR op that keeps its vectors inside
(`Lower::UNSAFE_KERNELS`: skipped in a checked build).

| op | meaning | LIR op |
|---|---|---|
| `find16(p, off, byte)` | index of the first `byte`, 16 when none | `vfindb` |
| `count16(p, off, byte)` | how many are `byte` | `vcntb` |
| `find_high16(p, off)` | index of the first byte >= 0x80, 16 when none (`ascii_len`: the UTF-8 walks, mbstring validation) | `vhighb` |
| `replace16(dst, src, off, from, to)` | a copy with `from` as `to` | `vrepb` |
| `flip16(dst, src, off, lo, hi)` | a copy with bit 0x20 flipped in the bytes of `[lo, hi]` | `vflipb` |
| `reverse16(dst, src, dstOff, srcOff)` | the bytes in reverse order | `vrev16b` |
| `lookup16(dst, src, dstOff, srcOff, table64)` | each byte 0..63 through a table (a checked build fails on another byte) | `vtbl64b` |
| `map16(dst, src, dstOff, srcOff, table128)` | each byte through a table, 255 past 127 | `vtbl128b` |
| `find_set16(p, off, m0, m1, m2, m3)` | index of the first byte in the 256-bit set, 16 when none | `vsetb` (arm64 only: `find_set` asks `vec_find_set()` and goes byte by byte elsewhere) |

`find_byte`, `count_byte`, `replace_byte`, `flip_case` (native strtoupper / strtolower), `strrev`, `base64_encode`, `base64_decode` and `find_set` (strspn, strpbrk, native strcspn) are written on them. The three byte
scans ask `__native_backend()` (a constant on both backends) and hop by libc `memchr` on LLVM, where a block op is a scalar loop. With the data
as `table64` and constant positions as `src`, `lookup16` is a byte shuffle (`__mc_b64_enc`); it reads 64 bytes there. x86_64 is
SSE2 only: the two lookups are 16 scalar loads.

**Who may call it.** Recommendation, adopted: `src/Runtime` and `prelude/` only. A user program that wants raw memory
already has FFI (`Ffi\Ptr`, `#[Symbol]` bindings). Opening it to user code is a superset feature to decide later; when
it happens it comes with the `#[Unsafe]` opt-in of §3. Enforcement (built in round 2): the analyzer rule
`unsafe.outside-runtime` (`src/Analyze/Rules/UnsafeOutsideRuntime.php`, case `tests/analyze/cases/unsafe_outside_runtime.php`)
refuses a call into, or a `use` of, `Runtime\Unsafe\` from a file outside `src/Runtime` / `prelude` (by path segment), and
the library stubs (`bin/manticore stubs --library`) leave `Runtime/Unsafe.php` out so the LSP does not offer it.

## 3. `#[Unsafe]`: not adopted now

The attribute would give an audit list, an analyzer error outside it, a scope for the checked build and a user opt-in.
With a stdlib-only surface each of those is already there without it: the audit list is `grep -rn 'Runtime\\Unsafe\\'
src prelude`; "outside" is a file-path rule, not a function rule; the checked build instruments the ops themselves (§4),
which is finer than a function scope. So round 1 does not add it. It becomes worth having the day user code may call
the surface: then `#[Unsafe]` on the calling function is the opt-in, the analyzer refuses an unsafe op outside one, and
§5's ownership annotations are required on it.

## 4. The checked debug build

Unchecked by default. `MANTICORE_UNSAFE_CHECK=1` compiles the bodies of `Runtime\Unsafe` with a bounds check: the ops are
PHP, so the check is PHP too and the same on both backends. **As built (round 2):** each op tests `__unsafe_checked()`, a
codegen builtin both backends fold to the constant of `Debug::$unsafeCheck` (native also under `NBE_CHECK`; twin: `false`),
so a normal build carries nothing; under the flag it calls `Runtime\Unsafe\check()`, a PHP side table (start → end, writable
bit). A trap prints `UNSAFE CHECK: read|write of N bytes at 0x… is outside every [writable] string range` and `_exit`s 134
(no PHP trace: a throw would make every op may-throw). LLVM needs the stdlib rebuilt under the flag too
(`MANTICORE_UNSAFE_CHECK=1 bin/manticore build --libs-only`); native compiles the stdlib with the program. Not built yet: dropping a
range when its string is released (ranges are keyed by start and replaced by a new `addr` at the same address), so a use
after free inside a stale range passes. Design as written:

- `addr($s)` records `[s, s + len]` in a small side table (the string's address range, keyed by address);
  `str_alloc` records its fresh range as writable, every other range read-only.
- `load_*`, `store_*`, `copy`, `find*`, `str_from` look the access range up and trap (`UNSAFE CHECK: <op> out of
  bounds at <addr>`, with the PHP trace) when it is not inside one recorded range, or writes into a read-only one.
- A string released while a range of it is recorded drops the range; the native `NBE_CHECK` quarantine ring and the
  LLVM `MANTICORE_REF_QUARANTINE` build keep the block unreused, so a later access traps instead of reading a new
  owner's bytes.

Native `NBE_CHECK` (`Program::$check`) turns this on with its other checks. On LLVM the ops lower to plain loads,
stores and libc calls, so `MANTICORE_ASAN=1` sees them as well, except inside the string pool (a pooled block is never
freed, so ASAN cannot see a use after free of it: use the quarantine build). The tests for the functions written on the
surface (`tests/aot/cases/str_search_unsafe.php` and the existing explode / str_replace / strpos cases) run under it.

## 5. Ownership annotations (design only)

Minimal Swift-like set, all on stdlib functions:

- `#[Borrowed]` parameter: the callee does not keep the value after it returns. **The default**, and already the
  convention of both backends: a parameter is a borrow; a callee that stores it takes its own count
  (`OwnershipFlow`: `paramNames`, `containerStoreRetains`; native `Lower::$paramNames`, `RefPlan`).
- `#[Consumed]` parameter: the callee takes the caller's reference. When the argument is the caller's last use of a
  local, the caller passes its +1 instead of keeping it (a move); the callee then sees rc 1 when nobody else holds the
  value and may write in place. When the argument is not a last use, the caller retains before the call, so the
  semantics stay value semantics and only the speed changes.
- `#[Fresh]` return: the result is unique (rc 1). Stronger than today's call convention, which says a call result is
  +1 owned (`Ownership::classifyStored`, "calls mint fresh") but not that nobody else holds it (a function may return a
  retained shared value). A caller may write into a `#[Fresh]` result without the COW check.

Decisions on the principles:

1. **Plain PHP writes nothing.** Agreed. `OwnershipFlow` / `InferAllocKind` already compute, per function, whether
   a parameter escapes (stored into a container, returned, captured) and whether a return value flows from a fresh
   allocation on every path. Those two facts are the summary: `param i: borrowed | escapes`, `return: fresh | owned |
   borrowed`. They go into the per-function summary of #817 and into the `.sig` for #815 (a prebuilt vendor body is
   not visible, the same position the LLVM stdlib `.o` is in today, where the fixed convention stands in for a summary).
   Inference never produces `Consumed`: moving the caller's reference is a caller-side decision, and the callee can
   always be called with a non-last-use argument.
2. **Annotations in the stdlib: allowed; required where inference cannot see.** Required on a function whose body
   writes through an address into a string or array it did not allocate itself in that body (an in-place builder,
   `Consumed`), and on a function returning memory that inference sees only as an int address (`Fresh` on a
   `str_alloc` result that was handed through a helper). With `#[Unsafe]` deferred (§3), the rule attaches to "the body
   calls `Runtime\Unsafe\store_*` / `copy` with a destination not derived from its own `str_alloc`"; the analyzer can
   check that syntactically. None of the round 1 pilots needs one: they read borrowed parameters and return a fresh
   result of their own `str_alloc` / `str_from`, which is exactly the default convention.
3. **Verification.** Static: `#[Fresh]` is checked against the inferred summary (a return not fresh on every path is
   an error); `#[Consumed]` needs no static check on the callee, and the caller's move is `OwnershipFlow`'s last-use
   fact (a non-last use retains). Checked build: a `#[Fresh]` return asserts rc 1; a write through `Runtime\Unsafe`
   into a string asserts rc 1 at the first write (§4's writable range).
4. **User code:** at most a later superset opt-in, with `#[Unsafe]`.

**Mapping onto what exists.** Borrow is the parameter convention; `__mir_array_retain*` (refcount only) and
`__mir_array_adopt*` (a value copy) are the two halves of "take a count" vs "take a value"; an element read is a borrow
(AGENTS.md invariants). `Consumed` is a new edge on the call: today the only moves are a returned owned local
(`Return_::$ownMove`) and a local handed to a container (`containerMoves`). `Fresh` is `InferAllocKind`'s RcHeap
verdict on the returned value, carried across the call. Native has the same split (its `Ownership` plan is the
front end's; `freshStr` / `cellOwned` are the fresh-temp predicates the lowering asks).

**Would the pilots gain?** Measured on the round 1 bodies (`stdlib.md` §38): `strops` does `$u = strtoupper($b[…]);
$r = str_replace('O', '0', $u);`. `$u` is fresh and the `str_replace` argument is its last use, so with `Consumed` on
`$subject` an equal-length replacement could run in place: it saves one `str_alloc` + one copy of ~20 bytes per
iteration. On native that is ~8 ns of the 68–80 ns strtoupper + str_replace iteration, ~10 % (§38). `explode` gains nothing (its subject is an array
element read, never a last use, and its parts are fresh already). The first real user is a `StringBuilder` /
`ByteWriter` (an append that must not copy: `$b = sb_append($b, …)` with `$b` consumed), which round 2 needs for json
and sprintf; the annotations land with it.

## 6. Strict typing rule for code on the unsafe surface

A function that calls `Runtime\Unsafe`:

- has every parameter and return typed with a scalar or `string` (no `mixed`, no union, no `?T`); a php-faithful
  public signature with unions keeps a thin dispatcher and calls a typed body (`str_replace` → `str_replace__s3`,
  a typed `#[Overload]`), because a union parameter makes every use a cell helper call natively
  (`__nrt_cell_same`, `__nrt_cell_str`: 25 % of the str_replace profile before the overload);
- uses `int` sentinels (-1), never `int|false`, on its internal paths;
- takes `addr()` only of a parameter or a named local that is not reassigned while the address is in use, never of
  a temporary (native refuses `str_bytes` of a fresh temp already);
- writes only into a string from its own `str_alloc`, before that string escapes (stored, passed, returned);
- keeps addresses in locals only: never in an array, a property or a static, never across a call that may release
  the base.

Reusable PHP abstractions on top (`ByteCursor`, `StringBuilder`, `ByteWriter`) are extracted when two functions need
the same one. Round 1 extracted two plain helpers that three functions share: `__mc_count_hits` (strpos-style count
over a byte range: `substr_count`, `str_replace__s3`, `__mir_str_replace_one`) and `__mc_replace_hits` (the
exact-size two-pass replace). They are functions, not objects: an object helper is zero-cost only after native gets
small-method inlining plus scalar replacement of a non-escaping object (round 2+).

Round 3: the json encoder's writer is a by-ref `string &$out` appended with `.=` (in place on both backends), not a
`ByteWriter` object: natively `$obj->buf .= …` copies the buffer per append (quadratic, `stdlib.md` §41), so an object
writer waits for that fix plus scalar replacement. The escaper is the exact-size two-pass shape (`__mc_json_esc_size` /
`__mc_json_esc_fill`, the latter also feeding `__mc_json_esc_into`, which appends `"…"` straight into the writer).

## 7. Bootstrap

The pinned release compiles `src/` (the compiler application includes `src/Runtime`) before the new compiler builds
the stdlib `.o`. Every op of §2 but `str_alloc` is built from builtins the pin knows, so each body is its own fallback.
`__unsafe_str_alloc` (round 1) and `__unsafe_checked` (round 2) are new: `__unsafe_checked`'s twin returns false; `__unsafe_str_alloc`'s stdlib twin (`src/Runtime/Stdlib/BuiltinTwins.php`) is `str_repeat("\0", $len)`,
which the old compiler links and the new one shadows. Writing into that result is fine on the old compiler too: the
twin's string is a fresh heap string there as well.

Learned the hard way in this round: a twin protects against an *unknown* builtin, not a *wrong* one. The first
LLVM `__unsafe_str_alloc` passed `len` where `__mir_str_alloc` counts the NUL, so its strings were one byte short. A
compiler that knew that version compiled the tree's `str_replace` (now on `str_alloc`) into the next compiler, whose
library build then emitted IR with the tails of substituted templates cut off (clang: `expected instruction opcode`).
Recovery was one generation in which `Runtime\Unsafe\str_alloc` called the twin's body (`str_repeat`) directly, built
by the bad compiler (its emitter fix compiled in, its own wrong builtin unused), then the call back. Rule: a new unsafe
builtin lands with an AOT case exercising it on both backends **before** any `src/` body calls it, i.e. the two-step
rule inside the branch: generation 1 knows the builtin and passes the case, generation 2 may use it.

## 8. Runtime support found necessary

- Native small-string free lists (`Runtime::poolPop` / `reclaim`): the same two size classes as LLVM's
  `__mir_strpool0/1` (`MemoryAbi::STRING_POOL{0,1}_CAP`, at most `STRING_POOL_MAX` blocks each). A block is recognised by
  its cap word, so any heap string of that cap may enter a list (every heap string's block holds at least `HDR + cap`
  bytes). `NBE_CHECK` keeps its quarantine instead.
- Native array block pool (round 2, `ArrayRuntime::blockAlloc` / `blockFree` / `blockRealloc`): LLVM's classes (`MemoryAbi::POOL_GRAIN`
  multiples up to `POOL_MAX_SMALL`), a free list of malloc blocks per class (at most `STRING_POOL_MAX` each). A block's class
  follows from its header (capacity × entry size), so it needs no span table, and a pooled block stays a malloc chunk.
  `NBE_CHECK` bypasses it.

## 9. Migration rule

Per function:

1. Write (or rewrite) the PHP body on the surface, strongly typed (§6); one typed overload behind a php-faithful
   dispatcher when the signature has unions.
2. Native: route the builtin to the body (drop its native runtime helper if one exists) once the body is within
   **1.2×** of the LLVM emitter on its bench case and a micro case, and the native suite and AOT cases are green.
3. LLVM: the emitter stays until the LLVM build calling the PHP body is also within 1.2× of the emitter (measured,
   both bench and micro); then the emitter and its IR runtime helper are deleted and LLVM calls the body.
   Until LLVM inlines across the stdlib `.o` (it does not today: the stdlib is a separate object), most emitters fail
   this test, and they stay until LLVM is removed (`gaps.md` item 8). That is fine: the point of the rule is that
   native never needs an emitter port.
4. A function where the body cannot reach 1.2× without optimizer work gets the gap measured and written up, not a
   native helper.

Round 1 result per pilot: §38.

## 10. Draft public surface

A draft, not a promise: the surface stays `src/Runtime` and `prelude/` only, and `unsafe.outside-runtime` stays.

### 10.1 Patterns repeated across the bodies (2026-12-24)

None was extracted. Each candidate is either already one function, or its copies differ in what they report, or a shared
form would need a per-byte callback in the loop.

| pattern | where | proposed public name | a user-facing version would check | why not extracted now |
|---|---|---|---|---|
| return the input if nothing changes, else count, `str_alloc` exact, fill | escaping, codecs, url functions | `str_build(int $len): StringBuilder` (write, then `finish(): string`) | every write inside `$len`; no write after `finish`; the header bits forgotten on each write | the two passes differ per function; a shared driver is a callback per byte |
| 256-byte membership or class table | `__trim_table`, `__mc_word_table`, `addcslashes`; literal tables in `addslashes`, `urlencode`, `quotemeta` | `byte_set(string $characters): ByteSet` | `$characters` with php's `a..z` rules; a table of exactly 256 bytes | the two builders that parse ranges differ on invalid `..`; a literal table is the cheapest form |
| first / count / replace of a byte, 16 at a time with an overlapping tail | `find_byte`, `count_byte`, `replace_byte`, `flip_case`, `strrev` | `find_byte(Bytes $s, int $byte): int`, `count_byte(...)`, `replace_byte(...)` | the view's range; `0 <= $byte <= 255`; source and destination do not overlap | already one function each |
| set scan | `strspn`, `strpbrk`, `strcspn` through `__mc_span` | `find_set(Bytes $s, ByteSet $set, bool $member): int` | the view's range | one builder already (`__mc_span`) |
| UTF-8 step | `__mc_mb_u8_scan` (valid or not), `__mc_mb_u8_step` (mbstring's error granularity), `__mc_utf8_seq_len` (`htmlentities`' error codes) | `utf8_next(Bytes $s, int $i): int` | `$i` inside the view; a truncated tail reads nothing past it | three different error contracts, each php-visible |
| characters = bytes that are not continuations, a word at a time | `mbstring` length and seek | `utf8_count(Bytes $s): int` | valid UTF-8 (the header bit, or a scan) | two loops with different stop rules |

`Bytes` is the view of §2.1. It does not exist yet, so a public op today would take `(Ptr, int)` and could check neither:
a public surface needs the view (bounds in every build, not only `MANTICORE_UNSAFE_CHECK`), the string's borrow tracked
against release, and a write only into a builder the caller owns. `load_*` / `store_*`, `addr` and `str_from` over a raw
address are not candidates.

### 10.2 What blocks user code (measured 2026-12-24)

The same loop (copies of the `__mc_bin2hex` and `quotemeta` bodies as user functions, 6 KB, macOS arm64), user / stdlib:

| program | native | LLVM |
|---|---|---|
| no trace query | 1.00x / 1.00x | 7x / 4.4x |
| queries `debug_backtrace` | 1.55x / 1.00x | 17x / 8.5x |

- Native inlines the ops into user code. With a trace query the user loop also stores the frame's line number before the
  inlined ops (a stdlib body does not); no frame is pushed per inlined call. The earlier "about 3x" no longer holds.
- LLVM: each op is a real call into the stdlib object (§7). This is the blocker: it needs the ops inlined across the object
  boundary (or lowered as builtins) before user code gets the speed the stdlib has.
