# Native backend: closures and callables (M5 + M5b, as built)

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
- **Dynamic call** (`Invoke_` on a cell, a string or an array; M5 form, M5b replaced the six cells by argv, below):
  the arguments are boxed (six cells, unused ones null) and `__nat_call_dyn(c, argc, a0..a5)` (prelude/native) resolves the callable: an object's thunk word, a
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

## M5b (as built, branch `spike/native-m5b`, 2026-11-18)

- **Any arity.** Isel passes arguments past x7 / d7 (arm64) and the sixth integer / eighth float (x86_64) on the
  stack in argument order (8-byte slots: every value is 64-bit, so Apple's packing is the same) and reads such params
  from the caller's area (above the frame record, or the frame in a leaf); the "more than 8 params" refusal is gone.
- **Thunks take `(env, argc, argv)`.** A dynamic call stores its boxed arguments to consecutive frame slots
  (evaluated first, so a nested dynamic call reuses the slots before they are written) and passes their address;
  `thunkEntry` loads each `__aN` when passed, else its default. `__nat_call_dyn(c, argc, argv)` resolves through
  `__nat_thunk_of` (+ `__nat_recv`). No arity limit; the thunk of a variadic function packs the rest of argv
  (`__nat_argv_rest`, a counted cell its boundary converts: `int ...$n` too).
- **Spread / named arguments** (into a callable, a known closure, a fixed-arity or variadic function, a method, a static
  method): the argument array is built in MIR (positional prefix literal, then `__nat_spread` / `__nat_named`) and
  `__nat_call_arr(c, args)` binds it against the thunk's parameter names (table 3 `[n, (thunk, "a,b")…]`, only in
  programs with such calls), with php's Errors (unknown named parameter, overwrite, positional after named);
  a skipped parameter is passed as `MemoryAbi::CELL_UNDEF_ARG`, replaced by its default or "Argument #N ($x) not
  passed". An array literal with spreads builds the same way (converted to the literal's element class).
- **Call-site text.** Before a dynamic call the caller points `nrt_dyn_site` at its record `{" in F on line N",
  " given, called in F on line N"}` (the empty record for a prelude / stdlib caller); a thunk's ArgumentCountError and
  boundary TypeErrors read it. Closures are named as php 8.4 does (`{closure:where:line}`, after `C::` in a class).
