# Native backend: compile cache and `-j` (M12)

Status: as built, 2026-11-18, branch `spike/native-m12`. Plan row: `gaps.md` §8, M12.

The native backend keeps no LLVM and no object parts: every function's **optimized LIR and machine code** are
cached by content, one entry per function, and reused by any later compile (same or other program) whose function
has the same inputs. `-j N` selects the functions without a hit in N forked processes. The output is byte-identical
with the cache off, cold or warm, and for any `-j`. Code: `Native\PartCache`, `Program::link`, `Inline::calleeState`
/ `charge`, `StdlibSource::roundsHint`; test: `tools/native_cache_test.php [--e2e]`.

## 1. Where compile time goes (measured first)

`NBE_TIME=1` now prints `lower inline opt regalloc isel cache` and the same total split by function kind (`user`:
the program's own functions, `lib`: stdlib / prelude / other compiled PHP, `rt`: generated `__nrt_*` / `nrt_*`
helpers); `MANTICORE_PHASE_TRACE=1` the front-end steps and `native cache: H hits, M misses, …`.

macOS arm64 (M-series, 10 cores, shared with other jobs: load 8–20), the stdlib index and analyzer caches warm,
before any of this work (`--no-cache` is that pipeline: same machine code, `tools/native_cache_test.php`):

| case | compile | front end | rounds | backend | lower / inline / opt / regalloc / isel (ms) | user / lib / rt (ms) | peak RSS |
|---|---|---|---|---|---|---|---|
| hello (`echo`) | 160 ms | ~100 ms | 1 | 7 ms | — | — | 66 MB |
| `json_array` (aot) | 230 ms | ~190 ms | 1 | 50 ms | | | 98 MB |
| `loop_carried_cell_local` (aot) | 400 ms | ~170 ms | 1 | 137 ms | | | 173 MB |
| `obj_enums` (mid) | 1040 ms | ~700 ms | 3 | 175 ms | 10 / 9 / 75 / 52 / 10 | 92 / 16 / 37 | 216 MB |
| `preg_callback` | 1440 ms | ~1070 ms | 2 | 275 ms | 19 / 13 / 119 / 86 / 15 | 181 / 15 / 37 | 314 MB |
| `clo_stdlib` (largest case) | 1470 ms | ~800 ms | 2 | 456 ms | 27 / 22 / 196 / 142 / 23 | 116 / 229 / 38 | 420 MB |
| `frame_large` (one 8400-line function) | 27 s | | 1 | 26 s | 0.1 / 0.1 / **18.7 s** / 6.9 s / 0.1 | | |

The rest of a compile is the link (`cc`, 50–120 ms) and the object writer (2–10 ms).

Findings, in order of weight:

1. **The front end dominates and ran 2–3 times.** (Fixed by M12b, below: one round.) The stdlib unit is cut from
   source by demand; the names native lowering itself routes to (`explode` → `__nat_explode`, `match` →
   `__nat_unhandled_match_msg`, `printf` → `__mc_format`, the sort helpers, `__nat_call_dyn`) were found only after a
   whole `lower_module`, which then ran again with them (`stdlib.md` §1 step 4). Each round costs the full front end
   (≈ 200–400 ms on the cases). Before M12b, cold: 204 of the 217 `tests/native` cases ran 2 rounds, 10 ran 3 (every
   program: a prelude generator in `core_interfaces.php` made `Generator` a demand of round 2).
2. **The backend is 15–35 % of a compile**; of it, the stdlib / prelude bodies and the runtime helpers are the larger
   half for any program that touches arrays, strings or closures (`clo_stdlib`: lib 233 ms, rt 40 ms, user 120 ms).
   `opt` is the biggest phase, then `regalloc` (RangeScan), `isel` small; `inline` and `lower` ≈ 5 % each.
