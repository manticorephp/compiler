# Native backend: compile-time name tables for dispatch by name

Status: stage 1 (method calls on a cell receiver) landed; stage 2 (properties) designed, not built. Native only; LLVM
unchanged.

## Problem

A member access whose receiver the front end could not narrow to one class (a cell, an interface with many
implementations, a dynamic name) is lowered as a class switch: one arm per class (group) that can answer, the arm's
code specialised for the class (argument coercion, the method's direct call, the slot's offset and type). The switch
is materialised per operation *and per calling scope*: a member name some class declares non-public makes every
calling class its own copy, since the visibility Errors name the scope ("from scope S"). Whole-program dispatch by
name, copied per scope, is now the largest family of the output.

Measured on the binaries of a03545688 (`nm -n`, size = next symbol's address − this; MB of `__text`):

| family | what | symfony-demo (318.1) | Laravel (579.2) |
|---|---|---|---|
| `*__cellmm_m/k` | method call on a cell receiver: shared / class-scoped / closure-scoped | 6.9 / 14.0 / 0.9 = 21.8 (6.9 %) | 66.2 / 66.1 / 20.6 = 152.8 (26.4 %) |
| `*__cellp_R`, `_Rq`, `_D` | `$o->$name` read / quiet read / isset over a cell | 9.4 + 3.8 + 9.8 = 23.0 (7.2 %) | 33.6 + 14.7 + 33.6 = 81.9 (14.1 %) |
| `*__ndyn`, `__closure_ndyn` | `$o->$name` store / unset per scope | 9.6 + 13.2 = 22.8 (7.2 %) | 11.6 + 8.4 = 20.0 (3.4 %) |
| `__mc_unser*` | unserialize store fallbacks | 10.5 | 9.5 |
| `__mc_pset` / `__mc_pget` | per-property reflection setters / getters | 7.8 / 1.9 | 4.2 / 1.9 |
| method thunks (`…$t`, `(env, argc, argv)` ABI) | dynamic-call entry per method, already built | 21.6 (32041) | 25.8 (44128) |

Laravel's 16054 `__cellmm_` helpers average 9.5 KB: a common name (`get`, `make`, `handle`) has hundreds of
implementing classes, and the same switch exists once per signature (argument types, result type, argument count)
and per calling scope.

## Design

One per-program table, keyed by (class id, lowercased member name), read by a shared runtime lookup; the per-class
behaviour lives in code that exists once per member (the method's thunk, the slot's row), not once per site, signature
and scope. The calling scope is a run-time argument (its class id, 0 = global code, −1 = sees every member: prelude
code, a bound closure); the messages name it through the class-name table, so they stay php's.

### Methods (stage 1)

```
nrt_mtab      {cid, class record}*                  sorted by class id      ObjectRuntime::FIND
class record  [n, {hash, row}*n]                    sorted by name hash     ObjectRuntime::FIND (MemoryAbi::stringHash)
row           [lcname, thunk, receiver mask, vis, decl cid, related ids, decl name]  (MemoryAbi::MTAB_ROW_*)
related ids   [n, id*] sorted                       protected: decl's ancestors and descendants (ObjectRuntime::CID_IN)
```

- A row's thunk is the method's existing dynamic-call thunk (`LowerClosures::makeThunk`, ABI `(env, argc, argv)`):
  php's argument coercion and TypeErrors, defaults, ArgumentCountError, by-value variadics, generators, return by
  reference — what `$o->$m()` and `call_user_func` already run. Rows are shared by content (an inherited method shares
  its parent's row).
- Where it runs: inside the shared method-call helper (`LowerCellShare::cellMethodHelpers`), not at the site. A name the
  table serves gets one helper per (name, argument types, result type) for every calling scope (`|tab` in the key):
  the scope travels as two extra operands (class id: 0 global code, −1 a bound closure; and its display name for the
  messages), so the per-scope helpers of a non-public name collapse into one. The site's code is what it was: one
  call of the helper (plus the lookup helper `k` first when an argument has effects, php's order).
- The helper body (`LowerCellObjects::cellTabCall`): the receiver's tag test, an 8-slot direct-mapped cache per helper
  keyed by (class id, scope + 1 << 32) — slot = the key's halves xor-ed, mod 8 — holding (key, thunk, receiver mask,
  method name); on a miss (or a non-object) one call of `__nat_meth_res` (prelude, a trace hop): the native
  `__nat_mres` (two binary searches, the visibility test, the fill); a class answering through `__call` gets an entry
  whose thunk is `__nat_magic_call`; anything else raises php's Error there ("Call to a member function m() on T",
  "Call to undefined method C::m()", "Call to private method D::m() from scope S" / "global scope"), its text built by
  `__nat_meth_msg` and `__nat_meth_miss` — frames of their own that name nothing, so the Error's trace is the site's.
  Then the helper's arguments are boxed into the frame's argument slots and the entry's thunk is called
  `(env, argc, argv, object, entry)`; the site's location record (`__nat_dsite`, an operand) gives the thunk's
  ArgumentCountError its "passed in F on line N".
- Visibility: public always; private when scope = declaring class; protected when the scope is in the row's related
  id set; −1 sees every member.
- A static method called through an instance: the cache's receiver mask is 0 (the thunk takes no receiver).
- The rows and thunks are demand-driven: the reach walk records every method name user code calls on a cell receiver
  (stdlib and prelude sites keep their switches: their bodies are absent from the walk that collects the stdlib's
  demand), and the callable round builds a thunk and a row for that name on every live class (enums excluded: a
  thunk's receiver is no enum case).
- Only names at least `MemoryAbi::MTAB_MIN_CLASSES` (9) live classes answer take the table (`NBE_MTAB_MIN` overrides;
  a test case forces it with `// @nbe-mtab-all`): a switch arm calls the method directly with the site's typed
  arguments, the table boxes them through a thunk — `bench/cases/cell_mcall_mega.php` with the table forced runs
  0.45 s against the switch's 0.30 s (8 classes, best of 7). The table pays where the switch is big: many classes per
  name, and scoped names (one helper per calling scope before).

What stays a switch (the existing `__cellmm_` helper or the inline switch), decided per method name at lowering time:

| case | why |
|---|---|
| fewer than 9 live classes answer the name | the switch's direct calls are faster |
| some live class's method of that name has no thunk (a signature taking no cells, an uncompiled prelude body), or an enum answers it | no row to call: the table would answer "undefined" |
| a by-reference / variadic parameter in reach of the site's arguments, a spread, an untyped argument | the same exclusions the shared helpers have (`cellMethodMode`) |
| a rebound closure's `$this->m()`, an unscoped / rebound scope | the scope is the bind's run-time scope |
| a site in prelude or stdlib code | inline switch as before |
Not php-faithful before or after (unchanged): php calls the calling scope's own private method when the object is an
instance of the scope and the scope declares `m` private; the native lookup takes the object's class row.

### Stage 1 results

Both apps built with `NBE_REFUSE_ALL=stub` (a03545688 refuses `League\Uri\UriTemplate\VariableCanNotBeExtracted::dueTo`
on Laravel without it, before and after this change), `__text` MB:

| | before (a03545688 binaries) | after | `__cellmm_` before → after |
|---|---|---|---|
| symfony-demo | 318.1 | 302.3 (−5.0 %) | 21.8 → 0 |
| Laravel | 579.2 | 518.6 (−10.5 %) | 152.8 (16054 helpers) → 92.1 (12029) |

The rest of the output is unchanged (thunks, closures, rtramps within 0.1 MB). Laravel's remaining 92 MB are names
fewer than 9 classes answer (each still copied per scope when non-public) and the sites the table cannot take.
Requests (300 sequential GETs, curl): Laravel `/` and `/up`, demo `/en/blog/` within run-to-run noise of the old
binaries; RSS +0.5 MB (Laravel) / −0.9 MB (demo). Build (Laravel, -j all): 676 s wall, 7.9 GB max RSS.

### Properties (stage 2)

The unserialize table (`unser-store-table.md`) already holds, per (class id, property name), the slot offset, kind,
init word and bit, and the type check of a store. A dynamic read / isset / store (`$o->$name` over a cell or a wide
class: `__cellp_R/Rq/D`, `__ndyn`) reads the same records with two more words per row: the visibility and the declaring
class id (+ related ids for protected), and the class record's magic methods (`__get`, `__isset`, `__set`, `__unset`
thunks) and bag flag. One runtime helper per operation (`read`, `quiet read`, `isset`, `store`, `unset`) takes
(object, name, scope) and does what the switch arm did for the row's code: init check ("must not be accessed before
initialization"), readonly ("Cannot modify readonly property C::$p" — scope-dependent: modifiable only from the
declaring scope), typed store (the row's conversion and TypeError suffix), the bag for a dynamic property, the magic
method when the name is not visible / not declared. Rows the generic code cannot serve (hooks, virtual and lazy
classes, typed references, narrow `#[TypeDef]` slots, unions) keep their class in the residual switch, which the
lowering filters to them as `unserCode` does today. `__mc_pset` / `__mc_pget` (reflection, prelude scope: every
member visible) and the unserialize store read the same rows.

### Layout ownership

Row and record offsets are `MemoryAbi::MTAB_*` (methods) and the existing unserialize row layout (properties); the
emitters and the resolver read only those constants. Strings are immortal literals; every pointer is a relocation
(`AsmData`, `Reloc`), so Mach-O / ELF and arm64 / x86_64 share the emitter.

### Cost model

A cell method call through the table: the helper call, tag test, class-id load, one cache compare, argument boxes into
the frame, an indirect call, the thunk's unboxing and the result's box. A switch arm called the method directly with
the site's typed arguments. Hence the class-count threshold above.

### Notes

- `nrt_ctab1`'s method rows (the `$o->$m()` path) keep the declaring class as `classId << 2` in one word with the
  visibility bits; the inaccessible-method message printed "object" for its class. The table's rows carry the
  declaring class's display name instead (`MTAB_ROW_DNAME`). The `$o->$m()` path keeps that bug (not touched here).
