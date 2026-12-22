# Design: frozen-code inference cache ("vendor summaries")

Status: **proposal, 2026-12-21.** Narrows [`front-end-modules.md`](front-end-modules.md) (#817) and
[`inference-fixpoint.md`](inference-fixpoint.md) from "any function" to "code that did not change since the last
build". Goal-first: native builds of symfony / Laravel apps, warm front end.

## Why

Native `symfony-app` (`-O 0 -j 0`, 2026-12-21): 79 s wall, 41 s of it the **serial** front end; ~22 s of that is seven
full-module `InferTypes` runs. Laravel: front end ~150–190 s of ~330 s. The front end is a function of the PHP input,
not of the output, and nothing caches it (the per-function LIR/machine-code cache, `cache.md`, starts after it).
Vendor code is ~60 % of the functions (symfony-app: 23 351 of 39 492) and does not change between builds.

## Measured premise (stage 0, done)

`MANTICORE_FN_FP=<file>` (branch `exp/vendor-fp`) writes, after `Verify`, one line per function: name, source file,
a hash of every node's `exactString()` type, and the return type. Two front ends of symfony-app: base, and base plus
a new controller (`Request`, `JsonResponse`, a loop building arrays, headers).

| class of function | in base | changed in variant | new |
|---|---:|---:|---:|
| vendor | 23 351 | **1** (`__mc_constant`, an aggregate) | 2 |
| prelude / stdlib / synthesized | 16 076 | 245 (all `__mir_dump_object_arm_<n>`: numbered by class order) | 3 |
| app | 18 | 0 | 4 |

So an app edit that uses vendor APIs already seen moved the final types of **no** vendor function. The one limit of the
experiment: the edit adds no call shape the vendor code had not seen. Reverse flows (app call sites widening a vendor
parameter, app stores widening a vendor property) are exactly what the cache key must catch; see Validity.

## Goals / non-goals

- Goal: front end of an unchanged-vendor build costs ~parse + lower + inference of the changed set. Target for
  symfony-app: inference 22 s → ≤ 4 s; for Laravel the same shape. Output **byte-identical** to a cold build.
- Goal: also covers prelude / stdlib / synthesized functions (the "other" row), not only `vendor/`.
- Non-goal: caching parse and lowering (~9 s on symfony-app) — a later step needs MIR serialization.
- Non-goal: vendor as separately compiled library (`.sig` units): it gives up whole-program reachability and
  `Monomorphize` across the boundary, which is what keeps Laravel at ~313 MB.
- Anti-goal: a cache that can return a type a cold build would not. Every step is gated on byte-identical output.

## Approaches considered

1. **Per-function annotation cache (chosen).** Store a function's final node types; replay onto the freshly lowered
   body; skip its inference.
2. Vendor as a library with a signature file. Rejected: closed-world reachability and mono lost.
3. Snapshot the whole module after the front end. Rejected: needs full MIR serialization, helps only an unchanged input.

## Design

**Unit and key.** A function. Key = compiler identity + structural hash of the lowered body (before inference).
Names of clones and closures (`$mono$…`, `__closure_<id>`, `__mir_dump_object_arm_<n>`) must become content-derived
first, or the key is unstable (stage 1).

**Record.** Final node types in walk order (`Type::exactString`, decoded back through the type interner), parameter
and return types, and the function's **contributions**: what its body asserts about slots it does not own (argument
shapes per callee parameter, stores into foreign properties / statics / globals, requested instantiations).

**Validity = recorded dependencies.** During inference a function logs every slot it read (callee returns, parameter
slots, property types, class facts) with a hash of the value. A record replays only if every logged value equals the
current one. A changed slot re-infers its readers and nothing else (early cutoff). This is what makes reverse flows
sound: an app call site that changes a vendor parameter's joined type changes that slot's value, so the readers miss.

**Where it plugs in.** `InferTypes::run` walks `functionsForScope`; frozen (replayed) functions are skipped by the walk
and by the re-inference queues, but stay in `sigs` as read-only sources. The 45 `scan*` methods (≈ 17 of the 25 s)
iterate every function: they must consume cached per-function contributions for frozen functions and extract only for
the changed set, then reduce in module order (fixpoint doc, phase 3). This is the bulk of the work.

**Verification.** After replay, one read-only round must move nothing (cold == warm). `MANTICORE_INFER_DIFF`-style
harness: run the cold front end beside the replayed one and compare `MANTICORE_FN_FP` dumps; CI-able on symfony-app.

**Storage.** Beside `PartCache` (same location, keep-N policy, compiler identity in the key). One file per source
file (storage unit), keyed by source hash; a `composer.lock` change just misses by hash.

## Stages (each lands only with byte-identical output)

0. Feasibility experiment — done above.
1. Content-derived names for clones, closures, dump arms; measure that two cold builds give identical keys.
2. Slot-read log in `InferTypes` (recorded dependencies); measure log size and determinism.
3. Per-function scan extraction + ordered reduce, **cold, no cache yet** (also the prerequisite for parallel scans).
4. Snapshot write + replay for frozen functions; verification harness; symfony-app, then Laravel / demo.
5. Invalidation edge cases: reverse-flow widening test (an app edit that widens a vendor parameter), vendor edit.

