# Native backend: references

Status: steps 0, 0d and 1–6 built (branch `spike/native-refs`, 2026-11-17; see "As built" at the end); M6.1–M6.5 and M6.10 of `references-m6-plan.md` built (2026-11-18/19: by-ref method / constructor args and returns, static props as static boxes, boxes of cells, cell-to-typed by-ref argument conversion); M6.6–M6.8 (REF cells, 2026-11-19) and M6.9 (closures, `&...$xs`, spreads and thunks, 2026-11-19) built; M6.11 open. Scope: every PHP `&` in `src/Compile/Native`
(MIR → LIR → optimizer → RangeScan → Isel → Mach-O). Companions: `backend.md` (LIR, optimizer
rules, shared ownership), `objects.md`, `exceptions.md`, `cells.md` (reconciled in §8: its
§2.6 reserves nibble 9 for this doc, its C4 / C7 steps are this doc's step 7). The rule this doc applies is the LLVM path's
(`docs/design/reference-cells.md`): **a reference must agree with its target's representation**.
Binding rule as everywhere: no LLVM, no fallback; a form not covered is refused, naming the node.

Today native refuses every reference: `Lower::lowerFunction` rejects `$p->byRef`
(`Lower.php:254`), `LowerArrays::foreachArray` rejects `$fe->byRef` (`LowerArrays.php:681`),
and `RefAlias_` / `RefBind_` / `RefAddr_` / `RefCell_` / `StaticLocalDecl_` fall into
`rejectNode`.

## 1. Inventory: MIR forms and the LLVM lowering

| form | MIR | LLVM lowering (file:line) | LLVM storage |
|---|---|---|---|
| `$y = &$x` (locals) | `RefAlias_(target, source)` `Nodes.php:982` | `emitRefAlias` `EmitLlvmObjects.php:3977`: shares the source's alloca; over two boxed names `emitRefAliasBox` `:4042` (retain source box, release target's, copy box ptr) | alloca, or frame box when `LocalSlots::aliasBoxNames` `LocalSlots.php:176` |
| `$r = &f()` | `RefBind_(target, call)` `:1002`; callee `FunctionDef::$returnsByRef` | `emitRefBind` `:4067` (`rawRefCall`: the call answers an ADDRESS, `$r` becomes a refLocal); callee `emitReturn` `EmitLlvmModule.php:3022` returns `byRefAddrOf(v)` | raw address |
| `$r = &$o->p` / `&$a[k]` | `RefAddr_(target, lvalue)` `:1024` | `emitRefAddr` `:4092`: cell-channel element → `elemRefBoxAddr` `:4289` (promote to box, frame co-owns via `elemRefBoxes`); else `byRefAddrOf` address alias; unaddressable → silent VALUE COPY | box or raw address |
| `[&$x]`, holder-kept args | `RefCell_(src)` `:1056` (also synthesised by `VivifyRefArgs.php:463` for `holds`) | `emitRefCell` `:4174`: `cell(REF, box)`; local source → frame box (`refCellTargets`, `emitRefCellBoxes` `EmitLlvmModule.php:2150`); element → `__mir_array_ref_box*`; property → `__mir_ref_promote_slot`; raw by-ref param → `__mir_ref_fresh` COPY | box |
| by-ref param | `Param::$byRef` `Param.php:38` | caller `emitByRefArg` `EmitLlvmCalls.php:6335` → `byRefAddrOf` `EmitLlvmLocals.php:1705/1751`; repr mismatch → scratch slot + write-back `emitByRefCellBox` `:5264`; callee: `refLocals`, store `refParamOverwriteIr` `EmitLlvmLocals.php:1396` | raw address |
| by-ref foreach | `Foreach_::$byRef` `Nodes.php:1434`, `$bindRef` `:1492`, `LiveByRefLoop` | `emitForeach` `EmitLlvmControl.php:1476`: `$v` is a COPY, written back by key each step (`:2039`) and after every body statement naming it (`liveByRefSyncIr` `:2104`, `liveByRefWriteBackIr` `:2135`) | value copy |
| `global $x`, `static $n` | `StaticLocalDecl_(name, cell, guard, init)` `Nodes.php:810` (globals: `LowerFromAst.php:4225`, `LowerStmts.php:939`; superglobals `LowerSuperglobals.php:105`) | `LocalSlots::collectStatics` `:304` → `globalBacked`; once-init `emitStaticLocalDecl` `EmitLlvmObjects.php:3940`; store `globalCellOwnIr` `EmitLlvmLocals.php:1501` | module global word |
| `use (&$x)` | `Closure_::$captureByRef` `Nodes.php:1177` | `emitClosure` `EmitLlvmCalls.php:350` packs the box ptr; frame boxes `EmitLlvmModule.php:1352`; captured by-ref PARAM → `boxCapturedByRefParamIr` `:1985` (box + write-back on every exit) | box |
| `&...$vars` / spread into by-ref | `Param::$refPack` `Param.php:33`; `LowerFns::lowerRefSpread` `LowerFns.php:1210` | pack of REF cells | box per element |
| `&` arg element stored by callee | `ArrayAccess_::$refStored` `Nodes.php:1681` | element promoted, box handed over | box |
| `unset($ref)` | `Unset_` | `emitUnset` `EmitLlvmObjects.php:7830`: alias → restore own slot; boxed → fresh box; global → `unsetBound` flag | — |

**Which locals become boxes** (LLVM, per function, `LocalSlots`): `refCellTargets` = `RefCell_`
local sources ∪ `aliasBoxNames`, closed over `RefAlias_` pairs (`closeRefCellsOverAliases` `:124`);
`byRefCaptured` (`:279`); `elemRefTargets` (`:361`). `VivifyRefArgs::computeRefStoring`
(`VivifyRefArgs.php:229`) marks by-ref params a callee KEEPS (stores, aliases, captures, forwards
to a keeper), fixpoint over the module, conservative for dispatch; the caller's local at such a
position becomes a `RefCell_` target. `InferNodes::collectRefCellLocals` retypes all of them to
`cell`. `OwnershipFlow::collectExcluded` (`OwnershipFlow.php:1055`) takes every reference-bound
name OUT of the flow; their retain/release is decided by the emitter.

**Cost model (LLVM):** by-ref arg = alloca address (free; mem2reg loses the local); frame box =
`__mir_ref_new` (malloc) in the prologue + release on every exit; element box = promote + REF tag
on every later read of that array; property box = `__mir_ref_promote_slot`; foreach by-ref =
write-back per step and per body statement.

**LLVM-path behaviour NOT to copy** (php is the oracle; all measured on this tree):

