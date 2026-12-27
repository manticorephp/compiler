# Native backend: M6 "References finish" plan

Status: plan approved 2026-11-18 (decisions in §4), branch `spike/native-m6` off `spike/native-backend` @ be0d0a190.
Scope (gaps.md §3, §8 M6): references.md steps 7, 8, 9; lazy boxes; by-ref method args; static props on the
box layout; the `VecCopyOnAssign` fix; `refKept` on Monomorphize clones; `use (&$x)`; the by-ref boxes M7
left as emitter boxes. Companions: `references.md` (design, as built 0–6), `cells.md` (§2.6 R1–R5, "M1 cell
closure: as built", "M7 sink boxes: as built"), `closures.md`, `objects.md`.

M6 is the only milestone with LLVM-output impact. **This plan keeps that impact to two small shared-MIR
slices (M6.3, M6.4)**. Everything else is `src/Compile/Native/**` only, and the LLVM IR stays byte-identical.

## 1. Inventory

### 1.1 Status per form (probes, 2026-11-18)

Each probe is a 3–10 line program, compiled with `bin/manticore compile` (LLVM, -O2) and
`compile --backend=native` from this worktree, and compared byte for byte with `php -d xdebug.mode=off`
(PHP 8.5.12). Probe sources are in §1.4. **ok** = matches php, **refuse** = compile error naming the node
(the message is quoted), **WRONG** = runs but disagrees with php.

| # | form | LLVM | native |
|---|---|---|---|
| r01 | `$y = &$x` between plain locals (int, string, array; main + function) | ok | refuse `reference $h of a cell (needs REF cells, step 7)`: the front end types plain–plain aliases `cell` (`LocalSlots::aliasBoxNames`) |
| r02 | by-ref param, function, int / array | ok | ok |
| r03 | by-ref arg to a constructor / method / static method | ok | refuse `by-ref argument to C____construct (method / constructor calls)` (`LowerObjects.php:554`) |
| r26 | by-ref arg to an instance method only | ok | refuse (same) |
| r04 | by-ref param of a closure called directly | ok | ok |
| r05 | dynamic call by string of a user fn with a by-ref param | ok | ok (the front end resolves it statically) |
| r05b | dynamic call by string of a by-ref **builtin** (`$s = "sort"; $s($a)`) | **WRONG** (`Call to undefined function sort()`) — new repro | refuse `call to non-user function sort` |
| r06 | `&f()` with a static; `&$obj->get()` returning an element | ok | refuse `$v = &method_call (needs a by-ref function call)` |
| r27 | by-ref method return of a property | ok | refuse (same) |
| r30 | `function &id(int &$p) { return $p; }` | ok | refuse `return by reference of $p (… needs REF cells, step 7)` (`LowerRefs.php:349`) |
| r35 | the same with untyped `&$p` | **WRONG** (prints `3.4584595208887E-323`) — new repro | refuse `ref_bind : void` |
| r07 | scoped by-ref foreach | ok | ok |
| r08 | foreach puzzles (`1,2,2`, `2,4,99`) | ok (0d) | refuse `by-ref foreach over load_local whose elements stay references after the loop` |
| r36 | by-ref foreach over a by-value `array` param | ok | refuse (non-scoped: `return $a` after the loop) |
| r37 | element of a by-value `array` param passed by ref | ok | refuse `by-ref argument of borrowed $a` (`VecCopyOnAssign` does not count it, `LowerRefs::ownsBuffer`) |
| r09 | `use (&$x)` int / string | ok | refuse `by-ref closure capture (closures, step 9)` |
| r31 | `use (&$g)` where `$g` is a `global` in the enclosing function | **crash** (SIGSEGV) — new repro | refuse (same) |
| r10 | `global $g` | ok | ok |
| r11 | `static $n`, static array | ok | ok |
| r17 | `$GLOBALS['g']` read / write | ok | ok |
| r12 | by-ref arg of a property; `$r = &$o->v`; `$q = &$o->a` | ok | refuse `$r = &property_access (element / property reference: needs REF cells, step 7 / 8)` |
| r25 | by-ref arg of a property only | ok | refuse `by-ref argument property_access (property / temporary: objects step 8)` |
| r40 | write a string through `$r = &$o->intProp` | **WRONG** (stores a pointer; php: `Cannot assign string to reference held by property P::$v of type int`) — new repro | refuse |
| r23 | by-ref foreach over a property | ok | refuse (non-scoped) |
| r13 | `inc(S::$n)`; `$r = &S::$n`; `$l = &S::$l` | ok | refuse `$r = &static_prop` |
| r32 | `function &sp() { return S::$n; }` then write through it | ok | **WRONG** (prints `0`, php `4`): `refReturnBox` puts any other value in a fresh box (`LowerRefs.php:343`), so the reference is a copy |
| r33 | `$x = &S::$l` in a function | ok | refuse `$x = &static_prop` |
| r14 | `$r = &$a[1]; $b = $a; $b[1] = 9;` (element ref, shared on copy) | ok | refuse `$r = &array_access` |
| r34 | rc-1 unwrap: `$r = &$a[0]; unset($r); $b = $a;` | ok | refuse (same) |
| r16 | `[&$x]`, `$a[] = &$x`, copy of an array that holds a ref | ok | refuse `ref_cell of load_local (needs REF cells, step 7)` |
| r19 | `[$a, [&$b, $c]] = $arr` | ok | refuse `$b = &array_access` |
| r15 | `function f(int &...$xs)` | ok | refuse `ref_cell of load_local` |
| r18 | `sort($a)`, `array_walk($b, fn(&$v))`, `array_push/pop`, `preg_match(…, $m)` | ok | refuse `reference $v of a cell` in the `array_walk` closure (a by-ref param of kind `c`) |
| r20 | `unset($y)` of an alias | ok | refuse `reference $y of a cell` |
| r22 | callee keeps the ref (`$this->refs[] = &$x`) | ok (first line) | refuse `ref_cell of load_local` |
| r24 | element passed to an untyped `&$n` | ok | refuse `by-ref element of vec[int] : int` (param kind `c`, element `i`: native never converts) |
| r24b | missing element passed to `int &$n` | **WRONG** (vivifies 0; php `TypeError`) — new repro | refuse `by-ref element of vec[unknown] : cell` |

Five LLVM bugs the probes found had no repro. They are now XFAIL repros, committed with this plan;
`tools/file_bug.sh` files each one (not run: filing is the user's call):
`tests/aot/repro/crash/byref_capture_of_global_in_function.php` (r31),
`wrong/return_byref_untyped_byref_param.php` (r35), `wrong/byref_typed_param_vivified_null_no_typeerror.php`
(r24b), `wrong/dynamic_call_builtin_byref_by_name.php` (r05b),
`wrong/typed_prop_ref_store_wrong_type.php` (r40). `xfail.sh -k <name>` says XFAIL for each.

### 1.2 Corpus tally (native)

`tools/native_refusals.sh -k byref -k ref_ -k refbox -k foreach_by -k global -k static_local -k unset_ref -k
unset_local -k closure_by -k _ref -v --run` (274 `tests/aot` cases):

| count | key | slice |
|---|---|---|
| 34 | pass | — |
| 32 | `ref_cell of load_local` | M6.6 / M6.7 |
| 23 | `by-ref argument to X (method / constructor calls)` (sum of per-method keys) | M6.1 |
| 19 | `$r = &array_access` / `&property_access` / `ref_cell of array_access / property_access` | M6.6, M6.8 |
| 15 | `reference $x of a cell` | M6.5 |
| 15 | non-scoped by-ref foreach | M6.7 |
| 13 | by-ref closure capture | M6.9 |
| 6 | `by-ref argument … (property / temporary: objects step 8)` | M6.8, M6.10 |
| 4 | `&method_call` / `&invoke` / `return by reference of $n` | M6.1, M6.7 |
| ~110 | not reference work (`__mir_argc` 15, `__mc_errno` 10, generator 9, reflection, `stdClass`, …) | other milestones |
| 3 | wrong: `self_ref_accumulator`, `reflection_reference_plain_elements` (SIGSEGV in `__mir_var_dump`), `typedef_refine` — none contains `&`; picked up by the name filter only | not M6 |

Case names per key: the `-v` output (regenerate; the list is long and goes stale as other milestones land).

### 1.3 Existing repros and issues that belong to M6

| repro / issue | LLVM | native today | M6 slice that must answer it |
|---|---|---|---|
| #746 `crash/byref_static_return_compound_assign_loop` | crash | **pass** | — (LLVM-only bug; native's `&f()` is right) |
| #749 `wrong/byref_param_null_default_omitted` | wrong | refuse (method by-ref arg) | M6.1 (then the omitted-null default of kind `a`, M6.10) |
| #720 `wrong/foreach_byref_elements_not_references` | fixed by 0d on the spike branches (not on main yet) | refuse | M6.7 |
| #72 `foreach_byref_object_ids` (promoted by 0d) | ok | refuse (non-scoped) | M6.7 |
| #642 `wrong/local_read_before_later_ref_bind` | wrong | refuse `$x = &array_access` | M6.6 |
| #551 `wrong/unset_reused_ref_name_keeps_value` | leak | refuse `ref_cell of array_access` | M6.6 |
| #41 `wrong/foreach_byref_array_shift` | wrong | refuse (non-scoped) | M6.7 (references.md §3.5: position + bindRef scan) |
| #549 `wrong/foreach_byref_store_keeps_old_object` | wrong | refuse `$v of a cell` | M6.5 / M6.7 |
| #597 `wrong/erased_invoke_literal_to_byref_corrupts` | wrong | refuse `$x of a cell` | M6.5, then M6.9 (dynamic calls) |
| #353 `wrong/ref_store_property_arg_dynamic` | wrong | refuse `dyn_prop` | M6.8 (a dynamic property stays refused) |
| #613 `crash/ref_prop_nested_append_elem` | refused at emit | refuse `ref_cell of property_access` | M6.8 |
| #630 `wrong/global_unassigned_reads_zero` | wrong | **wrong** (same: the front end types the global `int`) | not M6: front end (type an unassigned global nullable); M6.2 must not hide it |
| #671 #672 element ref rebind / unset drops the value | wrong | refuse | M6.6 (store into a REF slot stores through; `unset($a[k])` drops the REF, not the value) |
| #669 self-capture by ref never freed | leak | refuse | M6.9 (needs a cycle collector: ceiling, both backends) |
| #667 by-ref captured array in a generator closure | leak | refuse (generators) | M8 |
| #687 `unset($GLOBALS['h'])` never releases | leak | not probed | M6.2 (module cell unset) |
| #752 raw int element whose bits look like a REF cell is dereferenced | wrong | n/a (native never derefs outside the element read path, R4) | — (native safe by construction; the LLVM fix is separate) |

### 1.4 Probe sources

The probes were deleted after the run (scratch). The ones that found bugs are now the repros above. The
rest are one-liners that M6's native tests reproduce (§3 lists them per slice).

## 2. Design

### 2.1 What stays from references.md

The representation is unchanged. A name is V, S or A (`RefPlan`). An A name is `addr` plus `own`. A box
uses the `MemoryAbi` REF layout, and `data` is a value-slot address. Module cells are static boxes with
`REF_RC_STATIC = -1`. Native never converts a representation at a binding: it verifies the kinds agree, or
refuses. A REF cell exists only inside a cell-channel element or a cell property slot. An A name never holds
a REF word in a vreg (R4). Lazy boxing is already built (fd0a91650): a frame box is allocated at the first
access before any binding, so `$r = &f()` never mallocs.

### 2.2 New pieces, per gap

**Boxes that hold a cell (M6.5).** `RefRuntime::NEW` already stores any word. Add `ref_rel_c`: at count 0 it
runs `cell_drop(value)`. `RefRuntime::relFor` maps the `cell` flavor to it (today it answers null, so
`boxRel` refuses). Remove `refKinds`' `k === 'c'` refusal (`LowerRefs.php:96`). `refLoad` of a `c` name
already goes through `cellElemRead` (the R3 door). `refStore` of `c` already takes `cellElemWord`. The drop
side is `refSlotDropFlavor('cell')`. `CellVerify` gains R5: a `ld` through an A name's `addr` whose kind is
`c` is a producer. This is the largest single unlock (r01, r18, r20, 15 corpus cases). It needs no REF
cell, because a box of a cell is not a REF cell.

**REF cells (M6.6).** As references.md §3.4 and cells.md §2.6. In detail:

- `__nrt_cell_retain` / `__nrt_cell_drop` get the tag-9 arm (`ref_retain` / `ref_rel_c`).
- `cellElemRead` (`LowerCells.php:348`, a `ponytail:` stub today) gets the deref arm: tag 9 →
  `ld [payload]`. The cell property read gets the same arm.
- The cell element store and the property store test the old word. If it is a REF, they store through the
  box: the old value is dropped by `c` and the slot stays unchanged.
- `ArrayRuntime::copy` / `cow` / the release walk handle a REF: if `!ref_shared(box)`, the copy gets the
  box's value (`cell_retain`); if shared, the copy retains the box. `__nrt_ref_shared` is new.
- `__nrt_a_ref_box{,_s,_c}`: a `ref_slot`, then promote the element in place to `cell(REF, box)`.
- `RefAddr_($r, $a[k])` → `ref_retain(a_ref_box)`, rebind `$r`.
- `RefCell_(local)` → the source is A + boxed (RefPlan already boxes `RefCell_` sources on the LLVM path,
  and native must add it), and the cell is `CELL_REF_TAG_BITS | box`.
- `RefCell_(element)` → `a_ref_box`.
- `unset($a[k])` of a REF element drops the REF (`ref_rel_c`), never the value (#671).

The MIR already types every array whose element is referenced as cell-elemented: `dump-mir` of r14 shows
`vec[cell]` for `$a` (`collectRefCellLocals` / `hasRefStoredElems`). So native needs no promotion. A
raw-channel element `RefAddr_` stays refused, naming the node.

**Kept by-ref params (M6.7).** The callee side: a `refKept` param is A with `own = 0`, and its `addr` is
a box (the caller's obligation). The caller side, per the argument:
- a local becomes A + boxed (RefPlan adds it, as for a `RefCell_` source);
- an element → `a_ref_box`;
- a static prop → its static box (M6.2);
- a property → the slot promotion of M6.8;
- anything else is refused.

`return $p` by ref from a by-ref function: today it is refused (`$refKept` does not count it). Native
computes **"returned by ref"** itself, in `RefPlan`: the function is `returnsByRef` and has a `return $p` of a
by-ref param. Callers treat such a param exactly as a kept one. No MIR change: see open question 3.

**Non-scoped by-ref foreach (M6.7).** 0d already rewrites it into `$v = &$a[$k]` per step
(`LowerFromAst::bindRefTakenForeachVars`). Once `RefAddr_` on an element works, RefPlan accepts
`Foreach_::$bindRef` and the loop falls out. Iteration goes by position over the live buffer, with the
re-find after the body (#41 shape). Over a property subject (r23) it waits for M6.8.

**Static props on the box layout (M6.2).** `LowerObjects::globalSym` emits `[REF_TAG_MAGIC, value,
REF_RC_STATIC]`, the same as `LowerRefs::cellSym`. Every static-prop access adds the `+8` value offset: one
helper, `staticAddr($g)`, and the `ld` / `st` sites call it. `staticInits` for string / cell defaults
writes at +8.

New forms then come with no REF cell: `RefAddr_($r, C::$p)` binds `addr = own = static box`, and a by-ref
return of `C::$p` hands out the static box. `refReturnBox` must stop boxing a copy for every non-A source.
It refuses property / element sources until M6.6 / M6.8. **This closes r32, a silent wrong answer
today.** That refusal lands in M6.1, before anything else.

A static prop rebound by reference (`C::$p = &$x`) needs an indirection slot, so it stays refused, naming
the node. `unset` of a module cell in main scope (#687 family): rebinding the cell name to a fresh frame
box in `__main` is the same as in a function. The refusal at `LowerRefs.php:374` goes away.

**By-ref method / constructor / static-method args (M6.1).**
- `callMethod` already routes a by-ref arg through `refArg` when `$refOk` is set. What is missing:
  - `RefPlan::scan` must see `MethodCall` / `StaticCall` / `New_` args. Today it scans only `Call`, so their
    S names never get slots.
  - `refCheck` must run after the method call.
  - For a multi-target dispatch, every arm's param must agree on by-ref and kind. Refuse otherwise.
- By-ref method returns: `RefBind_` over a method call through `userCall($call, true)`'s method twin.

**Properties (M6.8).**
- By-ref arg of a property (transient): pass the slot address `obj + propertyOffset`. Conditions:
  - the receiver is a local, or a temp held for the call;
  - the declared kind equals the param kind;
  - the callee is not kept.

  Kept, or `$r = &$o->p` / `RefCell_($o->p)`, needs a cell-typed slot. The MIR already retypes
  ref-bound props (`Module::$refStoredProps`, `findRefBoundProps`). The slot then holds
  `cell(REF, box)` (promote on first bind), and `clone` retains the box.
- php's typed-reference rule (r40): a store through a REF that came from a typed property checks the
  declared type, with php's `TypeError` text. Native records the type source per box: the slot's class
  and prop for a property promotion, checked in the store-through path when the box was promoted from a
  typed slot. See open question 5.
- A dynamic property (`$o->$name`) stays refused.

**Closures (M6.9; touches files M5b owns, so it lands after M5b merges).**
- `LowerClosures::closureNew` (`:627` refusal): a by-ref capture stores the source's box (`ref_retain`).
  The source local is A + boxed (`RefPlan` adds by-ref-captured names). A `global` / static source hands
  out its static box: the r31 shape, which crashes on LLVM.
- `closureEntry`: the capture param is already `Param::$byRef` in MIR (`LowerFns.php:560`). It becomes A
  with `addr` = the env word and `own = 0`, plus `nonBox` = false (it is a box).
- `closureFunctions` drop fn: a by-ref capture word releases by `ref_rel_<k>` of the capture's binding.
- `&...$vars` / ref spread (r15): the pack is an array of REF cells (`RefCell_` per arg, M6.6 machinery).
  The callee's `foreach ($xs as &$x)` is the non-scoped form over a cell array.
- By-ref params through thunks: today a closure with by-ref params has no thunk, so a dynamic call raises
  "Object of type Closure is not callable" where php calls it. See open question 4.
- `LowerCellObjects.php:417` skips by-ref args in cell-receiver calls. They become `refArg` like typed
  receivers.
- `prelude/native/callables.php` (`__nat_call_dyn`) is unchanged, unless open question 4 picks "thunks take
  addresses".

**Representation conversion at a by-ref argument (M6.10, the M7 leftover).** The LLVM path converts with a
scratch slot and a write-back (`emitByRefCellBox` and its family, cells.md implicit-boxing table, "by-ref /
reference boxes"). Native refuses (r24). Proposal, native-only:
- The callee does not keep, the arg is a V/S local or element of kind `k`, and the param is `c`. Then the
  `fslot` holds `box_k(local)`, with the payload moved, not retained (the S slot owns what it holds).
- After the call, on both edges: if the cell's tag is exactly `k`, it is unboxed back. Otherwise the
  boundary `TypeError` (`CellRuntime::ARG_FAIL` text) is raised, because the local cannot hold another
  kind: that would mean the front end's typing of the local was wrong.
- The reverse direction (param `k`, arg a cell) unboxes in, checking with the param's boundary message
  (r24b's `TypeError` falls out), and boxes back.

This is representation, not ownership. The ownership is the S slot's move, which the shared plan already
models (`refArgIn`), so no MIR `Box_` is needed. See open question 2.

**Lazy boxes, the rest (M6.11).** Allocation is lazy already. The remaining cost is the `boxAt` null test
on every access of a lazily boxed name. Plan: a dominance fold. After the first `boxAt` on a path, later
tests in blocks it dominates are dead. This is local to `LowerRefs` (remember the block that boxed), with no
optimizer change. Measure first with `swap` / `&cell()` / foreach benches from references.md "Measured". If
it is under 5 %, drop it.

### 2.3 Ownership (shared plan) and M7's `Box_::$retain`

- Every REF-cell store into an element / property slot is a `RefCell_` / `RefAddr_` / `ref_bind`. M7
  deliberately left these unboxed ("references rebind the slot"). Their counts are fixed rules (retain the
  new box, release the old binding), not data-dependent decisions. So M6 adds **no** `Box_` and no new
  OwnershipFlow fact for them. The one shared flavor stays `Ownership::boxValueFlavor`. A box holding a
  cell gives `'cell'`, which native maps to `ref_rel_c`.
- A store through `addr` keeps `Ownership::refSlotDropFlavor` (built in step 0b). The retain half is
  native's `coOwn` / `cellElemWord`, which for a cell sink already executes the M7 planned
  `Box_::$retain` (`cellElemWord` reads it). So a typed value stored through a `c` A name reuses M7's
  model unchanged.
- The borrowed-name rule (references.md §4) stays. A by-ref foreach / element by-ref arg over a by-value
  param is legal only when the param is copied on entry. M6.4 makes the shared `VecCopyOnAssign` answer
  that.

### 2.4 Shared-MIR changes and their LLVM effect

| slice | change | files | expected LLVM IR effect | proof |
|---|---|---|---|---|
| M6.3 | copy `Param::$refKept` onto the clones: `Monomorphize::cloneWith` (`:626`), `freshenClosures` (`:991`), `ResolveMethodFcc` (`:300`, `:406`, `:458`) | 2 files, ~6 lines | **byte-identical expected.** The only LLVM reader is `InferScans` (`:3357`, `:3362`: retype a kept by-ref param to cell). A clone made from an already retyped param carries `cell` anyway. If a case differs, it is a by-ref *dim* clone (`$at` replaces the retyped type), which means a latent LLVM bug. Each such diff is explained, with a repro, before landing | md5 diff below; the expectation is 0 lines; every non-zero line is named in the commit |
| M6.4 | `VecCopyOnAssign::paramCopiedOnEntry` also counts (a) a by-ref `Foreach_` whose subject is the param, (b) the param as the root of an element passed to a by-ref parameter (`passedByRef` extended to `ArrayAccess_` roots), and (c) the param as a whole passed by ref (a `mutatesArg0` superset) | `VecCopyOnAssign.php` | **intended diff, output identical.** LLVM already gets r36 / r37 right, by separating at the loop / call. After the change those functions copy on entry and enter OWNED (`OwnershipFlow` keys ownership off the same predicate), so the IR moves the copy to the prologue and adds the exit drop. Expected diff set = exactly the cases whose functions contain those shapes over a by-value `array` param | md5 diff, plus a grep that predicts the differing set (§2.5); AOT `-k foreach -k byref -k ref` green on LLVM; `leak_*` among them flat |

Nothing else in M6 touches `Nodes.php`, `Ownership.php`, `OwnershipFlow`, passes or `MemoryAbi`. A later
slice that finds it must is out of plan: it stops and the plan is revised.

### 2.5 Proof method (as M7)

```
cp bin/manticore /tmp/mc.base        # before the slice (rm first: cp over a signed binary is SIGKILL on macOS)
# after bin/build:
for f in tests/aot/cases/*.php; do
  printf '%s %s\n' "$(basename $f)" "$(/tmp/mc.base dump-llvm-mir "$f" 2>/dev/null | md5)" ; done > /tmp/base.md5
for f in tests/aot/cases/*.php; do
  printf '%s %s\n' "$(basename $f)" "$(bin/manticore  dump-llvm-mir "$f" 2>/dev/null | md5)" ; done > /tmp/new.md5
diff /tmp/base.md5 /tmp/new.md5 | head -200
```

All 2896 cases, base vs the slice's commit. Both lists are deleted after reading. For M6.4 the predicted
set is the cases where a function has an `array`-hinted by-value param that is the subject of `as &` or
the root of a by-ref element arg. A small `php` scan over `dump-mir` gives that set. The two sets must be
equal. A case outside the prediction blocks the slice.

## 3. Slices

Each slice can land and be gated on its own. It is one commit or one small PR on the spike branch. Gate:
- its `tests/native` cases (php's output, a 200k-iteration `memory_get_peak_usage` flat check where it
  allocates), run with `run.sh`, `--asm`, and `NBE_EH_ASSERT=1`;
- the refusal tally delta (`native_refusals.sh` with the §1.2 filters, `--run`): no new `wrong`;
- the named AOT cases added to `tests/native/aot_ok.txt`;
- `xfail.sh` for the named repros.

The user runs the heavy gates. **LLVM** column: does the slice change LLVM IR?

| # | slice | LLVM | depends | tests | risk | size |
|---|---|---|---|---|---|---|
| M6.0 | Five new XFAIL repros (§1.1), this plan. File the issues with `tools/file_bug.sh` (user) | none | — | xfail.sh: 5 XFAIL | — | done here |
| M6.1 | Hardening + methods: `refReturnBox` refuses property / element / static-prop sources (**r32 silent wrong → refusal**); `RefPlan` scans `MethodCall` / `StaticCall` / `New_` by-ref args (S slots, `refKept` refusal); `refCheck` after method calls; dispatch arms must agree on by-ref + kind; `RefBind_` over a method call (by-ref method returns of static / frame box / fresh value) | none | — | native `ref_method_args` (r03, r26, ctor, static, abstract dispatch, out-param of a defined local), `ref_method_return`, `leak_refs` part 2; AOT `byref_params`, `byref_abstract_method_arg`, `byref_default_omitted_static`, `byref_retype_call_kinds`, `ctor_byref_array_param`, `byref_method_return` (+ the other method-key cases that then pass); #749 moves to its own key | low; `callMethod` already has `$refOk` | S–M, ~250 |
| M6.2 | Static props on the box layout (`globalSym` = `cellSym` layout, `staticAddr`), `RefAddr_` / by-ref return / alias of `C::$p`, `unset` of a module cell in main, `C::$p = &$x` refused by name | none | M6.1 | native `ref_static_prop` (r13, r32, r33, cell + string defaults, inheritance-shared static), `leak_refs` part 3; AOT `ref_to_static_prop`, `static_prop_global_const`, `static_local_*` stay green; #630 stays XFAIL (front end) | low–medium: every static-prop access site moves by 8 (one helper; `--asm` cross-check) | S, ~150 |
| M6.3 | **Shared:** `refKept` on Monomorphize / freshenClosures / ResolveMethodFcc clones | **yes, expected identical** | — | md5 over all cases (expect 0); AOT `-k byref -k ref` on LLVM; native: a kept by-ref dim param refused by name (no longer silently treated as not kept) | low, unless a diff shows a latent LLVM bug | S, ~10 + evidence |
| M6.4 | **Shared:** `VecCopyOnAssign` counts by-ref foreach / by-ref element / whole by-ref arg of a by-value array param | **yes, intended diff** (output identical) | — | md5 set = predicted set; AOT `-k foreach -k byref -k ref -k leak` on LLVM; native r36, r37 compile (scoped / element path), `ref_byval_param` | medium: a param copied on entry also changes ownership (enters owned) on LLVM; leak cases are the check | S, ~40 + evidence |
| M6.5 | Boxes of cells: `ref_rel_c`, `relFor('cell')`, `c` A names (frame boxes, aliases, by-ref params of kind `c`, `&f()` of a cell), `CellVerify` R5 | none | M6.1 | native `ref_cell_box` (r01, r20, untyped `&$n` params, `array_walk` closure `&$v` r18, alias + unset, `&f()` returning a cell), `leak_ref_cell_box`; AOT `ref_assign`, `ref_alias_conditional_branch`, `unset_ref_alias_keeps_source`, `global_ref_alias_join`, `byref_param_retype` | low (no new atom) | M, ~250 |
| M6.6 | REF cells: tag-9 arms (`cell_retain` / `cell_drop`, `cellElemRead`, property read), store-through on element / property stores, `ref_shared` + copy / cow / release unwrap, `a_ref_box{,_s,_c}`, `RefAddr_` / `RefCell_` on locals and elements, `$a[] = &$x`, list refs, `unset($a[k])` of a REF | none | M6.5 | native `ref_elem` (r14, r34, r16, r19, #642 / #551 / #671 / #672 shapes), `ref_cell_literal`, `leak_ref_elem`; AOT `ref_element_rc1_shared_on_copy`, `ref_elem_relocation`, `ref_cell_literal_local`, `ref_cell_walkers`, `byref_destructure`, `refbox_sources`, `ref_element_string_write`, `ref_element_write_through_ownership`; repros #642, #551 checked natively (green there, XFAIL on LLVM until fixed) | **high**: touches every cell element read / store and the array copy walk; `NBE_CHECK=1` run of the whole native suite required | L, ~550 |
| M6.7 | Non-scoped by-ref foreach (accept `bindRef`, position + re-find), kept by-ref params (caller boxes / `a_ref_box`), "returned by ref" params (`return $p`) | none | M6.6, M6.3 | native `ref_foreach_puzzles` (r08, append in body, `$b = $a` in body), `ref_kept_param` (r22, r30, r35), `leak_ref_foreach`; AOT the 15 non-scoped foreach cases (§1.2), `ref_store_*` (12), `byref_variadic_*` waits for M6.9; repros #41, #549, #720 natively | medium–high: iteration identity under mutation (#41) | M, ~350 |
| M6.8 | Properties: by-ref arg of a property (slot address), `&$o->p` / `RefCell_($o->p)` with slot promotion, clone shares, typed-reference store check (r40), by-ref foreach over a property (r23) | none | M6.6 | native `ref_prop` (r12, r25, r23, r40, clone), `leak_ref_prop`; AOT `byref_property`, `prop_ref_assign`, `prop_ref_rebind`, `ref_cell_property`, `byref_array_property`, `ref_store_prop_arg`, `byref_typed_prop_type_error`; #613 natively | medium | M, ~350 |
| M6.9 | Closures: `use (&$x)` (incl. a global / static source, r31), capture drop, `&...$vars` / ref spread, by-ref args through cell receivers (`LowerCellObjects:417`); **after M5b merges** (its files) | none | M6.6, M5b | native `ref_closure` (r09, r31, r15, capture outlives frame, overwrite releases old), `leak_ref_closure`; AOT the 13 capture cases, `byref_variadic_*` (7), `spread_into_byref`, `spread_byref_*` | medium; file conflict with M5b if started early | M, ~300 |
| M6.10 | By-ref representation conversion (typed ⇄ cell, strict write-back), omitted by-ref defaults of every kind (`null_const` arg) | none | M6.5 | native `ref_convert` (r24, r24b, int / string / array locals into untyped `&$x`, a callee storing another kind → `TypeError`), `leak_ref_convert`; AOT `byref_mixed_param_repr`, `byref_cell_scalar_out`, `byref_mixed_default_null_omitted`, `omitted_byref_array_default_released`, #749 | low–medium | S–M, ~180 |
| M6.11 | Lazy boxes: the dominated `boxAt` test fold; measure first, drop if < 5 % | none | M6.5 | bench numbers in references.md "Measured"; native suite unchanged | low | S, ~60 |

Order: M6.1 → M6.2 → M6.3 → M6.4 → M6.5 → M6.6 → M6.7 → M6.8 → M6.10 → M6.9 → M6.11. M6.3 and M6.4 are
independent of the native slices and may land first, as their own small PRs, to keep the LLVM diffs
separate from native work. M6.9 waits for M5b.

**Bootstrap two-step rule.** No slice adds syntax, a builtin, a stdlib / prelude name or a `MemoryAbi`
layout change (`REF_RC_STATIC` already exists). Nothing in `src/` uses any of it. So every slice builds
with the pinned v0.18 and the tree needs no follow-up generation. Native runtime helpers are LIR
(`RefRuntime`, `ArrayRuntime`), not PHP. If M6.9 picks the thunk option (open question 4) and adds a body
to `prelude/native/callables.php`, that file is compiled only by the native backend, so the pin never sees
it. M6.3 and M6.4 change compiler passes only. Their effect on the compiler's own build is the md5 /
self-host build (`bin/build` twice, bit-identical), run by the user at the end.

**Linux.** Nothing in M6 touches `src/Runtime/`, syscalls or errno. The native tests run on Linux once M10
(ELF) exists. Until then, macOS arm64 only, stated in each slice's report.

## 4. Open questions (recommendation first)

**Decisions (user, 2026-11-18): all seven recommendations approved.** (1) M6.4 is the shared `VecCopyOnAssign`
change, with its intended LLVM IR diff. (2) The by-ref boxes M7 left as emitter boxes are converted natively
(M6.10), no MIR `Box_`. (3) "Returned by ref" (`return $p`) is computed natively in M6.7; no `refKept` change.
(4) Thunks for by-ref signatures take a scratch cell per by-ref param; a dynamic `$f($x)` with a variable
argument whose targets have a by-ref param is refused at compile time, naming the call. (5) Typed-property
references enforce php's `TypeError` natively in M6.8. (6) Raw-channel element references stay refused; a
front-end miss is a repro + issue. (7) #669 (cycle collection) is out of M6.

1. **M6.4: the shared `VecCopyOnAssign` change (intended LLVM IR diff) or a native-only answer?**
   *Recommend shared.* One predicate already decides "copied on entry ⇒ owned" for both backends. A
   native-only path would need a second ownership fact for the separated copy, which OwnershipFlow would
   have to plan anyway: also shared, and bigger. The LLVM cost is a prologue copy in place of a separate
   at the loop / call: the same work when the loop runs, an extra copy when a by-ref element arg sits on a
   cold branch. If that cost matters, restrict (b) and (c) to arguments not under a condition.
2. **The by-ref boxes M7 left as emitter boxes: materialize as MIR `Box_` (LLVM byte-identical, as M7) or
   convert natively (M6.10)?** *Recommend native.* These sites convert a representation around one call,
   with a write-back. Their only ownership is the S slot's move, already planned (`refArgIn`). A MIR node
   would add a third planned fact (unbox-back kind) and touch eight LLVM emitter sites for no LLVM
   benefit. The LLVM sites die with LLVM.
3. **`return $p` from a by-ref function: extend `Param::$refKept` (an LLVM IR diff through `InferScans`,
   which may fix the new r35 repro) or keep it native-only (M6.7)?** *Recommend native-only in M6.7.* Then
   try the `refKept` extension as a separate LLVM fix slice against r35's repro, with its own md5 diff, only
   if that repro turns out to be this cause.
4. **Dynamic calls of functions / closures with by-ref params (no thunk today: "Object of type Closure is
   not callable", where php calls it).** *Recommend:* thunks for by-ref signatures take a scratch cell per
   by-ref param. That gives php's `call_user_func` semantics (by value, with php's warning text as an
   exception per the project's warnings rule). A direct dynamic `$f($x)` whose target set has a by-ref
   param and whose argument is an lvalue is refused at compile time, naming the call. That is narrow and
   correct, and the full runtime by-ref decision (`ZEND_SEND_VAR_EX`) waits until the corpus needs it.
5. **Typed-property references (php checks every write through a reference to a typed property; LLVM
   stores garbage, r40).** *Recommend:* native enforces it in M6.8. A promoted box from a typed non-cell
   property records its type source: one extra word after `REF_RC_OFFSET` in a native-only box variant,
   or a side table keyed by box. Store-through checks it with php's text. This is a superset of LLVM, and
   the repro records it. Alternative: refuse `&$o->typedProp` when the reference is stored or bound, and
   allow only transient by-ref args, where the callee's param type already guarantees the kind. The
   cheaper option, if the corpus does not need it.
6. **`$a[] = &$x` / element refs over a raw-channel array the front end did not promote.** *Recommend:*
   refuse by name, as today. The MIR promotes every array whose element is referenced (r14 shows
   `vec[cell]`). A miss is a front-end bug, filed with a repro, not converted natively.
7. **Cycle collection (#669: a closure capturing itself by ref).** *Recommend:* out of M6 for both backends.
   It stays a known leak until a collector exists.

## 5. As built: M6.1–M6.5 (2026-11-18, branch `spike/native-m6`)

| slice | commit | what landed |
|---|---|---|
| decisions | ae2ed3965 | §4 decisions recorded |
| M6.1 | 11a288c8f | `RefPlan` scans `MethodCall_` / `StaticCall_` / `NewObj` by-ref args through `LowerRefs::refTargets` (kept-param refusal); `callMethod`, `staticCall`, `dispatch` pass addresses and copy S slots back on both edges (`refCheck(..., $keep)` per dispatch arm, one `refCopyBack` at the join); dispatch arms must agree on by-ref and kind. `$r = &$o->m()` / `&C::m()`: `refBind` sets `refRaw`, the method call keeps the callee's box (`methodRetKind`, `refResult`); value context derefs it. `refReturnBox` refuses property / element sources (r32 was a silent copy) |
| M6.2 | f7dabed0f | `LowerObjects::globalSym` emits `[REF_TAG_MAGIC, default, REF_RC_STATIC]`; every static-prop access (`staticSlot`, `staticInits`, `refArg`) uses the value word at +8. `RefAddr_` of a `StaticProp_` binds the static box (`refAddr`, `staticBox`), `refReturnBox` hands it out. `unset` of a module cell in `__main` drops the value (a later `global $x` sees null), refused when main aliases the name (`RefPlan::$mainAliased`) |
| M6.3 | b76064fc0 | `refKept` copied by `Monomorphize::cloneWith` / `freshenClosures` and the three `ResolveMethodFcc` forwarders (any candidate keeps) |
| M6.4 | 925cf4d4f | `paramCopiedOnEntry` also counts `refTaken`: a by-ref foreach over the param, `$r = &$p[…]`, the param or an element path rooted at it passed to a free function's by-ref param |
| M6.5 | c6f841bf1 | `RefRuntime::relFor('cell')` = `__nrt_ref_rel_c` (`cell_drop` at count 0); `refKinds` accepts a cell binding; `nullOf` (`CELL_NULL` for a fresh box / a vivified cell element); `derefResult` / `refReturnBox` of a cell; `++` / `--` through a cell reference (`CellRuntime::INCDEC`, old value dropped; postfix in value context refused) |

**LLVM IR evidence** (`dump-llvm-mir` md5 over all 2896 `tests/aot/cases`, base = `be0d0a190`'s compiler):
- M6.3: **0 differences**.
- M6.4: **109 cases differ**, all inside the predicted set. Prediction: a Zend-hosted scan of the final MIR (native front end) listing every function whose array-hinted by-value param is copied on entry only because of `refTaken`: 116 cases, of which 7 fail the front end (no IR either side: `call_undefined_function`, `keyword_backslash_name_*` ×2, `new_undeclared_class`, `qualified_call_falls_back_to_bare_function`, `static_call_absent_class`, `undefined_constant_throws`). The other 109 equal the differing set exactly. Most come from two prelude functions: `__mc_call_shutdown_array$args` (81 cases: shutdown / error-handler / session / pdo programs) and `__McPdo__callArgs$args` (38); then `mysqli_stmt_bind_{param,result}$vars`, user functions in `byref_variadic_*`, `byref_location*`, `ref_elem_nested_write`, `superglobal_ref_alias*`.

**Native tally** (`native_refusals.sh` §1.2 filters, `--run`, 274 cases): pass 34 → 42 after M6.5 (`byref_abstract_method_arg`, `byref_closure_literal_retype`, `byref_params`, `closure_in_referenced_local_released`, `global_ref_alias_join`, `ref_alias_conditional_branch`, `ref_assign`, `w4_byref_write_changes_type`); wrong 3 → 3 (the same three non-reference cases). On the final tree (merged with M5b + #756–#760): 44 pass, 3 wrong.

**Tests.** `tests/native`: `ref_method_args`, `ref_method_return`, `ref_static_prop`, `ref_cell_box`, `ref_byval_param`, each with a 200k-iteration flat-memory check; every one fails (refused) on the base compiler.

**Found on the way.** #761 (`tests/aot/repro/leak/static_prop_bare_array_overwrite.php`): overwriting a static property typed bare `array` never releases the old array, both backends (the declared type has no release flavor). `ref_static_prop` uses a `@var string[]` slot. Not fixed here (shared ownership code, outside M6).

**Deviations.**
- M6.2 `unset` of a main-scope global: dropping the value in place instead of rebinding to a frame box (a frame box would leave later `global $x` readers on the old value).
- `RefBind_` of a function returning a cell whose target the front end types `unknown` at its loads (`$r = &f(); $r .= …`) stays refused at the load: a front-end typing gap, not a reference form.
- A by-value param retyped `cell` because it is passed to a typed by-ref param (`byref_param_retype`'s `inner`) and the omitted `null` by-ref default are M6.10.

**Stopped before M6.6.** M6.6 (REF cells) needs every raw cell-element read outside `cellElemRead` audited — `ArrayRuntime` copy / cow / release / compare / search helpers, by-value foreach over cell arrays, list destructuring — plus the store-through arm on every element / property store and an `NBE_CHECK=1` run of the whole suite. That is the plan's L / high-risk slice; it is left for its own session rather than half-landed. M6.7–M6.11 depend on it (M6.10 only on M6.5).

## 6. As built: M6.10 (2026-11-19, branch `spike/native-m6b`)

| slice | commit | what landed |
|---|---|---|
| M6.10 | (this commit) | `LowerRefs::refConvert`: a cell slot (a cell local through its S slot, a cell A name, a cell element through `a_ref_slot`) handed to a typed by-ref param gets a scratch frame slot in the param's class. In: php's boundary coercion (`unboxTo`, the param's `TypeError` text), an `#[RefOut]` param starts at its class's null, a nullable param takes a null cell as that null; the scratch owns a +1. Back, on both edges of the call's `chkexc` (before the S copy-backs, which then read the slot): boxed (the count moves into the cell), stored over the source, the old cell dropped. A null cell into an erased `?array` param goes in as a fresh empty buffer, and the write-back recognises it untouched (the cell stays null; php keeps the variable null when the callee skips the write, `byref_out_undefined_unwritten`). A by-value param the front end widens to a cell (`$p = $p : cell`, `byref_param_retype`'s `inner`) is boxed once at entry (`Lower::boxWidenedParams`; an int / float param retyped this way was a silent wrong answer: the raw word read as a cell). |

**Deviations from §2.2.**
- Only the cell → typed direction: a typed slot into a cell param does not arise (the front end widens such a local / array to a cell before native sees it, probed for function / method / element / param sources), so that half is not built; `refArg` refuses it by name.
- The "unknown"-typed omitted by-ref default (`Wrap::fill(…, ?array &$out = null)` typed `unknown` by the front end: `byref_default_omitted_static`, `byref_array_retype_method_callees`, `omitted_byref_array_default_released`) stays refused: the callee itself has an `unknown` param, a front-end typing gap, not a conversion.

**Fixed on the way (native).**
- `unset($x)` of a cell local wrote a raw 0 (the float 0.0) and of a string local a 0 pointer; now `CELL_NULL` / the null string.
- A missing element passed to a user function's non-nullable int / float / bool / string by-ref param vivified the class's zero and called (php: `TypeError`). Now the `TypeError` with php's text, without vivifying: a typed-element array cannot hold the null php leaves there (the front end's typing, LLVM repro `byref_typed_param_vivified_null_no_typeerror`).
- After each `a_ref_slot` level the base local reloads from its S slot: a throw between the slot call and the call (a later argument, a boundary check) dropped a stale (possibly grown-away) buffer.
- An untyped function that never returns a value (`function inc(&$n) { $n++; }`, typed `unknown`) is lowered as void (refused before: "return type : unknown").

**Native tally** (`native_refusals.sh` §1.2 filters, `--run`; the filter now matches 283 cases): pass 44 → 58
(`byref_arg_union_receiver`, `byref_cell_scalar_out`, `byref_mixed_default_null_omitted`, `byref_out_undefined_in_loop`,
`byref_out_undefined_receivers`, `byref_out_undefined_unwritten`, `byref_param_cell_widen_entry`, `byref_param_retype`,
`byref_typed_param_input_type_check`, `byref_untyped_params`, `fcc_interface_receiver_byref_named`, `global_keyword`,
`global_typed`, `superglobal_byref_out`); wrong 3 → 3 (the same three non-reference cases).

**Tests.** `tests/native/ref_convert` (cell locals / elements / `$_GET`-style cells into typed by-ref params, `#[RefOut]`
stdlib out-params from a null cell, nullable `?array` out-params unwritten / written / emptied, missing elements →
`TypeError`, a write before a throw lands, widened int / float / string params, a 200k-iteration flat-memory loop);
refused on the base compiler.

**Not done in M6.10** (still refused, by name): an `unknown`-typed callee param (front end), an element of a cell
*base* (`$m['a']` where `$m` is a cell, `byref_erased_array_element`), arrays whose element type is `unknown`
(`vec[unknown]`), by-ref args through a cell receiver (M6.9).

**M6.6 entry notes (2026-11-19; landed in §7):**
- Native compiles the stdlib from source per program (`StdlibSource`), with the same `Lower`, so a per-program gate
  for the deref / store-through arms (references.md R4: "program contains `RefCell_`, a non-scoped element /
  property reference, or a ref pack") covers stdlib bodies too; the part cache keys on the lowered LIR text, so the
  gate needs no key change.
- Raw cell-word readers outside `cellElemRead` to audit: `ArrayRuntime` `elemOp` (retain = share the box: right for a
  shared REF, wrong for the rc-1 unwrap the copy needs), `copy` / `cow`, `IN_ARRAY*`, `SUM*`, `IMPLODE`, `CMP`,
  `KEY_CELL_AT`, `CELLIFY`, `TYPED`, `UNION`; `CellRuntime` `ELEM`, `SEP`, `EQ` / `SAME` / `CMP` over arrays;
  `LowerCells::probeElem` (already `cellElemRead`), `LowerArrays::fromWord` (foreach / element reads: already
  `cellElemRead`).
- Element-store sites that need the store-through arm (old word REF → store into the box): `LowerCells::cellStoreElement`,
  `LowerArrays::storeElement` (4 `SET*` sites), `LowerObjects` (2), `StdRuntime` (1), `RefRuntime::refSlot` (vivify);
  `CellRuntime` `rc` needs the tag-9 arm (`ref_retain` / `ref_rel_c`).
- NBE_CHECK baseline before it: 6 cases abort on the base compiler too (`arr_unset_leak`, `leak_obj_printers`,
  `m4_enum_in_cell`, `m4_enum_narrowed_from_mixed`, `obj_enums`, `obj_printers_recursion`: "use of a freed object
  (release)", enum objects), so "whole suite under NBE_CHECK=1" starts from 212/218.

## 7. As built: M6.6 (2026-11-19, branch `spike/native-m66`)

**Step 0 (before M6.6): enum singletons.** The six NBE_CHECK aborts ("use of a freed object (release)") were a real
over-release, not only a checker miss: boxing a typed enum into a cell takes no count (`LowerCells::boxNode`), dropping
the cell releases one, so the singleton's rc word (`1 << 30`, `nrt_enum_<id>`) drifted down by one per box / drop and
would reach 0 after 2^30 cycles (then `__nrt_obj_release_slow` would free static data; proven with the rc set to 3:
SIGABRT after three cycles). `ObjectRuntime::releaseSlow` now restores `ObjectRuntime::ENUM_RC` on a block whose tag
word is `ENUM_TAG_MAGIC` (the singleton is immortal, MemoryAbi), and NBE_CHECK's live test accepts that tag. Zero cost
on the hot path (the slow path only). `arr_unset_leak` warms up past NBE_CHECK's 4096-string quarantine ring. Case
`check_enum_singleton` (`@nbe-check`).

| piece | where |
|---|---|
| per-program switch `Program::$refCells` = `Module::$hasRefCells` or any `RefCell_` / element `RefAddr_` / bound-per-element foreach in the reachable functions (the stdlib is lowered with the program, so its bodies follow; the part cache keys on the LIR text) | `Program::refForms` |
| deref on read: `cellElemRead` (tag 9 → `ld [payload]`), `StdRuntime::ELEM_CELL` (dynamic foreach, erased reads), `CellRuntime::ELEM` (cell bases), `ArrayRuntime::operandOf` (array compares), `TYPED` (converts the value, drops the REF word), `LowerBuiltins::erasedRead` (now through `cellElemRead`) | |
| store through: `LowerCells::cellSlotSet` (`lookup`; a REF slot stores into its box and drops the box's old value; `$a[k] = &$x` rebinds); used by `cellStoreElement`, `storeElement`'s cell slot (also the `dropF = ''` erased buffer), and a typed store into an erased buffer that is CELL at run time | `LowerCells`, `LowerArrays` |
| element addresses: `a_ref_slot` answers the box's value word for a REF element of a CELL buffer; a scoped by-ref foreach's `$v` likewise | `RefRuntime::refSlot`, `foreachArray` |
| rc: `cell_retain` / `cell_drop` tag-9 arm (`ref_retain` / `ref_rel_c`) | `CellRuntime::rc` |
| copy: `ArrayRuntime::copy` / `union` per element through `elem_dup` (`zend_array_dup`: a REF whose box has rc 1 copies as its value, else shared) | `ArrayRuntime::elemDup` |
| `a_ref_box{,_s,_c}`: separate, cellify a typed buffer the front end retyped (`$a = $a : vec[cell]` of an `int[]` param, #642's shape), vivify `CELL_NULL`, promote the element in place to `cell(REF, box)` | `RefRuntime::refBox` |
| `$r = &$a[k]…` (`RefAddr_` of an element, any depth; a level whose array is a cell element is separated out of it with `CellRuntime::SEP` into a frame slot and boxed back), `RefCell_` of a local (frame box / module cell), of an element, of a static prop | `LowerRefs::elemBox`, `refCellExpr` |
| by-value params a reference is taken to arrive in a temp and are boxed at entry (the box co-owns) | `LowerRefs::paramBox` |
| `array_pop` / `array_shift` of a REF element hand out its value (retained) and give the box count back | `LowerBuiltins` |
| `unset($a[k])` of a REF element drops the REF (`ref_rel_c`), never the value (#671) | (falls out of the rc arm) |

**Deviations (M6.6).**
- Property store-through and property REF promotion moved to M6.8 (no REF can reach a property slot before it).
- `var_dump`'s `&` marker for a shared reference element is not printed (the LLVM path does not either; the native
  cases avoid dumping arrays that hold shared references).
- `in_array` / `array_search` over a cell array stay refused (a builtin gap, not a reference one: `ref_cell_walkers`).

## 8. As built: M6.7 + M6.8 (2026-11-19, branch `spike/native-m66`)

One commit (the two slices touch the same `LowerRefs` / `RefPlan` code; gated together).

**M6.7.**
- Bound-per-element by-ref foreach (`Foreach_::$bindRef`, the front end's `$v = &$a[$k]` heading the body) over a local:
  `LowerRefs::foreachBindRef` walks by position over the live buffer (length re-read each step: appended elements are
  seen); after the body `ArrayRuntime::REF_NEXT` follows the element `$v` is bound to (a shift moved it: found by scan;
  the body unset it: the position stays when the array shrank). `$v` keeps the last binding (the classic puzzles).
- A by-value foreach whose value variable is a reference stores through it (`refAssign`: co-owned, old value released).
- Kept by-ref params: `RefPlan::keeps` = `Param::$refKept` or a by-ref function's `return $p` (computed natively, plan
  decision 3). The callee's param is a box (`RefPlan::$kept`, not `nonBox`): `ownExpr` hands it out, so `RefCell_` / alias
  / `return $p` by reference take counts on it. Callers pass a box: a local becomes a frame-boxed A name, an element goes
  through `a_ref_box`, a module cell / static prop passes its static box, a cell property its promoted box
  (`RefRuntime::SLOT_BOX`); anything else is refused by name. VivifyRefArgs' `holds` statement (`RefCell_` of a local at
  entry) only boxes the local.
- Not done: non-scoped by-ref foreach over a property / non-local subject (refused), `&...$xs` (M6.9).

**M6.8.**
- By-ref argument of a property: the slot's address (`propSlotAddr`: receiver a non-fresh local, no hook / magic, not
  readonly, the declared class equal to the param's; a cell slot holding a REF answers its box); to a kept param the cell
  slot's box.
- `$r = &$o->p` / `[&$o->p]` on an untyped (cell) property: the slot promoted in place to `cell(REF, box)`; a store into
  the property stores through (`storeProperty`); an element write through a cell property addresses the box
  (`cellPropSlot`); clone shares the reference (its cell retain is the box's); unset of the holders keeps the property.
- A name bound by `$r = &<cell slot>` is a cell local whatever the front end types its stores (`RefPlan::$cellBound`); its
  int / float reads convert (`TO_INT` / `TO_FLOAT`), a string / array / object-narrowed read stays refused (the front end's
  flow typing of a reference is not trustworthy).
- Typed properties: no REF cell (plan decision 5, the narrow option): `&$o->typedProp` stored or bound is refused, a
  transient by-ref arg passes the slot (the param's declared class guarantees the kind). r40 stays refused natively.
  **Superseded by §11** (decision 5 enforced: type sources per box).

**Found on the way (native).**
- A spread into a callee with a by-ref parameter (`inc(...$args)`) compiled to a dynamic call that found no thunk
  ("Call to undefined function inc()", exit 255): now refused by name (`Lower::spreadByRef`, M6.9 builds the binding).
  It surfaced once `ref_element_rc1_shared_on_copy` got past its earlier refusals.
- A typed store into an erased (`vec[unknown]`) buffer that is CELL at run time overwrote a REF slot with a raw word
  and restamped the buffer's hint (`ref_element_string_write` leaked): in a program with REF cells the store boxes and
  goes through `cellSlotSet`.

**Named AOT cases (native, after M6.8):** pass `byref_destructure`, `ref_cell_literal_local`, `ref_element_string_write`,
`ref_return`, `prop_ref_assign`, `ref_cell_property`, `foreach_byref_elements_not_references` (#720's shape),
`foreach_byref_grow_then_read`, `foreach_byref_break`; repros #642 (`local_read_before_later_ref_bind`) and #551
(`unset_reused_ref_name_keeps_value`) give php's output natively (XFAIL on LLVM). Still refused: `ref_cell_walkers`
(`in_array` over a cell array), `refbox_sources` / `ref_element_write_through_ownership` (`new stdClass`, typed props),
`byref_property` (a property of a property), `byref_array_property` (element of a property by ref),
`prop_ref_rebind` (element write through a cell reference), `foreach_byref_live_unset` (a cell subject),
`ref_element_rc1_shared_on_copy` (spread into by-ref, M6.9).

**Stopped.** M6.9 (closures: by-ref captures, `&...$xs`, spreads into by-ref params) touches the closure env drop fn,
`Closure::bind`'s capture copy, the closure views and the thunks, more than its plan estimate; left for its own
session rather than half-landed. M6.11 (lazy-box test fold) not attempted (needs a base-compiler bench comparison).
- `$o->p = &$v` over a property slot that already held a REF stored the new REF cell *into the old box* (store-through
  applied to a rebinding, `property_ref_assign_copies` SIGSEGV): `storeProperty` rebinds on a `RefCell_` value.

**Native tally** (`native_refusals.sh` §1.2 filters, `--run`, 283 cases): pass 58 → 90; wrong 3 → 3 (the same three
non-reference cases; `property_ref_assign_copies` was the fourth until the rebind fix above). Biggest remaining keys:
by-ref closure capture (19, M6.9), `__mir_argc` (15), `__mc_errno` (11), element write through a cell base (13),
`new stdClass` (7).

**Gates** (tree at `133688765`, the spread refusal; the rebind fix after it re-ran plain + `NBE_CHECK=1 -k ref`):
`bin/build` twice, gen1 == gen2 bit-identical; `tests/native` 224/224 with `run.sh`, `--asm`, `--arch x86_64`, `--linux`,
`--linux --arch x86_64`, `NBE_EH_ASSERT=1`, `NBE_OFF=inline`, `NBE_POOL_POISON=1`, `NBE_CHECK=1`, `NBE_CACHE=0`; every
`tools/native_*_test.php` passes, `native_cache_test.php --e2e` PASS; `xfail.sh` 80 XFAIL, 0 XPASS. No shared (non-Native)
code changed, so no LLVM IR proof or AOT LLVM subsets were needed. Bench (`tests/native/bench`, best of 3, load ~25):
acc 0.14, concat 0.12, dispatch 0.09, fib 0.19, list 0.11, mandel 0.43, vec 0.07 s — the bench programs hold no
references, so `Program::$refCells` is off and their code is unchanged apart from the enum release slow path.

## 9. As built: M6.9 (2026-11-19, branch `spike/native-m69`)

One commit (`de877ac1c`): every piece shares the thunk / RefPlan plumbing. No shared (non-Native) code changed, so no
LLVM IR proof was needed; the native-only prelude file `prelude/native/callables.php` gained two helpers (compiled by the
native backend only: no bootstrap step).

| piece | where |
|---|---|
| `use (&$x)`: `RefPlan` makes every by-ref-captured local an A name with a box (frame box; a `global` / `static` / superglobal source keeps its module cell's static box: r31 natively); `closureNew` stores the box with `ref_retain` (a by-ref param that is not a box, a scoped element binding, or a kind mismatch is refused by name) | `RefPlan::scan`, `LowerClosures::closureNew` |
| the body: a capture param with `byRef` is a kept by-ref param (`RefPlan` `$capN`), its address the env word (`closureEntry`) | `closureEntry` |
| env drop fn: `ref_rel_<k>` by the capture's value class (`boxRelFor`: a closure-typed box releases as an object / a cell; also fixes `boxRel` for an aliased closure local); rebind fn (`bindTo`, `Closure::bind`, `->call`): `ref_retain`; view record: kind + 8, `__nat_clo_cap` loads through the box | `closureFunctions`, `cloRebindFn`, `cloView`, `cloCap` |
| a name captured before its first store (`$fib = function () use (&$fib)`): the literal's capture type is the name's first store's (`storedType`), and the body's `unknown` reads of it are retyped (`retypeLoads`) | `closureCallees`, `closureEntry` |
| thunks of by-ref signatures (decision 4): each by-ref param is an A name holding a count on its box: a REF cell argument binds its box, the not-passed mark / a missing optional argument a fresh box of the default, a plain value raises `f(): Argument #N ($p) must be passed by reference, value given` (php's warning, as an Error: the LLVM path's text, `dyn_callback_byref_by_value`). Typed params convert through M6.10's `refConvert`. By-value params read through a REF cell argument | `makeThunk`, `thunkEntry`, `thunkRefArg` |
| compile-time refusal of a user-code dynamic `$f($x)` / `$f($a[k])` / `$f($o->p)` when some thunk of the program has a by-ref param at that position (`dynRefCheck`; prelude / stdlib callers pass values) | `invokeDyn` |
| spreads into by-ref params (functions, methods, static methods): the front end's promotion block (`lowerRefSpread`) runs first, then `__nat_spread_ref($acc, &$xs)` (`$acc[] = &$xs[$k]`) builds the argument array and `__nat_call_arr_ref` hands its packed buffer to the thunk as argv, REF cells included; string keys fall back to `__nat_call_arr`. Demanded only when the spread can reach a user by-ref param (`spreadMayRef`), so other spread programs keep `Program::$refCells` off | `invokeArr`, `spreadByRef`, prelude/native/callables.php, `Routes::DYN_ALL` |
| `&...$xs`: the refusal is gone; the callee's `foreach ($xs as &$x)` over the cell-element pack is the scoped element walk (`foreachArray`; the dynamic-foreach route refused by-ref) | `RefPlan`, `Lower::stmt` |
| by-ref args through cell receivers: `refTargets` answers the instantiated classes' methods for a cell receiver, so `RefPlan` gives the locals S slots / boxes | `LowerRefs::refTargets` |

**Not built / ceilings.**
- By-ref generators (`function &gen()`, `foreach (gen() as &$v)`): they did not fall out (a generator's frame words hold
  values, not boxes; `genWalk` still refuses by-ref returns and parameters).
- A spread into an *invoked closure's* by-ref param (`$cl(...$args)`): the front end makes no references for that call
  shape, so the thunk raises the by-value Error (php binds). A spread of a non-variable (`f(...[&$a[0], 1])`) likewise.
- A dynamic `$f($x)` with a variable argument where a by-ref thunk exists is refused (decision 4), even when `$f` never
  names that function (`byref_retype_forwarding`, `ref_store_dynamic_callee`, `ref_store_property_arg_dynamic_callee`,
  `ref_store_typed_property_arg`, `closure_bindto_erased_receiver`). The upgrade is php's `ZEND_SEND_VAR_EX`: the
  call site hands a REF cell of a boxed cell local.
- A by-ref thunk param the callee keeps (unless it is a cell) or of a typed-element array: no thunk (as before).
- var_dump / print_r of a closure print a by-ref capture's value without php's `&`.
- A closure capturing itself by reference is a cycle (#669): it leaks until a cycle collector exists (both backends).
- `byref_variadic_write` / `byref_variadic_store` / `byref_variadic_foreach_keep` now reach other gaps (a cell local read
  in a `match`, an element reference of a by-value pack param, a by-ref foreach over a property).

**Tests.** `tests/native/ref_closure` (counter outliving its frame, strings, arrays with a copy, global / static / by-ref
param sources, two closures sharing one box, nested by-ref forwarding, recursion through `use (&$fib)`, `bindTo` sharing
the box, unset of the source, 200k-iteration loops with a flat-memory check), `tests/native/ref_variadic` (`&...$xs`,
spreads into function / method by-ref params, a cell-receiver by-ref arg, `call_user_func` of a by-ref function raising
the by-value Error, a by-value callable still called, a 200k-iteration flat check). Both refused on the base compiler.

**Native tally** (`native_refusals.sh --run`): reference-named filters (§1.2, 283 cases) pass 93 → 112, wrong 1 → 1
(`typedef_refine`, not a reference case); closure-named (`-k closure -k capture -k spread -k variadic`, 242 cases) pass
72 → 91, wrong 11 → 11 (the same cases: cycle collection, dynamic spreads of native builtins by name, closure printing).
No case that passed before regressed.

**Gates** (tree `de877ac1c`): `bin/build` twice, gen1 == gen2 bit-identical; `tests/native` 239/239 with `run.sh`,
`--linux`, `--arch x86_64`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1` (encoder, x86_64 isel, inliner, pool and cache untouched);
`xfail.sh` 82 XFAIL, 0 XPASS. Bench (`tests/native/bench`, best of 3): acc 0.13, concat 0.12, dispatch 0.08, fib 0.17,
list 0.11, mandel 0.43, vec 0.07 s, sizes unchanged vs the base compiler (no regression).

## 10. Front-end typing gaps (2026-11-19, branch `spike/native-m6r-fe`)

Two shared-front-end roots behind `unknown`-typed by-ref params (`InferScans::scanCallSiteArrayElems`):
- An omitted by-ref default (`?array &$out = null` called without it) reached the call-site scan as a `null_const`
  argument and conflicted, masking every later site (a cell-floor `$m` included): methods / static / ctor callees kept
  `unknown`. A null at a by-ref param is now no argument (`InferTypes::callArgElemsAt`).
- A by-ref `array` param nothing refines (every site omits it, or a closure: invokes, spreads and callbacks are no
  sites this scan reads) stayed `unknown`. It now rides a cell slot (`byRefArrayFloor`), the slot an untyped `&$p` has:
  it holds the caller's array, the `?array` null and a spread's REF box; callers' locals widen to it (`refArgSlotSink`).
- LLVM: a spread into a known closure handed by-ref params the element VALUE (SIGSEGV, AOT
  `closure_spread_byref_param`); it now binds a REF element's box, else a scratch slot (`emitSpreadFill`'s binding).

LLVM IR changed in 11 AOT cases, each a param `unknown` → `cell` / `vec[cell]` by the rules above; they and the
`ref` / `closure` / `spread` families pass. Native: `byref_default_omitted_static`, `omitted_byref_array_default_released`,
`byref_erased_param_foreign_write` pass; `tests/native/ref_frontend_gaps`.

**Still refused.** `byref_array_retype_method_callees`: `$out !== null` on a `?array &$out` the call sites refine to
`vec[cell]` (native has no null array: M6.10 hands a null cell in as an empty buffer). A spread of a plain array (no REF
elements) into an invoked closure's by-ref param binds a scratch (php makes the elements references: the front end
promotes only for `$o->$m(...$xs)`).

## 11. As built: M6 finish (2026-11-19, branch `spike/native-m6r`)

| piece | commit | what landed |
|---|---|---|
| typed-property references (decision 5, enforcing) | e90434c84 | see "Typed references" below |
| by-ref generators | 4d518fbde (merged d7bb29589) | `generators.md` "References (M6, as built)" |
| front-end typing gaps | 1fae8fc0d (merged 2e5ac0ac4) | §10 |
| by-name refusals | 0cb4e8eaa | see "By-name refusals" below |
| fixes found on the way | e90434c84, 647927aac | Cast typeErr, array_shift tombstone, front-end bool / cell-alias typing |

**Typed references.** §8's narrow option (refuse) is replaced by php's rules:
- **Storage.** `Program::$tref` holds every typed instance property a reference is taken to: `$r = &$o->p`, `[&$o->p]`,
  `$o->p = &$x`, or a by-ref argument to an untyped / kept param. The set includes every class that shares the slot.
  Such a slot is stored as a cell (`slotType` answers a cell, `declSlotType` the declared type), so it can hold a REF
  cell. Typed reads of it convert (`trefRead`). Element writes and by-ref foreach separate its array as a cell slot's.
  A slot the front end itself retyped to a cell (the target of `= &`, `InferScans::scanRefCellProps`) takes its
  declared type from the hint (`trefDeclType`).
- **Type sources.** In such a program every box is 32 bytes. While a box has sources, its magic word is
  `RefRuntime::TYPED_MAGIC`, and word 16 holds the source list `[n, rec…]`, grown by realloc and freed with the box.
  A record is one static `[code, nullable, class ids, "C::$p", type]` per declaring class. Helpers:
  `ref_t_add` / `ref_t_del`; `ref_t_slot` promotes a slot and adds its source; `ref_t_drop` / `ref_t_clone` run on the
  object's drop / clone.
- **Checks.** These run in `prelude/native/refs.php`, php's `zend_verify_ref_assignable_zval` /
  `zend_verify_prop_assignable_by_ref` over the sources:
  - weak coercion, which every source must agree on;
  - "Cannot assign X to reference held by property C::$p of type T";
  - the inconsistent-conversion message;
  - "Reference with value of type … is not compatible with property …";
  - a binding's in-place coercion.
- **Where the checks run.** Every store through a box: an A-name store (`refStore`, `refAssign`, cell `++` / `--`), an
  element REF slot (`cellSlotSet`), a property REF slot (`storeProperty`). Each tests the magic word before it calls.
  For an A name whose `addr` is not a box, the word before the slot is read; the magic is a value no cell, header or
  pointer takes (ponytail). `$o->p = &$x` runs the binding check, then moves the source. A direct store into a slot the
  front end retyped is checked against the slot's own type (`__nat_tref_prop`: the front end coerces only int / float /
  string there).
- **Typed scalar by-ref arguments.** A typed scalar property passed to a by-ref param of another scalar type raises
  php's boundary TypeError ("must be of type string, int given") and the call is not made (`refTypeRefused`).
  A typed-ref slot into a typed param of its own type converts through M6.10's scratch. That write-back is of the
  param's class and is not re-checked (ponytail).
- **Ceilings.**
  - A static box takes no source: a global / static bound to a typed property is not checked.
  - A union-typed or enum-typed property, or a bare `array` (an erased `vec[unknown]`), is not in the set, so its
    reference stays refused.
  - `$r++` past PHP_INT_MAX through a typed int reference raises the assign message, not php's increment message.
  - A fractional float string into an int truncates without php's deprecation.
  - `&$o->p` of an uninitialized typed property does not raise php's "by reference" Error.

**By-name refusals (§7–§9 lists).**
- **Element writes through a cell reference** (`$r = &$o->items; $r[] = 4`). `cellBaseCheck` / `Read` / `Write` take a
  cell A name; its value word owns the cell.
- **By-ref foreach over a property / cell local / cell reference.** The front end now binds a by-ref foreach over a
  property per element too (`LowerFromAst::rebindRefTakenForeach`: a property subject is never scoped; LLVM IR changed
  in 47 AOT cases, mostly the pdo / mysqli preludes, and they and `-k foreach` pass on LLVM).
  - `foreachBindRef` reads the live buffer of any subject (`bindRefSubject`).
  - `elemBox` takes property, static, cell-local, cell-reference and by-ref-pack roots. A pack's buffer is the call's
    temp of REF cells.
- **String / array / object reads of a name bound to a cell slot.** Fixed in the front end: an alias of a cell slot
  (`$r = &$o->untyped`, `&$a[k]` of a cell array) stays a cell (`InferNodes::inferRefAddr` sets `refBoundCell`), so its
  stores box and its reads are the cell, not the last value stored through this name. A name bound only to typed
  properties of one class reads as that class (`RefPlan::$trefType`).
  - LLVM IR changed in one AOT case (`ref_to_static_prop`), which passes.
  - `-k ref` on LLVM: 329 / 329.
- **`in_array`, and one-array `max` / `min`, over a haystack the inline lowering does not take** (cell elements, loose
  compares). These go to `prelude/native/arrays.php` (`__nat_in_array` over the stdlib's `array_search`; `__nat_max` /
  `__nat_min` with php's empty-array ValueError).
- **`byref_variadic_*`:**
  - a cell string offset (`$types[$i]` with a cell key): an int cell's value, else php's TypeError;
  - an element reference of a by-ref pack;
  - by-ref foreach over a property.

  `byref_variadic_foreach_keep`, `_pack`, `_store` and `_write` pass.

**Fixed on the way.**
- Native: a typed sink's string coercion (`TypeCheck::coerceScalar`'s `Cast::$typeErr`) was ignored. A non-numeric
  string stored 0 instead of raising "Cannot assign string to …" (`typed_prop_ref_store_*`).
- Native: `array_shift` after an unset of the head returned the tombstoned element. This also happened on the base
  compiler (case `arr_shift_after_unset`).
- Front end, LLVM-visible: a store through a reference to a typed `bool` property kept the raw scalar. It now takes the
  truth value (AOT case `ref_typed_bool_prop_coerce`).

**M6.11 (lazy-box test fold): measured, dropped.** In a ref-heavy microbench (aliases, a by-ref int param and a swap in
a 30M-iteration loop), the loop has 4 lazy-box `cbnz` tests among about 450 instructions. Each test is one predicted
branch on the hot path, and the three redundant tests after an allocation are in the prologue. Best of 5 the binary
runs 0.25–0.30 s against the base compiler's 0.30 s, at load average 65, so the difference is lost in noise. The plan's
threshold is 5 %, and the fold cannot reach it.

**Tally** (`native_refusals.sh` §1.2 filters, `--run`): before (2f97f2744, 283 cases) 112 pass, wrong 1 (`typedef_refine`);
before the `spike/native-backend` merge (285 cases) 147 pass; final tree (dd9788096, merged with bc436f894) **176 pass**,
wrong 3: `typedef_refine` (not a reference case) and `array_spread_keeps_refs` / `byref_variadic_mixed_spread`, both
wrong on bc436f894 alone too (the async merge lets `[...$xs]` of a cell array compile through `__nat_spread`, which copies
values: php keeps a shared reference element, and a spread into a by-ref pack binds references). No case that passed
regressed. Fixed on the merged tree: `byref_cellify_owned_source_no_leak` (SIGSEGV on bc436f894 and on the base: a
cell-element array stored into a typed-element local was reinterpreted; now `ArrayRuntime::TYPED` converts it, case
`arr_cell_to_typed_store`).

**Gates** (tree dd9788096): `bin/build` clean; `tests/native` 255/255 plain, `--linux`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`;
`--arch x86_64` 250/250 (5 OpenSSL / Rosetta skips); `xfail.sh` 83 XFAIL, 0 XPASS. Bench (`tests/native/bench`, best of
5): acc 0.13, concat 0.12, dispatch 0.08, fib 0.17, list 0.10, mandel 0.44, vec 0.07 s, the same as the base compiler.
LLVM: each shared change was checked with the `dump-llvm-mir` md5 over all AOT cases against the base compiler, and
the differing cases plus the `ref` / `foreach` / `closure` / `spread` families pass on LLVM (counts above and §10).

**Still refused (M6-related).**
- **Element writes:**
  - a nested element write through a cell base (`$q["a"][] = 3` with `$q` a cell; 5 cases);
  - a by-ref argument / reference of an element of a raw-element array property (`byref_array_property`; the front end
    promotes local arrays only);
  - a by-ref argument of a property of a property (`byref_property`: the receiver must stay alive for the call).
- **`new stdClass` (10 cases).** This belongs to another milestone.
- **Spreads:** `[...$xs]` keeping shared reference elements and a spread into a by-ref pack (the two wrong cases above).
- **Dynamic calls:**
  - the decision-4 refusal of a dynamic `$f($x)` where a by-ref thunk exists;
  - `byref_array_retype_method_callees` (§10: native has no null array).
- **Refs and leaks:**
  - by-ref returns of a property slot (2 cases);
  - var_dump's `&` marker;
  - cycle collection (#669).

## 12. As built: M6 residue (2026-11-19, branch `spike/native-m6z`)

| item | status | what landed |
|---|---|---|
| 1. nested element writes through a cell base | done | `$q['a'][] = 3`, `$q['c']['d'] = 4`, `$h->p['k'][] = …` with `$q` / `$q['a']` cells: `cellBaseRead` opens the level walk `elemBox` already did for references (`elemBox(…, open: true)`: every cell level separated out into a frame slot, a REF level deref'd), the leaf store goes through the slot, `elemChainClose` boxes the levels back. `unset($c['a']['b'])` stays refused (the walk vivifies) |
| 2. element references of array properties | done (front end, both backends) | `Module::$refElemProps`: an element of an array property handed to a by-ref parameter (VivifyRefArgs, any callee), `$r = &$o->a[k]`, `return $o->a[k]` from a by-ref function, an element argument of a dynamic call: the property's elements become cells (`scanCellElemProps`). Natively a property / static root element by-ref argument passes its box (`refArg` → `elemBox`, a typed param through M6.10's scratch) |
| 3. by-ref argument of a property of a property | done | `bump($l->a->x)`: the receiver rides a `__bd` temp holding a count until the call returns (`refArg`); `$r = &$l->a->x` / `[&$l->a->u]` promote the slot through the inner object (`propBox`: the box outlives it) |
| 4. by-ref returns of a property / element slot | done | `Program::$cellRet`: a by-ref function returning `$o->p` / `$a[k]` hands out the slot's box (`propBox` / `elemBox`, retained); a typed property becomes a typed-reference slot (`trefMark`), so stores through the binding are checked. Callers read the box as a cell (`derefResult`, `RefPlan::$cellRetBound` with the call's type as `trefType`). Dispatch requires every target to agree |
| 5. reference-keeping spread | done (wrong answers fixed) | `__nat_spread` hands a cell-hinted array to `__nrt_a_spread_c` (php's ZEND_ADD_ARRAY_UNPACK: `elem_dup`, a shared REF stays shared, an rc-1 one unwraps). `array_spread_keeps_refs`, `byref_variadic_mixed_spread` pass |
| 6. var_dump `&` | done | routed to `__nat_var_dump` (prelude/native/printers.php): an element whose REF box has another holder prints `&` (`__nat_elem_ref`); a closure's by-ref captures print it. print_r prints none (php) |
| 7. decision-4 dynamic by-ref refusal | replaced | `$f($x)` where some thunk takes parameter i by reference hands a REF cell of the variable (`LowerClosures::dynRefArg`): a cell local lives in a box (`RefPlan::$dynRef`), an element / property / static gives its box; a typed local or a raw-channel element rides a temp box read back after the call (a target writing another type raises the local's TypeError: the front end typed the name). The thunk binds the box for a by-ref param and reads the value for a by-value one. Internal callers pass values, except `array_walk` (position 0 by reference, php's semantics) |
| 8. typed-reference ceilings | partly | a bare `array` property (code 5) takes references; a global / static bound to a typed property is checked (static boxes carry the source word in a typed-reference program); `$r++` / `$r--` past the int range raise php's increment message (`__nat_tref_step`); a fractional float (string) into an int reference raises TypeError with php's deprecation text (our rule: a deprecation throws). Union / enum typed properties stay refused (a record is one class code; a union needs a list of them) |

**Fixed on the way.**
- `$a = $b[$k] = v` with a cell slot returned the slot's boxed word typed as the value (`storeElement` now answers `assignResult`).
- `isset($c['a']['b'])` over cells raised for an absent outer level (`probeElem` probes each level).
- `array + array` of two array cells trapped (`__nrt_arith`): php's union, cellifying when the hints differ.
- A cell-element array passed to a parameter the front end narrowed to raw non-cell elements of a class `TYPED` cannot convert into (`vec[vec[int]]`, stdlib compiled from source with call-site refinement) read cells as raw words; refused by name.
- Returning a cell local that lives in a box (it went to a dynamic call by reference) moved the plan's count out of a
  box the exit then freed: the caller now takes a retain (`cellReturn`).
- The temp of references a spread into a by-ref pack builds (`__rsp_N`, LowerFns::lowerRefSpread) lived to the end of
  the scope, so every spread element stayed a shared reference (var_dump `&`): natively it is released once the pack
  shares them.

**Still refused / open (M6-related).**
- `unset($c['a']['b'])` through cell levels (the slot walk vivifies the outer level; php creates nothing).
- A dynamic by-ref argument that is a foreach key / value variable or a by-ref param without a box (named refusal).
- A typed local handed to a dynamic call's by-ref target that writes another type raises TypeError (php retypes the
  variable; the front end typed it).
- Union / enum typed-property references (a type record holds one class code).
- A fractional float into a typed int property assigned directly (not through a reference) still truncates silently
  (TypeCheck's coercion); through a reference it throws.
- Cycle collection (#669).
- Not reference work, newly reachable once nested writes compile: `array_intersect_key(...$l)` (a spread call to a
  builtin through a Monomorphize clone name: "Call to undefined function array_intersect_key$mono$p0_vec_cell",
  `array_merge_spread_assoc_keeps_source`); a stdlib function compiled from source whose array param call-site
  refinement narrowed to `vec[vec[int]]` while the caller passes `vec[cell]` (`cow_nested_after_array_map`): refused by
  name now, the root is the front end's call-site element refinement.

**Tally** (the §1.2 name filters, plus `spread`, `var_dump`, `print_r`: 388 `tests/aot` cases, compiled and run
natively; base = 7bde7682d). §1.2 filters (285 cases): 176 pass, 3 wrong → **192 pass, 1 wrong** (`typedef_refine`, not
a reference case). All filters: 216 pass, 12 wrong → 234 pass, 10 wrong (the rest are dynamic-builtin spreads,
`spread_hash_outer_not_from_zero`, closure printing: not reference work). No case that passed regressed. The 76 AOT cases
with a nested element write: 5 → 34 pass, the "element write through a cell base" refusal 44 → 0.

**LLVM.** `dump-llvm-mir` md5 over all 2910 AOT cases against the base compiler: 5 differ (`byref_array_property`,
`byref_method_return`, `foreach_ref_var_captured_by_closure_ref`, `ref_append_prop_listeners`, `ref_elem_append_nested`:
array properties promoted to cell elements); all 5 pass on LLVM; `-k byref_` 149 / 149, `-k ref_` 219 / 219.

**Gates** (tree 17496e965; `spike/native-backend` has nothing newer to merge): `bin/build` clean; `tests/native` 264 / 264
plain, `--linux`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`; `--arch x86_64` 259 / 259 (5 OpenSSL / Rosetta skips); `xfail.sh` 83
XFAIL, 0 XPASS. Bench (best of 5, base compiler in brackets): acc 0.13 (0.13), concat 0.12 (0.12), dispatch 0.08 (0.08),
fib 0.17 (0.17), list 0.11 (0.11), mandel 0.44 (0.44), vec 0.07 (0.08) s. New cases (each fails on the base: refused or
wrong): `ref_nested_cell_write`, `ref_prop_slots`, `ref_prop_of_prop`, `ref_spread`, `ref_var_dump`, `ref_dyn_call`,
`ref_return_addressed`, `ref_typed_more`, `cell_array_union`; the leak-prone ones carry a 200k-iteration flat check.

## 13. As built: M6 last residue (2026-11-19, branch `spike/native-m6y`)

| item | status | what landed |
|---|---|---|
| 1. union / enum typed-property references | done | A typed slot whose hint is a union (`int\|string`, `int\|float`, `Foo\|array\|null`) or an enum (`Suit`, `?Suit`) is a typed-reference slot (`LowerRefs::trefArms`; `trefDeclType` answers a cell for it). Its record has code 7: word 16 points at its arms `[n, record…]`, each arm a record of code 1–6 (an enum arm: code 6 with the enum's class id, which its case singletons carry); the strings are php's display (`zend_type_to_string` order: classes, array, string, int, float, bool; `?T` / `\|null`). `prelude/native/refs.php`: `__nat_tref_ok` answers 1 when an arm takes the value, −1 when a scalar arm may coerce it; `__nat_tref_coerce_r` coerces a union by php's preference (`zend_verify_weak_scalar_type_hint`: int, float, string, bool; an `int\|float` string by its numeric kind); several holders must agree on the coerced value (the existing inconsistent-conversion rule). A typed read of such a slot: a union read is the cell, an enum read the singleton's ordinal (`trefRead`) |
| 2. `unset($c['a']['b'])` through cell levels | done | `cellUnsetElement` probes the outer levels first (`probeElem`: absent / null unsets nothing), tests the outer level's tag (a string raises "Cannot unset string offsets", an object "Cannot use object of type X as array", false the autovivification deprecation as an Error, any other scalar "Cannot unset offset in a non-array variable"), then walks the levels as before. The probe evaluates the keys again, so only side-effect-free keys (locals, constants) are taken; a computed key and a program with ArrayAccess classes (offsetUnset is not dispatched) stay refused by name |
| 3. dynamic by-ref argument of a foreach variable / box-less by-ref param | done | `dynRefArg`: a by-ref param the caller handed no box (`RefPlan::$nonBox`) or a scoped by-ref foreach variable rides a temp box like a plain local, written back through its address after the call (`refPut`, the old value released). Root fix on the way: OwnershipFlow typed a vec's foreach key as a cell (`$at->key ?? cell`; a vec has no key type) while InferNodes types it int, so a borrowed key handed by reference got a cell `own_retain` on an int (`cell vN defined by mov`); a vec key is int now (shared, LLVM IR: see below) |
| 4. typed local retyped by a dynamic by-ref target | documented, message fixed | php retypes the variable. Natively a local's value class is the front end's static type, and the dynamic call's target set is only known at run time (a union of every closure taking the position by reference), so matching php needs a whole-program callable-flow fact the front end lacks; widening every argument of every dynamic call to a cell would de-type every program that has one by-ref closure. The LLVM path refuses the same binding at run time ("cannot bind argument N … initialise it to null first"). Natively the write-back raises `TypeError: Cannot retype $i of type int through a by-reference argument of a dynamic call, string written`; an array / object local is tag-checked too (before, an int written into an array local was taken as a buffer pointer) |
| 5. fractional float into a typed int property / return | done (shared) | `TypeCheck::scalarCast` of a float into an int sink: `floor($t = v) != $t ? throw TypeError("Implicit conversion from float 4.5 to int loses precision") : (int)$t` (`fracCheckedInt`, both backends; the native backend lowers `__mir_throw_type_error`) |
| 6. `cow_nested_after_array_map` | done (shared) | Root: the call-site element scan (`InferScans::scanCallSiteArrayElems`) re-refined a Monomorphize clone's dimension param from a round where the caller's local still had a narrower literal type (`vec[array{e:string}]`), while the clone was cut for `vec[cell]`: a clone's dimension is the key it was cut for, so the scan skips it (`Param::$monoDim`). The case then ran into a native bug: a raw-element array stored into a `vec[cell]` local was stamped CELL by a nested write's slot walk without boxing its words (`refElemRaw` now cellifies first) |
| 7. `typedef_refine`, `spread_hash_outer_not_from_zero` | `typedef_refine` done; the other is spike/native-stdx's | `#[TypeDef]` natively: `$v->prop` is the carrier, a method is a direct call with the carrier as `$this` (as EmitLlvm), and the walk reaches those methods. `spread_hash_outer_not_from_zero` fails on `array_intersect_key(...$l)` through a Monomorphize clone name (a spread to a builtin), the other agent's area |

**Fixed on the way.**
- LLVM (shared emitter): the value of a float assignment expression was the slot's bit pattern typed i64, so a consumer
  converted it as an int: `floor($y = 2.5)` answered 4.6E+18, `($w = $z * 2) + 1.0` likewise. `emitStoreLocal` now
  answers the double (no new instruction: IR text of a statement store is unchanged). AOT case `float_assign_expr_value`.
  Item 5's check (`floor($t = v) != $t`) ran into it.
- OwnershipFlow typed a vec's foreach key as a cell (item 3).
- `refElemRaw` stamped CELL over a typed buffer in a `vec[cell]` local (item 6).
- Native write-back of a dynamic by-ref argument into an array / object local took the payload of whatever cell the
  target wrote (an int became a buffer pointer): tag-checked now (item 4).
- Monomorphize: a clone dimension keyed off a spread argument (`array_intersect_key(...$l)` keyed `p0` as the pack's
  type) is not pinned by `$monoDim`, so the scan still withdraws it (pinning it crashed the LLVM clone).

**Still open (M6-related).**
- A typed local retyped by a dynamic by-ref target raises TypeError (item 4: php retypes; needs a whole-program
  callable-flow fact).
- The dynamic by-ref temp box (a plain local, a box-less slot) is read back after the call: a target that keeps the
  reference (`static $k = &$x`) does not alias the variable afterwards; a write made before the target throws is lost.
- `unset($c[f()]['b'])` (computed outer key) and nested unset in a program with ArrayAccess classes stay refused.
- The fractional check does not cover a float-string into an int sink directly ("2.5" into `int $p` still truncates
  through `Cast::$typeErr`), NaN / INF answer the precision message instead of php's "Cannot assign float", and an
  integral float out of the int range is not checked.
- A union-typed slot's arm list holds classes, enums and the five scalar codes; `false` / `true` / `iterable` /
  `mixed` arms or a DNF type keep the slot out of the typed-reference set (refused as before).
- Cycle collection (#669).

**Tally** (the §1.2 name filters plus `spread`, `var_dump`, `print_r`: 388 `tests/aot` cases, native, `--run`; base =
06692047f). §1.2 filters (285 cases): 192 pass, 1 wrong → **193 pass, 0 wrong** (`typedef_refine`). All filters: 234
pass, 10 wrong → 235 pass, 9 wrong; the nine are spike/native-stdx's (dynamic-builtin spreads,
`spread_hash_outer_not_from_zero`, `array_merge_spread_assoc_keeps_source`) and closure printing
(`var_dump_closure_nested`). No case changed state otherwise except `pdo_fetch_class_ctor_args_var_dump_garbage`
(refused either way: `__mir_throw_type_error` is lowered now, a later `ternary : unknown` refuses it). The corpus has no
case for items 1–4 (none hit those refusals): the native cases below carry them.

**LLVM.** `dump-llvm-mir` md5 over all AOT cases against the base compiler: 436 differ, almost all a dropped
`store i64 0` key-slot init (a vec's foreach key no longer tracked as an owned cell, item 3's root fix), plus the
fractional-float checks and the clone-dimension change; all 436 pass on LLVM (run per case; four that failed in the ad
hoc runner pass under `tests/aot/run.sh`, one was the spread crash fixed in 2b260cdf9). Families on LLVM: `byref_`
149 / 149, `ref_` 219 / 219, `foreach` 92 / 92, `closure` 121 / 121, `spread` 89 / 89, `typed` 81 / 81, `unset` 22 / 22,
`float` 62 / 62, `typedef` 9 / 9. New AOT case `float_assign_expr_value` (LLVM fix).

**Gates** (tree 2b260cdf9; `spike/native-backend` has nothing newer): `bin/build` clean; `tests/native` 271 / 271 plain,
`--linux`, `--arch x86_64`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`; `xfail.sh` 83 XFAIL, 0 XPASS. Bench (best of 5; binaries
the same size as the base compiler's, timings equal within noise at load average 80+): acc 0.15, concat 0.14, dispatch
0.09–0.10, fib 0.18–0.19, list 0.11–0.13, mandel 0.44, vec 0.08–0.09 s, base the same. New native cases (each fails on
the base): `ref_union_enum`, `ref_nested_unset`, `ref_dyn_slots`, `ref_dyn_retype`, `typed_prop_frac_float`,
`cow_mono_refine`, `typedef_refine`.

## 14. As built: §13 "still open" closed (2026-11-19, branch `spike/native-m6x`)

| item | status | what landed |
|---|---|---|
| 1. dynamic by-ref temp box | done | Two holes, two roots. (a) A target that keeps the reference: the front end already holds such a variable in a ref cell (VivifyRefArgs' storing holds), but natively the thunk handed the kept callee a FRESH box: `refEntry` re-bound a thunk's by-ref `__aN` (addressed through the kept call) to a lazy box after `thunkEntry` had bound it to the caller's. `refEntry` skips `kept` names now, so `$inc = $h($n)` with `function (&$x) { return fn() => $x++; }` aliases `$n`. (b) A write the target makes before it throws: the temp box (typed local, box-less slot, raw element) is written back on the exception edge as well (`dynWriteBack(…, silent: true)`: class-checked by tag, a value of another class leaves the variable as it was, since a second exception cannot be raised over the pending one). A native "box for the rest of the frame" promotion was built and dropped: with (a) and item 4 the front end hands every such local over as a cell, so it had no reachable case |
| 2. typed int sinks | done (shared) | `TypeCheck::intSink`: a float or string into an int parameter (`checkArgs`), property or return goes through `__mir_float_int_sink` / `__mir_string_int_sink` (prelude/exceptions.php, both backends; native demand: the `int` keyword, `Routes::constructHelpers`). NaN, INF, a value out of the int range and a non-numeric string raise the sink's own TypeError text (`Cannot assign float to property A::$p of type int`, `f(): Argument #1 ($x) must be of type int, float given, called in … on line N`, `f(): Return value must be of type int, string returned`); a fractional float / float-string raises php's deprecation text (`Implicit conversion from float-string "2.5" to int loses precision`; our rule). Natively the cell boundary (`CellRuntime::floatArg`, every `ARG_INT`) does the same for a cell. A direct store into a typed slot that holds a reference checks the property's own type first (`__nat_tref_prop`: php's "property" message, not "reference held by") |
| 3. union arms | done | `trefArms` takes `false` / `true` (codes 8 / 9: the exact value only; weak mode coerces to them only through a whole `bool`), `iterable` (arms array + Traversable, displayed `Traversable\|array`), interfaces, intersection arms of a DNF type (code 11: word 16 lists code-6 records, every one must match; displayed `(I&J)\|null`) and `false` alone (the front end now types a `false` / `true` hint bool, `LowerTypes::lowerSourceName`; `trefDeclType` routes it to the arm record). `mixed` takes every value: no source. php's coercion order is unchanged (int, float, string, bool) |
| 4. typed local retyped by a dynamic by-ref target | done (shared, narrow) | The front end has the fact after all: `FunctionSignatures::closureRefUnion` (the slots some closure takes by reference). `VivifyRefArgs::holdRefSlots`: a defined local at such a slot of an erased callee holds a ref cell for its frame, so a target writing another type retypes it (php) on both backends. Not in prelude / stdlib code (internal callers pass values), not foreach key / value variables (bound per element: they keep the temp box and the TypeError). Cost: zero for a program with no by-ref closure (the compiler's own `src/` has none: self-host IR unchanged) |

**Fixed on the way.**
- A known-closure call whose body returns a cell the front end typed (`return $x++` over a by-ref capture) refused
  ("invoke result cell as : int"): unboxed with php's check now (`invokeResult`).
- NBE_CHECK double free in typed references (pre-existing): a store through a reference to a string-armed slot (`?string`, `string|true|null`) of a value read from a local (`$r = $v`, the foreach variable) coerced in place: `trefCall` wrote the coerced string into the LOCAL's register, which later dropped it a second time. The three sinks that hand over a value they do not own copy it into a fresh vreg first (`trefCopy`: `refStore`, the property store, `cellSlotSet`).
- Expectations changed by the int-sink rule: native `cell_params` (2.9 into `int`), `cell_union_overflow` (1.5 into an
  int return), AOT `float_arg_to_int_param_forms` (2.7 into `int`) now expect the TypeError.

**Still open (M6-related).**
- A foreach key / value variable retyped through a dynamic by-ref target still raises TypeError (item 4 excludes it).
- A named function called through a string (`$f = 'name'; $f($i)`) that writes another type into a typed local: the
  string-callee branch holds only storing callees (php retypes; TypeError here).
- On the exception edge a temp box whose value changed class (or a BIGINT / boxed denormal) is not written back.
- LLVM: a cell carrying a float into an int parameter reads it as 0 (`f($v)` with `$v` untyped 2.0): the cell
  channel is not self-describing there; native is right. Not reference work.
- `unset($c[f()]['b'])` (computed outer key) and nested unset with ArrayAccess classes; cycle collection (#669).

**Tally** (the §1.2 filters plus `spread`, `var_dump`, `print_r`, native `--run`; the set is now 416 cases: other
branches added cases since §13's 388): 235 pass, 10 wrong. The wrong list is §13's nine (spike/native-stdx's
dynamic-builtin spreads, `spread_hash_outer_not_from_zero`, `array_merge_spread_assoc_keeps_source`,
`var_dump_closure_nested`) plus `byref_erased_array_param_overwrite`, a peak-memory leak check that passes run alone
(load-sensitive under the parallel tally). The corpus has no case for items 1, 3; the native cases below carry them.

**LLVM.** `dump-llvm-mir` over all 2911 AOT cases against the base compiler, function bodies compared with the two new
prelude helpers left out (they are linked into every module): 15 differ (the int-sink calls and the ref-cell holds:
`byref_untyped_dynamic_callable`, `closure_bindto_erased_receiver`, `closure_byref_cell_local`,
`closure_return_type_not_coerced`, `dyn_closure_byref_het_array_local`, `erased_invoke_shared_helper`,
`float_arg_to_int_param[_forms]`, `invoke_erased_nested_call_arg`, `numeric_string_to_int_param_not_converted`,
`ref_store_typed_property_arg`, `return_float_to_int`, `scalar_sink_coercion`, `superglobal_byref_invoke`,
`typed_int_property_rejects_non_numeric_string`); all pass on LLVM. New AOT case `dyn_byref_closure_retype`.
New native cases (each fails on the base): `typed_int_sink`, `ref_union_arms`, `ref_dyn_sound` (its foreach variable
exercises the exception-edge write-back); `ref_dyn_retype` now expects php's output.

**Gates** (tree = this branch merged with `spike/native-backend` 4d6a50b1b): `bin/build` clean; `tests/native` 279 / 279
plain, `--linux`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`; `--arch x86_64` 272 / 274 + 5 OpenSSL skips: the two failures are
`obj_arrayobject_cell` / `obj_reflection` from spike/native-objx (they link OpenSSL, which has no x86_64 slice on this
Mac, and lack the `// @nbe-openssl` mark); `xfail.sh` 83 XFAIL, 0 XPASS. Bench (best of 5, base compiler the same):
acc 0.13, concat 0.12 (0.13), dispatch 0.09 (0.08), fib 0.17, list 0.11, mandel 0.44, vec 0.07 s; sizes equal.

## 15. As built: §14 "still open" closed (2026-11-20, branch `spike/native-m6y`, round 4)

| item | status | what landed |
|---|---|---|
| 1. foreach variable / string-named callee retyped through a dynamic by-ref target | done (shared, both backends) | `VivifyRefArgs::holdRefSlots` takes the slot mask as a parameter. A string callee (`$f = 'name'; $f($i)`) holds the defined locals at `fnRefUnion`'s slots (the by-ref params of every user function a string can name: no closures, no instance methods, no prelude / stdlib); an erased callee holds `closureRefUnion \| fnRefUnion` (it may hold a function name). A by-value foreach key / value variable is no longer excluded: `rebindForeachVars` makes the loop bind a fresh local (`__fe_rk` / `__fe_rv`) and the body's first statement stores it into the held variable, so neither backend binds a loop variable through a box (both did it wrong: LLVM read the object words as floats, native over-released). A typed by-value parameter held this way is boxed into its cell slot at entry first (as a by-ref capture of a parameter is; native refused it). A by-ref foreach variable stays out (it is rebound to the element slot). Internal code is recognised natively too: the stdlib / prelude/native unit a native compile takes from source (`StdlibSource::owns`, shared with `Lower::internalFn`), the closures internal code creates, and `.sig` externs (no body) are neither holders nor in `fnRefUnion`. Cost: zero for a program without a by-ref closure or a by-ref user function; else only at the dynamic call sites with a local in such a slot |
| 2. exception-edge write-back of the temp box | done (native) | `dynFits` runs the normal edge's conversion (`ARG_INT` / `ARG_FLOAT` / `ARG_STR`: a BIGINT, a boxed denormal, a coercible scalar) with the pending exception taken aside; a value the variable cannot hold raises the same retype TypeError, which takes the pending exception as its `previous` (`ObjectRuntime::MERGE`, `dynRetypeMerge`) and becomes pending, the variable left as it was. No silent skip remains. The walk reaches `__mc_finally_chain` (MERGE's body) for any dynamic call in user code; `Routes::DYN` demands it |
| 3. LLVM: an untyped cell holding a float into an `int` parameter / property / return | done (LLVM emitter) | `__mc_co_int_slow`: an untagged word with exponent bits is a double (`__manticore_tagged_to_double`, so a boxed denormal decodes) and goes through `__mir_float_int_sink` with a fourth message (`…, float given`): integral → the int, NaN / INF / out of range → TypeError, fractional → the deprecation text (our rule). An untagged word with exponent 0 keeps the plain unbox (a raw int word still reaches cell slots). Fixes #721 and its return twin #743 (repros promoted) |
| 4. nested unset: computed key, ArrayAccess | done (native) | `unsetLevels` evaluates every computed key once, up front, outermost first, the target's own key last (php delays the fetches: all keys run before any `offsetGet`), into synthetic locals (`\0ukey`). A cell root is class-tested first (null unsets nothing, a scalar raises php's Error; the probe used to answer "absent" for an int root). In a program with ArrayAccess classes an object level is probed with `offsetGet` alone (php's FETCH_DIM_UNSET; `unsetViaObj`), an object at the outer level gets `offsetUnset` (another object: "Cannot use object of type X as array"), and an array an `offsetGet` answered is a temporary: unsetting in it changes nothing. `unset($c[k])` (one level) keeps `cellOffsetUnset` |

**Still open (M6-related).**
- php notices "Indirect modification of overloaded element of X has no effect" when a nested unset goes through an
  array an `offsetGet` answered; natively nothing is printed or thrown (a notice, not a warning).
- A string root with an integer outer key: php raises "Cannot use string offset as an array"; natively "Cannot unset
  string offsets" (the level message). Intermediate levels of a 3+-level unset that are scalars still read as absent.
- A box-less by-ref param / raw element written another class by a dynamic by-ref target raises TypeError (php
  retypes); now also on the exception edge, chained to the pending exception.
- LLVM: `tests/aot/repro/crash/arrayaccess_erased_nested_unset` (nested unset through an erased ArrayAccess receiver) still
  crashes there; natively the same shape answers php (`ref_nested_unset_more`).
- Instance methods called through an array callable (`[$o, 'm']($i)`) are not in `fnRefUnion` (an array callee holds
  only storing slots).
- Cycle collection (#669).

**LLVM.** `dump-mir` over all 2915 AOT cases against the base compiler (0582caebc): 8 differ, the new holds and
loop rebinds of item 1 (`cell_promoted_string_no_leak`, `closure_dyn_byref_gate_object_arg`,
`dyn_byref_foreach_named_retype`, `dyn_name_call_extra_args`, `dyn_name_call_outlined`, `dynf_default_arity`,
`static_array_elem_no_leak`, `ws_protocol_errors`); all pass on LLVM. `dump-llvm-mir` differs in 2910 of 2915: item 3's
change is in `__mc_co_int_slow`, which prelude code puts in nearly every module (one cold block, the
`__manticore_tagged_to_double` runtime, a fourth message constant); no function body outside it changes. Families on
LLVM: `ref_` 222 / 222, `typed` 81 / 81, `float` 64 / 64, `unset` 22 / 22, `byref` 158 / 158, `foreach` 93 / 93,
`closure` 122 / 122. New AOT cases `dyn_byref_foreach_named_retype`, `dyn_byref_param_retype`, `cell_float_to_int_sink`;
repros promoted: `float_cell_to_int_param` (#721), `cell_to_int_return_coercion` (#743).

**Gates** (tree = this branch merged with `spike/native-backend` 7f6d28682): `bin/build` twice, the second generation
byte-identical to the first; `tests/native` 293 / 293 plain, `--linux`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`; `--arch x86_64`
282 / 282 + 11 OpenSSL skips; AOT on the final binary `ref_` 222, `typed` 81, `float` 64, `unset` 22, `dyn_byref` 4, `cell_to_int` 2, `cell_float` 6, all pass; `xfail.sh` 82 XFAIL, 0 XPASS, 3 skip (two XPASS promoted above). New native cases (each fails on the base: refused or wrong): `ref_dyn_foreach_named`,
`ref_dyn_param_retype`, `ref_dyn_exc_edge`, `ref_nested_unset_more`.

## 16. As built: §15 "still open" closed (2026-11-20, branch `spike/native-m6z`, round 5)

| item | status | what landed |
|---|---|---|
| 1. box-less by-ref param / raw element retyped by a dynamic by-ref target | done (shared, both backends) | Closed at the root in `VivifyRefArgs`, no TypeError left. (a) A by-ref param that sits at a dynamic call's by-ref slot (`holdRefSlots`' mask) is a *storing* param in `computeRefStoring`'s fixpoint (the target may keep it or write another type): its callers hold the argument local in a ref cell and hand the box (natively `RefPlan::keeps` via `refKept`), transitively through forwarding by-ref params; the param binds a box of a cell, so a string written into `int &$p`'s caller variable retypes it (php). (b) An element argument at such a slot is marked `refStored`: its array (local root: `collectRefElemBases`; property root: `findRefElemProps`) becomes a cell channel and the target binds the element's REF box. The fixpoint now also runs when only a dynamic slot union is non-zero. Cost: zero for a program with no by-ref closure / function / method; else only the params / arrays that reach such a slot. The round-4 native write-back (temp box + retype TypeError) stays for what no longer reaches it. `ref_dyn_exc_edge` now expects php's retype on the exception edge |
| 2. array callables of instance methods | done (shared) | `VivifyRefArgs::$methRefUnion`: the by-ref argument slots of every user instance method (`$this` excluded). An array callee (`[$o, 'm']($i)`, `$cb = [$o, 'm']; $cb($i)`) holds `fnRefUnion \| methRefUnion` (static methods are in `fnRefUnion`); an erased callee adds `methRefUnion` too (it may hold an array). Natively the front end's array-callable dispatch (`is_string ? … : $o->m(…)`) is a discarded cell conditional the plan does not own: lowered as two statements (`Lower::stmtInner`). LLVM already answered php; native refused (`ternary : cell`). `call_user_func([$o, 'm'], $i)` passes values (php warns and passes a copy) — unchanged |
| 3. nested unset messages | done (native) | An `offsetGet` answer that is not an object at a level of a nested unset raises `Error: Indirect modification of overloaded element of C has no effect` (php's notice; our rule: it throws), class of the container (`cellOffsetProbe`). Every fetched container is class-tested in the probe (`LowerCells::$unsetFetch`): null unsets nothing, a scalar raises "Cannot unset offset in a non-array variable", false the deprecation, an object without ArrayAccess classes "Cannot use object of type C as array", a string php's FETCH_DIM_UNSET text: an integer / integer-led key "Cannot use string offset as an array", any other "Cannot unset string offsets" (`unsetStrFetch`, run-time keys through `CellRuntime::STR_NUM`); the outer level keeps "Cannot unset string offsets". The root special case is gone (the probe covers it). A level of an object the front end typed (`$o['z']['k']`, `obj<Outer>`) goes through `offsetGet` too (refused before); the walk below it is unreachable (an array answer raised) and not emitted. The `$via` skip of round 4 is dead and removed |
| 4. LLVM crash `arrayaccess_erased_nested_unset` (#771) | done (LLVM emitter), repro promoted | `EmitLlvmObjects::emitUnsetLevelGuards`: a nested unset with an erased (cell / unknown local) or typed-object container class-tests each container before the array walk, as native: array goes on, null to the end, object through `emitUnsetObjChain` (each level `instanceof ArrayAccess` else php's Error, `offsetGet` that must answer an object else the overloaded-element Error, then `offsetUnset`; the answers released), string / false / scalar php's Errors. Only for side-effect-free keys (each guard reads the levels again); `ArrayObject` / `ArrayIterator` typed roots keep the old in-place walk (php modifies their storage) |

**Still open (M6-related).**
- LLVM: a string container fetched with a key read at run time answers "Cannot use string offset as an array" for every key (native tests the integer lead); a computed key in a nested unset skips the guards (old walk).
- A float / bool / null key into a string container: php warns "String offset cast occurred" before its Error; both backends raise only the Error.
- Native: a nested unset through an `ArrayObject` held in a cell raises the overloaded-element Error (php modifies the storage in place; before it silently did nothing). A nested unset under a typed array of objects (`$w['x']` typed `obj<Box>` from a literal) is refused natively (`array_access : obj<Box>`); `$this->d[$o] ?? null` with a typed assoc property refused (`nullcoalesce : assoc`) — not reference work.
- Cycle collection (#669).

**LLVM.** `dump-mir` / `dump-llvm-mir` md5 over all 2922 AOT cases against the base compiler (505b1b9ba): 7 / 30 differ — the new holds (`dyn_byref_boxless_retype`, `erased_invoke_shared_helper`, `foreach_iterator_refcell_locals`, `ds_reified_claim_routes`), the new unset cases, and the level guards in prelude bodies with erased nested unsets (curl, lazy objects, WeakMap, `array_unset_separates`, `unset_nested_absent_parent_vivifies`, `lvalue_index_once`, static-prop / obj-compare cases); all 30 pass on LLVM. New AOT cases `dyn_byref_boxless_retype` (fails on the base: LLVM refused the binding at run time), `dyn_byref_array_callable`, `unset_nested_erased_aa`, `unset_nested_levels_aa`, `unset_nested_levels_scalar` (LLVM segfaulted on all three); repro promoted: `arrayaccess_erased_nested_unset` (#771).

**Gates** (tree 12d3c29de = this branch merged with `spike/native-backend` 00a7fe19f): `bin/build` three generations, the third byte-identical to the second; `tests/native` 321 / 321 plain, `--linux`, `--arch x86_64` (OpenSSL cases skipped), `NBE_EH_ASSERT=1`, `NBE_CHECK=1`; AOT on the final binary `ref_` 224, `byref` 160, `dyn_byref` 6, `unset` 26, `arrayaccess` 14, `callable` 46, `foreach` 93, all pass; `xfail.sh` 81 XFAIL, 0 XPASS, 3 skip (#771 promoted). New native cases (each fails on the base: refused or wrong): `ref_dyn_boxless_retype`, `ref_dyn_array_callable`, `ref_nested_unset_levels`, `ref_nested_unset_scalar`, `ref_nested_unset_erased_aa`.

## 17. As built: §16 "still open" tail (2026-11-20, branch `spike/native-res`)

| item | status | what landed |
|---|---|---|
| LLVM run-time key into a string level | done (LLVM emitter) | `emitUnsetStrFetchRt`: a string / cell key read at run time tests the integer lead (`@__mir_str_int_lead`, an IR scan emitted on demand: whitespace, sign, digits within int64, no `.digit` / exponent after — the same rule as `intLeadRe`); an int cell keeps "Cannot use string offset as an array", a string answers per the scan; a float / bool / null cell key raises the first (as native, no "String offset cast" warning) |
| LLVM computed keys skip the guards | done (LLVM emitter) | a nested unset evaluates each computed key once, root level first, into `preEvalNodes` (temps released after the unset); `emitUnsetLevelGuards` takes pre-evaluated keys, so the guards and the walk read the same registers |
| native: nested unset under a literal-typed array of objects (`array_access : obj<Box>`) | not reproducible | the shapes tried (`$w = ['x' => new Box]` local, captured, typed `array<string, Box>` param, computed key) compile natively and print php's output on the base (d644dc81c); what still refuses is an erased `array $w` param (`unknown`, see stdlib.md §12 residue) |
| native: `$this->d[$o] ?? null` on a typed assoc property (`nullcoalesce : assoc`) | done (native) | `coalesceObj` takes array elements; `?? null` boxed into a cell (a `mixed` return) answers null for an absent key; a raw array result with a null default stays refused (native `[]` is the null pointer) |

**Still open (M6-related).** A float / bool / null key into a string container: php warns "String offset cast
occurred" before its Error; both backends raise only the Error. Native: a nested unset through an `ArrayObject` held
in a cell raises the overloaded-element Error. Cycle collection (#669).

**LLVM.** `dump-llvm-mir` md5 over all AOT cases against the base compiler (d644dc81c): the unset changes alter `unset_nested_erased_aa`, `unset_nested_levels_aa`, `unset_nested_levels_scalar` (and the new `unset_nested_string_runtime_key`, which fails on the base: every run-time key answered "Cannot use string offset as an array", the computed key skipped the guards); all pass. A string level the front end typed (`['a' => 'hello']`) is now guarded too (it was neither tested nor walked as a string).

## 18. As built: by-ref foreach over a computed name (2026-12-27, branch `fix/ndef-cells`)

php makes the property itself a reference while `foreach ($o->$n as &$v)` runs. Native lowers it that way:

- **Front end** (`LowerStmts::lowerForeachDynRef`, native only): `$t = &$o->$n; foreach ($t as &$v) …; unset($t)`, `$t` =
  `__fe_dref_N`, unset before a `break N` / `continue N` that leaves the loop. The base of an index chain (`$o->$n['k']`)
  is replaced the same way; `self::${$n}` binds through a name chain of `RefAddr_`s (`lowerDynStaticRef`). Always bound
  per element, so a leftover `$v` stays a reference. A temporary subject (literal, `$b = $a`, a cast) is copied to a local.
- **Element channel**: a property the name may reach and whose hint admits an array holds cells
  (`VivifyRefArgs::bindDynProp` → `Module::$dynRefProps`); the runtime's own classes and properties the function may not
  see are left alone.
- **Slot box** (`LowerRefs::dynPropBox`): a class switch, one arm per name: promote the slot to a REF box, php's Error for
  readonly / hooked, else the bag element.
- **Copies**: `clone`, `(array)$o` and `get_object_vars` copy a property reference nobody else holds as its value
  (`ArrayRuntime::ELEM_DUP`). `var_dump` of an object prints php's `&` for shared references, properties included (not the
  property itself of a class with a maybe-uninitialized typed property: its generated arm reads the slot by name).

**Still open.** `$c::$s` (class in a variable) and `foreach ($p->r() as &$v)` over a by-ref method result lose the writes on
both backends. `$r = &$o->$n` still copies (#979).