## Risks

- Order dependence: several scans keep the first observation; any change in extraction order can reach another
  fixpoint. Mitigation: reduce in module order; byte-identity gate.
- Non-monotone steps (`NarrowReturns` narrows down, properties widen up, withdrawn doc claims): cache **final** values
  and require the verification round.
- Name-keyed dispatch: an untyped receiver reads every class declaring that method name; slot-read logs must key the
  method family, or one edit wakes most of the program.
- In-place MIR mutation during inference must not be replayed twice (fixpoint phase 4).

## Left to the builder

Type decode format, file layout of the store, whether stage 3 lands as its own PR (it is useful alone: parallel scans).

## Stage 1 result (2026-12-22)

Unstable names were the `__closure_<N>` counter (lowering order) and the program-wide dispatch arms. A closure edit in
`ProjectController` renamed or retyped 1 130 vendor and 40 other functions; a new class retyped 245 arms.

- User closure ids come from `sha1(file | class::function # ordinal)` in `[2^48, 2^49)` (`LowerFns::allocClosureId`;
  prelude ids stay at 2^53 and up, which `frameIsPreludeCode` tests). `Monomorphize` freshened closures derive from
  the clone name and the original id, not from `max id + 1`.
- `__mir_dump_object_arm_`, `__mir_obj_to_str_arm_`, `__mc_uninit_`, `__mc_unser_magic_arm_`, `__mc_dsf_arm_`,
  `__mc_static_callable_arm_` carry `sha1(class)[0:12]` instead of an index / class id.

Measured with `MANTICORE_FN_FP` on symfony-app: the closure edit now changes 1 app function (2 new), no vendor or
other function. A new controller class changes 1 vendor (`__mc_constant`) and 6 other functions, all whole-program
aggregates (`class_uses`, `__mc_uninit_ci`, `__mc_uninit_by_name`, `__mc_unser_set`, `__mc_unser_msg`,
`__mc_incl_resolve`): keyed by the whole class set, they are re-inferred, as they should be.

`tests/aot/mir` goldens were already stale before this work (pass list and types differ); not regenerated.

## Stage 3 plan: scan extraction (2026-12-22)

Survey of `InferScans.php` + `InferTypes::run` (20 module scans, 25 call sites in `run`). What it found:

- A facts layer is half built: `bodyHas`, `bodyNodesOf(fn, 'callsite'|'stores'|'byref')` (keyed by `bodyGen`), and
  `MANTICORE_SCAN_VERIFY=1`, which runs the old walk beside the replay and throws on a difference. Five scans already
  replay these lists, but none separates extract from reduce: they fold into shared `$observed` / `$conflict`
  maps and mutate params in the same method.
- Nearly every extractor reads node `->type`, so a fact is valid only relative to the inference state, not
  syntactically. Under the frozen-group rule that state is fixed by the group's source and the contributions into it.
- Scan accumulators live on `$this` (`assocFound`, `propReturnsFound`, `cellElemPropsFound`, `callArgCand*`,
  `docListCand`, `byRefAdoptFound`, …); output channels (`rescanTouched`, `rescanProps`, `retypedProps`,
  `rescanTargets`, `lastInferenceChangedFunctions`) are reset by callers between scans.

**Target shape**, one pair per scan:

```php
/** @return array<string, int|string> flat facts of one function; pure: no $this accumulators, no module writes */
private function extractX(FunctionDef $fn): array
/** folds the facts in MODULE ORDER into slots; owns every write and every output channel */
private function reduceX(Module $module, array $factsByFn): bool
```

`scanX` becomes `foreach functions → extractX; reduceX`. Facts are flat string-keyed maps (no `Node`, no nested arrays:
self-host constraint), so they can be stored and replayed later. A later step swaps the extract loop for a lookup in
the group cache; the reduce does not change.

**Gate for every step:** emitted types byte-identical (`MANTICORE_FN_FP` dump of symfony-app against the dump taken
before the series), `MANTICORE_SCAN_VERIFY=1` clean on the five replaying scans, filtered aot/native subsets. One
commit per scan.

**Order (easiest first):** scanRefCellProps · scanPropTypeFromArrayAssign · scanPropElementReturns · scanCellElemProps
· scanGlobalTypes · scanUnshiftElemWiden · scanNestedElemStoreWiden · scanLocalElemFromStores · scanAssocProps ·
scanDocListKeyPromote · scanStaticLocalTypes · scanPropElemFromStores · scanStaticPropElemFromStores ·
scanCallSiteRefParams · scanCtorPropContainers · scanByRefCaptureWiden · then the hard ones: scanCallSiteArrayElems
(335 lines, order-dependent fold, 6 call sites), scanRefCellArgWiden + scanByRefParamRetype (read callee bodies,
mutate bodies), scanByRefElemWiden (module-wide `foreign` map, ~400 lines of helpers).

Blockers named by the survey, handled when their scan comes up: in-place body and node-type mutation inside scans
(`boxParamAtEntry`, `retypeByRefParamCell`, `retypeStaticPropNodes`, `widenStaticPropElem`: fixpoint phase 4),
`dynNameLiterals` (a module-wide input every call-site fact depends on), `foreign` map, name-keyed method families.
