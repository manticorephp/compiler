# Native backend: the parallel inline loop (`-j N`)

Status: as built, 2026-11-23, branch `spike/native-speed`; parallel lowering 2026-11-25 (§8). Code: `Program::linkParallel` / `step` / `runJob` /
`absorb` / `workerLoop`, `Inline::deps`, `Wire`, `ReadyHeap`, `CodePiece::wire` / `Text::fromWire`. Measurements:
[stdlib.md](stdlib.md) §30.

## 1. What runs in parallel

The backend after the front end is: lowering (MIR → LIR, every function, parked in the binary LIR codec, compact-ir.md §5), the link start
(EhVerify leaves / tolerate / strip / check over the skeletons, the inliner's call graph), then **the inline loop**:
per function, in call-graph order, unpark → compile cache → inline → optimize → (a function no caller can inline)
range scan + selection + encoding. Then liveness, selection of the copyable functions that stayed, layout, object
writer, link. The inline loop is ~70 % of the backend on the self-compile; it is what `-j N` spreads over N forked
processes. Lowering is forked too, chunk by chunk, since 2026-11-25 (§8); the link start stays in one process (its
answers — EhVerify leaves, the call graph — are whole-program).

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

## 8. Parallel lowering (as built 2026-11-25, `spike/native-lower-par2`)

Code: `Program::lowerParallel` / `lowerWorker` / `lowerChunks`, `LowerMerge` (`parFork` / `parDelta` / `parMerge`),
`Skel::wire` / `unwire`, `PartCache::parkedHead`, `Lower::settle`. Measurements: [stdlib.md](stdlib.md) §35.

**What made it possible** (2026-11-24 audit, fixed before the fork): no lowered body depends on which body was lowered
before it. Tables are named by content (`nrt_isa_` / `nrt_shape_` by the sha1 of their rows, generator descriptors by
the resume symbol); the program-wide sets the loop fills (data, used classes / enums / closures, raise / clone demand,
late helpers, trampolines, generator descriptors and resumes, the runtime's data / bss / raised classes) are ordered by
key once lowering ends (`Lower::settle`), so their order no longer records first use; the cell return types of untyped
`__mc_*` functions are set for every body before the loop (`Lower::cellReturns`); `safeSteps` / `nonNullRecv` are per
function; a static default's literal no longer emits a dead `adr` into whichever body named it first. With that, the
merge needs no order: a set union.

**Chunks** (`lowerChunks`): the reachable functions but `__main` grouped by source file; a file-less body (prelude,
generated, stdlib) by its class, else its namespace; a group past 256 functions split into `ceil(n / 256)` parts by
`crc32(name) % k`. Membership follows from the program's content alone — not from sizes, `-j` or the schedule.
Chunks are handed out largest first, one at a time, to whichever worker is idle.

**Flow**: `__main` is lowered in process first (its static initialisation decides what later bodies read), then
`-j N` workers are forked (`PAR_MIN` against reachable functions × 500, `NBE_PAR_MIN=0` forces it,
`NBE_LOWER_PAR=0` keeps lowering in process). Per chunk a worker lowers, CellVerifies (when on) and parks every body
and answers: the skeletons (`Skel::wire`: the shared-op sharing keys it created since its last answer, then each
skeleton as zigzag varints; the parent maps the worker's shared-op indices onto its own, `unwire`), park / lowering
µs, per body its position, name, symbol and parked form (the parent restores the header fields only,
`PartCache::parkedHead`; the body stays parked), then the generator resume bodies the chunk made. On quit a worker
answers its additions to the program-wide sets against a copy taken at the fork (`parDelta`); the parent unions them
(`parMerge`). An entry two workers made with different contents is an order dependence the lowering must not have: it
throws (that is how the mixed int|string-keyed literal map was found — its keys read back wrong in the natively
compiled compiler). A worker that dies or answers `X` (a refusal, any error) makes the parent lower everything in
process, so the error is reported as `-j 1` reports it.

**Determinism**: the program after `settle` is the serial one for any `-j`. Checked: ELF objects of every native case
(arm64 + x86_64), `-j 1` against `NBE_PAR_MIN=0 -j 4`, and against the compiler before the fork (`288990371`),
byte-identical; the self-compile's sections with parallel lowering twice and with `NBE_LOWER_PAR=0` once,
byte-identical (only `LC_UUID` and the code signature differ).

**Still serial** (self-compile, stdlib.md §35): the pre-loop work (`eraseCallables`, reachability, the `Lower`
constructor, ~6 s), the post-loop functions (static inits, raise / late / class functions, runtime roots), the MIR
release, and the link start (EhVerify leaves fixpoint, tolerate + strip, the inliner's call graph, ~9 s). Pipelining
lowered chunks into the inline-loop workers was not built: the inline loop needs whole-program answers before its
first function (the EhVerify leaves fixpoint, every function's callers for "no caller can inline it", `Inline::deps`),
so overlapping it with lowering means making those incremental — work that roadmap row 4b (object per chunk) removes
instead of speeding up.

**How chunks map onto row 4b** (each worker runs its chunk end to end and writes its own `.o`): the chunk is already
the unit — stable, content-derived, scheduled dynamically, with no lowered body depending on another chunk's. What
4b adds: the program-wide outputs `parMerge` unions today (data, late helpers, trampolines, class / raise functions,
runtime helpers) go to one program object built after the merge; cross-chunk inlining reads exported compact bodies
of small callees (part of the chunk's cache key) instead of the whole program's skeletons; the link-start answers
(leaves, callers) become per-chunk summaries exchanged before the inline step. A chunk's cache key = its functions'
MIR keys + the imported bodies' keys, so an unchanged chunk reuses its `.o` without lowering (#814 part 2).

## 9. Objects per chunk (as built 2026-11-25, `spike/native-objchunk`)

Design: [object-chunks.md](object-chunks.md). The chunks of §8 are now also the unit of the output: each lowering chunk
becomes an object of its own, the rest (data, generated functions, runtime helpers, `main`) the program object. What
changed in the loop of §3–§4:

- **Every function is selected** in the worker that optimizes it — a copyable one too, from a copy of its optimized LIR
  (callers still copy the unselected body). The answer of an `I` function carries its machine code; the parent runs no
  liveness walk, no selection after the loop and decodes no copyable body back (only its header, for the debug scopes).
- **Chunk-cache hits** (object-chunks.md §2.3) are final before the loop: never scheduled, their bodies, sizes and keys
  sent to the workers with the jobs like any final dep.
- **Objects are written by forked writers** once the debug names are known (`Program::emitObjects`), largest first; the
  parent places only the program object's functions, and indexes every function (size, marks) for the crash table.

The scheduling, the whole-program answers of the link start and the determinism argument of §5 are unchanged; the
chunk objects of every native case are byte-identical `-j 1` against `NBE_PAR_MIN=0 -j 4` (stdlib.md §36).