3. Peak RSS grows in the backend (90 → 420 MB on `clo_stdlib`): LIR of every function stays live until selection.
4. One pathological case: `frame_large` (one 8400-line function) spent **18.7 s in Licm**: every overflow branch's
   cold block, laid out last and branching back, is a layout "loop" spanning most of the function, and each was
   scanned against every block. Now: a call-free span is an O(1) prefix-count test, and the entry scan stops at the
   second entry (same decisions; 18.7 s → 0.86 s). RangeScan still takes ~7 s there (ceiling, §8).
5. Link (`cc`) 50–120 ms, emit 2–10 ms: not worth caching.

## 2. The cached unit: one function

Decided by measurement: across the native cases 60–90 % of a program's functions (by count) are shared with an
earlier, different program (stdlib bodies, runtime helpers, class functions of the same shape); a per-closure or
per-chunk unit would hit only for the same program. Entry = file `<cache>/native-parts/<id>/<sha1>`:

    npc8 \x1d size \x1d LIR byte length \x1d optimized LIR (binary) machine code (CodePiece::wire, or \x00: never selected)

(`npc8`, 2026-11-24, [compact-ir.md](compact-ir.md) §5: the LIR is the binary codec's, so its length is stored and the
machine code follows it directly. `npc7`, 2026-11-24, [module-cache.md](module-cache.md): the machine code is the encoded piece — bytes, relocations,
marks — that a hit places as it is; `npc6` kept `Inst` text, decoded and re-encoded serially after the loop: 121 s of a
307 s warm self-compile.)

**Key** = sha1 of: the target and every knob that changes optimization or selection (arch, os, `NBE_OFF`,
`Isel::$noLeaf`, `NBE_CHECK`, `NBE_POOL_POISON`, crash trace, `-g`, the `Inline` thresholds incl. `NBE_INLINE`);
the function's LIR as the inliner receives it (after Lower, runtime-root expansion, `EhVerify::strip` /
`assertNothrow` — so `NBE_EH_ASSERT` is in the text); and **what `Inline::into` reads outside the function**
(`Inline::calleeState`): for every callee, sorted, its own cache key once final (Merkle: a callee's key determines
its optimized body), `~` when it is in the program but in the function's own SCC or outlined (never copied, so
whether it is done does not matter: the state is the same in any order), `?` when absent, whether it has
exactly one reference (`single` tier), is recursive, leaves an exception (`EhVerify::retStates`). A function the
inliner does not consider (runtime helpers, cold functions: `Inline::takes`) gets only its callees' leaf bits.
The identity of the compiler's code generation selects the directory (§5), so it is in every key too.

**No program-wide budget** (since the parallel inline loop, [parallel.md](parallel.md) §2): until then a 40 %-of-the-
program budget spent in call-graph order was the one input that depended on everything before the function, and
entries carried its replay range (`npc5`: spent, lo, hi). Each caller now has its own growth cap (`Inline::$growPct`,
`$growAdd`, in the key with the other thresholds), so a function's entry depends on its key alone.

**What crosses a function boundary.** The inliner copies a callee's *optimized LIR* into its callers, so an entry
keeps that LIR, not only machine code: a hit refills the `LirFunc` in place and marks it final, and later callers
inline it exactly as on a miss. A function inlined everywhere (dropped by `live()`) gets an entry with the LIR alone
(`\x00` as machine code); if a later program keeps it, it is selected then and the entry gains its code. A body no
call site can inline (`Inline::inlinable`: larger than the `single` / loop caps and than the `always` tier at the
widest call site of the program) keeps only a **stub** — header, debug scopes and one `call` / `adr` per symbol it
references, for `live()` — with its real size (stored negative); a stub is reused only where the current program
has no call site that could inline it, else it is a miss. Stubs cut the entries' LIR by ~90 % (`clo_stdlib`: 1.5 MB
of LIR, 1.37 MB of it in bodies over 140 ops) and its decode time. Nothing
else crosses: data symbols, descriptors, class tables, the crash table, DWARF, unwind info and the symbol table are
built per program from the `Inst` stream and `Program` data exactly as without a cache (the `loc` / `cfi` marks are
part of the cached code), so they are correct by construction.

