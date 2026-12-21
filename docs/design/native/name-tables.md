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
  name, and scoped names (one helper per calling scope before). A class answering the name through `__call` counts
  toward the 9 (the switch holds an arm for it too): Laravel's names declared by a few classes and answered by dozens
  of `__call` classes were 1594 switches over 20 KB, 47.7 MB (`mtab_call_size.sh`: 2388 → 420 bytes). The price is
  the thunk on a hot name few classes declare: 2 declaring + 10 `__call` classes, 2e7 calls, 0.17 → 0.22 s.
- Magic methods (`__get`, `__isset`, `__call`, `__serialize`, `__construct`, …) share the dynamic-name and cell-call
  helpers of their class's scope (`LowerBags::dynScope`); only clone, hook and `__mc_` bodies keep a scope of their own.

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

As landed (`LowerPtab`). `nrt_ptab = [n, {cid, record}*]`, sorted by class id. A class record `nrt_pcls_*` is
`[flags, n, {hash, row}*]`, sorted by name hash. `flags` holds the bag, readonly and `__get` / `__isset` / `__set` /
`__unset` bits (`MemoryAbi::PTAB_CLS_*`). A row `nrt_prow_*` has `MemoryAbi::PTAB_ROW_*` words. The first seven are
the unserialize store row (`unserRow`: name, store code | flags, offset, init word, init bit, TypeError suffix, aux).
After them come the read code (| `PTAB_READ_INIT`, `PTAB_READ_LAZY`), the visibility (| `PTAB_VIS_UNDECL`, `PTAB_VIS_RO`), the declaring
class id, its related-ids set (`nrt_mrel_*`, shared with stage 1), the declaring class's display name, and the next row
of the same name (php's private shadowing: a subclass's slot first, then each ancestor's private one).

The helpers stay per scope (`__cellp_R/Rq/D`, `__ndyn`). The scope is a compile-time constant in each one, and the
residual arms need it. The brief asked for the scope as a run-time argument, which was not done: with the class switch
gone, a per-scope helper is ~2 KB, so sharing across scopes would save little. Inside a helper:

1. `CID_IN` against the residual set (`nrt_pres_*`). A residual class keeps all its old arms: an enum, a class with
   virtual properties, or a name-hash clash. A single slot the generic code cannot serve has read code `UC_CODE`, and
   its row branches to its class's arms, restricted to those rows (`ptabCodeRow`; `ptabNameOnly` for the isset /
   unset switch). Such a slot is a hook, a narrow `#[TypeDef]` slot, an enum or `Ffi\Ptr` slot, a union, or an
   init-checked slot of a class with `__get`. A store sends a slot without an unserialize row, or a readonly or enum
   one, the same way.
2. A direct-mapped 16-entry site cache `nrt_icq_<fn>_<n>` of `[cid, name, word, kind]`.
   - A read or isset caches the slot offset of a plain slot, one with no init check.
   - A store caches the visible row.
   - Only immortal names (literals) enter the cache, because their address is their identity.
3. On a miss: `FIND` the class record, `FIND` the name hash, `STR_EQ`, then walk the shadow chain to the row this
   scope sees. Then check visibility. A hidden or undeclared name goes to the magic method or the bag (the class
   switch, now over table classes grouped by miss behaviour), or raises php's "Cannot access private/protected
   property C::$p".
4. Run the row's code:
   - a lazy-ghost holder's clear slot (`PTAB_READ_LAZY`) runs `__mc_lazy_init` first: read, isset, store;
   - read: the init check, then box by read code;
   - isset: null / empty tests;
   - store: `unserArm` in coercive mode (`$strict = false`), with the row's TypeError suffix. A readonly or code row
     goes to the class arms;
   - unset: a readonly row gets php's "Cannot unset readonly property" unless it is uninitialized and in its
     declaring scope; a typed slot has its init bit cleared; the old value is released.

