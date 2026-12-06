# Native backend: class tables for cell-receiver member access (R39 design round)

Status: design + measured prototype, 2026-12-03, `spike/native-r39` (base `be9afbada`). **Phase 1 is DONE in R40, phase 2 in R41, phase 3 (all but the property read) in R42: -3.89 M blocks (16.17 M -> 12.27 M, -24.1 %), cold symfony-app 206 -> 168 s, RSS 5.04 -> 4.24 GB; `stdlib.md` §83** (`stdlib.md` §81, §82: phase 2 measured -12.2 % blocks (18.42 M -> 16.17 M), DeepClone lowering chunk 38.3 -> 23.8 s; phase 1:
blocks -15.8 % measured on the production change; the prototype's -22.7 % over-merged readonly slots and bag reads).
The rest of this file is the R39 design. Related: `stdlib.md` §74-§76 (where the arms come from), §79 (the cost model), §80 (pointer to this file),
`object-chunks.md` (data lives in the program object), `parallel.md` (chunks), `gaps.md` Round 39.

## 0. Summary

- symfony-app lowers to 21.9 M blocks; 81 % sit in ~480 bodies; the cause is the per-class arm switch at every site
  whose receiver is a cell (`LowerCellObjects::cidSwitch`). Measured now, per site kind: §2.
- **Most arms are not different code.** A cheap, byte-identical-semantics re-keying of the *existing* switches
  (no table, no new runtime data) removes **22.7 % of all blocks** (21.87 M -> 16.90 M), user CPU 991 -> 744 s,
  peak RSS 6.95 -> 6.20 GB, wall 259.6 -> 200.3 s (machine load 22-29 both runs: wall is +/- 10 %). §4.
- The two biggest remaining shapes are not arms at all: **13 identical 134 k-block dynamic-store helpers** (one per
  function, same shape, same scope) and **cell `foreach` lowering the loop body once per iteration kind**. §2.4, §2.5.
- Real tables (property offset+kind, method pointer, magic slot) are the end state for the compare chains and the
  arms that survive the merge, but they are the *last* phase, not the first: phases 1-3 need no runtime data. §6.

## 1. Method

`bin/build` of the worktree (started from `../manticore-nbe/bin/manticore`: a build from the pinned 0.18 release ran 30+
minutes in pass 1 on this tree and was killed; the pin predates the inference-livelock fix of #707). Throw-away probe
in the lowering (stashed, not committed: `git stash list`, entry `r39 probe + prototype`):

- `cidSwitch` records, per attributed node kind (`NBE_ATTR=1 NBE_WORKER_TRACE=1`, printed under each body of 5 000+
  blocks): switches, groups, compare blocks (`cmp` = classes outside the largest group, one `cbr` each), inclusive
  blocks, a histogram of groups per switch, and a per-category count of the group keys (`slot` / `magic` / `vis` /
  `bag` / `none` / `aa` / `fn` / `call` / `undef`). `armName`: the (kind, member name) of every switch, to count
  *distinct* ones.
- Four env flags, off by default, each only changes a group KEY (the arm code is the existing lowering of a
  representative class of the group): `NBE_PROTO_AA` (ArrayAccess arms by the implementing method, not by class),
  `NBE_PROTO_SIG` (property store / isset / unset arms by layout signature, not by class), `NBE_PROTO_VIS` (an
  inaccessible property is one arm per visibility, its Error names the object's class from the class id; a bag
  read keyed by bag offset).
- symfony-app = `examples/symfony-app` + vendor (1 183 files, 7.3 MB), cold (`MANTICORE_OBJ_CACHE_DIR` empty), `-j 8`,
  `--backend=native`, one heavy job at a time under `lockf` + the 8 GB watchdog. Program: 1 235 classes after reachability.
- Inclusive block counts double count nested switches (a `foreach` body contains the others); the R38 exclusive
  attribution (`StoreDynProp_` 2.65 M, `ArrayAccess_` 2.63 M, foreach 1.79 M, `PropertyAccess_` 1.56 M, `Unset_` 1.14 M,
  `StoreElement` 0.93 M, `NullCoalesce_` 0.86 M, `Isset_` 0.48 M) stays the ranking; the table below is for groups per site.

## 2. Inventory (base build, 453 giant bodies printed; blocks and groups are summed over them)

### 2.1 Per site kind

| site kind | switches | groups / site (median / p90 / max) | blocks (incl.) | what the arms are |
|---|---|---|---|---|
| cell `foreach` | 1 032 | 4 / 4 / 4 (`it`, `agg`, `aggx`, `plain`) | 11.3 M (bodies inside) | **the loop body lowered once per kind** (+ once more for the array case) |
| `StoreDynProp_` (`$o->$n = $v`) | 46 698 | 1 / 5 / 195 | 2.49 M | name compare, then per class slot store with coercion; 13 x 134 k + 3 more helpers (below) |
| cell method call | 6 053 | 19 / 32 / 717 (`__construct`) | 2.47 M | `fn` 40.6 k groups, **`call` (`__call`) 95.1 k**, `vis` 1.6 k, `undef` = fallthrough |
| cell `ArrayAccess_` read | 9 676 | 30 / 30 / 30 | 2.36 M | 29 `aa:<class>` arms + `no` (php Error) |
| cell `PropertyAccess_` read | 3 582 | 50 / 82 / 212 | 1.37 M | **`vis` 97.3 k**, `slot` 31.3 k, `magic` 28.6 k, **`bag` 28.6 k**, `none` 3.6 k |
| `unset` (element / property / dynamic name) | 951 | 30 / 30 / **1 176** | 1.08 M | `aa` arms; the 1 176 are `unset($o->$name)` in three DeepClone closures |
| cell `Isset_` / `NullCoalesce_` / `StoreElement` | 2 734 / 4 074 / 5 260 | 30 / 30 / 30 | 1.03 / 1.00 / 0.66 M | the same 29 `aa` arms (offsetExists / offsetGet / offsetSet) |
| cell property store | 1 878 | 5 / 22 / 199 | 0.25 M | `slot` per class, `magic`, `bag`, `none` |
| `count($cell)` | 581 | 44 / 44 / 44 | 0.22 M | `fn` + `call` arms |

Arm cost: ~5-8 blocks per group (PropertyAccess_: 1.37 M / 189 k = 7.2) plus one compare block per class outside the
largest group (`cmp` 246 k for property reads = 69 per site). The largest group is the fallthrough and costs nothing.

### 2.2 Top bodies (blocks; share of those blocks by site kind, groups per site)

| body | blocks | sites by kind (groups/site) |
|---|---|---|
| `DeepClone::reconstruct` | 1 461 713 | foreach 100 (4), `??` 1 934 (30), store elem 1 388 (30), `[]` read 807 (30), unset 500 (30), method 149 (19) |
| `RegisterControllerArgumentLocatorsPass::process` | 915 093 | prop read 1 237 (**82**), isset 80 (30), foreach 8 (4), `[]` read 135 (30) |
| `CacheDataCollector::calculateStatistics` | 805 617 | `[]` read 1 077 (30), prop read 550 (39), store elem 535 (30), foreach 31 (4) |
| `DeepClone::deepclone_to_array` | 635 191 | store elem 910 (30), isset 875 (30), `[]` read 671 (30), foreach 39 (4) |
| `__closure_621` / `_620` | 485 646 / 484 306 | `unset($o->$n)` 6 x **1 176**, foreach 1, dyn store 1 796 (3.4) |
| `CompiledUrlMatcher::doMatch` | 424 305 | `count()` 295 (44), `??` 20 (30), method 302 (19), isset 65 (30) |
| `__closure_690` | 286 188 | `unset($o->$n)` 5 x 1 176, foreach 1 |
| `PDOStatement::makeObject` | 275 273 | dyn store 3 592 (3.4) |
| 13 x `__closure_6xx__ndynK` | 133 971 each (1.74 M together) | the outlined dynamic store: same shape, same switch |

### 2.3 Which arms are the same code

Measured per group key (PropertyAccess_ read, 3 582 sites):

| arm kind | groups | semantically | verdict |
|---|---|---|---|
| `vis` (inaccessible slot) | 97.3 k = 51 % | `raiseText("Cannot access <vis> property <Class>::$p")`; the key held the object's class, but the text IS the object's class name = what the runtime `cid` already names (`raiseClassMsg` does it for `none`) | **identical**: 1 arm per visibility (private / protected) |
| `bag` (dynamic-property bag) | 28.6 k | `bagRead` at the bag offset; the key was `bag:<class>` | **mergeable by bag offset** (an offset is agreed over a class tree) |
| `magic` (`__get`) | 28.6 k (8 per site) | `magicGet` of the class's `__get` | keyed by implementing fn already; the 8 are 8 distinct implementations: **different code, one uniform calling shape** (string -> mixed) |
| `slot` | 31.3 k (8.7 per site) | load at `(offset, kind)` + hook + init test | **same operation, different (offset, kind, init bit)**: a table row |
| `none` | 3.6 k | fallthrough (php's undefined-property Error) | already free |

Offset-equivalence alone (key `(offset, slot type)` instead of the full read signature): 189 472 -> 174 826 groups
(-7.7 %); declaring-root keys are *worse* (198 649). The read key was already offset-based; the merge that matters is `vis`
and `bag`, which were keyed by class. For the other kinds the key *was* the class:

- ArrayAccess family (5 call sites of `cellObjSwitch`): `'aa:' . $class` for 29 implementing classes. The arm is a call of
  the class's `offsetGet` / `offsetExists` / `offsetSet` / `offsetUnset`; keyed by the implementing method: **30 -> 16 groups
  per site** (the 29 classes have 15 distinct implementations of the method).
- Property store / isset / unset: `propKeyOf` ended in `':' . $k` for a slot, so every class had an arm. The slot's
  layout (declaring class, offset, init-map offset, get / set hook, slot type, readonly, init bit) decides the code; the
  class does not (typed-reference slots keep their class).
- Method call: 19 / 32 / 717 groups. `call` arms (class has `__call` and not the method) are 70 % of all method-call
  groups (95.1 k of 136 k); they differ only in WHICH `__call`.

### 2.4 The dynamic stores

`outlineDynStores` (R34) cuts one helper per (function, shape). In symfony-app 13 helpers of exactly 133 971 / 133 972
blocks exist (`__closure_605` ... `_621`, DeepClone's hydrators: same shape, same scope), 52 k (`createService`), 51 k
(`finalizeDeferred`). Sharing them program-wide by `(shape, scope class, bound flags)` is a MIR-level dedupe of FunctionDefs
(no new lowering): -1.6 M blocks measured as the sum of the duplicates (not prototyped: the helper's `internalSyms` file /
line and the `fnClass()`-by-name scope need a naming scheme first, §5.2).

### 2.5 Cell foreach

4 groups per site but each arm lowers the WHOLE loop body (`foreachCell` for `plain`, `foreachIter` for `it` / `agg` /
`aggx`, plus the array path): `reconstruct` has 100 such sites; the inclusive blocks under them (2.4 M) are larger than the body itself (1.46 M) because
nested sites are counted in every copy. The iterator arms also call `current` / `key` / `next` / `valid` on an `Iterator`-typed receiver,
which is itself a class switch. Not a table problem: a body must exist once (§5.4).

## 3. What a table would hold (and what it costs)

Names (distinct property names with a declared slot): 1 795; classes: 1 235; (class, name) pairs: 6 743.

| layout | bytes | lookup | note |
|---|---|---|---|
| dense name x class, u32 | 1 795 x 1 235 x 4 = **8.9 MB** | `ldh cid; ld tab[name][cid]` | a 4 KB-page-sized table per name, ~99 % empty |
| name-major, class-id ranges (needs hierarchy-ordered ids) | >= 27 KB, likely < 1 MB | cid range test + load | class ids today follow declaration order: native-only ids or an `armIdx` descriptor word |
| class-major sorted `(nameId u16, entry u32)` per class, pointer in the class descriptor | ~40 KB + 1 235 ptrs | load descriptor field, search ~5.4 entries (max ~100) | descriptor ABI gets a new word (`MemoryAbi`, append only) |
| one open-addressed hash `(cid << 16 \| nameId)` | 16 k entries x 8 B = 128 KB | hash + ~1.3 probes | no ordering, no ABI; tables in the program object |

Entry word: `kind` (4 bits: i64 / f64 / string / array / object / cell / bool / SLOW) | flags (init-bit present, typed-ref)
| offset (u16) | init bit (u8). `SLOW` = anything not a plain slot (hook, magic, bag, visibility error, none, readonly store,
typed reference): falls to the existing arms, now over the *exotic* groups only (1-3 per site).
Magic table: 5 words per class with a magic method (`__get __set __isset __unset __call`), each a per-class cell-ABI thunk
(owned cell result), `__call`'s argument array built once at the site. Only classes with a magic method need a thunk
(16 distinct `__call`, 8 `__get` in symfony-app).
Method table per method name: `cid -> fn pointer`, arms per calling-convention signature, not per fn (typical: one).

## 4. The prototype (measured; the numbers of §0)

symfony-app, cold, `-j 8`, same binary, flags only: base = no flag; `proto` = `AA` + `SIG`; `proto2` = `AA` + `SIG` + `VIS`.

| | base | AA + SIG | + VIS | delta (all three) |
|---|---|---|---|---|
| lowered blocks | 21 872 697 | 17 271 816 | **16 897 136** | **-22.7 %** |
| lowered ops | 59.79 M | 46.82 M | 45.63 M | -23.7 % |
| bodies >= 100 k blocks: blocks | 11.04 M | | 5.94 M | -46 % |
| parked LIR | 801 MB | 622 MB | 607 MB | -24 % |
| lowering workers end (s from start) | 112.3 | 103.6 | 95.6 | -15 % |
| user CPU (s) | 991.4 | 757.0 | 743.8 | -25 % |
| wall (s) | 259.6 | 216.9 | 200.3 | -22.8 % |
| peak RSS / footprint (GB) | 6.95 / 7.02 | 6.08 / 6.09 | 6.20 / 6.53 | -11 % / -7 % |

Per kind (groups / site, base -> proto2): `ArrayAccess_` 30 -> 16, `NullCoalesce_` 30 -> 15, `Isset_` 30 -> 14.4,
`StoreElement` 30 -> 21.8, `PropertyAccess_` 52.9 -> 22.0 (its blocks 1.37 M -> 0.66 M), property `StoreProperty` 11 -> 6.6.
Largest bodies: `reconstruct` 1 461 713 -> 1 116 529, `RegisterControllerArgumentLocatorsPass::process` 915 093 -> 404 021,
`calculateStatistics` 805 617 -> 592 207, `doMatch` 424 305 -> 232 511. Blocks per second of wall: -5.0 M blocks = -59 s,
i.e. ~12 µs of wall per block (R38: 8.6 µs of CPU-bound stage time per block; the measurement is load-noisy).

Correctness of the prototype is NOT established: native cases with the flags on (`-k cell` 93, `prop` 48, `magic` 6,
`access` 6, `offset` 3, `vis` 2) passed, and a hand probe (private / protected / undefined property read and store on
`A`, `B extends A`, `C` through a `mixed` receiver) printed the same bytes with and without the flags. The `SIG` key
(slot type + readonly + init bit instead of the class) has not been audited against typed-reference slots and hooks; it must
be before it ships (§6 phase 1 lists the cases).

## 5. Design options

### 5.1 (0) Re-key by what the arm does (no table) — the phase-1 change

`readSig`-style signatures for every site kind: the arm is lowered from a representative class of a group, so the key must
cover *everything the arm reads from the class*. Costs nothing at run time (the same compare chain), nothing in data.
Not enough alone: a merged group still costs one compare block per class (`cmp` stays 0.9 M blocks; ArrayAccess 280 k -> 255 k).

### 5.2 (c) Out-of-line shared helpers: arms once per program

The `outlineDynStores` mechanism generalised: a MIR pre-pass (native only, end of `Lower::reachable`) replaces a cell-receiver
node by a call of a synthesized FunctionDef whose body is the original node over its parameters (`$o`, key, value); the existing
lowering produces the arms once. Helper identity: `(node kind, member name, receiver / key / result type kinds, scope class when
some class has a non-public member of that name, bound flags)`, named from a content hash, no counters (shared-generics rule).

Evidence (distinct vs per-site groups, same probe, the 453 giants): property reads: **68 distinct names, 2 029 groups vs
189 474 at the sites** (93x); cell method calls: 354 distinct names, 8 079 groups vs 143 347 (18x); ArrayAccess family: no
name, 4-5 shapes in all. So arms become ~1 % of today's, each site costs a call + one `chkexc` + hold (~8-10 blocks).
Constraints that decide the design:

- **Result ownership.** A cell read at a site is a BORROW held in the caller's `magicHeld` slot. A helper cannot hold for its
  caller. Convention: the helper returns an OWNED cell (the `$fresh` arms of `cellReadArm` / `hookFreshRead` already do this),
  the site `holdCellResult`s it. Cost: one retain + the later release per heap-valued read; ints / bools / null are tagged
  (free).
- **Argument order.** php finds the method before it evaluates arguments (`$o->undef(f())` never calls `f`). Property, `[]`,
  isset, `??`, unset sites take no side-effecting argument (key is evaluated first in php too): safe. **Method calls need two
  phases** (find, then args, then call): they go with the method table, not here.
- **Quiet contexts** (`??`, isset: `quietProp`) are decided by the parent node, so the helper is per (kind, quiet).
- **Locations.** A raised Error names the site's file and line: the helper is an internal body for the caller's pad, as R34.
- **Scope.** `visibleFrom` reads `fnClass()`; a helper whose name has no non-public member in any class is scope-free and
  shared by every caller; otherwise one per scope class.
- **Where the helper lowers.** MIR level => it is an ordinary function in some chunk (chunk name from the helper hash, so
  the layout does not depend on `-j`); a helper chunk "#cell" is lowered in parallel with the rest.

### 5.3 (a) / (b) Tables

(a) property: `SLOW`-or-`(offset, kind)` word per (class, name) in the §3 layout; the helper does descriptor -> cid ->
entry -> a 7-arm kind switch -> boxed result; arms stay only for the exotic groups. (b) method: per method name `cid -> fn`
(+ a thunk for `__call` / visibility Error / undefined), indirect call, arms per calling-convention signature.
Run time per access: compare chain avg 25 compares (+ misses) -> 3 dependent loads + 1 predictable switch; faster than
today at 50+ groups, equal at ~5. Branch prediction: the kind switch is monomorphic per site in practice.
Magic (`__get __set __isset __unset __call`) has fixed signatures, so one `nrt_magic[cid]` row of per-class thunks
removes every `magic` / `call` arm (95 k + 28.6 k groups) without any layout work: **the best first table**.

### 5.4 Cell foreach: one body

The loop body must not be copied per kind. Lower the subject once into an iteration protocol: `cell_iter_init(cell) -> state`,
`cell_iter_next(state) -> (key, value) | end` (array, `Iterator` through the descriptor's dyn-method / magic-style thunks,
`IteratorAggregate` unwrapped by `getIterator`, plain object = the `(array)` view); the body is lowered once over the
state. Run-time cost: a call per element on an erased subject (today an inline protocol); typed subjects are untouched.

### 5.5 Interaction table

| concern | (0) re-key | (c) helpers | (a)/(b) tables |
|---|---|---|---|
| readonly | in key (`ro`) | in the helper arm as today | `SLOW` flag on a readonly store |
| typed property + coercion | slot type in key | as today | store kind switch coerces; untyped = `cell` kind |
| hooks | in key (`get` / `set` fn) | as today | `SLOW` |
| `__get` / `__set` / `__call` | by fn | arm once | magic row of thunks |
| dynamic-property bag | by bag offset | arm once | `SLOW` (bag offset in the entry for reads) |
| visibility / scope | arm per visibility, class from `cid` | scope in the helper identity | scope-free tables; visibility is `SLOW` when the site's scope cannot see it (so per scope class again, or a flag bit + scope test) |
| uninitialized typed prop (#846 area) | init bit in the key | as today | init bit in the entry |
| enums (`name` / `value`) | untouched (`cellEnumProp` precedes the switch) | same | same |
| closures (`$this` rebound) | unchanged | rebound `$this` keeps the inline switch (R34 rule) | same |
| traits | trait members are copied into the using class: the layout / fn key sees the copy | same | same |
| abstract / interface methods | `cellArmClass` already excludes abstract classes | same | table has only concrete classes |
| parallel lowering | none | helper names are content hashes; demand is discovered in the MIR pre-pass, before workers fork | tables built by the parent from the class table (sorted by name), referenced by symbol; a body's text does not depend on the class set |
| object cache / incremental | a new class still changes every body with a switch | **bodies stop depending on the class set**: they call `__cellget_x`; only the helper chunk changes | same, plus the table in the program object (rebuilt every compile already) |
| LLVM backend | not affected (all in `src/Compile/Native/`) | the pre-pass is native-only | descriptor words: shared ABI file — keep the table native-only (program object symbol indexed by class id) |

The warm-build row matters more than its size suggests: today ANY class added or removed changes the LIR of every body that
holds a cell switch, so those chunks miss the object cache; with helpers the call sites are class-set independent.

## 6. Recommendation (ranked phases, each independently mergeable)

Savings are against the 21.87 M-block / 260 s / 6.95 GB base of this round (§4), at ~12 µs wall per block (the one
slope measured), and are upper-bound estimates except phase 1.

| phase | change | blocks | wall (cold) | evidence | guard |
|---|---|---|---|---|---|
| 1 | **Re-key**: ArrayAccess arms by method; store / isset / unset slot arms by layout signature; `vis` one arm per visibility with the class from `cid`; `bag` by offset. | **-4.97 M (-22.7 %)** | **-59 s (-23 %)**, RSS -0.75 GB | measured end to end (§4) | `tests/native/arm_size.sh` style: 24 `ArrayAccess` classes over 6 distinct implementations, 12 sites of each kind: limit on blocks; private / protected read / store / isset / unset through `mixed` vs php; a typed-ref + readonly + hooked + `?int` uninit case that must still split |
| 2 (DONE R41, -2.25 M measured) | **Share dynamic-store / unset helpers program-wide**; outline `unset($o->$n)` the same way (3 closures x 5-6 sites x 1 176 groups). | -1.6 M (stores, measured sum of duplicates) and ~-0.9 M (unset, 3 x 335 k incl.) | ~-30 s, and the `DeepClone.php` lowering chunk (R38: 45 s of the 54 s lowering stage) shrinks | §2.4 | extend `dyn_size.sh`: two functions, one shape, one scope => one helper (blocks of the program, not per function) |
| 3 (DONE R42 except the property read: -3.89 M measured, see `stdlib.md` §83) | **Shared out-of-line switches (c)** for `[]` / isset / `??` / unset / property read and store: ArrayAccess family (4-5 helpers), property by name. Result owned, site holds. | ArrayAccess family ~1.15 M + isset .39 + `??` .50 + store elem .50 -> ~0.25 M; `PropertyAccess_` .66 -> ~0.1 M: **~-2.4 M** | ~-28 s; warm builds stop missing on class-set changes | 93x fewer property-read arms, 18x method (distinct vs per site) | block count of a function with N sites independent of the class count: same program with 20 and 80 classes, ratio < 1.2 |
| 4 (DONE R43: method calls -92 %, foreach -74 % micro; with R42's leftovers symfony-app 12.27 M -> 7.64 M, `stdlib.md` §84) | **Cell foreach, one body** + magic slots (`__call` / `__get` thunk rows). | foreach exclusive 1.79 M (R38) + the body copies (not separable in this probe); `call` arms 95 k groups | -15 .. -30 s | foreach 4 arms x body; `call` = 70 % of method-call groups | foreach body block count independent of the number of iteration kinds |
| 5 (R43 verdict: does not pay now, see below) | **Tables (a) + (b)**: `(offset, kind)` for the surviving slot arms, method pointer tables with arms per signature, compare chains gone (`cmp` 0.9 M blocks). | ~-0.9 M compare blocks + the rest of the arms | ~-10 .. -20 s | `cmp` column of §2.1 | per-site block count independent of both class and name counts |

**Phase D (R43, NBE_ATTR on the 7.64 M-block build; 172 bodies of 5 000+ blocks hold 3.98 M, 35 of 20 000+ hold 2.82 M).** Attributed blocks by kind: `StoreDynProp_` 1 478 k, `StoreProperty` 236 k, `stmt:Foreach_` 151 k, `PropertyAccess_` 133 k, `LoadLocal` 113 k, `MethodCall_:end` 101 k, `stmt:Unset_` 58 k, `DynProp_` 53 k, `ArrayAccess_` 32 k, `MethodCall_:info` 30 k, `StoreElement` 25 k. The per-class arm kinds that tables would shrink (StoreProperty, Foreach, PropertyAccess_, the two MethodCall_ leftovers, Unset, ArrayAccess) sum to ~0.75 M (10 % of blocks); phase 5 can save a fraction of that, so tables do not pay. The next target is `StoreDynProp_` (1.48 M, 19 %): the synthetic line-0 closures (`__closure_618..621`, ~140 k blocks each) and `PDOStatement::makeObject` (205 k), dynamic-name stores the R41 outliner does not reach.

**Phase E (R44, \`stdlib.md\` §85): the dynamic stores that phase D named.** Not tables: `LowerBags::outlineDynStores` learned three more sites. (1) `$o->$n = &$local` is a helper with `$local` by reference (`refKept`, so every caller hands the box); (2) prelude owners (`PDOStatement`, closures of prelude code) get helpers too: scope key `:p`, the helper is a prelude body (`isPrelude`), so it sees every member as its owner did and is never shared with user code; a compiler-synthesized prelude owner (`__mc_unser_set`: scope '') keeps its inline site; (3) the index of `$o->$n = &$a[$i]` is a cell parameter when it is an int or a string. 7.64 M -> 6.64 M blocks. A helper still costs ~120-134 k blocks per shape at symfony's class set (the store switch is names x classes); the next cut is fewer shapes or a table for that switch, not more outlining.

**Phase F (R45, `stdlib.md` §86): lazy holders.** The 4 430 one-class arms of the big dynamic-store helpers were lazy holders (`storeSig` kept their class key); keyed by slot + `:lz<tracked>` they merge like any subclass: 6.64 M -> 6.17 M blocks (-7.2 %), the six big helpers 122-134 k -> 66-73 k. What is left is one arm per DECLARED slot (3 432 groups, ~35 k blocks per helper) plus the name chain and the class-id chain (~13 k each); a table for the store would need the declaring class name per row (typed Error text), so the next cut is not worth its risk (`stdlib.md` §86).

Sum: phases 1-3 ~-9.0 M blocks (-41 %), ~-115 s cold; with 4-5 ~-14 M, ~-150 s (R38 estimated -95 s for the whole
table-driven design: the measured phase 1 alone is -59 s, so that estimate was low, not high). Floors that do not move: front end 47 s,
stdlib round / reachable 16 s, link start 29 s (phase "callee sets in the workers", R38 lever 3), emit 8 s.

Order argument: 1 has measured payoff, no runtime change and no new data; 2 is a MIR dedupe on a mechanism that exists; 3
reuses the arms unchanged (the helper body is the node over parameters) and is the first to remove the class-set dependence;
5 is the only phase that needs a layout decision (§3), so it comes after the other four shrink the problem and the remaining
number of groups per site is known.

## 7. Questions for the user, and what I am unsure of

1. Phase 3 changes the reading convention at a cell site (helper answers an owned cell, site holds): ok to pay a retain /
   release per heap-valued cell read, to get the arms out of line? (Ints, bools, null: free.)
2. Tables: native-only (program-object symbol indexed by class id, no descriptor change) or a descriptor word (shared
   `MemoryAbi` / LLVM emitter)? And class ids by hierarchy preorder (range tests) are a shared front-end change.
3. Phase 1 ships behind no flag; the prototype flags exist only to measure. Merge as one PR with the guard, or per site kind?
4. Should `quietProp` (`??` / isset) helpers exist per (kind, quiet) or should the parent node fold into the helper
   (one helper answers `isset` and `??`)?

Unsure:

- The `SIG` key (store / isset / unset) is measured, not audited: readonly + typed-reference + init-bit + hook combinations
  need explicit cases before phase 1 ships. 152 native cases and one probe passed with the flags on; that is not an audit.
- Wall times: the machine ran at load 22-29 (other sessions) during all three runs; the block / op / RSS counts are
  exact, wall and user CPU are +/- 10 %. The 12 µs / block slope is two points.
- `-5.0 M` blocks for phase 1 is for the 453 giants printed; the 42 497 others are unchanged (their total is 4.2 M).
- Phase 2: the duplicate helpers share a name prefix of their function, not a proven identical scope (`fnClass()` is
  derived from the name; `$bound` / `$rebound` flags are copied by name). The block counts are equal to one block;
  equal behaviour is not shown.
- Foreach: the saving of "one body" is not measured: the probe attributes by switch, the body copies are inside the
  inclusive counts. The exclusive R38 figure (1.79 M) is the floor.
- Table memory: only the dense and the hash/class-major figures are exact; the range-compressed one needs hierarchy-ordered
  ids, which I did not build.
- Run-time cost of the helper convention (call + retain) was not measured; the cell paths are not the hot typed paths, but
  symfony's container reads go through them. A phase-3 guard needs a micro bench (`wrk` `/` 4 887 req/s is the reference).

## 8. Reproduce

Probe and flags: `git stash list | grep r39`, `git stash show -p <entry>` (not in the tree). Run: a cold `build --backend=native manticore.json` in a
copy of `examples/symfony-app` with `NBE_WORKER_TRACE=1 NBE_ATTR=1 MANTICORE_PHASE_TRACE=1 NBE_TIME=1`, stderr filtered of the
`worker lowers` lines; flags `NBE_PROTO_AA=1 NBE_PROTO_SIG=1 NBE_PROTO_VIS=1`. The `armstat` / `armname` lines come out under
each body of 5 000+ blocks.