**What misses across programs.** String literal symbols are named by content (`s` + 16 hex digits of the literal's
sha1, `Lower::litSym`, since [module-cache.md](module-cache.md)). Across different programs that changed no hit on
the sample (§7: the stdlib unit is lowered first, so first-use numbers of stdlib bodies rarely moved); for an EDITED
program it is what keeps the misses to the edited functions — with first-use numbers one new literal renumbered every
later one, and a one-literal edit of `__main` missed 45–177 functions instead of 1. The misses are genuine program facts in the LIR: the drop-fn
lists of `__nrt_obj_release_slow` / `__nrt_dtor_sweep`, class defaults and constructors whose shape follows the
program's classes, `__main`.

**Object parts** (2026-11-25, [object-chunks.md](object-chunks.md)): a big program is now written as one object per
lowering chunk plus a program object, and a chunk whose functions' keys all match reuses its cached object (`c-<key>.o`
beside its bundle `c-<key>`, format `ncb2`, in this directory); the per-function entries stay the unit below it. The
paragraph that follows is the reasoning of the one-object design it replaced.

**No object parts, no weak symbols** (until 2026-11-25). The alternative — compile parts to separate `.o` files and let the linker
coalesce duplicate bodies (`weak_definition` / `STB_WEAK`) — was not built: reuse at the machine-code level needs no
second object, no cross-part relocations, no per-part DWARF / unwind / crash table, and keeps one `cc` input per
program (the link is already 50–120 ms). The writers are unchanged; one object per program means no duplicate
definitions to coalesce. If object parts ever pay (a much bigger program, a parallel link), they start here.

## 3. The rounds hint (front end)

