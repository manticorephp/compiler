# Native backend: inliner

Status: **I0–I6 implemented** (2026-11-17, see "As built" at the end); I7 deferred. For `src/Compile/Native` (see `backend.md`).
Keeps the no-LLVM rule: the inliner is a LIR → LIR pass of this backend; it inlines user
functions, prelude / stdlib bodies the backend compiled, and the `Native\Runtime` helpers alike.

## 0. Why

Measured gaps vs LLVM `-O2` (references.md, objects / cells "as built"), arm64, rough:

| bench | native | -O2 | what native pays |
|---|---|---|---|
| `swap(&$x, &$y)` × 3e7 | 0.097 s | 0.018 s | `bl`, `str` × 2 before, `ldr` × 2 after, per call |
| `acc(&$s, $i)` + `facc(&$f, 1.0)` × 3e7 | 0.161 s | 0.038 s | same, plus the frame of the loop function |
| `global $counter; $counter++` + `static $n` × 3e7 | 0.137 s | 0.039 s | a call per increment, loads / stores through the static box |
| `$r = &cell(); $r += $k` × 1e7 | 0.182 s | 0.015 s | `malloc` + `free` of `$r`'s entry box, `ref_retain` / `ref_rel` calls |
| vector class 5e6 × (`new`, `add`, `scale`, `dot`) | 0.22 s | 0.10 s | method calls, `obj_retain` / `obj_release` calls, `calloc` |
| int\|float cell accumulator 30M | 0.35 s | 0.26 s | `step` call, `__nrt_box_f` call, `__nrt_arith_n` call |

Each row is a loop around a call that LLVM inlines and then optimizes. Native code has no
inliner, so the calls stay. Gcse and Licm then see no work to do, because Licm handles only
call-free loops and nothing moves across a `call`.

## 1. Level: LIR, not MIR

| | MIR (tree, pre-emit) | **LIR (CFG, post-Lower)** |
|---|---|---|
| shared with EmitLlvm | yes. A shared pass changes LLVM IR, which the byte-identity rule forbids. A native-only clone pass forks the pipeline after `lower_module` | no. Native-only by construction |
| ownership | the plan (`ownLive`, `ownDrops`, `ownMove`, `Return_` retains, `catchOwn`, `StoreLocal::$boxBack`) is per function. Inlining after OwnershipFlow means re-deriving it. Inlining before it changes the shared plan | already executed. Args are borrowed by the callee and the caller releases fresh ones (`releaseArgs`). The callee's `ret` already carries its `returnRetain`. A copy of the body keeps every count as it was |
| control flow | `Return_` inside nested statements, `try` / `finally`, `break N`: needs a goto encoding MIR does not have | explicit blocks. `ret` becomes `br` |
| exceptions | `NothrowSummary`, pads not built yet | `chkexc` / `setexc` / `takeexc` with explicit pads. x28 state at the call boundary is the same with the body inline (§2.4) |
| refs | `RefPlan` V / S / A is per function. An inlined callee's by-ref param would need re-classification | a by-ref param is an address vreg. The caller's `fslot` / box / element address flows in directly |
| runtime helpers | invisible: `__nrt_*` exist only as LIR | first-class LIR functions. The rc fast paths, `ref_rel`, `box_f` and the cell tag tests inline like user code. **This is where most of the measured gap is** |
| size / cost model | node counts, before lowering | op counts close to the final instruction count |
| type info | yes | no. Not needed: specialization already happened (Monomorphize, CHA in `LowerObjects`) |

**Decision: LIR.** MIR inlining cannot reach the helpers, and it cannot run without either
changing LLVM IR or redoing the ownership plan. LIR inlining keeps semantics by construction:
the callee's code is the contract (its ABI, borrowed args, return count, x28 protocol), and the
copy runs the same ops in the same order. The front end needs no change.

## 2. Mechanics: `Native\Inline`

One new file, `src/Compile/Native/Inline.php`. It is a whole-program pass, because it needs the
call graph.

### 2.1 Placement in `Program::link`

Today: helpers appended → `EhVerify::leaves` / `strip` / `check` (/ `assertNothrow`) → for each
function `Optimize::run` + `RangeScan` + `Isel`. New:

```
helpers appended → EhVerify leaves/strip/check (/assertNothrow)       (unchanged, whole program)
→ Inline::order($lirs)          call graph over call syms + calli target lists; Tarjan SCCs, callees first
→ for f in that order:
      Inline::into(f, $done)     inline sites whose callee is already final (optimized)
      Optimize::run(f)           the unchanged pipeline; f is now final
      (EhVerify::check([f]) when f changed: cheap, keeps the soundness net on the result)
→ Inline::dead($lirs, $relocs)   drop functions with no remaining reference (§2.6)
→ RangeScan + Isel per remaining function
```

