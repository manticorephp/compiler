# Reference cells — a `&` that is a value

Status: **implemented (as of 2026-09-14).** `[&$a]`, `[&$this->p]`,
`[&$a[$k]]`, `[$v, &$v]`, `$a[$k] = &$v`, cell-alias ownership, `unset` breaking the
binding and a mutated `mixed` by-ref param all match php; the deepclone witness is
byte-identical. Still open: the
static-property source, `R:` in `serialize`, the var_dump `&` marker, and the list in
["Still open"](#still-open-2026-12). `$a = &$b` on two locals
binds through a shared box (`LocalSlots::aliasBoxNames`), and `...$xs` into a by-ref
parameter passes references (`LowerFns::lowerRefSpread`) since 2026-10-25.
The box is counted and a property is promoted in place since 2026-09-23,
so `clone` now shares the BINDING as php does. The refusal this replaced
(`LowerFromAst::lowerArrayLit`, "an array literal cannot bind an element by
reference") is gone. The rest of this document is the design as it was decided.

## Why

PHP's `&` binds two slots to one storage. Manticore has three narrower
mechanisms and no general one:

- `RefAlias_` / `emitRefAlias` — aliases by **sharing the source's alloca**. Only
  works when the source HAS an alloca, i.e. a local.
- `RefAddr_` — binds a local to a slot **address**.
- by-ref parameters — the callee writes through a caller-supplied address.

None of them can express a reference whose source is a *property* or an *array
element*, and none can be **stored**. So every construct that needs a reference
as a first-class value is refused or silently wrong:

| construct | today | finding |
|---|---|---|
| `[&$a, &$b]` | refused, loudly | `parser-ref-in-array-literal` |
| `f(&...$vars)` | compiles, writes NOTHING back | `variadic-byref-no-writeback` (S0) |
| `fscanf($s, $f, $a, $b)` | refused | `fscanf-byref-form-absent` |
| `array_multisort($a, SORT_DESC, $b)` | desugared at the call site, by hand | — |
| `sscanf(...)` | desugared at the call site, by hand | — |
| `serialize()` emitting php's `R:` | cannot — "arrays carry no is_ref bit" | — |

The corpus witness is one file, `symfony/http-kernel/DataCollector/
DumpDataCollector.php:60`, and it is the shape that forces the general answer:

```php
$this->rootRefs = [&$this->data, &$this->dataCount, &$this->isCollected, &$this->clonesCount];
```

⚠ Those properties are **concretely typed** — `private int $dataCount`,
`private bool $isCollected`. So "the slots are already cells, just box them" does
not apply. Taking a reference has to be able to change a slot's representation,
and that is the whole of the work.

## The model

A **ref cell** is a NaN-boxed cell like any other, with its own tag nibble, whose
payload is a pointer to a one-word heap **box**. The box holds the value; every
holder of the reference holds a cell pointing at the same box.

```
$a = &$b;     both slots hold  cell(REF, ptr)  ->  box[ value ]
```

This is php's own model (a zval promoted to IS_REFERENCE), and it is what makes
the reference a VALUE: it can sit in an array element, cross a `.o.sig`, be
copied by `__clone`, and be stored — none of which an address-sharing alias can
do.

Encoding: a cell's tag is the nibble at bits 48-51 (`EmitLlvmExpr::cellTagIr`),
payload the low 48 bits. The container header magics in `MemoryAbi` run
`RC_TAG_MAGIC` 0 … `CLOSURE_TAG_MAGIC` 7, so **8 is free** for the box header.

## The box's lifetime (ABI v9)

The box is `[REF_TAG_MAGIC@-8, value@0, rc@+8]` (`MemoryAbi::REF_*`); every
reader addresses `data`, so the header moved nothing. Each holder owns one count:

| holder | takes it | gives it back |
|---|---|---|
| the frame that made it (`use (&$x)`, `[&$a]`) | `__mir_ref_new` in the prologue | every return and the fall-through, and `unset($a)` (which hands the name a fresh box) |
| a closure env's by-ref capture | `__mir_ref_retain` at the capture | the env's `__mc_drop` |
| a REF cell in an array / property | `__mir_cell_retain` (tag 9) at the store | `__mir_cell_drop` (tag 9) |
| an array element promoted by `[&$v[$k]]` | `__mir_array_ref_box` makes it rc 1 | the element's drop |
| a property slot promoted by `&$o->p` | `__mir_ref_promote_slot` makes it rc 1; `clone` retains | the class drop (`__mir_ref_slot_drop`) |
| a by-value parameter a `[&$x]` points at | boxed in the prologue, holding the argument | as the frame's own box |

The last holder drops the VALUE and frees the box. A holder that knows the
value's representation drops it by that flavor — a ref-cell target holds a
cell, a capture box holds the local's own type; a holder that does not (a REF
cell, a capture of a box some other frame made) either drops it as a cell or
frees the box shell alone, which leaks the value rather than misroute it.

`retain` / `unref` check the magic first. A REF cell or a by-ref capture can
still carry an address that is not a box — a static, a caller's by-ref slot —
and those have no count to touch.

A store through a box the frame owns releases the value it held, as a module
cell does, but only while the slot still points at that box: `$a = &$b`
rebinds the slot, and the storage it points at then has another owner.

## The three seams

1. **Create** — `boxToCell` (`EmitLlvmBuiltins:549`) gains a ref arm, and
   `&$x` PROMOTES `$x`'s slot: allocate a box holding the slot's current value,
   store `cell(REF, box)` back into the slot, and hand the same cell to the
   consumer.
2. **Read** — `unboxCellToType` (`EmitLlvmExpr:4580`) and the ~22 inline tag
   tests in the same file dereference a REF box before doing anything else. This
   is the same dispatch that already distinguishes int/float/string/array, so it
   is an arm, not a new machine.
3. **Write** — a store into a slot that MAY hold a ref must write **through** the
   box instead of overwriting the cell. This is the seam with no precedent and
   the one to design first.

## What decides the size: the promotion analysis

A slot that is ever referenced must carry a representation that can hold a ref
cell for its whole lifetime — the tree's existing rule that **one slot has one
representation**. So a pass has to mark every slot reachable by `&` (local,
property, static property, array element) as ref-capable, before repr is fixed.

Precedent to build on, not to duplicate: `VivifyRefArgs` already walks argument
positions to decide definitions, and `emitStoreLocal` already carries three
"un-cellify" plants for by-ref-pinned slots.

⛔ Do NOT start from the consumer side. Today's erasure family is exactly what
happens when a representation is decided per-consumer: `cell` is a static CLAIM
that three producers already violate. A ref cell that some readers deref and
others do not is that bug again, one layer deeper.

## Measured before starting stage 3: the element paths are not ready

The read/write seams are not one place each. In `EmitLlvmArrays`:

- the element STORE has **four near-identical arms** (~1094, 1112, 1143, 1165), each repeating
  the same `storeElemDeCellifyType` → `unboxCellToType` → `coerceToI64` → `rcRetainByType`
  sequence, under `emitStoreElement` (261) and `emitStoreElementUnified` (1040);
- the element READ decodes a cell in several more.

A REF tag has to be honoured in **every one of them**. Honoured in some and not others is
precisely the failure this document already warns about one section up — the erasure family is
what a representation decided per-consumer looks like after a year.

⇒ **Prerequisite, and it is a refactor with no behaviour change:** collapse those four store arms
to one before adding the tag. Then "a ref cell is dereferenced on read and written through on
store" is two edits instead of ten, and the suite gates the collapse on its own. Doing it the
other way round means landing the tag in a shape where a missed arm is a silent wrong answer.

## Staged plan

1. **Write-through first.** Pick the smallest end-to-end shape — `$a = &$b;` on
   two locals, both `int` — and make the promotion, the read and the write
   correct with an AOT case that fails without each of the three.
2. Property source (`&$this->x`), then static property, then array element.
3. Only then the array literal, which is the corpus witness and needs nothing new
   once an element can HOLD a ref cell.
4. Then retire the hand-written desugars: `array_multisort`, `sscanf`, and the
   `&...$vars` pack. Each has a finding and a probe already.

## Traps already paid for (2026-08-07/08)

> **2026-10: the Zend cold seed is gone** — the compiler bootstraps from the pinned release (AGENTS.md, "Bootstrap: the pinned release"). The seed-based recovery/validation advice below is historical.


- **A bare `array` return erases its element type across a delegation hop.** A
  method returning another `array`-returning method's result handed back cells.
  Cost: a (Zend) seed build that died three steps away, blaming `array_merge`.
- **New `private bool` fields on a hot class miscompiled natively.** The Zend-run
  lexer was byte-identical on every source in the tree while the natively built
  one silently lost prelude demand. Prefer a parameter and a local.
- **A failed `bin/build` poisons `bin/manticore` + `lib/*.o`**, and the next
  suite run measures the poison, not the source. Recover with a clean `bin/build` (then: `bin/build --seed`)
  before believing any number.
- **`bin/build` green said nothing about `bin/build --seed`, in BOTH directions** (historical:
  both were observed failing while the other passed, on one source tree).
- **Narrowing a node does NOT work inside a TRAIT.** The
  `private static function as…(Node $n): X { return $n; }` idiom resolves field
  offsets correctly in a CLASS (`Walk`, `NodeClone`, `DeadStore`) and not in a
  trait — and every `EmitLlvm*` / `Infer*` file is a trait on one host. Three
  symptoms, one cause: a SIGSEGV in `markVecElemBase`, a spurious "not
  addressable" refusal in `preallocateLocals`, and a SILENT miss in `InferNodes`
  that left a promoted local `int`. In a trait, take the child through
  `Walk::children`. ⚠ Zend resolves fields by NAME, so the whole class of bug is
  invisible when the compiler runs under php.

## The property box — the next instalment, and why it is not optional

S2 retypes a ref-taken PROPERTY to a cell and points the reference at the SLOT.
That is enough for reads and writes through the reference. It is NOT enough for
`clone`.

php shares the STORAGE. Measured on the witness shape:

```
$e = clone $d; $e->dump("three");
  php:       one,two,three|3|n  /  one,two,three|3|n     <- BOTH objects
  manticore: one,two|2|n        /  one,two,three|3|n
$d->reset();
  php:       |0|y  /  |0|y                               <- BOTH
```

A property holding a reference is shared by the clone, so the clone's writes are
the original's writes. Copying the CELL — which is what the clone path does now,
after the crash fix — copies the value, not the binding.

⇒ The property holds `cell(REF, box)` rather than merely being cell-typed — the
same box indirection the local promotion has. Shipped (2026-09-23)
as an IN-PLACE promotion, the way an array element is promoted, not as the
allocation-time box first planned here: the object may be allocated in another
module (a prelude or library class) that never saw the `&`, so only the `&`
itself can be relied on to make the box.

1. `EmitLlvm::$refCellPropNames` — the property NAMES a `[&$o->p]` in this
   module points at. By name, not class: the receiver may be typed as a parent
   or a child of the class the `&` named, and the slot's tag is the real answer.
2. `EmitLlvmLocals::byRefAddrOf` answers such a slot's BOX
   (`__mir_ref_promote_slot`: the slot's cell moves into a box, the slot keeps
   `cell(REF, box)` and the object's count on it). Every `&` to the property —
   storable reference, `$r = &$o->p`, by-ref argument — lands on the box.
3. `emitStoreProperty` writes THROUGH a promoted slot (`__mir_ref_slot_store`,
   dropping the value the box held).
4. `emitPropertyAccess` dereferences, as an element read does.
5. `clone` retains the slot's count (`__mir_ref_slot_retain`) — the clone
   SHARES the reference, php's semantics — and the class drop gives it back
   (`__mir_ref_slot_drop`, on every cell slot of every module: the drop body
   coalesces by name, so it cannot depend on which module saw the `&`).

`tests/aot/cases/refbox_sources.php` asserts the clone and the outliving read.

## A stored reference to a by-ref param

A callee that keeps a reference to its by-ref parameter (`$this->refs[] = &$v`,
`use (&$v)` in a closure that may outlive the call, or passing it on to a
parameter that does) is handed an ADDRESS: the caller's slot, a scratch slot the
call site made to convert a representation, a property slot or a buffer element.
None of those outlives the reference. Two halves make it safe:

1. **The caller boxes** (`VivifyRefArgs`). A local at such a position becomes a
   ref-cell target (a counted frame box); a property there joins
   `refCellPropNames` (promoted in place) and, when the receiver's class is known,
   `Module::$refStoredProps`, which retypes the slot to a cell even when it is
   TYPED (`scanRefCellProps`, the `[&$o->p]` rule — #353); an element is marked
   `ArrayAccess_::$refStored` and handed over as its box (`elemRefBoxAddr`).
   The analysis is conservative: a dispatched call asks every holder of the
   method NAME, a run-time callee (closure value, callable, function name,
   `$o->$m()`) asks every function of the module, for locals and elements only: a PROPERTY argument to a run-time callee is not covered (#353). Inherited constructors, first-class callables and spread calls are also missed (#352).
2. **The callee never rewrites what it cannot prove decodes REF.**
   `__mir_ref_adopt` shares an existing box (or the box a slot already holds as
   `cell(REF, box)`); any other address gets a fresh box holding a COPY
   (`__mir_ref_fresh`, rc 0 — the consumer's retain is its first count). A raw
   by-ref param (`int &$v`) always copies. A by-ref param a closure captures by
   reference is moved into a frame box for the call and written back on every
   exit, the unwind included (`EmitLlvmModule::boxCapturedByRefParamIr`).

The copy is the known ceiling, and it is wider than "a stale holder":

- a holder of a copy does not see the caller's LATER writes (a `global`-backed
  name, a static, a raw-elemented array element, a typed by-ref param — #344,
  `tests/aot/repro/wrong/ref_store_typed_param_stale.php`);
- every `&$v` on the copy path makes a NEW box, so two holders stored by ONE
  callee do not alias each other, nor the callee's own `$v` (#351);
- call shapes the any-holder rule misses hand the callee a plain address: an
  inherited constructor, a first-class callable, a spread call (#352), a typed
  property argument and a property argument through a run-time callee (#353);
- it does not always protect the callee itself: a typed by-ref param
  (`int &$v`) whose reference was stored and is then read in a mixed context
  in the callee decodes the raw slot as a cell — wrong value or SIGSEGV (#349).

The heap-safety claim is therefore limited to the caller's slot: the copy path
never leaves a dangling address behind, but it is not free of corruption (#349).

Every helper that reads `p-8` of an address that may not be a box is
`noinline` (`__mir_ref_is_box`, `retain`, `unref`, `adopt`): inlined next to the
caller's `alloca` that read is out of bounds, and -O2 used it to fold the
caller's receiver to null.

A frame's boxes are released on the unwind too: every cleanup pad of a frame
that owns one gives the counts back (`EmitLlvmExceptions::ehBoxReleases`).

## The 2026-11 cluster: one rule, four causes

Issues #353, #187, #488, #511, #41, #495, #515 were filed under "a reference
must agree with its target's representation". Reproduced on `fix/backlog-sweep`,
they split into four causes, not one:

| cause | issues | fix |
|---|---|---|
| **A. the callee outlives a representation-converting scratch slot.** When the caller's slot and the by-ref param disagree on repr, the call site hands over a scratch slot and writes it back after the call (`emitByRefCellBox`). A callee whose use of the address outlives the call — a GENERATOR body, a stored reference to a TYPED property — writes into a dead scratch. | #187, #353 (typed property) | Make the two agree instead of converting: a generator's by-ref param is retyped to a cell (`scanByRefParamRetype`; callers follow through `scanRefCellArgWiden`), and a scalar or object property handed to a reference-storing param is retyped to a cell (`Module::$refStoredProps` → `scanRefCellProps`, the existing `[&$o->p]` rule; an array property keeps its buffer, its elements carry the references). TypeCheck coerces a store to such a slot by its declared hint, which also restores the TypeError the `[&$o->p]` retype had lost. No new mechanism: both reuse the "one slot, one representation" retype. |
| **B. a body that rebinds a param / binds a foreach var through a box the emitter does not read.** | #488, #495, #515 | Already fixed on `laravel` (92606c34, f3f00284, 8426bead); cherry-picked. |
| **C. an rc-1 REF element is shared on array copy.** php's `zend_array_dup` unwraps a reference only one slot holds; Manticore's copies retained the box, so `$r = [&$a[0]]; unset($r); $b = $a; $b[0] = 9;` wrote `$a[0]`. | #548, #511 (dynamic) | Done, no ABI change. Every walk that fills a FRESH copy — the COW clone (`emitCowVariant`) and the adopt of `copy_bare` / a built list (`emitRetainVariant` without the rc bump) — loads each element through `loadElemForCopy`: a REF word whose box `__mir_ref_shared` says only the source holds is replaced in the copy by the box's value, and the copy co-owns the value. The gate is the CELL element hint the walk already reads (`ref_box*` cellifies before promoting), plus one compare of the word's top 16 bits; no header bit was needed. A retain (shared buffer) never unwraps. Two holders that outlived the reference were fixed with it: `unset($v)` of a name bound by `$v = &$a[$k]` now gives back the frame's count on the element box at once (it waited for the frame exit), and the by-ref spread (`lowerRefSpread`) promotes `$xs`'s elements in place, drops its temp and loop name before the call and spreads `$xs` itself, so after the call the boxes are `$xs`'s alone — except into a by-ref VARIADIC pack (`put(&...$x)` fed `...$xs`), whose literal keeps a REF only while another binding names it, so there the temp stays (the alias it leaves is still open). Open as well: #551, `unset($r)` of a name later rebound by `=&` does not drop the value it held. With that, `$o->$m(...$xs)` always takes the by-ref spread (`lowerInvoke`): harmless for a by-value callee. Also: a spread argument no longer types the by-ref params it covers by the pack's array type (`collectRefArgTypes`), which had made `$x++` write nothing. |
| **D. a by-ref foreach follows the KEY, php follows the ELEMENT.** The live loop writes `$v` back by key and re-finds its position by key; `array_shift` renumbers keys, so the step writes the old value into the element that slid into the key. | #41 | Not done — no contained fix. php's iterator tracks the NEXT bucket and `array_shift` moves it with the data. The v22 head gap almost gives that for free: a shift moves the header +8 and grows the gap, so the slot `key + gap` (relative to the block start `ptr - 8 - gap*8`) is invariant and `pos = key - (gapNow - gapAtFetch)` recovers the element, `< 0` meaning it was shifted out (visit position 0 next, no write-back). What breaks it is `__mir_realloc_tagged`: a grow compacts a gapped header back to the block start in the SAME block, moving the data, and from (ptr, gap, cap) alone that is indistinguishable from `gapAtFetch` unshifts — `array_shift($a); foreach ($a as &$v) { $a[] = 1; }` would write back one slot off, a regression over today. The fix therefore needs an identity the loop can verify: either a per-buffer MOVE EPOCH that realloc / promote bump (a `MemoryAbi` header word: then `pos = key - Δgap` is trusted only while the epoch is unchanged, the key lookup otherwise), or the bindRef shape (the loop holds the current element's BOX and checks the slot at `key - Δgap` still holds that REF before trusting it, scanning otherwise). The epoch is O(1) and covers the non-bindRef live loop too; both step paths (`EmitLlvmControl` step and `liveByRefWriteBackIr`) need it. `array_unshift` has the mirror bug (php's iterator stays on the element; ours on the key). |

`f($o->$n)` by reference (#353): a writable cell property (and a bag name) is bound as `$o->p` is (`byRefDynProp`
promotes the class's cell properties); readonly and hooked names raise php's Error. A typed, undeclared or
erased-receiver name is copied into a scratch and stored back after the call, so a reference the callee keeps does
not stay bound to it. Receiver and name are evaluated once, any receiver; the copy is stored back on the throw edge
too. Only a call argument does this: `=&`, `[&…]` and a by-reference return keep their by-value handling.

## `$o->p = &$v` on a typed property

A slot bound by `=&` is a cell whatever its declared type (`InferScans::findRefBoundProps` → `scanRefCellProps`), so an `array` or `?int` property holds `cell(REF, box)` like an untyped one. A by-ref array param the body keeps a reference to rides a cell too, and so does an array property handed to one; a capture does not, it binds an address already. A buffer an element write reallocates goes back through the box (`vecWriteBack`): the binding stays, and the count moved with the buffer, so nothing is dropped. An element argument marked `ArrayAccess_::$refStored` makes its base a cell channel, the same promotion `[&$a[$k]]` makes.

## Still open (2026-12)

A local rebound by `=&` or a by-ref `foreach` on some paths only is boxed from entry; a by-reference scratch copy
is converted back on the throw edge too. What remains, each with a repro under `tests/aot/repro/`:

| area | issues |
|---|---|
| by-ref `foreach`: `array_shift` in the body, old element object never released, `mixed` holding an object | #41, #549, #838 |
| `unset` of a name later rebound by `=&`; `&$this->data[...][]` appended into another property | #551, #613 |
| `$r = &f()` compound assign; omitted `= null` by-ref param; `int &$p = null` given a null element | #746, #749, #989 |
| dynamic / erased calls: `$this` written by ref, int into `array &`, literal to by-ref, returning-call result | #850, #858, #985, #990 |
| missing `TypeError` for an undefined variable into `string &` / `float &` / `array &` | #988 |
| typed property: dynamic-name `=&`, erased-receiver write-back leaks and coercion | #975, #976, #977, #979 |
| direct reference into a null / undefined / false local's element (LLVM) | #999 |
| `use (&$x)` / `[&$x]` leaks, and the generator string case | #1003, #1006, #1007, #1010 |
| native: static-property by ref, erased dispatch temporary, `[&$a]` refusals | #994, #1004, #1008, #1009 |
| `array_merge` argument literal leak; bare `array` static retyped by a whole store | #813, #996 |