With the cache on, the extra stdlib roots the rounds found are stored under
`<cache>/native-stdlib/<sha1>.txt`, keyed by the exact input: the index key (compiler, every stdlib / prelude-native
file's path, size, mtime), every `prelude/*.php` file's path / size / mtime, the `.sig` extern names,
`MANTICORE_MEMORY`, and each source's path and sha1. The next compile of the same input starts from them: one round.
The rounds still run until nothing is missing, so a stale hint cannot drop a function; the stdlib unit is sorted by
unit, not by root order, so the hinted round is byte-identical to the last cold round. An edited program misses
(the hint is per exact input). **M12b made round 0 complete** (`stdlib.md` §1: the routing registry
`Compile\Native\Routes`, construct triggers, `prelude/*.php` indexed for dependencies), so the hint is now only a
fallback for what the registry still misses; `NBE_ROUNDS=1` ignores it and fails a compile that needs a second round.

## 4. `-j N`

Superseded for big programs (over 200000 lowered ops) by the parallel inline loop ([parallel.md](parallel.md)): workers
forked before optimization run inlining, optimization and selection. Below that size, as before:
`-j N` (N ≥ 2; `0` = cores − 1, capped at 8, as the LLVM path) forks N workers after optimization; each range-scans
and selects its share of the functions without a hit (largest first to the least-loaded worker), writes their code
and their cache entries, and exits with `_exit`; the parent reads the code back in function order. Selection
depends on the function alone, so the bytes do not depend on the worker. A worker that fails leaves its functions
to the parent, which selects them in process and reports the error itself. Below 20000 LIR ops of selection work no
fork is made (a fork of a 100–400 MB compiler costs 10–30 ms).

Inlining + optimization became parallel with a per-caller budget (parallel.md §2): `into(f)` needs only `f`'s callees
optimized, and nothing order-dependent is left.

Measured (ms, best of 3, same machine and load as §1; cache off, then cold):

| case (machine insts) | `--no-cache` | `--no-cache -j 4` | cold | cold `-j 4` |
|---|---|---|---|---|
| `json_array` (10k) | 230 | 230 | 240 | 260 |
| `obj_enums` (37k) | 1040 | 1010 | 1080 | 1060 |
| `preg_callback` (63k) | 1440 | 1380 | 1450 | 1460 |
| `clo_stdlib` (96k) | 1470 | 1360 | 1540 | 1450 |

Selection is ~40 % of the backend and the backend ~30 % of a compile, so `-j` buys ≤ 8 % on today's programs; it
is there for the large ones (M15: the compiler itself), where the backend grows linearly and the front end is cached.

## 5. Location, invalidation, escape

- Directory: `dirname(obj_cache_dir())/native-parts/<id>/`, beside the stdlib index (`native-stdlib/`) and the LLVM
  object cache (`obj/`); `MANTICORE_OBJ_CACHE_DIR` / `MANTICORE_HOME` move all of them. `<id>` = sha1 of the format
  tag, `COMPILER_VERSION` and the backend id (§10); in a compiler that has none (LLVM built it), of the binary's size +
  mtime (`self_exe_id`, the identity the front end's side caches keep using: stdlib index, prelude demand, analyzer).
- **Never trusted across different code generators**: a compiler whose machine code from `Program::link` on differs
  opens a new `<id>` directory; directories of other identities that nothing wrote for a day are removed (detached
  `rm -rf`) when a new one is made. One directory now lives through many rebuilds, so it is bounded: past
  `NBE_CACHE_MAX_MB` (default 2048) the least recently used entries go (a hit touches its files), checked at most once
  an hour. `manticore cache clear` removes all of it. Under Zend (no
  binary identity) and for tools that call `Program` directly (`native_dev.php`, the unit tests) the cache is off.
- Entries are written through a temp name + rename; a short or foreign-format file is a miss. Concurrent compiles
  may write the same key: same bytes.
- `--no-cache` or `NBE_CACHE=0`: neither read nor write (front-end hint included).

## 6. Determinism

Every native case (203) compiled six ways — `--no-cache`, cold, warm, `-j 4` cold, `-j 4` warm, and `-j 4` into one
cache shared by all earlier cases (cross-program hits) — gives byte-identical objects: Mach-O arm64 (`--keep-ir`
objects; the linked Mach-O differs run to run anyway, ld's debug map stamps the object's mtime) and ELF x86_64,
203 / 203 each; `tools/native_cache_test.php --e2e` checks the same on four cases for Mach-O, ELF arm64 and ELF x86_64.
Against the compiler before this work, `__text` of every native case and every bench is identical (203 / 203,
7 / 7): the cache, the budget bookkeeping and the Licm change alter no decision, so bench parity holds by
construction. The compiler itself: two `bin/build` generations bit-identical.

## 7. Measurements

Best of 3, ms / MB, same machine and load as §1. `cold` = empty function cache (index caches warm), `warm` = the same
program again (one front-end round, every function a hit). Cache = the entries this one program wrote.

| case | `--no-cache` (before) | cold | warm | backend: before → warm | peak RSS: before → warm | cache |
|---|---|---|---|---|---|---|
| hello | 160 | 170 | 170 | 7 → 8 | 66 → 61 | 40 KB |
| `json_array` | 230 | 240 | 200 | 50 → 23 | 98 → 65 | 287 KB |
| `date_civil` (aot) | 220 | 240 | 200 | 38 → 15 | 91 → 67 | 190 KB |
| `buffer_bytebuffer` (aot) | 290 | 320 | 240 | 82 → 33 | 124 → 70 | 482 KB |
| `loop_carried_cell_local` (aot) | 400 | 430 | 330 | 137 → 57 | 173 → 78 | 727 KB |
| `obj_enums` | 1040 | 1080 | **450** | 179 → 52 | 216 → 86 | 802 KB |
| `preg_callback` | 1440 | 1450 | **770** | 275 → 86 | 314 → 115 | 1.3 MB |
| `clo_stdlib` | 1470 | 1540 | **780** | 456 → 129 | 420 → 122 | 1.9 MB |
| `frame_large` | 27 s | | | Licm 18.7 s → 0.86 s (fix, any mode) | | |

- Warm: 1.9–2.3× on the programs that ran 2–3 front-end rounds (the rounds hint) plus the backend's 70 %; peak RSS
  falls 2.5–3.5× (no LIR of the whole program is optimized and selected). A warm backend is now mostly decoding
  (`cache=` ≈ 60 ms of the 129 on `clo_stdlib`) and Lower.
- Cold costs 0–7 %: keys (≈ 25 ms on `clo_stdlib`: every function's LIR encoded and hashed) and the fork of the
  writer (the entries are encoded and written by a forked process while the object is written and linked).
- Across programs (20 native cases, one cache, in order): 66 % of functions hit an entry another program wrote;
  the 20 programs wrote 4.7 MB (6.3 MB on disk). The whole native suite (203 programs) fills 43 MB.

## 8. Ceilings and next steps

- The front end is now the cost of a warm compile (≈ 80 % of it). Done in M12b: round 0 is complete statically, so
  an edited program runs ONE round, cache or not (§9).
- A warm hit still decodes every function's LIR (needed when a later function inlines it, and by `live()`):
  ≈ 0.3 ms per function; lazy decoding of big non-inlinable bodies would cut it.
- Entries are verbose text (≈ 13 KB per function on average, ~1–4 MB per program); no compression (zlib in the
  compiler is pure PHP, slower than the work it would save).
- RangeScan is superlinear on huge functions (`frame_large`: ~7 s).
- `-j` covers selection only (≈ 40 % of a cold backend).
- `-j` workers' cache writes are not counted in the parent's `native cache:` line.
- `NBE_INLINE_TRACE=1` turns the function cache off (a hit skips the inliner, so it would print nothing).

## 9. One front-end round (M12b)

Status 2026-11-19 (`spike/native-m12b`): every `tests/native` case (217) compiles in ONE front-end round, cold, with
`NBE_ROUNDS=1` (before: 204 cases 2 rounds, 10 cases 3, 3 cases 1). How: `stdlib.md` §1 step 2 / 4 (`Compile\Native\Routes`
registry + construct triggers + `prelude/*.php` indexed for dependencies; `Generator` demanded only when a generator
function is REACHED, not when the module merely contains one). `MANTICORE_PHASE_TRACE=1` prints
`native stdlib rounds: N` (`(hinted)` when the rounds hint supplied roots).

An over-approximating demand costs front-end time (a unit the walk then prunes), so the triggers are narrow: string
literals count only in `fnLits` positions (call argument, stored / returned value, ternary arm) and only once a dynamic
call is demanded; a first version took every literal and pulled `date` / http / dns units into `clo_stdlib` (unit
7600 lines vs 1340 now, compile 1620 ms vs 1190).

Wall ms / peak RSS MB, macOS arm64, shared machine (load 8-20, ±10 %), compile only (`--quiet`). cold = `NBE_CACHE=0`;
warm = second compile with the part cache and rounds hint populated (the old compiler's hint made its warm compile one round).

| case | before cold | after cold | before warm | after warm | rounds before → after (cold) | RSS cold before → after |
|---|---|---|---|---|---|---|
| hello | 430 | 200 | 210 | 190 | 2 → 1 | 71 → 68 |
| `json_array` | 440 | 260 | 220 | 220 | 2 → 1 | 100 → 99 |
| `loop_carried_cell_local` | 580 | 510 | 330 | 390 | 2 → 1 | 181 → 175 |
| `obj_enums` | 1870 | 650 | 500 | 510 | 3 → 1 | 219 → 201 |
| `preg_callback` | 1710 | 1130 | 890 | 900 | 2 → 1 | 314 → 295 |
| `clo_stdlib` | 1520 | 1190 | 860 | 840 | 2 → 1 | 420 → 404 |

Cold gains 10-65 %; warm is unchanged (the hint already made it one round), and an edited program no longer needs a
cold first round. The static demand is slightly looser than a hint (it cannot know what is not reached), which is
why `loop_carried_cell_local` warm is ~60 ms slower; the index grew 1.68 → 1.91 MB (prelude dependency units),
thaw cost sits inside the `native stdlib index` step (not measured apart).
Left open: a program whose front-end rewrite introduces a helper nothing names falls back to the extra round
(`NBE_ROUNDS=1` names it); the hint still covers that for repeat compiles.

## 10. The backend id: a cache that survives a rebuild (#1140)

Status 2026-12-29, `perf/native-cache-key`. Until then `<id>` was the binary's size + mtime, so every `bin/build` started
cold. `Native\BackendId`:

- **What it is**: a sha1 over the *machine code* of every function reachable from `Program::link` and
  `Program::emitObjects` (inliner, optimizer, range scan, selection, encoders, object writers, `PartCache`, the runtime
  helpers' generators, and the stdlib and runtime helpers all of these call), and over the data they reference (tables,
  static property defaults, descriptors, with the functions those name). `__main` counts by its own code and data (static
  initialisers). Debug marks do not count. A symbol that is no part of the program (libc) counts by name. The by-name call
  and reflection tables are not followed: they name every function of the compiler, and nothing after lowering calls by a
  run-time name.
- **What it leaves out**: parser, analyzer, MIR passes, `Lower*`. They reach a cached entry only through its key (LIR,
  callee state, chunk membership).
- **How it gets there**: `BackendId::$code` holds a placeholder literal; when the program being linked is the compiler,
  `Program::link` overwrites it with the digest of the code it just linked (from `CodePiece`s, or from the chunk bundle on
  a hit, so cold, warm and `--no-cache` builds stamp the same value). No generated source file, no new builtin: the pinned
  release compiles it as a plain string, and the compiler it makes, like one LLVM built, falls back to size + mtime.
- **A miscompiled compiler**: a hash of the backend's *sources* would not tell a compiler whose backend was compiled wrong
  (by the generation before it) from a good one built from the same sources, and the good one would link the bad one's
  code. The digest is over the code that runs, so the two have different ids and never share a directory. The same holds
  for a front-end fix that changes the backend's own machine code: it opens a new directory. What a wrong *front end*
  lowers wrongly is a different LIR, hence a different key.
- **What still starts cold**: an edit that changes backend code, and an edit elsewhere that changes the code the backend
  shares: a class added (ids shift), a reference-counted property added (the class's drop function), a stdlib function
  the backend calls.

**Measured**, self-compile (`compile --backend=native --no-analyze src`), macOS arm64, 10 cores, shared machine (load 20–60; CPU
time is the steadier number). `--no-cache` and warm binaries are byte-identical (same sha1).

| | wall | user CPU |
|---|---|---|
| `-j 8`, `--no-cache` / cold | 110–116 s | 203–206 s |
| `-j 8`, warm | 97–107 s | 111–121 s |
| `-j 3` (a 4-core CI runner's default), cold | 130 s | 191 s |
| `-j 3`, warm | 97 s | 109 s |

The front end is ~60 s of it and lowering with its reachability walk ~25–30 s, both serial for the most part and run every time;
the cacheable inline-to-selection loop is 16 s wall at `-j 8` and 31 s at `-j 3`.

`bin/build --native` chains (each generation built by the one before):

| edit | cache | chunks hit | functions missed |
|---|---|---|---|
| a statement in `DeadStore::run` | same id | 1140 / 1162 | 12 |
| a method and an array property on `ConstFold` | same id for this build, a new one after it | 959 / 1162 | 14555 (the class's drop function is inlined widely) |
| a statement in `LocalOpt` (backend), built by a compiler rebuilt after a `Lower` edit | same id | 1144 / 1162 | 27 |
| the edits reverted, built by the compiler with the edited `LocalOpt` | new id | 0 / 1162 | all; the binary equals the one before the edits |

The id is per checkout path and per way of naming the sources: a closure's name hashes its file's path, so `bin/build`
(`build manticore.json`) and `bin/build --native` (`compile src`) of one tree have different ids, each stable from generation
to generation; switching between them starts cold once. An LLVM-built generation 1 (the pinned release's) and the native-built
one after it stamp the same id.