`PTAB_MIN_CLASSES` (1; env `NBE_PTAB_MIN`, `NBE_OFF=ptab` disables) is the threshold. The table measured faster
than the switch on `dyn_prop_mega`, so it always applies.

Reuse, as decided:
- The store words are the unserialize rows' (`unserRow`, `unserArm`). The unserialize table itself stays separate:
  its keys exclude shadow slots and its codes are strict (only int widens to float), so merging the two would change
  `unserialize`.
- `__mc_pset` / `__mc_pget` (prelude scope: every member visible) are untouched. Their 9.2 MB (demo) / 5.8 MB
  (Laravel) is the next candidate. They would read the same rows with scope "any".

Fixed as a side effect (php-faithful now, covered by `dyn_prop_tab*`):
- private shadow slots no longer leak as `_shadow__Base__p` dynamic names on store;
- a subclass scope reads and writes its own private slot;
- `unset()` of an initialized readonly property raises.

### Stage 2 results

Builds use `NBE_REFUSE_ALL=stub`, `-j 0`. `__text` is in MB; the "before" column is stage 1 (b55491be3).

| | before | after | dynamic-name helpers before (a03545688 binaries; stage 1 did not touch them) → after |
|---|---|---|---|
| Laravel (a8bd56309) | 518.6 | 423.1 (−18.4 %) | `cellp_R/D/Rq` 78.2 → 3.8, `ndyn` + closure 19.1 → 2.5 |
| symfony-demo (fefa3fc1c) | 302.3 | 268.7 (−11.1 %) | `cellp_R/D/Rq` 22.0 → 2.0, `ndyn` + closure 21.8 → 9.7 |

Most of Laravel's helpers were lazy-ghost holders. A program that makes lazy ghosts tracks every typed slot, and
each holder kept its per-name arms until the `PTAB_READ_LAZY` row flag. The demo build predates the last two
commits (per-row code arms, lazy holders), so its remaining `ndyn` is expected to drop further; it was not rebuilt.

Laravel build: 676 → 639 s wall, 7.9 → 7.4 GB max RSS. Responses for `/` and `/up` are byte-identical to php. 300
sequential GETs of `/` take the same time as on the a03545688 binary (within curl noise), and RSS is −0.5 MB. The
demo smoke at fefa3fc1c (pages, login, admin, edit POST) matched php, timestamps aside.

Runtime (`bench/cases`, best of 7; the baseline is the same compiler with `NBE_OFF=ptab`):

| case | switch | table |
|---|---|---|
| dyn_prop_mega | 0.13 s | 0.10 s |
| dyn_dispatch | 0.22 s | 0.22 s (prop-write mono 5 → 8 ms, the rest equal) |
| cell_mcall_mega, oop, unserialize, loop | equal | equal |

`tests/native/ptab_size.sh` (30 classes × 6 names, 7 scopes) shrinks from 904.9 KB of helpers to 71.1 KB.

### Layout ownership

Row and record offsets are `MemoryAbi::MTAB_*` (methods) and `MemoryAbi::PTAB_*` (properties; the first seven words are the unserialize row); the
emitters and the resolver read only those constants. Strings are immortal literals; every pointer is a relocation
(`AsmData`, `Reloc`), so Mach-O / ELF and arm64 / x86_64 share the emitter.

### Cost model

A cell method call through the table: the helper call, tag test, class-id load, one cache compare, argument boxes into
the frame, an indirect call, the thunk's unboxing and the result's box. A switch arm called the method directly with
the site's typed arguments. Hence the class-count threshold above.

### Notes

- `nrt_ctab1`'s method rows (the `$o->$m()` path) keep the declaring class as `classId << 2` in one word with the
  visibility bits. The "object" in the inaccessible-method message no longer reproduces (`__nat_class_disp`). The scope
  the same message names is wrong inside a `Closure::bind`-scoped closure: #951.
- Pre-existing, on both backends and both native paths: `unset($o->$name)` of a typed property with a default does
  not uninitialize it (#952), and a read of a typed property unset in the constructor does not call `__get` (#953).