| shape | php | LLVM | status |
|---|---|---|---|
| `foreach ($a as &$v){} foreach ($a as $v){}` | `1,2,2` | `1,2,3` | unfiled (no repro yet) |
| `foreach ($b as &$w) {…} $w = 99;` | `2,4,99` | `2,4,6` | unfiled — `$v` is not left bound to the last element |
| `foreach ($a as &$v){} $b = $a; $b[2] = 9; echo $a[2];` | `9` | `3` | unfiled |
| `foreach ($a as &$v) { $b = $a; $v = 9; }` | `9,9 9,9` | `9,9 9,2` | unfiled |
| `array_shift` / `array_unshift` in a by-ref foreach | element-tracking | key-tracking | #41 |
| fresh object per element in by-ref foreach; store into `$v` keeps old object | | | #72, #549 |
| a later `$x = &$a[$k]` in a loop body changes an earlier read | | | #642 |
| `unset($r)` of a name later rebound by `=&` | | leaks | #551 |
| stored ref to a typed / raw by-ref param is a COPY | shared | stale / corrupt | #344, #349, #351 |
| holder analysis misses (inherited ctor, FCC, spread, property via dynamic callee) | | plain address | #352, #353 |
| COW through a BORROWED name (`mixed` param) steals the owner's count | | under-count | rule in memory note; fixed per-site |
| unaddressable `RefAddr_` | reference | silent value copy | `emitRefAddr` fallback |

Native must be correct on each by construction or refuse. The first four share one root: the
element never becomes a reference. Owed by whoever lands step 7: a repro + issue per row
(AGENTS.md "Reporting a bug").

## 2. Native representation

### 2.1 Three storage classes for a local name

`Native\RefPlan` (new, per function, pure function of MIR + `Module`) classifies every name:

| class | when | value lives | name holds |
|---|---|---|---|
| **V** plain | default | vreg (today) | the value |
| **S** spilled-for-call | passed to a by-ref param that is NOT kept (`Param::$refKept`, §9 step 0), and in no row below | vreg; copied to a frame slot only across that call | the value |
| **A** addressed | by-ref param; `RefAlias_` endpoint; `RefAddr_` / `RefBind_` target; `RefCell_` source (incl. VivifyRefArgs `holds`); by-ref capture; non-scoped by-ref foreach var (§3.5); global-backed (`StaticLocalDecl_`) | memory: box value word, caller's slot, element, property slot, module box | `addr` vreg (pointer to the value word) + `own` vreg (box this frame holds a count on, 0 = none) |

Union rule (`closeRefCellsOverAliases` precedent): any name in a `RefAlias_` pair with an A name is
A. A name never changes class within a function.

**S is copy-in/copy-out, sound because the callee cannot keep the address**: before the call
`st v, [fslot]`; after it `v = ld [fslot]` — emitted immediately after `call` and BEFORE its
`chkexc`, so an in-frame handler sees what the callee wrote before throwing (php: it does). The
local owns whatever the slot holds afterwards — exactly OwnershipFlow's `refArgIn` model for a
non-excluded by-ref arg (`OwnershipFlow.php:1154`). No other code can reach the slot during the
call: a V/S local is unreachable from any callee. Cost: one `st` + one `ld` per by-ref call; the
local stays in a register everywhere else (better than LLVM, where the alloca escapes for the
whole function).

**A is always-through-memory.** Every `LoadLocal` = `ld [addr]` (`ldf` for float), every
`StoreLocal` = the container-slot store of §4. No register caching of an A value in this design
(ceiling: a later load-forwarding pass under the §6 alias rules). Consequence for RangeScan: an
A value never lives only in a register, by construction — it has no value vreg; `addr`/`own` are
ordinary X vregs (pointers), spilled like any other. Nothing in `RangeScan` changes.

### 2.2 Box layout and the static box

Heap box exactly `MemoryAbi` (`MemoryAbi.php:249-261`): `[REF_TAG_MAGIC @REF_MAGIC_OFFSET,
value @REF_VALUE_OFFSET, rc @REF_RC_OFFSET]`, `REF_BOX_BYTES`, `data = base - REF_MAGIC_OFFSET`.
The pointer every holder keeps is `data`, so **a box pointer is also a valid value-slot address**
(`value` at offset 0): one by-ref ABI serves boxes and plain slots.

**Header** (`RefRuntime::header`): `REF_TAG_MAGIC | kind << 4 | typed`. It says what the value word holds.

| bits | |
|---|---|
| 0 | typed: the box carries type sources (`ref_t_add` sets it, `ref_t_del` of the last one clears it; the kind stays) |
| 1-3, 32-63 | the magic |
| 4-6 | kind: `c` 0, `i` 1, `f` 2, `b` 3, `s` 4, `a` 5, `o` 6 (`b`: machine class `i` of a bool type) |
| 8-31 | reserved, 0 |

A test of the header masks the rest off (`RefRuntime::HDR_MASK`, `typedTest`); never compare the whole word. A creator
names the kind (`ref_new` a cell, `ref_new_<k>` a raw value, `RefRuntime::creator`). A static box's kind is the type the
whole program gives the cell (`LowerObjects::staticBoxKind`), not its first user's: workers and libraries lay out the same
bytes. Every read and write of a value word goes through `boxLoad` / `boxStore` / `boxValueAt` with the kind's class; under
`NBE_CHECK` those and the box's free trap when the header names another kind. The word before a plain slot or element is no
header and passes. Cell-class helpers of the runtime (`RefRuntime::load` / `store`) do not trap.

**Module cells become static boxes.** Every global-backed word (`global`, `static`, superglobal,
and static properties — today `nrt_g_*` in `__DATA,__data`, `LowerObjects::globalSym`) is laid
out as a box in `__DATA,__data`: `[header, default, REF_RC_STATIC]`; the name's `addr` =
`adr nrt_g_<x>` + `-REF_MAGIC_OFFSET`. Then `&$global`, `&C::$p`, `return $static` by ref and a
by-ref capture of a global all hand out a genuine box, and the LLVM leftover "static-prop source"
does not exist natively. `REF_RC_STATIC` = new append-only `MemoryAbi` constant (proposed `0`: a
live heap box never has rc 0, so the value is unambiguous); retain/release skip it. Static-local
once-init guard: separate `__bss` word `nrt_gg_<x>` (MIR `StaticLocalDecl_::$guard`).

