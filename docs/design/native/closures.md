# Native backend: closures and callables (M5, as built)

Branch `spike/native-m5`, 2026-11-18. Code: `Native\LowerClosures` (trait of `Lower`), `prelude/native/callables.php`,
the cell-receiver half in `Native\LowerCellObjects`. No shared MIR changed; the LLVM path is untouched.

## Representation

- **A closure is a native object.** Header (desc, rc, handle), then one word per by-value capture in the literal's
  order (`ld`/`ldf` at `OBJECT_HEADER_SIZE + 8i`). Pooled like any instance (`ObjectRuntime::newSym`), so it takes an
  object handle as php does. Descriptor `nrt_cd_clo_<id>`: class id `ClassTable::$closureId` (one id for every
  closure, past all class and enum ids, named `Closure` in the cname table), drop fn `nrt_drop_clo_<id>` releasing the
  counted captures (string / array / object / cell), pool word, and a **thunk word** (`LowerClosures::thunkAt()`,
  appended after the pool word; every class and enum descriptor carries it, a class's holds its `__invoke` thunk).
- **`callable` / `Closure` types are cells.** `eraseCallables` rewrites every KIND_CLOSURE type (nodes, params,
  returns, property and static slots, array elements) to `cell` before lowering: such a value may be a closure, a
  function-name string or a callable array. A literal's own type `obj<__closure_N>` stays an object (`kind` `o`).
- **Ownership.** The plan's `closure` flavor is the object helpers on an `o` local and the cell helpers on a `c`
  local; `freshObj` takes `closure` temps. A closure literal returned from an object-typed function is a fresh +1
  (the shared `returnRetain` reads it as a borrow; native overrides it in `ret`).

## Calls

- **Known closure** (`Invoke_` on `obj<__closure_N>`): a direct `call __closure_N(env, args…)`. The body's first
  param is `env`; its capture params are loaded from the env words at entry (`closureEntry`; their MIR types are
  `unknown`, the literal gives the class). Arguments go through `argVals` (defaults, cell boundaries, by-ref copy-back);
  extra arguments are evaluated and dropped; too few raise php's `ArgumentCountError` at run time (a branch the caller
  may not take: `array_filter`'s modes). A callee read off a slot is held for the call.
- **Thunks.** Every closure, every function a string may name and every method a callable array may name gets
  `<fn>$t(__env, __argc, __a0..)`: a synthesized MIR function whose body is `return box(call)` (an `Invoke_` on the env
  for a closure, a `Call` for a function / method). `thunkEntry` raises `ArgumentCountError` below the required
  count and fills defaults past `argc`; each `__aN` cell converts at the callee's boundary (`cellArg` → `unboxTo`,
  now also into array / object / interface slots: tag + class-id check, else the boundary `TypeError`,
  `CellRuntime::ARG_FAIL`).
- **Dynamic call** (`Invoke_` on a cell, a string or an array): the arguments are boxed (six cells, unused ones
  null) and `__nat_call_dyn(c, argc, a0..a5)` (prelude/native) resolves the callable: an object's thunk word, a
  function name in table 0, `'C::m'` / `[C::class, 'm']` through tables 2 and 1 (static check), `[$o, 'm']` by the
  object's class id in table 1. The call itself is the native builtin `__nat_thunk_call` (one `calli` whose target
  list is every thunk; with one thunk in the program the inliner's I5 rewrite turns it into a `call` and inlines it).
  php's Errors: undefined function / method, `Class "X" not found`, non-static called statically, the three array
  shape errors, `Object of type C is not callable`, `Value of type T is not callable`.
- **Tables** (`callableTables`, per program, `__DATA,__const`): 0 functions `[n, (lcname, thunk)…]`, 1 methods
  `[n, (cid, lcname, name, thunk, static)…]`, 2 classes `[n, (lcname, cid)…]`; read by `__nat_word` / `__nat_str`.
  Filled at the end of the reachable walk (`callableRound`) only when the program has a dynamic call: every user
  function; internal functions a string literal names in a callable position (call argument, stored / returned
  value) — a stdlib body is a demand of the next front-end round, a native builtin gets a typed wrapper
  (`BI_SIGS`, `__nat_bi_<name>`); methods string literals name, on instantiated classes and classes a `'C::m'` /
  class-name literal names; `__invoke`.