Bottom-up order means every function is optimized **once**, as today. A callee is copied in its
optimized (smaller, already Gcse'd / Licm'd) form, so the size estimate is close to the final
size. Inlined code is re-optimized only as part of its caller. Extra backend time is therefore
proportional to code growth, which §4 caps. Phase ordering stays a single sweep: no
inline → optimize → inline iteration.

`EhVerify::strip` stays before inlining. `leaves(f)` is a property of `f`'s behaviour, and
inlining does not change behaviour, so stripped checks stay valid. `NBE_EH_ASSERT` instruments
callees before they are copied, so the copies carry their asserts.

### 2.2 The transform (one call site)

Site: `d = call S(a0..an)` in block B (or a `calli` with exactly one target, §3.4), optionally
followed by `chkexc L, C` as B's terminator.

1. **Split** B after the call. The ops after it (or the `chkexc`) move to a new block J.
2. **Clone** the callee: vreg `v` → `caller.nextVreg + v`, block id `b` → `caller.nextBlock + b`.
   `fpr` and `cellVregs` are merged with the same offset, `fslot i` → `fslot (caller.frameSlots + i)`,
   and `caller.frameSlots += callee.frameSlots`.
3. **Params.** The k-th X `param` op maps to the k-th non-float call arg, the k-th float `param`
   to the k-th float arg (the AAPCS order Lower and `LirBuilder` both use). If the callee never
   redefines the param vreg, every use is **renamed to the arg vreg** (no `mov`). That matters for
   by-ref params: the `ld` / `st` base becomes the caller's `fslot` vreg directly, which §3.2
   needs. Otherwise a `mov p, a` goes at the head. The `param` ops themselves are dropped.