**Box value representation** = the MIR type of the names bound to it (one function → one kind
per name, native rule). MIR already makes all holders of one box agree (`InferNodes::
collectRefCellLocals` retypes ref-cell names to `cell`; `Monomorphize` specialises by-ref params to
the caller's slot type). Native **verifies, never converts**: at each binding (by-ref arg, alias,
capture, `RefCell_`) source kind ≠ target kind → refuse. There is no native scratch-slot
conversion (`emitByRefCellBox`, LLVM cause A in reference-cells.md) at a *binding*; **M6.10** added it at a by-ref
*argument* only: a cell slot (cell local, cell reference, cell element) handed to a typed by-ref param goes through a
scratch frame slot in the param's class, written back boxed on both edges of the call (`LowerRefs::refConvert`).

No magic test at run time: native never hands a non-box address to a holder that counts (§3.3),
so retain/release are unconditional on a box (debug: `NBE_REF_CHECK=1` traps when `[p +
REF_MAGIC_OFFSET] != REF_TAG_MAGIC`).

### 2.3 By-ref parameter ABI and returnsByRef

- **Param:** X register = address of a value word of the param's kind (`addr`); `own` = 0. The
  callee never releases what the address points at, only overwrites it (§4). A param with
  `Param::$refKept` receives a **box** (caller's obligation, §3.3), so `RefCell_` / alias / capture
  of it retains the address as a box.
- **Forwarding:** a by-ref param passed on to a by-ref param passes `addr` unchanged (no S copy).
- **returnsByRef:** returns an OWNED box (+1) in x0. `return $static` → `ref_retain` (no-op on a
  static box); `return $boxedLocal` → retain, then the frame's exit releases its own count (the
  local survives in the caller, php semantics); `return $p` (by-ref param) → `$p` must be
  `refKept` (§9 step 0a counts `return $p` in a by-ref function as keeping), so it is a box;
  element / property sources → after cells / objects (§3.4); anything else → refuse.
  `RefBind_` takes the +1 as the target's new `own`. A value-context call of a by-ref function:
  `v = ld [box]` + payload retain by kind (the value is a borrow from the box), then
  `ref_rel_<k>(box)`.

## 3. LIR ops and runtime helpers

### 3.1 New LIR op

| op | form | Isel | optimizer |
|---|---|---|---|
| `fslot` | `dst = address of frame slot imm` | `addi d, sp, outArea + 8*(nSlots + imm)` | PURE (CSE / Dce / Licm-able: a constant offset from sp) |

`LirFunc::$frameSlots` (count); Isel places them after the spill slots, before the callee
saves; the 4095-byte frame check stays. Everything else is existing ops: `ld/st/ldf/stf`, `adr`,
`call`. Float through an address = `ldf`/`stf` (objects added them).

### 3.2 Runtime helpers (`Native\RefRuntime`, LIR, on demand like `ArrayRuntime`)

```
__nrt_ref_new_<k>(v) -> data      k ∈ i,f,s,a,o,c ; malloc(REF_BOX_BYTES); magic; value = v
                                  (ownership of v moves in); rc = 1. (f: v passed as bits.)
__nrt_ref_retain(data)            rc != REF_RC_STATIC → rc += 1        (null-safe)
__nrt_ref_rel_<k>(data)           null / static → return; rc -= 1; at 0: drop value by k
                                  (s: str_release, a: a_release, o: obj_release, c: cell_drop,
                                  i/f: nothing) then free(data + REF_MAGIC_OFFSET)
__nrt_ref_shared(data) -> i64     rc > 1 || rc == REF_RC_STATIC   (array-copy unwrap, §3.4)
__nrt_a_ref_slot(slotAddr, key) -> elemAddr        int key; _s string key; _c cell key
                                  separate the array at *slotAddr in place (cow if rc > 1, the
                                  slot OWNS its count — §4 invariant), vivify a missing key with
                                  the channel's null, write the possibly new header back to
                                  *slotAddr, answer the element word's address. Chainable:
                                  the answer is the slot address of a nested level.
__nrt_a_ref_box(slotAddr, key) -> data             (after cells) as ref_slot, then promote:
                                  element not REF → box = ref_new_c(elem), elem = cell(REF, box);
                                  answer box (borrowed — the element owns one count).
```

One helper per value kind instead of LLVM's `unref` + caller-side drop + `free` pair: a native
holder always knows the kind statically.

### 3.3 Lowering, per form

- **Function entry** (A names): by-ref param → `addr = param`, `own = 0`; global-backed →
  `addr = adr + off`; every other A name → `addr = own = ref_new_<k>(null-of-k)` (MIR `box_new`,
  §4). V/S: unchanged.