- **Bind.** Every closure descriptor carries a rebind fn (programs that rebind): a copy co-owning the captures with
  the new `$this` in the `$this` capture (wherever it sits; a top-level closure's late-bound `$this` is a null object
  slot of the body's `$this` class). `Closure::bind` / `->bindTo` / `->call` go through `__nat_closure_bind`.
- **Printing.** Each closure descriptor points at a view record (name, file, line, parameters, capture names and
  kinds); `__nat_closure_view` builds php's debug view (`static`, `this`, `parameter`) for var_dump / print_r;
  var_export prints `\Closure::__set_state(array(...))`.
- **Shutdown and exit.** `exit()` / `die` raise a static exit marker (class id past `Closure`'s): frames unwind
  dropping their locals, no catch takes it, no finally runs for it; the uncaught path runs the shutdown drain, the
  sweep of what is left, flushes and exits with the status. `register_shutdown_function` routes to
  prelude/native/shutdown.php; the drain runs once on each way out (script end before the globals' destructors, exit,
  after an uncaught exception's fatal line); a callback's throw goes to the exception handler (`__nrt_xh_call`)
  and the queue carries on; exit inside the shutdown sweep ends it. Routes apply to Monomorphize clones.
- **Computed method names.** User code building `[$o, <non-literal>]` gives every method of the instantiated
  classes a thunk and a table 1 row.
- **Typed-element boundaries.** A cell into a parameter the front end narrowed to `int[]` / `string[]` / `float[]` /
  `bool[]` / `C[]` / `mixed[][]` is converted by `ArrayRuntime::TYPED` (the buffer itself when it already holds that
  class, else a converted copy, a misfit raising the boundary TypeError).
- **preg\_\***. The stdlib PCRE bodies compile natively (FFI to libpcre2-8; `Program::$libs` linked, cross builds write
  `<out>.ldflags`). General gaps closed on the way: `return null` from `?string`, a cell stored into an unknown-element
  array, `C::$a[k] = v`, untyped params as cells, a cell into a native builtin's scalar / array parameter, an omitted
  by-ref argument with a constant default, element writes / unsets through a cell property.
- **iterator_to_array / iterator_count**: prelude/native stand-ins without the generator arm.

Fixed on the way (native): `__mir_to_cell` of a borrowed value stored twice-counted (leaked per `preg_match`); a
cell argument's array / object payload was dropped before the call (use after free); the receiver `__nat_recv`
returns was leaked per dynamic closure call; an interface method whose single (or uniform) target narrowed its result
was not boxed for a cell site; a route stand-in's narrower result was not boxed.

## Ceilings (refused unless noted)

- Generators with by-ref captures or parameters (M8 refuses them).
- A by-ref parameter reached through a thunk binds only a REF cell argument (a spread of references); a value raises
  php's warning as an Error ("must be passed by reference, value given"). A user-code `$f($x)` passing a variable where
  some thunk of the program has a by-ref parameter at that position is refused at compile time (M6.9 below).
- A spread into an invoked closure's by-ref parameter (`$cl(...$args)`): the front end makes no references for it
  (it does for function / method calls), so the thunk raises the by-value Error.
- **Rebinding to another class**: the body reads `$this` at the offsets of the class it was compiled for, so
  `bindTo($objOfOtherClass)` raises an Error (php rebinds dynamically). The scope argument is ignored (lexical); a
  static closure bound to an object is copied (php warns and returns null). `->call()` on a top-level closure whose
  `$this` the front end did not type is refused (`property_access` on an unknown receiver).
- `Closure::fromCallable` of a runtime callable: the front end's wrapper forwards at most 8 arguments (shared MIR).
- A shutdown function that throws with no exception handler set: the queue stops and the exception is dropped
  (php prints it as fatal).
- Named arguments collected by a variadic parameter (`f(...$args)` with string keys into `...$rest`) raise
  "Unknown named parameter".
- php frees a call's argument temps inside the callee frame, native after the call: object handles reused after a
  throwing call can differ (`typed_property_uninit_ctor_analysis`).
- No cycle collector (pre-existing): `closure_capture_cycle_collected` and the gc cases stay wrong.
- A Monomorphize clone that keeps its original closure type is called through the thunk of the env actually passed.

## M6.9: references through closures (as built, branch `spike/native-m69`, 2026-11-19)

- **`use (&$x)`.** The captured local is an A name with a box ({@see RefPlan}: a frame box, or its module cell's
  static box for a `global` / `static` / superglobal source); the literal stores the box in the env word with a count
  (`ref_retain`). In the body the capture param is a kept by-ref param whose address is that word. The drop fn gives
  the count back by the box's value class (`boxRelFor`: a closure-typed box releases as an object or a cell), the
  rebind fn (`bindTo` / `Closure::bind` / `call`) retains it, the view record marks the kind + 8 and `__nat_clo_cap`
  reads through the box (var_dump prints the value without php's `&`). A name captured before its first store
  (`$f = function () use (&$f)`) takes the type of its first store, and the body's untyped reads of it are retyped.
- **Thunks of by-ref signatures** (plan decision 4). Each by-ref parameter is an A name of the thunk: a REF cell in argv
  binds its box (the thunk holds a count while the call runs), the not-passed mark / a missing optional argument gets a
  fresh box of the default, a plain value raises php's warning text as an Error. A typed parameter converts through
  M6.10's scratch (`refConvert`). A by-value parameter reads through a REF cell argument. Signatures refused (no thunk):
  a by-ref variadic, a by-ref parameter the callee keeps unless it is a cell, a typed-element array.
- **Spreads into by-ref parameters** (`f(...$a)`, methods, static methods; the front end first makes every element of
  `$a` a reference, `LowerFns::lowerRefSpread`): the argument array is built by `__nat_spread_ref` (prelude/native,
  `$acc[] = &$xs[$k]`) and passed by `__nat_call_arr_ref` as it is, so argv holds the REF cells; string keys fall back
  to `__nat_call_arr` (by value). Demanded only when the spread may reach a user by-ref parameter.
- **`&...$xs`**: the front end packs `RefCell_`s; the callee's `foreach ($xs as &$x)` over that cell-element pack is the
  scoped walk (`foreachArray`, element addresses through the REF cells), no longer the dynamic-foreach refusal.
- **Cell receivers**: `RefPlan` sees the instantiated classes' methods as the targets of a call on a cell receiver, so
  by-ref arguments there are S slots / boxes as for a typed receiver.

## M5b tally (`tools/native_refusals.sh --run`)

Closure sample (242 cases: closure / callable / call_user / lambda / arrow / fn_ / invoke / bind /
preg_replace_callback / shutdown / iterator_to_array) 54 → **83 pass**; stdlib sample (584) 207 → **259**; object
sample (795) 238 → **274**. Cases that compile now but differ from php all raise an explicit Error or TypeError
rather than print wrong data: an internal function named by a string built at run time (`'str' . 'len'`) or a
native builtin named dynamically (`max`) is not in table 0; named arguments collected by a variadic; `count()` of
an `ArrayObject` in a cell; `strlen(null)` raises (native policy); a missing array key throws (Manticore throws
where php warns). Fixed from the tally: `__mir_to_cell` double count, a cell argument's payload dropped before the
call, mixed raw / cell stores into one unknown-element array (a typed store boxes once the buffer holds cells), `?string` null in loose compares and
`isset` of a property, an element store through a cell property yielding a cell where its class is typed.