4. **Returns.** Every `ret r` → `mov d, r` (dropped when `d = -1`) + `br T`. The target `T` is
   picked per ret block from the EhVerify forward analysis, exposed as
   `EhVerify::pendingAtRets(f, $leaves)`, with "clear" as the entry fact because code runs only
   while x28 = 0:
   - x28 may be pending → `T = J` (J still starts with the site's `chkexc`, so the test is exactly the old one);
   - x28 provably clear → `T = C` (the continuation; skips the test);
   - the site had no `chkexc` (callee judged nothrow) → `T = J`.
   When every ret is classified, J has no predecessor and CfgClean prunes it. A callee pad
   `x = takeexc; drops; setexc x; ret` becomes `…; setexc x; br J`, and J's `chkexc` sends it to
   the caller's landing `L` unchanged.
5. **Layout.** The callee's hot blocks go right after B, in callee order, and J follows them. Hot
   means reachable from the callee entry without crossing a `chkexc` landing edge. Its cold blocks
   (pads, raise blocks) go to the end of the caller. Two reasons: Licm finds loops by layout ranges
   and treats any `call` in the range as a barrier, and Lower already puts cold code last.
6. **Annotate.** `LirFunc::$inlined[blockId] = callee symbol` for the first cloned block. AsmText
   prints it as `; inlined <sym>` at that label (new `Inst` op `note`; the Encoder skips it).

Nothing else is rewritten. Ownership, arena enter / leave, drops and retains are ordinary ops in
the body and run as before.

### 2.3 What is never inlined

- `__main`, `main`, `__nrt_uncaught`;
- any member of a non-trivial SCC, and any self-recursive function, in either direction (no
  recursive unrolling; fib's gap is tail-call-to-loop, a separate ceiling in backend.md);
- a call site in a cold block (pads, raise paths, catch landings): code size for nothing;
- a callee whose clone would push the caller past its cap (§4).

A function whose address is taken (descriptor drop fn, shape table, `adr`, `calli` target list)
can still be inlined at its direct sites. Its out-of-line copy stays (§2.6).

### 2.4 Exceptions

Covered by step 4 above. The full argument:

- **x28 at the boundary.** At a call, x28 = 0 on entry, and on return x28 is whatever the callee
  left. Inline, the body starts with x28 = 0 and reaches `T` with the value the callee would have
  returned with. The site's `chkexc` (kept in J) reads the same register. Nothing new is needed
  for correctness. The "clear" / "pending" classification only removes a test.
- **Pads.** The callee's pads release the callee's own temps and drops, then `setexc` and leave.
  The caller's landing (its pad, or its handler) then does its own work. That is the same
  two-stage unwind as before, without the `ret` / `bl` between the stages.
- **S copy-back** (references.md "Deviations": copy-back on both edges of the site's `chkexc`):
  J's `chkexc` still leads to the cold copy-back block and to C's copy-back. After §3.2 promotes
  the slot, both become `mov`s.
- **EhVerify** reruns `check` on every changed function (linear). `leaves` is not recomputed: it
  is unchanged by construction, and the rerun of `check` is the net for a bug in the transform.
- **Destructors.** An inlined `obj_release` fast path (§3.3) calls the same slow helper, which
  runs the drop fn. Order and resurrection are unchanged. The pad's `takeexc` / `setexc` bracket
  is in the copied code.

### 2.5 Ownership and cells

No ownership logic in the inliner. Lower's callee convention (args borrowed, `releaseArgs` in
the caller after the call, return count from `returnRetain`) is visible as plain ops on both
sides of the seam. A redundant `retain v … release v` pair across the seam is a later, narrow
peephole (I7). It is legal only when no op between them reads the count: a COW check `rc == 1`
would otherwise mutate a shared array in place.

Cells: `cellVregs` is merged (2.2 step 2). A renamed param or a `mov d, r` keeps CellVerify's
producer rule. CellVerify is not rerun in release builds (it checks Lower's output); the inline
fuzz test (§6) reruns it.

### 2.6 Dead functions

After the sweep, a function is kept iff one of these references it: a `call` sym, a `calli`
target list, an `adr` sym, a data relocation (`$relocs` values: descriptors, drop fns, shape
tables) or `main`. Everything else is dropped before RangeScan / Isel. That is a compile-time
win, since Isel stops being paid for bodies that live only inline, and it shrinks the binary.

## 3. Interactions

### 3.1 Frame, registers, leaf

- **frameSlots** grow by each clone's slots. No slot reuse, same ceiling as RangeScan; §3.2
  removes most of them.
- **RangeScan pressure.** Values that crossed the call now cross no call, so they can take
  x9–x15 / x0–x7 instead of x19–x27 and need fewer callee saves. A big body inside a loop
  lengthens ranges, and RangeScan has no splitting, so the caller cap (§4) is the guard.
  `spills` and `opt_string_spill` are the regression cases.
- **Leaf.** A caller whose only calls were inlined becomes a leaf and loses its frame record. The
  rule is unchanged (no `call` op means no frame).

### 3.2 `SlotPromote`: frame slots back into registers (needed for the by-ref rows)

After inlining `swap`, the caller holds `st x,[s1]; st y,[s2]; t=ld [s1]; u=ld [s2]; st u,[s1];
st t,[s2]; x=ld [s1]; y=ld [s2]`. That is call-free but goes through memory. `SlotPromote`
(new file, part of `Optimize`, first pass, run only when the function holds `fslot`) works like
this. A slot `i` qualifies when every vreg defined by `fslot i` is single-def and is used only
as the base of `ld` / `st` at imm 0, all integer or all float (`ldf` / `stf`), and never as a
value: not stored, not passed to a call, not `mov`'d. A qualifying slot becomes a fresh vreg `s`:
`st v,[a]` → `mov s, v` and `ld d,[a]` → `mov d, s`, with the `fslot` ops left for Dce. This is
sound because a frame slot is private to the frame and, with no escaping use, nothing else can
address it. LocalOpt, Gcse, Sink and Retarget then delete the copies. `swap` ends up as two
register moves, which the allocator coalesces. A slot still passed to an un-inlined call is not
promoted, so today's code is unchanged.

### 3.3 Helpers: split fast path / slow path by construction

The rc helpers are small already (`str_retain` is about 7 ops), and the inliner takes them whole.
Larger helpers are **written** as a small inlinable fast function that calls a `…_slow` sibling,
rather than having the inliner do partial inlining (outlining regions it picks itself is far more
code than writing two builders). Candidates, all in their `*Runtime` generators:

| helper | fast path (inline) | slow (call) |
|---|---|---|
| `__nrt_obj_retain` | null test, rc += 1 | — (whole) |
| `__nrt_obj_release` | null test, rc − 1, store, `> 0` → done | `_slow`: drop fn, resurrection test, free |
| `__nrt_str_retain` / `_release` | null, immortal (rc < 0), ± 1 | `free` (libc) stays the cold call |
| `__nrt_ref_retain` / `__nrt_ref_rel_*` | static (rc < 0) skip, ± 1, `> 0` → done | `_slow`: payload release by kind, free |
| `__nrt_arr_retain` / `_release` | null / immortal, ± 1 | `_slow`: element walk, free |
| `__nrt_cell_retain` / `_drop` | tag < heap tags → done | `_slow`: per-tag dispatch |
| `__nrt_box_f` | canonical / denormal test, box | — (whole, if ≤ budget) |
| `__nrt_obj_new` | — (calloc dominates; the pool allocator is a separate follow-up) | — |

`Runtime::mayThrow` and `readonly` keep working unchanged: they are computed over the reached
helpers, which now include the `_slow` siblings. The x28 classification of 2.2 step 4 makes an
inlined nothrow fast path test-free.

### 3.4 `calli`

- A `calli` whose target list has one symbol, or whose fn vreg is defined by `adr` of a function
  symbol, becomes a `call sym` before inlining. This is objects.md's "cheap devirtualization",
  one rule.
- Compare-chain dispatch (≤ 4 classes) already has one direct `call` per arm, so each arm is an
  ordinary site and inlines on its own merits. Table dispatch (`__nrt_find` + `calli` with ≥ 2
  targets) is not inlined. A guarded inline (compare the cid with the hottest target) needs
  profile data we do not have.

### 3.5 Lazy entry boxes (references.md lead decision 4)

Lazy allocation is a Lower / `RefPlan` decision: allocate a frame box at the first store that
comes before any binding, not in the prologue. It is independent of the inliner, and inlining
neither enables nor replaces it. What inlining changes:
- without lazy boxes, inlining `f` into its loop just moves the entry `malloc` / `free` into the
  loop. The cost is unchanged, so this is not a regression and not a gain;
- with lazy boxes, `$r = &cell()` binds before any store, so it never allocates. Inlined, the
  rebinding is `ref_retain(static box)` (fast path: rc < 0 → skip) plus `ld` / `add` / `st`
  through the box, with no call left. That row needs **both**;
- full box elision (a box that never escapes after inlining becomes a slot, then SlotPromote) has
  to emit the payload release `ref_rel_*` would have done. It is deferred until a benchmark asks
  for it.

### 3.6 Debug and `--emit-asm`

`; inlined <sym>` notes (2.2 step 6). `NBE_OFF=inline` (and `slotpromote`) through the existing
`Optimize::$off` switch, for A/B checks. `NBE_INLINE_TRACE=1` prints one line per decision to
stderr: caller, callee, depth, cost, verdict. Its length is bounded by the number of sites.

## 4. Heuristics

The size unit is LIR ops excluding `param` and terminators, measured on the **optimized** callee
(bottom-up order makes that free). Saved per site: the `call`, its arg moves and the result move,
`saved = 2 + nargs`.

| rule | value | why |
|---|---|---|
| always inline | `size − saved ≤ 8` | no bigger than the call sequence plus the frame record it forces; getters, rc fast paths, `swap` |
| site in a loop (depth ≥ 1) | `size ≤ 16 · depth`, capped at 48 (`Inline::$loopPer` / `$loopMax`; tuned down from the 24 / 64 first written) | call overhead plus lost Licm / Gcse scale with trip count |
| single call site, not referenced otherwise | `size ≤ 120`, **only inside loops** (`Inline::$single`; see "Deviations") | the callee dies (§2.6), so growth is ≈ 0 |
| caller cap | after inlining, `size(caller) ≤ max(2 · original, original + 300)` and `≤ 3000` | RangeScan has no splitting; Gcse bails past 6M pairs × blocks |
| module cap | total ops `≤ 1.4 · original + 500` | backend time and binary size |
| recursion | none (§2.3) | |
| cold sites | none (§2.3) | |

**Loop depth** = the number of layout loops (Licm's back-edge ranges) containing the block. Only
back edges from hot blocks count: a pad → landing edge is a layout back edge too, and it would
inflate the depth of everything after a `try`.

**Order within a caller:** sites by (depth desc, size asc). Each site is inlined while the caps
allow. A cloned body's own call sites are not reconsidered: their callees are final and were
already given their own chance to inline into the callee (the bottom-up invariant).

The numbers are starting points. I1 tunes them on the §6 benchmarks and records the result here.
`NBE_INLINE=<always>,<loopMax>,<single>` overrides them for measurement only: the second field is the loop **cap** (`$loopMax`, 48); the per-depth rate (`$loopPer`, 16) has no knob.

## 5. Compile-time budget

The backend is ≤ 2 ms per program natively today. Costs: call graph + Tarjan O(ops); clone
O(growth); re-optimization O(growth) through the existing linear passes; SlotPromote O(ops) and
skipped without `fslot`; dead-function removal saves Isel / RangeScan. With the 1.4× module cap
the worst case is about +40% backend time, and the expected cost is +10–20%, partly paid back by
dropped functions. Gate: the per-phase timing in backend.md "Measured" on `opt_modmul_const`
(8.7k instructions) and mandel. Backend growth > 25% on either is a failure to fix before merge.

## 6. Testing

- **`tools/native_inline_test.php`** (new, Zend-hosted, modelled on `native_gcse_test.php`).
  Random multi-function LIR programs of 2–6 functions: int params and returns, by-ref params
  through `fslot` / `ld` / `st`, multi-def locals, loops, calls with and without `chkexc`,
  `setexc` / `takeexc` pads over a modelled x28, `ret` with and without value, and one recursive
  pair that must never be inlined. Each program is interpreted before and after `Inline` +
  `Optimize`, comparing result, final x28 and the trace of `call`s to opaque externs (a stand-in
  for side effects: retains, output). `EhVerify::check` and `CellVerify` run on the output. Also
  a fixed set of hand-built cases: pending / clear / maybe ret classification, cold-block
  placement, param renaming vs `mov`, `d` aliasing an arg (`l = call COPY(l)`).
- **SlotPromote** joins the same tool: promoted vs not (escaping slot, mixed `ld` / `ldf`, slot
  passed to a remaining call).
- **`tests/native` cases** (php's output; each runs with `run.sh`, `--asm`, `NBE_EH_ASSERT=1` and
  `NBE_OFF=inline`, and all four must give the same output):
  `inl_leaf_getters`, `inl_byref_scalar` (swap, int / float accumulators, the same local twice),
  `inl_global_static`, `inl_exc_paths` (an inlined callee throwing into a caller's try / catch /
  finally, propagation through two inlined levels, S copy-back after a throw),
  `inl_obj_rc` (alloc-heavy, destructor order, resurrection), `inl_cell` (BIGINT / float / string
  cells across the seam), `inl_arena` (an arena-allocating callee inlined into a resetting loop),
  `inl_recursion` (fib, mutual recursion: correct, not inlined), plus the leak twins `leak_inl_exc`
  and `leak_inl_obj` (200k iterations, flat `memory_get_peak_usage`). Every existing case must
  stay green; their instruction counts are reported per step.
- **Benchmarks** (best of 5; same machine and minute as -O2; load average noted):

| bench | now | -O2 | target | needs |
|---|---|---|---|---|
| swap × 3e7 | 0.097 | 0.018 | ≤ 0.025 | I1 + I3 |
| int + float by-ref accumulators | 0.161 | 0.038 | ≤ 0.05 | I1 + I3 |
| global + static counters | 0.137 | 0.039 | ≤ 0.08 (≤ 0.05 with I7 loop promotion) | I1 |
| `$r = &cell(); $r += $k` | 0.182 | 0.015 | ≤ 0.03 | I4 + I6 |
| vector class | 0.22 | 0.10 | ≤ 0.15 (rest = calloc / pool) | I1 + I4 |
| linked list | 0.19 | 0.09 | ≤ 0.14 | I4 |
| int\|float accumulator | 0.35 | 0.26 | ≤ 0.30 (parity needs the C6 float arm) | I1 + I4 |
| fib, loop, mandel, concat, dispatch | — | — | within noise of today | all |

Static: binary size ≤ +30% on every `tests/native` case; backend time per §5.

## 7. Slices

Each slice is independently testable and lands with its tests.

| step | does | buys | tests |
|---|---|---|---|
| **I0** | `Inline::order` (call graph, Tarjan), `Program::link` restructured into the bottom-up loop with inlining off, `NBE_OFF=inline`, `Inst` `note` | nothing at run time. Proves the reorder is neutral: `--emit-asm` byte-identical on all `tests/native` | asm diff over the suite |
| **I1** | the transform (§2.2), user and prelude callees, heuristics (§4), EhVerify `pendingAtRets` + rerun of `check`, cold placement, trace | call overhead on small functions; Gcse / Licm across former calls; leaf callers | `native_inline_test`, `inl_leaf_getters`, `inl_exc_paths`, `inl_recursion`, `inl_cell`, `inl_arena`, `leak_inl_exc` |
| **I2** | dead-function removal (§2.6) | binary size, backend time | suite; size table |
| **I3** | `SlotPromote` (§3.2) | the by-ref rows | fuzz extension, `inl_byref_scalar`, `ref_*` cases |
| **I4** | helper fast / slow split (§3.3) for obj / str / arr / ref / cell rc and `box_f`; helpers inlined | the object rows, the `&cell()` row (with I6), the cell accumulator | `inl_obj_rc`, `leak_inl_obj`, all `leak_*`, `obj_dtor` |
| **I5** | `calli` → `call` devirtualization; Licm also hoists `adr`, `fslot` and `ldh` of an invariant vreg out of call-free loops (now common after inlining) | dispatch on known receivers; global-box addresses out of loops | `obj_dispatch`, `inl_global_static` |
| **I6** | lazy entry boxes (references.md lead decision 4). Lower / `RefPlan`, not the inliner; listed because the `&cell()` target needs it | `malloc` + `free` per call gone | `ref_return`, `leak_refs`, `inl_byref_scalar` |
| **I7** (optional, measure first) | scalar promotion of module-box / A-name loads and stores in call-free loops; the retain / release pair peephole across a seam (§2.5) | global counters to -O2 parity; fewer rc ops | fuzz, `inl_global_static`, leak cases |

## Lead decisions (open choices; recommendation first)

1. **Level.** LIR (§1). The alternative, a native-only MIR clone pass, cannot reach the runtime
   helpers and has to redo the ownership plan. *Recommend LIR.*
2. **Partial inlining.** Helpers split by hand into fast + `_slow` builders (§3.3), versus
   automatic region outlining in the inliner. *Recommend the hand split*: a few builder edits
   instead of an outliner, and the fast paths are the code we want inline anyway.
3. **Order.** A single bottom-up sweep, each function optimized once and callees copied
   optimized (§2.1), versus inline-first-then-optimize. *Recommend bottom-up*: no extra
   Optimize run, better size estimates.
4. **SlotPromote in this epic** (I3). Without it, inlining removes the `bl` but keeps the
   `fslot` traffic, so the by-ref rows stay ~2× behind. *Recommend yes.*
5. **Dead-function removal** (I2). *Recommend yes*: small, and it pays for part of the backend
   time inlining adds.
6. **Thresholds** (§4). Fixed constants, tuned once in I1 and recorded here. The
   `NBE_INLINE` override is for measurement only; no user-facing knob and no `#[Inline]`
   attribute. *Recommend as stated.*
7. **Guarded inlining for table dispatch / raising the compare-chain limit above 4.** *Recommend
   no* until a benchmark shows table dispatch hot. Compare-chain arms already inline.
8. **Loop scalar promotion and the rc pair peephole** (I7). *Recommend deferring* until I1–I6
   are measured. The global counter row is the only target that needs it.
9. **Full box elision after inlining** (§3.5). *Recommend deferring*: lazy boxes (I6) cover the
   measured case.

## As built, I0–I6 (2026-11-17, branch `spike/native-inline`)

All nine lead decisions taken as recommended; I7 deferred.

| step | commit | what landed |
|---|---|---|
| I0 | `f7d6aed6` | `Native\Inline` (call graph, Tarjan SCCs); `Program::link` optimizes callees first; `Inst` `note` (`// inlined <sym>` in `--emit-asm`, skipped by the Encoder). `--emit-asm` byte-identical on all 89 cases |
| I1 | `5100a19c` | the transform of §2.2: renumbered clone, params renamed to args unless the callee redefines them, `ret` → `mov` + `br` to the continuation / landing / kept check by `EhVerify::retStates` (CLEAR / PENDING / MAYBE must-analysis), cold blocks last, `EhVerify::check` rerun on every changed function; `NBE_OFF=inline`, `NBE_INLINE=always,loopMax,single`, `NBE_INLINE_TRACE=1`; `tools/native_inline_test.php`; cases `inl_*`, `leak_inl_*` |
| I2 | `a52faf4f` | `Program::live`: functions reachable from `__main` / flush / uncaught and every data relocation; the rest skips RangeScan and Isel |
| I3 | `e11d428c` | `SlotPromote` (first pass of `Optimize`, `NBE_OFF=slotpromote`); `NBE_TIME=1` prints inline / opt / regalloc / isel microseconds |
| I4 | `76fc477a` | `__nrt_obj_release` → fast path + `__nrt_obj_release_slow`; `__nrt_ref_rel*` → fast path + `__nrt_ref_free*`; `Inline::outlined` keeps the slow halves calls. `str` / `a` retain / release were already small or already split (`__nrt_a_dtor`) and inline whole |
| I5 | `c1193867` | single-target `calli` → `call`; Licm hoists `adr` / `fslot` (no operands, no memory access). No `ldh` hoisting: a rotated `while` loop may run zero times, and an `ldh` hoisted above it would load from a null receiver |
| I6 | `fd0a9165` | lazy frame boxes in `LowerRefs`: address and `own` start at 0; `boxAt` allocates at run time on the first access before any binding; `unset` of a lazy name goes back to 0; case `ref_lazy_box` |
| tuning | (last commit) | runtime helpers take no inlining (callers inline them); loop tier `16 · depth ≤ 48`; single-site tier only in loops; ret states / hot blocks computed on a callee's first inlining; one pass per block for several sites and one layout rebuild per function (the per-site splice was quadratic: +5 ms on `opt_modmul_const`); `Retarget::forwardCopies` (`x = mov s` read once later in the block takes `s`); promoted slot vregs get no initial def (it started their range at the entry and defeated copy coalescing: the float accumulator kept two `fmov` on its chain) |

**Deviations from the design.**
- SlotPromote: Lower reuses one slot index for the by-ref args of successive calls, so one slot can be
  read as an integer at one site and as a float at another. The first version moved raw bits (`fbits` /
  `bitsf`) for such a slot, which put two cross-domain moves on the float accumulator's dependency chain
  (acc 0.15 → 0.24 s). Now each value class gets its own vreg. This is sound because Lower types every
  access of one call's slot by the param's value class: it refuses a by-ref arg of another class.
- No inlining into runtime helpers (compile time, see tuning). User code inlines the helpers it calls.
- The single-call-site tier applies only inside loops. At depth 0 it bought nothing measurable and re-optimized
  formatting helpers.
- `EhVerify::retStates` treats only calls to leaving functions as "maybe pending". libc and target-less
  `calli` count as nothrow, as they do in `EhVerify::leaves`.

**Measured** (2026-11-17, Apple M-series, `uptime` load average 7–9 during the runs; best of 3 wall,
seconds). Native = this branch; inline off = the same binary with `NBE_OFF=inline` (lazy boxes still on);
-O2 = the main checkout's `bin/manticore compile -O2`.

| bench | native before (ffe90f8c) | inline off | **native** | -O2 | target |
|---|---|---|---|---|---|
| `swap(&$x, &$y)` × 3e7 | 0.09 | 0.09 | **0.01** | 0.01 | ≤ 0.025 ✓ |
| `acc(&$s, $i)` + `facc(&$f, 1.0)` × 3e7 | 0.15 | 0.17 | **0.03** | 0.03 | ≤ 0.05 ✓ |
| `global` + `static` counters × 3e7 each | 0.13 | 0.13 | **0.03** | 0.03 | ≤ 0.08 ✓ (≤ 0.05 without I7) |
| `$r = &cell(); $r += $k` × 1e7 | 0.17 | 0.07 | **0.02** | crashes (#746); 0.015 in references.md | ≤ 0.03 ✓ |
| vector class 5e6 × (`new`, `add`, `scale`, `dot`) | 0.22 | 0.24 | **0.19** | 0.10 | ≤ 0.15 ✗ (calloc / free per object) |
| linked list 50 × 1e5 nodes | 0.21 | 0.24 | **0.17** | 0.11 | ≤ 0.14 ✗ (same) |
| int\|float accumulator 30M + int twin | 0.35 | 0.35 | **0.33** | 0.25 | ≤ 0.30 ✗ (needs the C6 float arm) |
| fib(38) | 0.17 | 0.17 | 0.17 | 0.16 | no regression ✓ |
| 3-class dispatch × 3e7 | 0.18 | 0.18 | **0.07** | 0.16 | ✓ |
| mandel 800×600 | 0.87 | 0.88 | 0.89 | 0.86 | noise ✓ |
| concat 40k × 50 | 0.08 | 0.08 | 0.08 | 0.41 | ✓ |

The swap / acc loops are now `add` / `fadd` on registers (`fadd d8, d8, d16`), as in -O2. Inline off
is slower than before on some rows: functions are now optimized once, callees first, and the by-ref
function boxes are lazy. The difference is within this machine's noise except vec / list (0.22 → 0.24),
which are not re-measured below that.

Backend time (best of 7; `NBE_TIME` = inline + opt + regalloc + isel, the part this work touches; `native
backend` = the whole backend including Lower, ms): `opt_modmul_const` 24.9 → 30.1 ms (+21%), whole 33
→ 39 ms (+18%); mandel 2.2 → 2.8 ms (+27%), whole 3 → 4 ms; vec 3.2 → 3.7 ms (+17%); acc 3.2 → 3.3 ms
(+2%). Whole-backend growth is under the 25% budget. mandel's post-Lower slice is at 27%: its inlined code is
float formatting called from `echo`. Static size: all `tests/native` cases 198,021 → 219,723 instructions (+11%).

**Follow-ups (not done).** `__nrt_cell_retain` / `__nrt_cell_drop` / `__nrt_box_f` fast/slow split after
the M1 cells work merges (it moves float boxing inline). Object allocation is still `calloc` + `free` per
object, which is the rest of the vector / list gap (pool allocator). I7 (loop scalar promotion, rc pair
peephole) is not needed for the by-ref rows: they reached -O2 without it.

**Tests.** All 100 `tests/native` cases pass in all four modes (`run.sh`, `--asm`, `NBE_EH_ASSERT=1`,
`NBE_OFF=inline`). `tools/native_inline_test.php`: 3000 random programs, none out of fuel, about 90% of them
inlined into. A mutation of each of the ret target, the param rename, SlotPromote's store and the multi-site
split turns it red. Every other `tools/native_*_test.php` passes unchanged.

### After merging M1 (cells, `ovf`) and M10 (ELF arm64), 2026-11-17

- **`ovf`** (a checked-arithmetic terminator: its dst is defined on both edges, and t1 is the overflow raise or the
  float fallback) needed no inliner change. The clone remaps it like any terminator. A raise target is cold
  (it holds `setexc`), so it goes to the end of the caller. `EhVerify::retStates` follows its successors.
  SlotPromote counts its dst as a non-address def and its srcs as non-address uses. Licm sees no call.
  `tools/native_inline_test.php` now generates `ovf` add / sub near `PHP_INT_MAX` and a helper called several
  times per block. Fuzz fix: a thrown value is never 0 (`setexc 0` is not a pending exception, and the inliner
  rightly treats `setexc` as pending).
- **Cold-only functions** take no inlining: functions reachable from `__main` only through cold blocks (a raise
  site's `nrt_new_*`, the Throwable constructor and defaults) are compile time for nothing. After M1, every
  checked int op can raise, and mandel's post-Lower slice grew +41% before this rule; it is +24% now. Data
  relocations count as hot (drop fns).
  ponytail: a function called only from a catch body is cold by this rule. Mark catch landings hot if one shows up.
- **cell_retain / cell_drop / box_f split: moot.** M1 already gates each `cellRc` call site with one compare
  (`c >= PTR header`) and puts the helper call in a cold block. `box_f` is called only from the cold arm of the
  inline float box. There is no hot call left to split.
- **The "BIGINT + int wraps" report was wrong.** In `big(int $i): int|float { return $i === 3 ? PHP_INT_MAX : $i; }`,
  NarrowReturns narrows the return to `int`, so `$b + big($i)` is a typed int add. Before M1, native wrapped there;
  now it raises `ArithmeticError: Integer overflow`, as the LLVM path does (superset rule, not CellRuntime). With a
  genuine cell (a function that can also return a float), BIGINT on either side of `+ - *`, unary minus and
  `++` / `--` overflows into a float exactly as php does: new case `cell_bigint_overflow`. `inl_cell` keeps its
  `1 << 50` shape; the original shape now (correctly, by the superset rule) raises.

Gates on `fd04a0c9`: `tests/native` 120/120 in `run.sh`, `--asm`, `NBE_EH_ASSERT=1`, `NBE_OFF=inline`,
`--linux`, `--linux --asm`; every `tools/native_*_test.php` passes.

| bench (s, best of 3, load 17–40) | inline off | **native** | -O2 |
|---|---|---|---|
| swap | 0.09 | **0.01** | 0.01 |
| acc + facc | 0.21 | **0.03** | 0.03 |
| global + static | 0.14 | **0.03** | 0.03 |
| `&cell()` | 0.08 | **0.02** | crashes (#746) |
| vector class | 0.25 | **0.19** | 0.10 |
| linked list | 0.28 | **0.17** | 0.11 |
| int\|float accumulator | 0.14 | **0.14** | 0.30 |
| fib(38) | 0.18 | 0.17 | 0.18 |
| dispatch | 0.18 | **0.07** | 0.19 |
| mandel | 0.88 | 0.88 | 0.86–1.24 (load) |
| concat | 0.08 | 0.08 | 0.41–0.56 |

Backend time (best of 7, inline off → on): `opt_modmul_const` post-Lower 31.2 → 36.8 ms (+18%), whole 43 → 49 ms
(+14%); mandel 2.5 → 3.1 ms (+24%), whole 4 → 4 ms; vec 3.9 → 4.2 ms (+7%); acc 4.3 → 4.6 ms (+7%). Static size
339,848 → 379,049 instructions (+11.5%).

### M11: inline rc, pool allocator (2026-11-18, branch `spike/native-m11`)

- **The release fast paths now inline.** I4 split `__nrt_obj_release`, but in any program whose classes have rc
  members `release → release_slow → drop fn → release` formed an SCC, and `isRecursive` kept every release a call
  (the vector row above was paying a call per release). The SCC walk skips edges into `Inline::outlined` slow
  halves, which never inline; `__nrt_a_dtor` joined that list, so `__nrt_a_release` inlines too.
- **Drop fns are hot only through a hot `new`.** `hotFns` no longer seeds every data relocation, nor follows a
  drop-fn `calli` list: a hot block's `adr` of a descriptor (or method table) makes the functions that data names
  hot. Without this, the first change inlined releases into every Throwable drop fn (`acc` +16 KB).
- **Allocation** is the pool of objects.md (M11), its alloc fast path inlined at each `new`, refill outlined.

Measured (2026-11-18, best of 5, load 8–25; `bash tests/native/bench/run.sh --o2 <main bin/manticore>`; sources in
`tests/native/bench/`). Before = 91774d76 built through `tools/native_dev.php` (no compiler binary of that commit
was kept; the dev loop is within ~1% of it), sizes are of those binaries.

| bench | before | **after** | -O2 | target |
|---|---|---|---|---|
| vector class 5e6 × (`new`, `add`, `scale`, `dot`) | 0.19 | **0.07** | 0.10 | ≤ 0.11 ✓ |
| linked list 50 × 1e5 nodes | 0.17 | **0.10** | 0.11 | ≤ 0.12 ✓ |
| int\|float accumulator 3e7 + int twin | 0.13 | 0.13 | 0.27 | no regression ✓ |
| fib(38) | 0.17 | 0.17 | 0.16 | ✓ |
| 3-class dispatch × 3e7 | 0.08 | 0.08 | 0.16 | ✓ |
| mandel 800×600, 1000 iterations | 0.43 | 0.43 | 0.42 | ✓ |
| concat 50 × 200k | 0.12 | 0.12 | 0.25 | ✓ |

Binary size (bytes, before → after): vec 34,224 → 34,912, list 34,824 → 35,144, acc 36,272 → 36,528, fib 34,800 →
35,104 (the pool helpers and bss heads; -O2 binaries are ~109 KB). All `tests/native` cases: 5,943,280 → 6,032,224 bytes (+1.5%).
Backend time, Zend-hosted dev loop (inline + opt + regalloc + isel, best of 7, µs; relative only):
`opt_modmul_const` 141,026 → 135,049 (noise), `leak_obj` 26,436 → 30,070 (+14%: releases inline into drop fns and
user code), vec 18,081 → 18,691 (+3%), mandel 13,971 → 16,400 (+17%).