- **`LoadLocal` of A**: `ld/ldf [addr]` (borrow; co-own rules as an element read, `elemReadCoOwn`).
- **`StoreLocal` to A**: §4 container-slot store through `addr`.
- **By-ref arg** (callee param `p`, arg `a`), kinds must match:
  - `a` V/S local, `p` not kept: S copy-in/out through `fslot`.
  - `a` A name: pass `addr`. If `p` kept and `own == 0` and `addr` is not a box (by-ref param not
    kept itself, scoped element `$v`) → impossible by VivifyRefArgs' fixpoint; Lower asserts and
    refuses.
  - `a` = `$x[k]…` element: `fslot` holds the base local (S-style), `e = a_ref_slot(fslot, k)`
    per level, pass `e`, reload the base after the call. **Pinned-base rule:** legal only when
    the base is a V/S local (no callee can reach that array and relocate it during the call) and
    `p` is not kept. Base A, or `p` kept → element box (after cells, `a_ref_box`), else refuse.
  - `a` = `$o->p` (objects): `obj + ClassDef::propertyOffset`, `propertyWidth == 8`, declared
    type kind == param kind, receiver not a fresh temp (the caller's reference keeps it alive), no
    `byRefTypeErrorHead`; `p` kept → after cells (slot promotion), else refuse.
  - `a` = `C::$p` → static box address.
  - undefined out-param: VivifyRefArgs' entry `$x = null` with `declaredType` — native needs the
    null of that kind (open question 3).
- **`RefAlias_($y, $x)`**, both A: `ref_retain(x.addr)` (a static box: no-op); `ref_rel_<k>(y.own)`;
  `y.addr = x.addr; y.own = x.addr` — except `x.own == 0` and `x.addr` not a box (by-ref param not
  kept, scoped element): then `y.addr = x.addr; y.own = 0` after releasing `y.own` (legal only
  because `$y` cannot outlive the frame: `$y` is not kept anywhere, else `x` would be kept).
- **`unset($a)`**, A name: `ref_rel_<k>(own)`; non-global → `addr = own = ref_new_<k>(null)`
  (php: unset breaks the binding; the name is a fresh variable); global-backed → the `unsetBound`
  flag model (a frame vreg, read by `isset`). A V local: today's path.
- **`RefBind_`**: call (returns +1 box), `ref_rel(target.own)`, `addr = own = result`.
- **`RefAddr_($r, $o->p | $a[k])`** and **`RefCell_`**: after cells/objects only (§3.4); no
  value-copy fallback — an unaddressable source is refused (LLVM's silent copy is a bug).
- **`StaticLocalDecl_`** with guard: `ld guard; cbz → init: store-through + st guard, 1`.
- **`Closure_` by-ref capture** (after closures): env slot = `x.addr`, `ref_retain` at capture,
  env drop releases by the capture's kind; closure body: capture param is A with `own = 0`.
  `x` must be a box: true, by-ref-captured names are A with a frame box (entry rule).
- **`&...$vars`**: after cells (pack of REF cells, element boxes); refuse until then.

### 3.4 Element and property references (after cells / objects)

A **stored** element reference is php's: the element becomes a reference slot inside the
array. Natively that is `cell(REF, box)` in a cell-channel element (`CELL_REF_TAG_BITS |
(data & CELL_PAYLOAD_MASK)`, `MemoryAbi.php:306-310`); the box value is a cell. A raw-channel
array (`int[]`, `string[]`) cannot hold one, so MIR must type every array whose element can be
referenced beyond a scope (§3.5) as cell-elemented — **a MIR promotion pass, not a native
conversion** (§9 step 0d). Then:

- read of a cell element: if tag == `CELL_TAG_REF` → `ld [payload]` (one arm in the single
  element-read path cells.md defines);
- store into a cell element: if the old word is REF → store-through into the box (drop old
  value by `c`), slot unchanged; else today's store;
- release walk / `cell_drop`: tag REF → `ref_rel_c`;
- **array copy / COW** (`a_copy`, `a_cow`): per cell element, REF with `!ref_shared(box)` →
  the copy gets the box's VALUE (co-owned: `cell_retain`); shared → the copy retains the box.
  That is `zend_array_dup` and the LLVM fix C (`loadElemForCopy`);
- `RefAddr_($r, $a[k])` → `b = a_ref_box(slot, k)`; `ref_retain(b)`; `ref_rel(r.own)`;
  `r.addr = r.own = b`; `RefCell_($a[k])` → `cell(REF, a_ref_box(...))` + `ref_retain`;
- property `&$o->p` stored / bound (objects + cells): the slot holds `cell(REF, box)`; requires
  a cell-typed slot (MIR `Module::$refStoredProps` / `findRefBoundProps` retype, as LLVM); clone
  retains the box (shares the binding).

### 3.5 By-ref foreach over an array

**Scoped** (`RefPlan::foreachScoped`), no cells needed, any element channel. All of:
1. subject is a V local of kind `a` (or an A name: base slot = its `addr`);
2. body never names the subject except through `$v` (no read, store, arg, `unset`, nested
   foreach), and `$v` is not aliased, captured, `RefCell_`'d or passed to a kept param;
3. after the loop `$v` is never named again, and every later use of the subject is a borrow:
   `ArrayAccess_` base, by-value `Foreach_` subject, or an arg of a borrowing builtin (`count`,
   `implode`, `in_array`, `array_sum`, `array_key_exists`, `echo` of an element). (php leaves `$v`
   bound to the last element; this condition makes that binding unobservable: no copy of the
   subject that is later written, no write through `$v`.)

Lowering: separate once (`a = a_cow(a)`; NULL → zero iterations), `n = live_len(a)` once (nothing
in the body can grow or compact it: condition 2), element `i` at `a + i·stride`; `$v` is an A name
with `addr = elemAddr`, `own = 0`; a store through `$v` is an element store (old value released by
`elemSlotDropFlavor`, new co-owned, hint stamped); key var as by-value. Exceptions need nothing
extra (element storage is the array's).

**Non-scoped** (anything else): requires a cell-channel subject (§3.4). Each step:
`b = a_ref_box(slot, key_at(pos))`, rebind `$v` to `b` (retain new, release old `own`); after the
loop `$v` keeps the last box (the classic puzzles come out right). Iteration identity: by position
over the live buffer, re-reading the header from the slot and `live_len` every step (php sees
elements appended in the body). After the body, if the slot at `pos` no longer holds `cell(REF,
b)` (compaction, a shift), find `b` by scan — reference-cells.md cause D's "bindRef shape", O(1)
normally; this tracks the element as php does (#41).

## 4. Ownership

**One invariant**: every value word an address points at is OWNED by its storage (box value,
caller's local, array element, property, module box). A reference target is a container slot:

- store through `addr` = `old = ld [addr]; retain new by Ownership::storeRetainFlavor(value,
  bindingType); st new, [addr]; release old by Ownership::releaseFlavor(bindingType)` (release
  AFTER the store, as `emitStoreProperty`); `$s .= …` through `addr` = `reserve` on the slot;
- read = borrow (never released by the reader); copy into a V local takes the element-read
  co-own rule;
- COW through `addr` (`a_ref_slot`, a store into an element of an A array) is legal because
  the slot owns its count. A BORROWED name (a by-value `mixed`/array param the flow does not
  own) must never become S or A: Lower refuses unless the name is in `ownLocals`
  (the open "COW on a borrowed name steals the owner's count" bug, by construction).

`OwnershipFlow::collectExcluded` (`OwnershipFlow.php:1055`) keeps reference-bound names out of the
flow, and the LLVM emitter decides their counts itself. Per mir.md §6 / backend.md "Shared
ownership decisions", these move into MIR **before** native executes them (LLVM IR byte-identical,
checked with `tests/aot -k ref -k byref -k foreach`):

| decision | LLVM today | move to |
|---|---|---|
| frame box creation per A name, release on every exit and unwind | `newOwnedBoxIr` (prologue), `ownedBoxes`, `ownedBoxReleaseIr`, `ehBoxReleases` `EmitLlvmExceptions.php:394` | `MemoryOp_` `box_new` (entry) / `box_drop` (in `Return_::$ownDrops`, `Call::$ownLive`, `Throw_::$ownLive`) with the value flavor, written by OwnershipFlow |
| rebinding counts (alias, element ref, `&f()`, unset) | `emitRefAliasBox`, `emitRefAddr` `elemRefBoxes`, `emitUnset` | a `$boxFlavor` on `RefAlias_` / `RefAddr_` / `RefBind_` / `Unset_` targets; the rule "retain new, release old own" is fixed |
| store through a by-ref param / owned box / module cell | `refParamOverwriteIr` `EmitLlvmLocals.php:1396`, `ownedBoxOverwriteIr` `:1452`, `globalCellOwnIr` `:1501` | `Ownership::refSlotStoreFlavor(StoreLocal, Type $binding)` returning retain + drop flavor (pure, like `propSlotDropFlavor`) |
| which by-ref params are kept | private `VivifyRefArgs::$refStoring` | `Param::$refKept` (written by VivifyRefArgs; `return $p` in a by-ref function counts) |
| borrowed name passed by ref | per-site fixes | OwnershipFlow registers such a name as owned (entry retain, exit drop) |
| element promotion for non-scoped element refs | absent (LLVM uses copy + write-back) | InferTypes scan: subject of a non-scoped by-ref foreach / `RefAddr_` element / `RefCell_` element → cell element type (also fixes the four LLVM rows in §1) |
| array copy unwrap of rc-1 REF | `loadElemForCopy` | runtime rule (no MIR fact); both runtimes |

## 5. Exceptions interplay

- S copy-out is between `call` and `chkexc` (both edges): php keeps writes made before a throw.
- Box counts on exceptional exits come from the plan (`box_drop` in `ownLive`), executed by the
  propagate pad like any drop (`exceptions.md` §4). In-frame handlers drop nothing.
- A store through `addr` whose old-value release may run a destructor (objects): released after
  the store, so the slot is consistent if the destructor throws; bracket per `exceptions.md` §4.
- returnsByRef propagate path: no box is returned; `RefBind_` never reads x0 on the pad.
- `ref_rel_o` / `ref_rel_c` become may-throw exactly when object release does
  (`Runtime::mayThrow` picks it up from the generated LIR; no list).

## 6. Optimizer impact

Reference memory is ordinary `ld/st/ldf/stf/call`, which no pass moves, CSEs or deletes
(backend.md "Side effects"), so the design is correct on today's optimizer with no change except
`fslot` (pure). Rules for any future load optimization (load forwarding, LICM of loads, the
objects `ldh` purity):

- may-alias: a load through an A `addr`, an element address or a module box aliases every `st`/
  `stf` to any pointer and every `call`/`calli` (a callee may hold the box, a global, or an
  address it was given). Only `ldh` (immutable header) stays pure.
- an `fslot` address aliases only itself and only during a call it is passed to; between calls an
  S local's register copy is authoritative.
- `chkexc` landings may read A values (memory) — no constraint beyond liveness of `addr`/`own`.
- Gcse may CSE `fslot` and `adr` (pure); Licm may hoist them.

## 7. Test plan

`tests/native/cases/<name>.php` + `expected/<name>.out` = `php -d xdebug.mode=off`; leak cases use
the `memory_get_peak_usage` idiom (`leak_strings.php`) and print `flat`.

| case | contents | step |
|---|---|---|
| `ref_param_scalar` | swap ints / floats / bools; `inc(&$x)` in a loop of 1e6; by-ref chain through 3 calls (forwarding); same local passed twice; out-param of a defined local | 3 |
| `ref_param_string` | `function ap(string &$s) { $s .= "x"; }` ×1e5 (in-place append), overwrite releases old | 3 |
| `ref_param_array` | `push(array &$a, $v)` growth; `$b = $a; push($a, 1)` leaves `$b`; `inc($a[1])`; `inc($m[2][3])` on `[]` (vivify, php `1`); nested write through a by-ref array param | 3, 6 |
| `ref_alias` | `$y = &$x` int/string/array; conditional alias (`100 2`); `unset($s2)` keeps `$s1` (`1`); chain `$c = &$b; $b = &$a`; rebinding releases (string) | 5 |
| `ref_static_global` | `static $n` counter (`3`); `global $g` bump (`6`); static array accumulate; `inc($g)` inside a function holding `global $g`; static with no init | 4 |
| `ref_return` | `function &counter() { static $c = 0; return $c; } $r = &counter(); $r += 10; echo counter();` (`10`); `&slot(int &$n)` (`ref_return.php`); value-context call | 5 |
| `ref_foreach_scoped` | `foreach ($a as &$v) $v *= 2; unset($v);` over int / float / string / assoc / nested arrays; key + value; break / continue; string overwrite releases | 6 |
| `ref_foreach_puzzles` | `1,2,2`; `2,4,99`; `$b = $a; $b[2] = 9` → `9`; `$b = $a` in body → `9,9 9,9`; append in body (`1,10,11,12`) | 7 |
| `ref_elem` | `$r = &$c[1]; $d = $c; $d[1] = 50;` → `50 50`; `unset($r); $e = $c; $e[1] = 7;` → `7 7` (still shared with `$d`); rc-1 unwrap (`ref_element_rc1_shared_on_copy`) | 7 |
| `ref_exc` | callee writes `$x = 5` then throws, caller catches → `5`; boxed local + throw → flat | 10 |
| `leak_refs` | 2e5 iterations: boxed locals, alias rebinding, string through ref, unset of refs, scoped foreach over strings, element boxes (step 7) | 3–7 |
| refusals | raw-channel element `RefAddr_`, non-scoped foreach over `int[]` before step 0d, kept param fed a non-box, `&...$xs`, kind mismatch at a binding: each names the node | each |

AOT corpus (`bash tests/aot/run.sh -k <name>` with `--backend=native`; allow-list
`tests/native/aot_ok.txt`, grown per step; never the whole suite unasked): `byref_params`,
`ref_param`, `ref_param_chain`, `ref_assign`, `byref_callee_overwrite`,
`byref_param_overwrite_releases_old`, `byref_string_append`, `byref_str_append_inplace`,
`byref_array_element`, `byref_global_slot`, `ref_return`, `ref_alias_conditional_branch`,
`ref_alias_of_ref_local`, `unset_ref_alias_keeps_source`, `unset_local_keeps_ref_binding`,
`global_ref_alias_join`, `foreach_by_ref`, `foreach_by_ref_assoc`, `foreach_byref_break`,
`foreach_byref_live_unset` (non-scoped), `refbox_lifetime`, `ref_elem_relocation`,
`ref_element_rc1_shared_on_copy`, `ref_static_into_global_array`; then (objects / closures)
`byref_property`, `prop_ref_assign`, `ref_to_static_prop`, `refbox_sources`, `closure_byref`,
`byref_capture_global_cell`. xfail repros to watch: `foreach_byref_array_shift` (#41),
`foreach_byref_store_keeps_old_object` (#549), `foreach_byref_object_ids` (#72).

## 8. Interface needed from `cells.md`

Checked against `cells.md` as written (2026-11-17). Agreed there: R1 (its §2.1 table, step 0
`MemoryAbi::cellHeader`, `cellHeader(CELL_TAG_REF) === CELL_REF_TAG_BITS`), R2 (its §3.2
`cell_drop` / `cell_retain` list nibble 9 → this doc), R5 (its C1 makes `c` a full kind), no
count-0 boxes (its §4). Still to be stated there:

R1. Cell encoding from `MemoryAbi`; a REF cell = `cellHeader(CELL_TAG_REF) | (data &
CELL_PAYLOAD_MASK)`, payload = box `data`, box value is a cell.
R2. `__nrt_cell_retain` / `__nrt_cell_drop` REF arm: retain → `ref_retain(payload)`, drop →
`ref_rel_c(payload)`.
R3. ONE element-read and ONE element-store path for cell-channel arrays (its C4; reference-cells.md's
"collapse the store arms first"), where §3.4's deref / store-through arm lives; `a_copy` / `a_cow`
walk with the rc-1 unwrap.
R4. Deref placement. cells.md §2.6 makes every cell consumer deref when the program "can hold a REF
cell", gated on `RefBind_` / `RefAlias_` / by-ref capture / `&` element. **Narrower here:** under
this design a REF cell exists only inside a cell-channel ELEMENT or PROPERTY slot (and as the value
of a `RefCell_` / `&...` pack being stored there). Locals, params, `RefAlias_`, `RefBind_` and by-ref
captures never hold a REF cell: an A name holds a box ADDRESS and loads the box's value word. So:
the gate is "program contains `RefCell_`, a non-scoped element / property reference, or a ref
pack", and the deref happens once, in the R3 element / property read, so a `c` vreg never carries
tag 9 and no other consumer needs the arm. cells.md §2.6 should adopt this (it also keeps
`CellVerify`'s "truthful tag" rule simple).
R5. `CellVerify`'s producer list (cells.md §2.5 rule 2) gains: `ld` through the `addr` of an A
name of kind `c` (a box value word, an element word of a cell array, a cell property) — the
store-through path writes only cells there.

## 9. Implementation plan

| # | step | depends on | size |
|---|---|---|---|
| 0 | MIR (shared, LLVM IR byte-identical): a `Param::$refKept`; b box / rebind / store-through ownership facts (§4 table); c borrowed by-ref names owned; d element promotion for non-scoped element refs (changes LLVM output: fixes the §1 rows, gated on the AOT ref corpus) | — | a 40, b 250, c 60, d 150 |
| 1 | `Native\RefPlan` (V/S/A, scoped foreach predicate, kind agreement check) + refusals with names | 0a | 200 |
| 2 | `fslot` (LIR, Isel, frame area, encoder test), `Native\RefRuntime` (`ref_new_<k>`, `ref_retain`, `ref_rel_<k>`, `ref_shared`), `MemoryAbi::REF_RC_STATIC` | — | 250 |
| 3 | by-ref params (int/float/bool/string/array/object), S copy-in/out, forwarding; `ref_param_*`, `leak_refs` part 1 | 1, 2, 0b (store-through flavor) | 300 |
| 4 | module cells as static boxes (`global`, `static` + guard, static props moved onto the box layout in `LowerObjects::globalSym`), `unset` of a global-backed name | 2, objects slice 2 (done) | 150 |
| 5 | A names: frame boxes, `RefAlias_`, `unset`, `RefBind_` + returnsByRef (static / boxed local / kept param) | 3, 0b | 300 |
| 6 | element by-ref args (`a_ref_slot*`, pinned-base rule), scoped by-ref foreach | 3 | 350 |
| 7 | REF cells: `a_ref_box*`, `RefAddr_`/`RefCell_` on elements, non-scoped foreach, copy unwrap, `cell_drop` arm; puzzle + `ref_elem` cases; file the §1 issues | cells C1 (kind `c`) + C4 (cell elements) = its C7, R1–R5, 0d | 500 |
| 8 | property refs: by-ref arg = slot address; stored / bound → `cell(REF, box)` slot, clone shares | objects (done), cells | 300 |
| 9 | `use (&$x)` env capture; `&...$vars` / ref spread | closures (objects step 8), cells | 250 |
| 10 | exceptions step 4 together: `box_drop` in pads, `ref_exc` | exceptions step 4 | 50 |

Gate per step: its `tests/native` cases + the refusal checks + `-k` AOT subsets; the user runs the
heavy gates.

## Open questions

1. `REF_RC_STATIC = 0` as an append-only `MemoryAbi` constant (static boxes in `__data`), or an
   immortal negative rc like `STRING_RC_IMMORTAL`? 0 needs no init and cannot collide with a live
   heap box; the LLVM runtime would ignore it (it never sees native boxes).
2. Step 0d changes LLVM output (it is the fix for four unfiled wrong answers). Land it in the
   shared front end now, or keep native refusing non-scoped element references until the LLVM
   path takes the fix through its own PR?
3. Null of a typed kind for VivifyRefArgs' out-param init (`$x = null` with `declaredType`): native
   has no null for `i`/`f`/`s`/`a` (string/array: 0 pointer works; int: indistinguishable from 0
   without a cell). Refuse, or require MIR to type such a local as a cell?
4. Frame boxes are allocated in the prologue (LLVM parity). Lazy allocation at the first `&`
   saves a malloc per call on paths that never bind; worth a measurement before step 5?
5. Scoped-foreach condition 3 uses a borrow allow-list of builtins; should that list live in
   `NothrowSummary`-style shared metadata (a builtin "borrows its array arg" bit) instead of
   `RefPlan`?

## Lead decisions on the open questions (2026-11-17)

1. **`REF_RC_STATIC`:** use the immortal convention strings already use (`STRING_RC_IMMORTAL = -1`): a negative immortal count, never 0. rc 0 stays reserved for "being freed", so a stray static box can never pass for a freed one.
2. **Step 0d (element refs through cell elements):** land it in the shared front end inside this epic. It fixes the LLVM path too, and that fix closes #720 (repro `tests/aot/repro/wrong/foreach_byref_elements_not_references.php`; move it to `cases/` with `Fixes #720`). The LLVM IR changes only for the shapes #720 covers; everything else must stay byte-identical.
3. **Null in by-ref out-params for int/float:** MIR types such locals as cells (`CELL_NULL`, per cells.md). Native refuses these shapes until cells C1 lands.
4. **Lazy box allocation:** measure before step 5, as proposed.
5. **"Borrows its array argument" builtin list:** put it in shared metadata (next to the existing effect / escape summaries), one owner for both backends. Never a list private to `RefPlan`.

## As built, steps 0, 0d, 1–6 (2026-11-17, branch `spike/native-refs`)

| step | status | where |
|---|---|---|
| 0a | done: `Param::$refKept` (appended), written by `VivifyRefArgs` from its fixpoint; `InferScans` reads it; `Module::$refStoringParams` (its only other reader) removed | `Param.php`, `VivifyRefArgs.php` |
| 0b | done as pure flavor decisions: `Ownership::boxValueFlavor` (moved from `EmitLlvmModule`, which delegates) and `Ownership::refSlotDropFlavor($binding, $moduleCell)` (what a store through a by-ref param / owned box / module cell releases; `refParamOverwriteIr` and `globalCellOwnIr` delegate). The retain half and the emitter's storage facts (alias / owned box / capture / closure ABI) stay in EmitLlvm | `Ownership.php` |
| 0c | already in the plan: OwnershipFlow's `refArgIn` takes a count on a borrowed local before a by-ref call (`mem_own_retain` before the call); native executes it | — |
| 0d | done: `Compile\Mir\ForeachRefScope::scoped` (shape predicate, blind to memory ops, order-aware: uses before the loop's outermost enclosing loop do not count); `LowerFromAst::bindRefTakenForeachVars` rewrites every NON-scoped by-ref foreach over a local into the existing `$v = &$a[$k]` form (`foreachBindRef`). Builtin borrow list = `EscapeSummaries::borrowsArrayArg` (lead decision 5). Fixes #720; #72 went XPASS and was promoted | `ForeachRefScope.php`, `LowerFromAst.php` |
| 1 | `Native\RefPlan`: V / S / A, module cells, frame boxes, `owning` (alias / `&f()` / unset targets), `nonBox`, binding types, scoped loops; refusals name the node | `RefPlan.php` |
| 2 | `fslot` (pure in Dce / LocalOpt / Gcse; Isel `add xd, sp, #off`; area after the spill slots, `LirFunc::$frameSlots`), `Native\RefRuntime` (`ref_new`, `ref_retain`, `ref_rel{,_s,_o,_a,_ab}`, `a_ref_slot{,_s,_c}`), `MemoryAbi::REF_RC_STATIC = -1` | `RefRuntime.php`, `Isel.php` |
| 3 | by-ref params of int / float / bool / string / array (object kinds follow the same path, untested), S copy-in/out, A forwarding, same local twice shares one slot | `LowerRefs.php` |
| 4 | `global` / `static` (+ once-init guard) / superglobal cells as static boxes `[magic, 0, -1]` in `__DATA,__data`; `C::$p` as a by-ref arg passes its word | `LowerRefs::cellSym` |
| 5 | frame boxes at entry for non-param, non-cell A names; `$y = &$x` over concrete kinds; `&f()` + by-ref returns (static box / frame box / fresh box for any other value); `unset` of an A name rebinds to a fresh box; every return and every propagate pad releases the `own` boxes (disabling the pad release turns `ref_exc` red) | `LowerRefs.php`, `LowerExceptions::pad` |
| 6 | element by-ref args through `a_ref_slot` per level (pinned-base rule: base is a V/S local, the callee does not keep), element hint stamped; scoped by-ref foreach: subject separated once, `$v`'s addr = element address | `LowerRefs::refElem`, `LowerArrays::foreachArray` |

**IR evidence.** Step 0: `dump-llvm-mir` on 130 ref-heavy `tests/aot` cases (`byref*`, `ref*`, `refbox*`, `foreach_by*`, `global*`, `static_local*`, `unset_ref*` / `unset_local*`, plus 30 more containing `&$`), base vs rebuilt: 0 differences. Step 0d: 7 differ, all by-ref foreach shapes now bound per element: `array_param_widen_on_write` (`return $a` after the loop), `foreach_byref_break`, `foreach_byref_erased_base_live`, `foreach_byref_erased_raw_store`, `foreach_byref_grow_then_read`, `foreach_byref_live_unset`, `foreach_byref_live_write_before_exit`. AOT `-k ref / foreach / byref / global / static`: 317 / 90 / 145 / 39 / 104 before, 319 / 92 / 147 / 39 / 104 after (the two promoted cases), 0 failures; `xfail.sh` 52 XFAIL before, 50 XFAIL + 0 XPASS after (#720, #72 promoted).

**Deviations.**
- `box_new` / `box_drop` are not MemoryOp_s: the two backends box different sets (LLVM shares an alloca for a plain alias and boxes ref-cell targets; native boxes every non-param, non-cell A name), so a shared op would be wrong for one of them. `RefPlan` is the per-function fact; the flavor is the shared `Ownership::boxValueFlavor`.
- `refSlotStoreFlavor` became `refSlotDropFlavor` (drop half only); native's retain is its existing fresh-producer `coOwn` (shallow arrays), as for element stores.
- An alias between two plain locals is typed `cell` by the front end (`LocalSlots::aliasBoxNames`), so it is refused until a box can hold a cell (`ref_rel_c`, step 7). **Done in M6.5** (`ref_rel_c`; no REF cell needed). Concrete aliases exist where one end is a by-ref param, a module cell, or in a by-ref-returning function.
- `return $p` (a by-ref param) from a by-ref function is refused (design: needs `$p` kept); `$refKept` does not count it.
- Static props keep their plain 8-byte word (not moved onto the box layout): nothing hands out a counted reference to one before step 8. **Superseded by M6.2:** static props are static boxes, `&C::$p` binds one.
- The static-local guard is a box-shaped word in `__DATA,__data`, not `__bss`.
- S copy-back runs on both edges of the call's `chkexc` (a cold landing block copies back, then enters the pad), so the call stays directly before its check for EhVerify / strip / Retarget.
- A reference-rooted element store evaluates key and value before fetching the base (php's order; a call there may rebind it).
- Steps 3–6 landed in one commit (one trait); steps 0, 0d, 1, 2 have their own.
- No `__nrt_ref_shared` (copy unwrap is step 7).

**Refused, with the node named:** element / property `RefAddr_`, `RefCell_`, kept by-ref params and args to them, `&...$xs`, by-ref closure captures, non-scoped by-ref foreach (bound per element), references whose value is a cell, by-ref args to methods / constructors, property by-ref args, an array and its element by ref in one call, `unset` of a module cell in the main scope, by-ref method returns, a by-ref foreach / element by-ref arg over a by-value array param not copied on entry (`VecCopyOnAssign` does not count a by-ref foreach as a mutation; counting it changes LLVM IR).

**Tests.** `tests/native`: `ref_param_scalar`, `ref_param_string`, `ref_param_array`, `ref_static_global`, `ref_return` (incl. aliases), `ref_foreach_scoped`, `ref_exc`, `leak_refs`; each carries a 200k-iteration `memory_get_peak_usage` check (`leak_refs` max RSS 1.9 MB). 89/89 with `run.sh`, `--asm`, `NBE_EH_ASSERT=1` on the tree merged with cells C1–C4; unit tools pass (encoder test gained `add x9, sp, #24`).

**Measured** (arm64, best of 3, `uptime` load 14–27, rough; -O2 = main checkout `bin/manticore compile -O2`):

| bench | native | -O2 |
|---|---|---|
| `swap(&$x, &$y)` × 3e7 | 0.097 s | 0.018 s |
| `acc(&$s, $i)` + `facc(&$f, 1.0)` × 3e7 | 0.161 s | 0.038 s |
| `global $counter; $counter++` × 3e7 + `static $n` × 3e7 | 0.137 s | 0.039 s |
| `$r = &cell(); $r += $k` × 1e7 | 0.182 s | 0.015 s |

Reading: the by-ref call itself is tight (`swap` is 4 instructions; the caller pays `add / str` before and `ldr` after per slot), but native has no inliner and -O2 folds these loops. The `&cell()` case pays a `malloc` + `free` per call for `$r`'s entry box, released at the rebinding: lead decision 4's lazy allocation is worth doing (allocate at the first store before any binding). Upgrade paths: Licm of `fslot`, lazy boxes, inline `ref_retain` / `ref_rel` fast paths.

## As built, step 7 / 8 (M6.6–M6.8, 2026-11-19, branch `spike/native-m66`)

REF cells exist natively: `cell(REF, box)` in a cell-element array slot or an untyped property slot, the box holding a
plain cell. A per-program switch (`Program::$refCells`) turns on the readers' deref arm (`cellElemRead` and the runtime
element readers), the store-through arm of cell element / property stores, the tag-9 arm of `cell_retain` / `cell_drop`
and the copy walk's rc-1 unwrap (`elem_dup`); a program without references pays nothing. Element boxes come from
`a_ref_box`, property boxes from `ref_slot_box`; `$r = &$a[k]…`, `$r = &$o->p`, `[&$x]` / `$a[] = &$x` / `$a[k] = &$x`,
by-value params a reference is taken to, bound-per-element by-ref foreach (position + `ref_next` re-find, §3.5), kept by-ref
params (callers hand boxes; `return $p` by reference counts as keeping) and property by-ref arguments are built.
Details, deviations and the tally: `references-m6-plan.md` §7–§8. Still refused: references to typed properties (beyond a
transient by-ref argument), raw-channel element references, non-scoped by-ref foreach over a non-local subject,
string / array / object-narrowed reads of a name bound to a cell slot.

## As built, step 9 (M6.9, 2026-11-19, branch `spike/native-m69`)

`use (&$x)` stores `x`'s box (frame box, or the module cell's static box) in the closure's env word with a count; the
body's capture param is a kept by-ref param addressed by that word; the env drop fn releases it by the box's value class.
`&...$xs` packs (the front end's `RefCell_` literal) are walked by the scoped by-ref foreach. Spreads into by-ref params
keep the REF cells in the thunk's argv; a thunk's by-ref param binds a REF cell argument's box. Details, ceilings and the
tally: `references-m6-plan.md` §9, `closures.md` "M6.9".

## As built, M6 finish (2026-11-19, branch `spike/native-m6r`)

Typed-property references enforce php's TypeError: a typed slot a reference is taken to is stored as a cell, every
box of such a program can carry type sources (magic `RefRuntime::TYPED_MAGIC`, source list at word 16), and every store
through a box checks them in `prelude/native/refs.php` (coercion agreed by all sources, php's messages). By-ref
generators (`generators.md`); element writes through a cell reference; by-ref foreach over property / cell subjects;
element references through property / static / cell / pack roots; aliases of cell slots stay cells in the front end.
M6.11 measured and dropped (< 5 %). Details, ceilings and the tally: `references-m6-plan.md` §10, §11.

## As built, M6 residue (2026-11-19, branch `spike/native-m6z`)

Nested element writes through cell levels (the reference level walk, left open for the store); element references of
array properties (the front end promotes the property's elements to cells, `Module::$refElemProps`, both backends);
by-ref arguments of a property of a property (the receiver held for the call); by-ref returns of a property / element
slot (the slot's box, read as a cell, `Program::$cellRet`); spreads keep shared reference elements (`__nrt_a_spread_c`);
var_dump's `&`; a dynamic call binds a variable by reference at run time when a target takes it so (the decision-4
refusal is gone, `LowerClosures::dynRefArg`); typed references of bare `array` properties, globals bound to typed
properties, php's increment overflow message, the lossy float → int conversion as an exception. Details, ceilings and
the tally: `references-m6-plan.md` §12.

## As built, M6 last residue (2026-11-19, branch `spike/native-m6y`)

Union- and enum-typed property references (a type record of code 7 holds its arms; php's union coercion order and
display); `unset($c['a']['b'])` through cell levels without creating an outer level (probed first, php's Errors for a
scalar outer level); a dynamic call's by-ref argument that is a box-less by-ref param or a by-ref foreach variable (a
temp box written back through the slot's address); a fractional float into a typed int property / return throws
(shared `TypeCheck`); a Monomorphize clone's dimension param is no longer re-refined by the call-site element scan
(shared); `#[TypeDef]` values natively. A typed local a dynamic by-ref target retypes keeps raising TypeError (now
naming the variable): php retypes, the front end typed it statically, and the target set is known only at run time.
Details, ceilings and the tally: `references-m6-plan.md` §13.

## As built, §13 "still open" (2026-11-19, branch `spike/native-m6x`)

A dynamic call's by-ref target that keeps the reference aliases the caller's variable (a thunk no longer re-binds its
by-ref argument to a fresh box before a kept call); a write made before the target throws reaches a temp-boxed
variable on the exception edge too. Typed int sinks follow php: NaN / INF / out of range / non-numeric raise the sink's
TypeError, a fractional float or float-string raises php's deprecation text (shared `TypeCheck::intSink`, prelude
helpers; the native cell boundary likewise). Typed-property references take `false` / `true` / `iterable` /
interface / DNF intersection arms and `false` alone. A local at a closure's by-ref slot of an erased call holds a ref
cell (shared `VivifyRefArgs::holdRefSlots`), so a by-ref target that writes another type retypes it, as php does.
Details, ceilings and the tally: `references-m6-plan.md` §14.
