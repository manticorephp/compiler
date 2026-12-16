# Native backend: compile-time name tables for dispatch by name

Status: design; stage 1 (method calls on a cell receiver) in progress. Native only; LLVM unchanged.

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
row           [lcname, thunk, static, vis, decl cid, related ids]           (MemoryAbi::MTAB_* offsets)
related ids   [n, id*] sorted                       protected: decl's ancestors and descendants (ObjectRuntime::CID_IN)
```

- A row's thunk is the method's existing dynamic-call thunk (`LowerClosures::makeThunk`, ABI `(env, argc, argv)`):
  php's argument coercion and TypeErrors, defaults, ArgumentCountError, by-value variadics, generators, return by
  reference — what `$o->$m()` and `call_user_func` already run. Rows are shared by content (an inherited method shares
  its parent's row).
- A cell method call site `$c->m(args)` becomes: the receiver's tag test (php's "Call to a member function m() on T"),
  a per-site inline cache keyed by class id (4 entries: class id, thunk, receiver mask), on a miss one call of the native
  resolver `__nat_mres(o, lcname, scope, ic)` (two binary searches, the visibility test, the cache fill), the arguments
  evaluated after the lookup (php's order: an undefined or inaccessible method raises before any argument runs), boxed
  into the frame's argument slots, one indirect call, the result cell converted to the site's type.
- The resolver answers 0 for what is not a plain visible row: then `__nat_meth_miss` (prelude PHP) raises php's
  Error (undefined method, "Call to private method D::m() from scope S" / "global scope") or, for a class with
  `__call`, the site's slow path `__nat_call_meth` calls it.
- Visibility: public always; private when scope = declaring class; protected when scope and the declaring class are
  one tree (the row's related id set). A cached entry is valid for the site's scope only: the cache is per site and
  the scope a site constant.
- A static method called through an instance: the row's static flag; the cache's receiver mask is 0 (the thunk takes
  no receiver).
- The table and the thunks are demand-driven: the reach walk records every method name called on a cell receiver
  (`LowerObjects::$lateCell`), and the callable round builds a thunk and a row for that name on every live class (one
  `new` reached, a Throwable, an enum).

What stays a switch (the existing `__cellmm_` helper or the inline switch), decided per method name at lowering time:

| case | why |
|---|---|
| some live class's method of that name has no thunk (a signature taking no cells, an uncompiled prelude body) | no row to call: the table would answer "undefined" |
| a by-reference / variadic parameter in reach of the site's arguments, a spread, an untyped argument | the same exclusions the shared helpers have (`cellMethodMode`) |
| a rebound closure's `$this->m()` | the scope is the bind's run-time scope |
| more arguments than the argument registers carry together with the resolver's operands | none in practice; the switch handles it |

Not php-faithful before or after (unchanged): php calls the calling scope's own private method when the object is an
instance of the scope and the scope declares `m` private; the native lookup takes the object's class row.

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

A cell method call through the table: tag test, class-id load, the cache probe (≤ 4 compares), argument boxes into
the frame, an indirect call, the thunk's unboxing. A switch arm called the method directly with the site's typed
arguments; the table adds the boxing and the thunk hop on a hit and the resolver (two binary searches) on a miss. A
site seeing more than four classes in rotation misses every time; `bench/cases/cell_mcall_mega.php` measures it.
