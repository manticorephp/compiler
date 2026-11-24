# Native backend: the parallel inline loop (`-j N`)

Status: as built, 2026-11-23, branch `spike/native-speed`. Code: `Program::linkParallel` / `step` / `runJob` /
`absorb` / `workerLoop`, `Inline::deps`, `Wire`, `ReadyHeap`, `CodePiece::wire` / `Text::fromWire`. Measurements:
[stdlib.md](stdlib.md) §30.

## 1. What runs in parallel

The backend after the front end is: lowering (MIR → LIR, every function, parked in the binary LIR codec, compact-ir.md §5), the link start
(EhVerify leaves / tolerate / strip / check over the skeletons, the inliner's call graph), then **the inline loop**:
per function, in call-graph order, unpark → compile cache → inline → optimize → (a function no caller can inline)
range scan + selection + encoding. Then liveness, selection of the copyable functions that stayed, layout, object
writer, link. The inline loop is ~70 % of the backend on the self-compile; it is what `-j N` spreads over N forked
processes. Lowering and the link start stay in one process (their state is program-wide: literal numbering, data
symbols, late functions, class tables).

Manticore has no shared-memory threads for PHP code (`docs/async.md`), so the workers are `fork`ed processes: the
parked bodies, the call graph and every table are shared copy-on-write, and only small things cross a pipe.

## 2. Making each function's result independent of the schedule

Before, the inliner kept one program-wide budget (40 % of the program's size), spent in call-graph order: a
function's decisions depended on everything optimized before it, so the loop could not be split without changing
the output. Two changes make a function's result a function of its own LIR and its callees' final bodies only:

- **The budget is per caller**: a caller grows by at most `growPct` % of its own size plus `growAdd` ops (40 / 100;
  `NBE_INLINE`'s 4th / 5th fields), on top of the existing caps (`callerMax` 3000, 2× or +300). Measured on every
  third native case (165 ELF objects): 74.04 MB against 74.13 MB with the program budget; without any budget 79.06
  MB (+6.6 %: the program budget did bind on small programs). The compile cache's entries lose their budget fields
  (format `npc6`) and the budget replay (`Inline::charge`) is gone.
- **SCC members**: a member of a recursive SCC never copies another (`isRecursive`), so `Inline::deps` leaves them
  out, and the cache's callee state reads `~` for a same-SCC or outlined callee whether it is done or not.

`Inline::deps(f)` = the program functions `f` calls, outside its SCC, not outlined: what must be final before `f`.

## 3. The scheduler (parent)

- Workers are forked once, after the link start (`Skel::release`), each with a job pipe and an answer pipe
  (`Wire`: raw `pipe` / `read` / `write` / `poll`, 20-digit length prefix, fields `len:bytes`).
- A function is ready when its deps are final. Ready functions sit in a max-heap by *height*: the lowered size of
  the longest chain of callers above them (so the chain that ends at `lower_module` starts first).
- An idle worker gets a batch (up to 4000 lowered ops or 64 functions) and, for every dep of the batch it does not
  hold yet, that dep's final size, cache key, and — if a caller could copy it (`Inline::inlinable`) — its optimized
  LIR text. One job in flight per worker: a worker writes its answer only while the parent reads, so no deadlock.
- The parent keeps the copyable bodies as text, the hits' machine code, and the early-selected functions'
  `CodePiece`s (bytes, relocations, marks); after the loop it decodes the texts back into LIR for the liveness walk
  and the final selection of copyable functions that stayed.
- A worker that dies (pipe EOF) or throws (`X` answer) is dropped; the parent runs its batch itself, so a real
  compile error is reported exactly as by `-j 1`. With no worker left, the parent runs the rest.

## 4. The worker

Runs `Program::step` (the same code as `-j 1`) over each function of a batch after taking its deps in
(`decodeLir` into its own copy of the function, `Inline::done`). Answer per function: symbol, kind (`H` cache hit,
`E` selected, `I` copyable), final size, cache key, LIR text (the hit's, the copyable body, or for `E` a stub:
debug scopes + references for `live`), machine code (`CodePiece::wire`: the hit's cached piece or the one just selected), and the
NBE_PROFILE times; then the job's phase times. On quit it writes its cache entries and answers its hit counts.

## 5. Determinism

The output does not depend on N or on the schedule: each function's result is a function of its LIR and its deps'
final bodies, the parent places code in the same layout order, and data symbols are built from `Program` data as
before. Checked: ELF objects of every native case, `-j 1` against `-j 4` with `NBE_PAR_MIN=0` (forces the parallel
loop on tiny programs), byte-identical.

## 6. Knobs

- `-j N` (`0` = cores − 1, capped at 8). `NBE_PAR_MIN` (default 200000 lowered ops): below it the loop stays in
  process (a fork of the compiler costs 10–30 ms per worker).
- NBE_EH_ASSERT and NBE_INLINE_TRACE run the loop in process (they write into process state / stderr order);
  `--emit-asm` too (it keeps `Inst`s, no `Text`).

## 7. Giant functions: hulls, rematerialized constants, the check per function

With the loop parallel, its wall time was ONE function's range scan (the critical path, `NBE_PROFILE` + a list-scheduling
estimate): `Sig::classMetaFromJson` (459 k ops, 135 k blocks, 195 k vregs) spent 75–114 s in `Ranges::compute`. Its
exact live sets are a per-vreg walk back from the uses, and ~40 k vregs live across most of the body (3.6 k multi-def
locals set to the null cell or 0 in 36 k places, 4 k `mov` locals), so the walk crossed ~135 k blocks 40 k times.

- **Hulls** (`Ranges::compute($f, $coarseAbove)`, `hulls`, `hull`): a body past `RangeScan::COARSE_VREGS` (20000 vregs with
  a range) was already allocated over whole intervals; it now gets only each vreg's start and end, from the same exact
  live-out blocks. A vreg whose walk passes 4096 blocks joins a batch: 62 vregs walk together as the bits of one int
  per block, and each one's lowest / highest live-out block is settled in one pass up and one down. `crosses` reads the
  hull (a call inside it). `NBE_RA_BENCH` on the dumped body: exact 50 s → hulls 3 s, every start / end identical.
- **Rematerialized constants** (`RangeScan::rematConsts`, the same bodies): a single-def integer constant is re-emitted
  before each op that reads it and its def dropped (exact ranges 103 → 50 s on that body before the hulls).
- **EhVerify's check** runs per function in `step` once the body is whole (in the workers), not over every skeleton at
  the link start.

Only bodies over 20000 vregs can change code (whole-interval `crosses`, rematerialized constants).

## 8. Remains: parallel lowering (audit 2026-11-24, `spike/native-lower-par`)

Lowering (~55 s serial on the self-compile, parking ~14 s of it) still runs in one process. Plan: fork the workers before
the lowering loop, each lowers a contiguous chunk of the function list from the fork-time `Lower` state and parks it,
the parent merges in chunk order. A chunk-order merge of insert-if-absent maps reproduces the serial first-use order
exactly, so the output can stay byte-identical for any N, provided no function's LIR reads what an earlier function
wrote. The audit of `Lower` + traits (every property, static or not) found what breaks that:

- **Already order-independent**: everything the reachability walk writes (thunks, closure statics, `$dead`,
  `$exitUsed`, `$ccTargets`, …) is done before the loop, so `count(self::$thunks)` in `dynRefPos` is constant while
  lowering (module-cache.md §4 assumed otherwise); literals are content-named; temp-local counters (`biTmp`, `kfN`,
  `nCellRecv`, …) only name locals, never symbols.
- **Counters in symbol names** (must become content- or function-named first): `nTables` → `nrt_isa_<n>` /
  `nrt_shape_<n>` (LowerExceptions `classTest`, LowerObjects `instanceOf` / `methodExists` / `shapeTable`; one table
  per site, no dedup), `count($genDescs)` → `nrt_cd_gen_<n>` / `nrt_drop_gen_<n>` (LowerGenerators `genCreate`).
- **First-use ordered sets read after the loop** (merge in chunk order): `usedClasses`, `usedEnums`, `usedClosures`,
  `raiseUsed`, `cloneClasses`, `ccTramps`, `handlers`, `ffiLibs`, `cellStrInits` (prepended to `__main`),
  `genResumes`, `data` / `ptrData` / `rwData` / `relocs`, `Program::$tref` (new keys change later `isset`s);
  OR-merge: `late`, `tablesUsed`, `cloViews`, `cloRebinds`, `$rt->needs*`, `fibers`, `exitUsed`.
- **Runtime side effects during lowering**: `helperMayThrow` → `Runtime::mayThrow` generates helpers lazily
  (`Runtime::$made`), and a helper's `gen()` writes `$rt->bss` / `data` / `raisedClasses` / `needs*`. A worker's writes
  are lost and their first-write order is lowering order; the throw answers must be computed up front or merged.
- **MIR mutated while lowering**: `lowerFunction` sets an untyped value-returning `__mc_*` function's return type to
  cell, which callers lowered after it read (pre-apply before the fork); `releaseMir` (compensated by `$returned`).
- **`spl_object_id` sets never reset** (`safeSteps`, `nonNullRecv`): stale ids after `releaseMir` can match new nodes;
  make them per function.
- **Transport**: parked body (`PartCache::encodeLir`) plus the skeleton, whose shared-op indices (`Skel::$ops`) are
  per process: send the sharing keys and remap in the parent.

Check for each step: lower in chunks with `NBE_PAR_MIN=0` and compare every native case's ELF objects and the
self-compile's sections with `-j 1`. Then pipelining (lowered functions straight into the inline-loop workers) and
caching lowered modules (module-cache.md §4) follow from the same order-independence.