- **Builtins.** `is_callable` (an object folds; else `__nat_is_callable`), `__mir_throw_error`, `__mir_to_cell`
  (a counted cell). First-class callable syntax, `Closure::fromCallable` of a literal, `call_user_func(_array)` with
  a literal and most callback stdlib calls are resolved or fused by the front end (InlineClosures / Monomorphize).
- **Callback stdlib** compiles from its prelude bodies: `array_map`, `array_filter` (modes), `array_reduce`,
  `array_walk` (by-ref closure params), `usort` / `uasort` / `uksort` (stable merge sort: php 8's order for equal
  elements), `sort` / `rsort` / `asort` / `arsort` / `ksort` / `krsort` with flags, `array_search` strict.
- **`set_exception_handler`** with a closure or a callable array: the value goes on a PHP stack (`__nat_xh_stack`)
  and the native handler stack holds `__nat_xh_dispatch`; a name handler pushes null there so `restore_` pops both.

## Fixed on the way (native)

`int_const 1 : bool` (a folded `is_callable('f')`) boxed as an int; a foreach key the body reads as a cell over a
`vec` the front end typed from a string-keyed store (array_map keeps keys) read raw words; cell-receiver arms over
classes no `new` reaches called uncompiled bodies (ArrayObject::offsetGet). From the tally: object elements of an array compare trapped (`[$a] == [$b]`, now the object compare); two closures compare as php (same object equal, others not); `json_encode` ignored JsonSerializable (`__mc_json_ser` now has a prelude/native body); a typed method call over an interface takes arms only for classes the program instantiates (closed world; none → the call is dead) and boxes when the targets' narrowed returns differ; Errors name a bool by its value (`false given`, `on false`, `CellRuntime::VALNAME`); `(array)` of a Throwable dropped the runtime's backtrace columns; a private member read in a closure declared outside any class raises php's Error; `$f->__invoke()`; callable method names match in any case; a function a literal names but whose signature takes no cells is refused (it was a runtime undefined-function Error).

## Ceilings (refused unless noted)

- By-ref capture `use (&$x)` (M6); generators (M8); named arguments to a callable; a spread into a dynamic call;
  more than six arguments through a dynamic call.
- A closure whose signature takes no cells (by-ref / variadic params, more than six) has no thunk: called
  dynamically it raises "Object of type Closure is not callable" (php calls it).
- `Closure::fromCallable` of a non-literal callable: the front end's generic wrapper has nine params (> 8).
- Dynamic-call `ArgumentCountError` / `TypeError` omit php's `passed in F on line N` / `called in F on line N`.
- A method named only by a computed string (`[$o, 'get' . $x]`) is not in table 1: undefined-method Error.
- `register_shutdown_function` (its prelude queue is drained by the LLVM path's atexit hook).
- `preg_replace_callback` (its stdlib body reaches a native null-const gap), `iterator_to_array` over the prelude
  `ArrayIterator` (a cell-property gap in that class); `bind` / `bindTo` / `call`; `var_dump` of a closure.
- `var_dump` / `print_r` / `var_export` of a closure raise "native: printing a Closure is not supported" (php 8.4+ prints name / file / line).
- A cell argument into a typed-element array parameter (`int[]`) is refused: its elements would need unboxing.
- php frees a call's argument temps inside the callee frame, native after the call: object handles reused after a throwing call can differ (`typed_property_uninit_ctor_analysis`).
- No cycle collector (pre-existing): `closure_capture_cycle_collected` and the gc cases stay wrong.
- A Monomorphize clone that keeps its original closure type (`uasort` → `usort$mono$…closure_<original>`) is
  called through the thunk of the env actually passed (correct, slower).
