# Native backend: the stdlib from source (M2)

Status: as built, 2026-11-17, branch `spike/native-m2`. Plan row: `gaps.md` §1 "Stdlib / prelude linkage", M2.

A native binary never links `lib/manticore_stdlib.o` (LLVM-built). Every stdlib or prelude function a native
program reaches is compiled from its PHP body by this backend, through the same MIR → LIR pipeline as the
program. Builtins that the LLVM path implements in its emitter are either lowered natively (inline LIR or a
generated helper) or routed to the prelude function the LLVM builtin itself ends in. Only libc is linked.

## 1. How the front end gets the bodies

`CompileCommand::nativeModule` (native compiles only; the LLVM path is untouched):

1. `Native\StdlibSource::load()` lexes every stdlib file (`src/Runtime/**.php`, as `discover_stdlib_files`
   reads them) plus the native-only PHP runtime `prelude/native/*.php` into **units**: one per top-level
   function, class or const, each with its namespace, its file's `use` lines, its source lines and its
   demand keys. A key is `f:name` for a call / `new` / static access (answered by a function or class unit)
   and `r:name` for any other mention (answered by a class or const unit), so a type name or a constant never
   pulls a function. The first file to declare a name wins (stdlib before `prelude/native`).
2. Roots = the program's own demand keys. The closure over unit keys also follows the **routing registry**
   (`Compile\Native\Routes`, one table the lowering reads too: `Lower::ROUTES` / `ARITY_ROUTES` are aliases of it):
   a mention of a routed builtin demands its helper (`explode` → `__nat_explode`, `sprintf` → `__mc_format`), `REACH`
   adds what a name's lowering reaches that no body names (`var_dump` → `__mc_dtoa_core`, `set_exception_handler` →
   `__nat_xh_*`), and `Routes::constructHelpers` maps SYNTAX to helpers the front end emits without the source
   naming them (`match` → `__mc_unhandled_match_msg`, `finally` → `__mc_finally_chain`, `$f(…)` / `__invoke` /
   spread / `bindTo` → the `__nat_call_*` family; with the dynamic-call family demanded, a program's string literals
   that spell a function name are demanded too: they get thunks). The same scan runs over every indexed unit, so a
   helper reached through a stdlib / prelude/native body is found by the closure. `prelude/*.php` is indexed for
   dependencies only (kind `p`, no text: the front end loads the prelude itself), so a prelude function a route
   lands on (`__mir_var_dump`) carries its stdlib callees into the demand. The closure over unit keys is cut out of the files and handed to `lower_module` as one extra source, braced per namespace
   (`namespace Runtime\Libc { use …; function … }`). Excluded: global functions / classes the program declares
   itself, and global functions in `Lower::BUILTIN_SET` (lowered inline; their stdlib twins are not compiled).
3. The `.sig` externs stay imported (they type everything the unit does not define); a unit definition
   shadows its extern (`fnDecls` wins). Two `.sig` artefacts are removed for the unit's names: imported class
   metadata (the front end refuses a class declared twice) and the stdlib build's own Monomorphize clones
   (`f$mono$p0_vec_int`, which this module mints again from the body — kept, the clone would stay a body-less
   extern).
4. After `lower_module`, `Lower::externCallees` walks the reachable set without refusing; a body-less callee
   the index has (a name the registry missed, a clone's base name) joins the roots and the front end runs
   again — at most 8 rounds. This is the FALLBACK: the common case is **one round** (`MANTICORE_PHASE_TRACE=1`
   prints `native stdlib rounds: N`). `NBE_ROUNDS=1` turns a second round into a compile error naming the
   missed helpers (and ignores the rounds hint, which would hide them); `tests/native/run.sh` sets it, so a
   lowering that starts reaching a helper `Routes` does not demand fails the suite, not a timing.
   `tools/native_routes_test.php` checks every helper the registry names is defined in the prelude or stdlib.

Debug: `NBE_STDLIB_DUMP=path` writes the unit of the last round; `MANTICORE_PHASE_TRACE=1` prints
`native stdlib index` and one `native stdlib round N: R roots` line per round.

**Alternatives rejected.** Linking stdlib.o or the `.sig`'s LLVM parts: ruled out (no LLVM pairing). Merging
the whole stdlib source into every program: 37.8k lines through every MIR pass — the front end would cost
seconds for a hello world. Lazily producing MIR per reachable function inside `lower_module`: the passes
(InferTypes fixpoints, Monomorphize, OwnershipFlow) are whole-module; doing it per function would mean
re-entering them, a shared-MIR change. The source-level cut keeps the front-end cost proportional to the
closure, with no shared-code change.

## 2. Which names stay builtins

Rule: a PHP body when one exists (stdlib twin, prelude), a native builtin for hot primitives and for the
LLVM emitter builtins nothing in PHP can express.

| kind | names | how |
|---|---|---|
| inline LIR (pre-M2) | `strlen strtoupper str_repeat abs sqrt floor ceil count sizeof in_array array_key_exists implode array_sum intdiv is_* get_class memory_get_peak_usage` | unchanged |
| inline LIR / `StdRuntime` helper (new) | `ord chr` (chr = an address in a 256-entry immortal one-byte string table, no allocation), `strtolower`, `substr` (php 8 clamping, `?int` length), `strlen` of a cell, `is_object`, `count` of a cell (TypeError otherwise), `intval floatval` and `(int)/(float)/(bool)` of a string or cell (the cell cast helpers), `spl_object_id` (objects now carry php's handle, LIFO reuse of freed handles), `__str_byte_at`, `__float_bits`, `__ryu_msp` (Ryu mulShift64 over the small pow5 tables, new LIR ops `umulh` / `shr`), `max min` (int / float chains, a cell form through `CMP`), `__mc_fmt_int/float/str` (one C conversion via libc `snprintf`, variadic on the stack per the Apple ABI), `__mc_fast_list / __mc_fast_cat` (answer false: the generic walk runs) | `LowerBuiltins::stdBuiltin`, `StdRuntime` |
| routed to PHP (`Lower::ROUTES`) | `var_dump` → `__mir_var_dump`, `print_r` → `__mir_print_r_str`, `var_export` → `__mir_var_export`, `sprintf / printf` → `__mc_format` (args packed as a `vec[cell]` literal), `__mir_float_repr` → `__mc_dtoa_core`, `implode / join` of non-string elements → `__nat_implode` | `LowerBuiltins::routed`: a synthetic MIR `Call` through the ordinary call path, so boxing into the `mixed` parameter and ownership are the call path's |
| over-arity forms (`Lower::ARITY_ROUTES`) | `array_keys($a, $search[, $strict])` → `__mc_array_keys_search` | the stdlib body has the one-arg form only |
| native-only PHP (`prelude/native/`) | `round` (php's HALF_UP algorithm), `__nat_implode` | compiled like the stdlib; never read by the LLVM path |
| libc | every `#[Ffi\Symbol]` binding (`Runtime\Libc\*`) | `LowerBuiltins::ffiCall`: `bl _sym`, ints / `Ffi\Ptr` in X regs (Ptr is an int-class value natively), strings as data pointers, doubles in d regs, narrow C returns sign- / zero-extended per `#[CType]`; C variadics and f32 refused |

A codegen-builtin call the front end left unpadded (it took the name for a builtin) gets the body's constant
defaults appended (`withDefaults`); an omitted optional by-ref scalar gets a scratch frame slot.

## 3. Language work the bodies needed (all native-side)

- `foreach` over a cell, and over an array whose element type is erased (`array<unknown>`, or `vec[cell]` — a
  bare `array` parameter): the value is a cell made from the element word by the buffer's hint
  (`StdRuntime::ELEM_CELL`), the key a cell (or an int when every read is typed int). Same for element reads:
  a `cell`-typed read of an erased array consults the hint first (inline CELL test, helper otherwise). This
  closed a latent miscompile: a typed array passed where the front end erased (a `vec[cell]` parameter) was
  read with its raw words reinterpreted as cells.
- `$x instanceof C` on a cell; narrowed reads of a cell local (`instanceof` / `is_array` / `is_string` →
  payload; int / float → the cast helpers); a local stored as int, float and cell becomes a cell local.
- String `== === < <=> …` with string operands (the cell compare helpers' php 8 rules); string offsets
  `$s[$i]` (immortal one-byte strings) and `$s[$i] = $c` (copy-on-write, space padding).
- `??` over a string element (conditional ownership: each arm +1 when the plan owns the result).
- Conditional return arms (`Return_::$ownArms`): the arm that is the returned word moves, the others drop.
- Packed variadic parameters (the call site's MIR already passes one array literal).
- Object arms of the printers (`__mir_dump_object`, `__mir_print_r_object`, `__mir_export_object`, generated
  from the class table) are compiled only when an object can exist: a `new` that is not thrown at once, or a
  `catch`. Otherwise they are trapping stubs — they cannot run, since `is_object` of every value is false.

## 4. Deviations, ceilings

- `round()`: matches php 8.5 on two random sets (1.9M values × precisions, 0 differences); only
  `PHP_ROUND_HALF_UP` (others throw ValueError). The reconstruction (`prelude/native/math.php`): an integral value
  at precision 0 is returned as is; the floor at the scale is replaced by the next integral when that divides back
  to the same double; a scaled value of 1e16 or more is returned as is; then the midpoint test.
- `$s[$i]` past either end: php warns and answers ""; here `OutOfBoundsException("Uninitialized string offset N")`
  (project rule: throw where php warns).
- A BIGINT element read through `ELEM_CELL` gets a fresh box that the borrow-reading caller never drops (leak of
  one box per read of an int past 48 bits from an erased array).
- `foreach` over a fresh cell (a call's result) is refused.
- `snprintf`'s variadic argument follows the Apple ABI (stack); Linux needs the d-register rule (M10).
- Still refused, found while writing the cases: `sort` family and every callback function (closures, M5);
  `array_count_values` (`+` on a cell element under `??`), `array_pad`, `array_fill_keys` (a cell read the
  prelude body's specialisation leaves typed `cell` without a slot); objects in `var_dump` (needs `(array)$obj`,
  `__mir_obj_bag`, `__mir_enum_name` natively: M4).
- Installed layout: the index reads `src/Runtime` next to the compiler; a release tarball without sources has
  no stdlib for native (same as `discover_stdlib_files`).

## 5. LLVM-path bugs found (filed, not fixed)

- #748 `sprintf("%G", 1e20)` drops php's `.0` (`1E+20`, php `1.0E+20`) — shared stdlib `__mc_format` / `__mc_fix_exp`.
- #749 an omitted by-reference parameter with default `null` reads non-null in the callee. Hit by this very
  backend (`Lower::reachable(Module, ?array &$externs = null)` silently ran in collect mode); the native code no
  longer uses that shape.

## 6. Refusal tally (`tools/native_refusals.sh`)

Sample: `tests/aot/cases` names matching printf, var_dump, print_r, round, json, number_format, implode,
explode, str_, count, string_, array_ (≈585 cases). Key = the first refusal, function name dropped.

| | before M2 (fb8e908d) | after M2 |
|---|---|---|
| compiled | 29 (not run) | 101: **89 pass** (byte-identical to php's expected), 12 wrong (see below) |
| top blockers | `call to non-user function var_dump` 184, `extern/generator/ffi function` 110, `print_r` 29, `substr` 19, `var_export` 12, `get_debug_type` 12, `round` 10, `printf` 10, `array_shift` 7, `sprintf` 6, `chr` 6 … | `__mir_obj_bag` 76 (objects in var_dump: M4), closures 24 (M5), `(array)` cast of a cell 22, `cstr_to_str` 19, `array_pop` 18, cell `load_local` 15, `strcspn` 15, `str_from_buffer` 11, `array_shift` 9, cell `array_access` 10, `invoke` 8 (closures), `array_key_last` 8, generators 7 … |

The next unlocks by count: objects in the printers (M4: `(array)$obj`, `__mir_obj_bag`, `__mir_enum_name`),
closures (M5), the `array_pop / shift / unshift / key_last` builtins (by-ref array, no stdlib body), the
Ptr / C-string builtins (`cstr_to_str`, `str_from_buffer`, `peek_*`) the libc-backed stdlib bodies use.

**The 12 "wrong".** Three (`printf_basic`, `string_concat`, `string_var`) differ only by the expected file's
missing final newline (the tally compares bytes; the AOT runner does not). Fixed after the tally: two
SIGSEGVs were stdlib twins that only name the LLVM builtin (`function is_numeric($v) { return \is_numeric($v); }`
calls itself natively) — such a twin is now refused (`is_numeric`, `gettype`, …); one was a cell store into a
buffer that still held raw words (a typed array passed to a bare `array` parameter, then `$a[] = …` stamped CELL
over INT words) — the buffer is now boxed in place first (`StdRuntime::CELLIFY`). Open (native, not stdlib):
`array_cast_enum_case_segfaults`, `enum_array_cast_static`, `leak_array_cast_of_owned_call` (`(array)` of
objects / enums), `prop_array_cow_outside_store` (property array COW), `explode_negative_limit`,
`array_merge_nested_into_int_array_param` (a `vec[cell]` result stored into an `int[]` property).

## 7. After the merge with spike/native-backend (M1, M3, M10, inliner), 2026-11-18

Fixed (native bugs): php `explode()` with a negative limit (the prelude body is a bootstrap twin without it; native
routes to `__nat_explode`); `(array)` of an enum case named at compile time; `(array)` of a fresh array and array
results of static / method calls are owned by their consumer (they leaked); a local assigned from an array property
co-owns its buffer (a write to the local used to modify the property, and its drop freed it). The tally now trims a
trailing newline like `tests/aot/run.sh`.

Stdlib index cache (`<cache>/native-stdlib/<sha1>.idx`, key: compiler id + path / size / mtime of every
`src/Runtime` and `prelude/native` file): index 88 ms cold → 3-4 ms warm; `var_dump` + `printf` hello compile
0.43 s cold → 0.28 s warm (object cache off).

Tally on the merged tree (same ~585-case sample): **108 pass**, 4 wrong, the rest refused. Top refusals:
`is_numeric` 67, `get_debug_type` 15 and `gettype` 6 (stdlib twins that only name the LLVM builtin: next to
implement natively), `__mir_obj_bag` 65 (objects in var_dump), `cstr_to_str` 19, `array_pop` 18, `strcspn` 11,
`str_from_buffer` 9, `array_shift` 9. The 4 wrong are outside the stdlib route: `array_identity_compare` and
`global_int_array_typed_int` (`$GLOBALS` / `global` arrays), `array_return_nullarm_widen` and
`stringable_cell_arg_to_string_param` (a `?string` return / parameter boundary refuses null).
## 8. Nullable boundaries, globals, builtin-only twins (2026-11-18)

- `?string` lowers to `string` in MIR; null is the null pointer. A null cell now passes a `?string` parameter / return
  (MIR appends `Param::$nullHinted` and `FunctionDef::$returnNullHinted`, read only by native; LLVM IR unchanged),
  the TypeError spells `?string`. The common consumers take the null pointer as "": concat parts, the concat
  helper, echo, `strlen`, `.=` (`reserve`); boxing it gives CELL_NULL (cell compares, `=== null`, var_dump). Other
  string helpers (`strtoupper`, `substr`, …) still assume a real string. `?int` / `?float` / `?bool` are cells already.
- `$GLOBALS['x']` and `global $x` share the module cell `@g_x` as the static box (value at +8), and a store / read
  through `$GLOBALS` uses the representation the reachable `global` bindings agree on (refused when they disagree).
- `prelude/native` is indexed before `src/Runtime`, so its php-exact bodies replace stdlib twins that only call the
  LLVM builtin: `is_numeric`, `gettype`, `get_debug_type`, `dechex`, `addslashes` (verified against php); plus
  `strcspn`. Native builtins: `cstr_to_str`, `str_from_buffer`, `get_class` of a cell. Still a builtin-only twin:
  `is_callable` (needs callables).
- Tally on 354d9125 (merged with M11): **114 pass, 0 wrong**. Top refusals: `__mir_obj_bag` 84 (M4), `int_to_ptr` 27,
  `array_pop` 18, `array_shift` 9, `array_key_last` 8, generators 7, `array_unshift` 7.

## 9. Null strings, array ends, raw memory (2026-11-18)

- **A `?string` holding null is `Runtime::NULL_STR`**: an immortal empty string at its own address, made at the
  nullable boundary and for a string local read before its first store. Every string consumer (helpers, libc, inline
  reads) therefore reads "" — php's coercion of null to an internal string parameter (php also prints a deprecation;
  the LLVM path coerces silently, and native matches the LLVM path). Boxing it (and a never-written 0) gives
  CELL_NULL, and `===` / `!==` with a string operand compares boxed values, so `$s === null` is true and
  `$s === ''` false for it; `$s ?? $default` takes the default. Test: `null_string_sinks` (16 sinks).
- **`array_pop` / `array_shift` / `array_unshift` / `array_key_first` / `array_key_last`** (`StdRuntime::POP`,
  `KEY_END`, `WORD_AT`, `REINDEX`): on any array lvalue (`separated` + `writeBack`). Pop removes the last element in
  place — packed: length and next index step back; hashed: the entry is unset and the next index steps back only
  when the popped int key was the last one handed out (php's rule). Shift / unshift rebuild the buffer like php's
  re-index (int keys renumbered from 0, string keys kept, each moved element retained, the old buffer released).
  The removed element's +1 moves to the result (a cell by the buffer hint, the element's class, or dropped in a
  statement). Ceiling: popping a statically empty `[]` (element type unknown) as a value is refused.
  Tests: `std_array_ends`, `leak_array_ends` (200k, flat).
- **Raw memory**: `int_to_ptr`, `ptr_to_int`, `ptr_offset`, `str_bytes`, `peek_*` / `poke_*` (8/16/32/64-bit,
  little-endian, signed and unsigned, f64) inline. Test: `ptr_peek_poke` (hand-written expected: superset).

## 10. Null into non-nullable parameters throws (2026-11-18, user decision)

php 8 deprecates (and coerces) null passed to a non-nullable scalar parameter of an internal function; the project
throws php 9's TypeError instead, in both backends, for user and internal functions alike:
`strtoupper(): Argument #1 ($string) must be of type string, null given` (user functions add php's
`, called in F on line N`). Natively the check is at the call boundary (`LowerBuiltins::nullArgChecks`, every
call to a compiled function) and in the native builtins with string parameters (`nullStrArg`): a string argument
holding `Runtime::NULL_STR`, or a CELL_NULL into a non-nullable numeric cell parameter (`round(int|float $num)`).
`NULL_STR` remains the representation of null inside a `?string` slot. Ceiling: a null into an erased union
parameter (`array|string`, typed `cell`) has no php spelling here and passes. Internal = taken from the stdlib /
prelude (`StdlibSource::$internal`, `FunctionDef::$isPrelude`). Stdlib parameter names made php-faithful where the
message names them (trim / ltrim / rtrim / ucfirst / lcfirst / ucwords / strrev / str_pad). The LLVM path still
coerces: repro `tests/aot/repro/wrong/null_to_internal_string_param_typeerror.php`, issue #751.
Test: `null_string_sinks` (hand-written expected).

## 11. Output buffering, runtime-built builtin names, one-round demand (2026-11-19, `spike/native-stdx`)

- **`ob_*`** run the LLVM path's own `prelude/ob.php` bodies (handlers, phases, `ob_get_status`, async context switch)
  over the same ten primitives (`__mir_ob_push/pop/level/len/peek/take/clean/inuse/incb/implicit`, same
  `MemoryAbi::OB_MAX_LEVELS`). `Runtime::ob` implements them: per level a malloc'd byte buffer (ptr, len, cap) and the
  in-use flag, plus the handler-running flag. Unlike the LLVM funnel (a headered string per level) a level holds raw
  bytes, because the native echo path is its own 64 KiB buffer: `peek` / `take` return a fresh owned string copy.
  `__nrt_out` (the funnel every echo, `print`, `printf`, `__mir_out_write_str` reaches) checks `depth | incb` first and
  hands the bytes to `__nrt_ob_write` when non-zero: a handler's own output is dropped, a level being drained is skipped
  (the LLVM `@__mir_ob_target` rules). `fwrite(STDOUT)` / `php://stdout` still bypass the buffers, as in php.
  `ob_implicit_flush` is a no-op (the echo buffer drains by size, not by a clock). Exit: `__nat_shutdown` (the register_shutdown_function queue's drain, demanded with `ob_start`) flushes every
  open level through `__mc_ob_shutdown` after the queue, on every way out. (A first version made a second drain symbol
  the runtime called; the self-built compiler then miscompiled itself, see residue.) `__mc_ob_call` is
  routed to `__nat_ob_call` (the handler through the dynamic-call family: an `[$obj, 'm']` handler needs no dynamic
  method call). Tests: `nat_ob_*` (10, php oracle; the aot `ob_*` cases).
- **Builtins by a runtime-built name** (`$f = 'str' . 'len'; $f(…)`): when the program has a dynamic call whose callee is
  not a literal, every inline builtin that has a typed wrapper (`LowerClosures::BI_SIGS`: `strlen strtoupper
  strtolower ord chr intval floatval is_* sqrt floor ceil intdiv str_repeat count max min`; `max` / `min` take exactly two
  arguments) is thunked, not just the names a literal spells. Ceiling: a stdlib function built from pieces
  (`'str' . 'rev'`) is found only if a literal spells it somewhere (the LLVM path's table holds every builtin; native's
  stdlib is demand-compiled), and `abs` (no cell form natively). Test: `nat_dyn_builtin_runtime_name`.
- **`strlen(null)`**: a literal null into a builtin's string parameter raises the project's TypeError at run time
  (§10) instead of being refused. Test: `nat_strlen_null_literal` (hand-written).
- **Named arguments collected by a variadic parameter** through a thunk (`$closure(1, n: 2)`, `g(...$assoc)`): a name the
  thunk's parameter list lacks goes to the variadic one (the names string of table 3 ends in `...`), carried in
  `__NatDyn::$extra` and merged, string-keyed, behind the positional rest by `__nat_rest_extra` (called by every
  variadic thunk). Test: `nat_named_into_variadic`.
- **Element writes into superglobals from a function** (`$_SERVER[$k] = $v` in `requestBegin`): the name is a box-bound
  cell (`global` / superglobal source), so `cellStoreElement` reads and writes the box's value word as it does a cell
  property slot. Test: `nat_superglobal_elem_write`.
- **One front-end round** (`NBE_ROUNDS=1`, cache.md §9): `Routes` now demands what the front end rewrites a call into
  or a construct needs — `count($x, $mode)` (two top-level arguments) → `__mc_count_mode` / `__mc_count_recursive`,
  `extract` → `__mc_extract_plan` / `__mc_extract_count`, `call_user_func` / `call_user_func_array`, `(expr)(…)`, `f(...)`
  → the dynamic-call family, `$_SERVER` → `__mc_server`, `$_ENV` → `__mc_env_mixed`, `ob_start` → its shutdown drain and
  handler call. Two checks in `StdlibSource::frontEnd` were wrong and demanded a second round for nothing: an
  extern spelled without a namespace names a GLOBAL function (`"free"` / `"read"` no longer match `Runtime\Libc\free`),
  and a class a bare mention (`catch (\FiberError)`) or a unit's dependency (`class Generator` through `yield` in a
  prelude method) already pulled counts as demanded. Test: `nat_rounds_one_names`.
- **Front end: a function whose only value returns are calls to itself** (`return $this->m($d - 1)`) is typed `cell`
  (`InferNodes::inferReturn`); a recursion inside an expression (`f($n - 1) + 1`) and mutual recursion stay `unknown` and
  native still refuses them (`backtrace_deep_recursion`). No function of `src/` changed type (none qualifies); the aot
  `recurs` / `narrow` / `infer` / `return` subsets are green.
- **Residue**: by-reference arguments the front end leaves `unknown` (`sort($got)` on an erased list,
  `socket_create_pair`: the value comes from `array_merge` of task results typed `unknown`); `extract()`; `abs` by a
  runtime-built name; a stdlib function by a piece-built name nothing spells.
- **Self-build hazard found on the way** (#773, fixed in the front end): a six-line change in `Lower::shutdownSym` made
  the self-built compiler miscompile itself (EhVerify's flow state, the Mach-O symbol offsets and, last, the register
  scan all read wrong: every vreg landed in `x9`), deterministically, from either bootstrap chain, while Zend ran the
  same source correctly. The chain: with the change, `prelude/ob.php`'s `__mc_ob_call` (`$o->$m(...)`) entered the
  compiler's own module, and one dynamic method call gives every class an invoke trampoline (`__mc_rtramp_*`). A
  trampoline hands each method `$a[0]` of its `mixed[]` arguments, and `InferScans::scanCallSiteArrayElems` took that
  cell site as the param's floor: `Ranges::add(array &$rs)` (the register scan; `EhVerify::flow(array &$pend)` and
  `ObjectWriter::blob(array &$off)` are the same shape) became `vec[cell]` while its direct caller kept a raw `int[]`
  buffer (a free function gets a Monomorphize clone per site; a method does not). Now a by-reference param retyped
  there is recorded in `byRefElemRetyped`, so its callers' arrays follow it to cell elements. Test: aot
  `byref_array_param_dynamic_invoke`. The trampolines themselves no longer drive that floor: a trampoline's call
  site is not counted for a by-value parameter (`InferTypes::callArgElemsAt`); its cell argument gets a typed copy at
  the call (`EmitLlvmCalls::trampCellArrayArg`, the decellify boundary, which now reads nested buffers by their own
  hint instead of conforming the caller's in place). A module without reflection synthesizes no trampoline for a
  method with a by-ref parameter (`TrampolineSynth::$byRefMethods`): the dynamic table never dispatched one. A
  docblock element claim (`@param int[] $xs` over a bare `array`, `Param::$docElemClaim`, user functions only) is
  checked on every path and both backends, direct or dynamic, a deliberate divergence from php, which ignores
  docblocks: a call whose known elements break it (the argument's element type, or an array literal's element at any
  depth the claim names) is a TypeError at the site (TypeCheck); a param a cell site floored to cell elements keeps that
  representation (the floor stays: removing it made ~100 doc-claimed params of `src/` receive cell buffers they read
  raw). Such a param is NOT checked at entry (dropped 2026-12-26, #1115: the walk was O(n) on every call, so a loop of
  calls was quadratic): its body reads cells, so a wrong element behaves as in php, failing only where php would;
  an unfloored param fed a cell array gets the typed copy, which raises
  at the copy (LLVM `trampCellArrayArg` / decellify; native checks the claim before `ArrayRuntime::TYPED`, which would
  otherwise coerce `'two'` to 0). A call that passes no cells pays nothing. The message is php's: `C::m(): Argument #1 ($xs)
  must be of type int, string given`. Monomorphize no longer clones around a claim. Ceilings: an untagged word with clear
  top 16 bits is accepted as a raw word only in an UNHINTED buffer (a CELL-stamped one holds cells only since #776, so
  there a `0.0` or denormal is a float); an object element is judged by tag, not class
  (`object given`); natively a runtime-built method name and a nested typed param (`array<int, int[]>`) fed cells at a
  direct site stay refusals. Found on the way, and fixed (#776, 2026-11-21, `spike/native-776`): `array_unshift` on a
  by-ref `array &$sib` param the callee reassigned to an object list stored a raw pointer into a cell buffer (the
  compiler's own `InferScans::refCallSite` has this shape). The producer was the front end, not unshift: the LLVM store
  through a by-ref array param CELLIFIES a typed-element value when the param's element channel is cell / unknown or the
  value is an object list (`EmitLlvmBuiltins::refStoreNeedsCellify` / `needsRefOutCellify`), while
  `InferNodes::inferStoreLocal` typed the name by the value (`vec[obj<N>]`), so every later mutator (`array_unshift`,
  `array_push`, `$sib[$k] = v`, `$sib[] = v`) wrote raw words into the cell buffer (`$sib[0] = new N` SIGSEGV'd, an int
  read back as a denormal). Now such a store types the name by the buffer it built (the value's shape, cell elements);
  native, which stored the typed buffer as it was, cellifies it at the same store (`LowerRefs::refStore`: `CELLIFY`, an
  enum list `ENUM_CELLS`). A CELL param slot (`?array &$out`) takes the array flat and is untouched. Tests: aot
  `byref_param_assign_then_unshift_object`, `byref_param_assign_then_mutate` (unshift / push / splice / pop / shift /
  element and append stores, int / string / float / object / enum / assoc), native `nat_byref_param_assign_then_mutate`,
  `nat_claim_cell_zero`. With it the claim check's raw-word rule is strict for CELL-stamped buffers (both backends);
  the self-built compiler builds itself through it. Tests:
  `byref_array_param_dyn_trampoline`, `tramp_typed_array_args_conform`, `docblock_elem_claim_typeerror`, native
  `nat_docblock_elem_claim`. With both, the trigger tree self-builds to a byte-identical second generation in
  normal time (174 s; the plain tree 169-222 s on the same machine). The workaround shapes (the ob drain in
  `__nat_shutdown`, writers returning offsets, EhVerify ints) stay: they are no worse code.
- **Claim cost (historical: the entry check is gone, #1115), and the abandoned no-floor attempt** (2026-11-20, `spike/native-sbug`). The entry check costs the
  self-build nothing measurable: the `src/` application build (`build --apps-only`, cold object cache) takes 456-462 s
  user CPU with the 91987161e compiler and 458-461 s with the checking one (wall time was noise: load average 100-190
  from parallel agents). The first attempt dropped the floor for claimed params and gave every CELL argument the
  trampoline's typed copy; its self-built compiler hit an ASan heap-buffer-overflow in `__mir_array_compact` under
  `lower_module`. The trampoline copy itself is clean: user programs feeding cell arrays (packed, hashed with
  tombstones, nested, holding REFs, object and string elements) to claimed params through `$o->$m()`,
  `call_user_func`, `call_user_func_array`, `'C::m'` and `[$o, 'm']` run ASan-clean (stdlib and app built with
  `MANTICORE_ASAN=1`). What broke was the compiler's own data: without the floor, ~100 doc-claimed params of `src/`
  received buffers in another representation than they read, and a CELL-stamped buffer can hold raw pointers (#776's
  shape sits in `InferScans::refCallSite`), so a copy that decodes by the cell tag reads a pointer as a double. Not
  reduced further than #776; the floor stays until such producers are fixed. #776 is fixed now (above); retrying the
  no-floor attempt is the next step, not yet measured.

## 12. Residue round (2026-11-20, `spike/native-res`)

- **Recursion inside an expression, mutual recursion** (shared front end, both backends): a value return whose type
  is `unknown` only because it reads a still-untyped call back into the function (`return f($n - 1) + 1`,
  `$n * fact($n - 1)`, `cat($n - 1) . 'x'`) or into an untyped function that calls back into it (plain calls only;
  `callsBackInto` walks the plain callees, cached per run) is left out of the return union (by induction on the call
  depth it adds nothing the other returns do not). The signature the other returns give is then checked by one more
  body pass with those calls typed by it (`InferNodes::inferFunction`): it holds when that pass ends on the same
  signature and a known union; else (after three tries) the function is marked `recOff` and inferred the old way,
  recursion merged. All-recursive returns keep the old cell rule. Method calls are never excluded (an override may
  answer another type). Tests: `nat_recursion_in_expr`, aot `infer_recursion_in_expr`; `backtrace_deep_recursion`
  now compiles natively.
- **A ternary guard narrows only its arms' reads** (shared): `joinArmLocals` restores the pre-arm type of a name
  neither arm stored (`$c instanceof \Closure ? $c != $p : $c !== $p` left `$c` `unknown` past the join: `closure`
  ∪ `obj<Closure>`). Test: `nat_narrow_ternary_join`; `callable_return_of_cell_retained` compiles natively.
- **`abs`** of a cell (the LLVM `biAbs` rule: fabs of a float, the int's abs, re-boxed) and by a runtime-built name
  (`BI_SIGS` `abs`, `sizeof`). Test: `nat_dyn_builtin_abs`.
- **`__call` / `__callStatic` behind callable arrays**: table 1 always takes them; `__nat_thunk_of` falls back to them
  for a method the class lacks (`__NatDyn::$magic`), and `__nat_call_dyn` / `__nat_call_arr` hand the thunk
  `(name, args)`; `is_callable([$o, 'x'])` answers them. Test: `nat_is_callable_magic`
  (`is_callable_runtime_pair` passes natively).
- **`@$s[$i]`** past the end answers `""` (php's warning silenced; unsilenced the read still raises
  OutOfBoundsException): `ArrayAccess_::silenced`, set by `LowerFromAst` on the dims under `@`, copied by `NodeClone`
  (no LLVM output change). Test: `nat_str_offset_silenced`; `str_offset_oob_read_no_leak` passes natively.
- **`$a[$k] ?? default` over an array element** (`coalesceObj` takes arrays): a non-null default as is; `?? null`
  only where it is boxed into a cell (native `[]` is the null pointer, so a raw array result cannot carry null and
  stays refused there). Test: `nat_coalesce_array_elem`.
- **The `unknown` parity floor: studied, not landed** (its root closed in §13). EmitLlvm lowers `unknown` as a raw i64 word whose meaning each
  consumer guesses (a cell inside a thunk, a raw pointer from a typed caller, `plausiblePtrIr` sniffing); natively a
  function whose param / return is `unknown` is refused. Measured: treating `unknown` as a cell everywhere natively
  (`Lower::kind`) compiled the three samples and printed wrong output on two (`callable_in_loop_reassigns_bool_array`
  `null`, `array_walk_recursive_mutates_caller_array` `[0,0,…]`): a call node typed `unknown` whose callee returns a
  concrete kind, and a typed buffer read as cells, disagree. Refusing stays the floor; the remaining cases need the
  front end to type them (bare `array` params reached only through dynamic calls).
- **Residue**: by-reference arguments the front end leaves `unknown` — `sort($got)` over `array_merge` of task results
  (`vec[cell]` into the erased prelude `sort(array &$arr)`: Monomorphize does not specialize a by-ref cell-element
  dimension, the representation-consistency note in `Monomorphize::isErasedArrayParam`), `socket_create_pair`
  (bare `#[RefOut] array &$pair`; a `@param \Socket[]` gets the body through, then the caller's `$pair` stays
  `unknown`), the reflection trampoline's `$a[0]` by reference out of its by-value `vec[cell]` param (needs
  `VecCopyOnAssign::refTaken` to see a method's by-ref slots so the param is copied on entry — shared, both
  backends); `extract()`; a stdlib function by a piece-built name nothing spells.
- **Tally** (stdx sample: `-k ob_ -k output -k stream -k socket -k recurs -k callable -k variadic -k named -k
  server`): 146 pass / 192, 2 wrong → 152 pass / 193 (the new `infer_recursion_in_expr`), 0 wrong. New passes:
  `backtrace_deep_recursion`, `callable_return_of_cell_retained`, `docblock_callable_element_cell`,
  `is_callable_runtime_pair`, `str_offset_oob_read_no_leak`.
- **LLVM impact**: `dump-llvm-mir` md5 over every AOT case against the base compiler (d644dc81c): 7 existing cases
  differ — `backtrace_deep_recursion`, `backtrace_ring_overflow` (recursion typed), `callable_return_of_cell_retained`,
  `object_union_element_consumers` (ternary join), `unset_nested_erased_aa`, `unset_nested_levels_aa`,
  `unset_nested_levels_scalar` (unset guards) — all pass on LLVM, as do the subsets `recurs`, `return`, `infer`,
  `narrow`, `unset`, `sort`, `callable`, `str_offset`, `backtrace_`. No prelude body changed.
- **Front-end cost**: `build --apps-only -O0` of `src/` (same tree, loaded machine): base compiler 210 s, this one
  190 s (20 → 18 narrow inference rounds); the recursion check only walks return values typed `unknown`.
- **Gates** (tree b015a9080 = this branch merged with `spike/native-backend` f51a23ea0): `bin/build` three
  generations, the third byte-identical to the second; `tests/native` 331 / 331 plain, `--linux`, `NBE_EH_ASSERT=1`,
  `NBE_CHECK=1`, 315 / 315 `--arch x86_64` (OpenSSL cases skipped); AOT `recurs` 9, `infer` 3, `narrow` 15, `unset`
  27, `str_offset` 1, `backtrace_` 10 on the final binary (`return` 78, `sort` 23, `callable` 46 before the merge);
  `xfail.sh` 79 XFAIL, 0 XPASS, 3 skip.

## 13. IO residue round 2 (2026-11-20, `spike/native-io2`)

- **Array-literal callables** (objects.md "IO residue round 2"): `mentions` keeps an array element's string literal
  (`[` / `array(` context, tracked per bracket) as an `l:` key only when the source calls a computed value (`$f(`,
  `](`, `)(`, a `CallableFlow::CB_ARGS` name before `(`); argument-position strings as before. A superset of what
  `CallableFlow` thunks, so `NBE_ROUNDS=1` holds.
- **Doc factories**: `getDocComment` / `getStartLine` / `getEndLine` / `getTraits` / `getTraitNames` / `isReadOnly`
  turn on every class's `__mc_cdoc_` (Main's trigger), whose body calls `__mc_unser_native`: `Routes::constructHelpers`
  demands it (and `__mc_unser_ok`) on those names.
- **`debug_backtrace()`**: a prelude/native body over the exception trace (objects.md).

## 14. The `unknown` residue (2026-11-20, `spike/native-unk`)

- **Root cause of the reverted "unknown = cell everywhere".** Natively a by-value parameter the front end leaves
  `unknown` (an untyped one, a bare `array`) was already a cell (`eraseCallables`), but only on the final module:
  everything inferred FROM it — a `return $v`, a ternary `$o === null ? [] : $o`, a call node reading the function —
  stayed `unknown`, and the thunk of a function whose return is `unknown` dropped the value (`makeThunk` treats it as
  no value: `callable_in_loop_reassigns_bool_array` printed `null`). Fix: the native front end types those
  parameters as cells right after Monomorphize (`Lower::eraseUnknownParams`, called from `lower_module` when
  `--backend=native`) and runs one more `InferTypes`, so returns, joins and call nodes agree with the callee and the
  memory passes see the cell. Same step: a by-ref bare `array` parameter is `assoc[cell, cell]` (an array of cells
  under keys of either kind; was a post-inference `vec[cell]` in `MirFixups`, its reads left `unknown`), and an
  untyped property no inference typed is a cell slot (declared `array` / `?array` slots keep their hint's checks).
  The LLVM path is untouched (its `unknown` parameter is a raw array word). Tests: `nat_unk_erased_params`.
- **Shared front end (both backends).**
  - `array_pop` / `array_shift` of an erased array (`[]`, a bare `array`) are cells: the node agrees with the `_cell`
    take `EmitLlvmBuiltins::takeSymbol` already lowers `unknown` to.
  - A static initialised `[]` takes the element its element stores join to (array elements included, a copy of its
    own element ignored, `[]` stores no evidence): `__mc_nbuf_op`'s `static $data = []` was `vec[unknown]` and every
    `array_pop($data[$h])` refused (60 corpus cases: SplFixedArray, `Manticore\Ds`, attributes). Test:
    `nat_static_erased_init`, aot `static_local_erased_init_elems`.
  - Monomorphize: a clone built from a generic an earlier round specialized keeps calls keyed by the generic's
    closure (`usort$mono$…___closure_N` while the clone freshened `N`): the specialization invoked `__closure_N`
    with the fresh closure's env (a capture typed `obj<…>` read as the generic's cell: "Value of type float is not
    callable"). Such calls are pointed back at the generic so the next round specializes them on the fresh closure
    (`unpointFreshened`). Test: `nat_mono_fresh_closure`.
- **Native.** `array_pop` / `array_shift` of a reference-rooted element (a static's `$data[$h]`: nothing but the
  pure-keyed base is evaluated, so `separated` walks the reference's current array); a no-value static method read
  as a value is null (the `boxNode` floor plain calls had; reflection trampolines' `return C::d()`; test
  `nat_refl_noval_static`); an element store the front end types `cell` into a string-element local (it re-kinds the
  buffer; LLVM converts it) is refused instead of reading the cell's payload as a string (was a SIGSEGV in
  `closure_capture_array_value_per_call` once it compiled).
- **Tried and dropped** (both broke LLVM cases): a `#[RefOut]` bare-`array` out-param initialised `[]` (an untouched
  out-param must stay unset: `openssl_cms_read`'s `isset($certs)`); copying a by-value args array on entry when an
  element reaches a method's by-ref slot (the copy cut the REF cells of `invokeArgs($o, [&$a])`). Both items stay
  residue below.
- **Tally** (all `tests/aot`, base = `spike/native-backend` e4ba4923b, same case list, 2939): compiled 2158 → 2247;
  refusals naming `unknown` 156 → 38 (`: unknown` 88 → 31). By producer: raw-channel REF of `vec[unknown]` 60 → 0
  (static `[]`), `ternary : unknown` 17 → 0, `return type` 5 → 1, `call : unknown` 5 → 0, `static_call` 2 → 0,
  `local $x : unknown` 22 → 8, `load_local : unknown` 17 → 5, `property type` 8 → 5, `method_call` 8 → 8. No case
  that compiled on the base refuses now. Of the 89 newly compiling, 74 print php's output and 15 do not, each a
  native gap the refusal hid, not an `unknown` reading: native `[]` is the null pointer, so a null in an array
  slot reads back `[]` (`array_shift_empty_int_list`, `erased_value_join`, `rc_cell_slot_flavor`); cycle / leak
  measurements (`cc_cycle_typed_array_buffer_leaks`, `ds_vec_cycle_leak`, `splfixed_cycle_leak`, #669); destructor
  timing (`elem_read_into_unowned_param_no_retain`, `splfixed_setsize_and_discarded_pop_release`,
  `foreach_aggregate_iterator_released`); `arrayobject_sort_methods` (an `ArrayObject::uasort` after a `foreach`
  over the object: "Undefined array key v"; the base compiles the 10-line repro and fails the same way);
  `tramp_defaults_single_call` (SIGSEGV in a parameter-default factory), `newdyn_spread_arm_helpers`,
  `dyn_method_visibility`, `access_props`, `spl_file_iterators_and_structures` (`SplFileInfo` not demanded).
- **Residue** (`unknown`): `method_call : unknown` on erased receivers (sessions, `closure_prop_erased_receiver`,
  `method_call_no_impl_anywhere`); by-ref out arrays whose caller variable stays `unknown` (`socket_create_pair`,
  `proc_open` pipes, `repr_byref_obj_array`, `runtime_env`: the `#[RefOut]` init of a bare `array` is a null typed
  `unknown`; it needs one cell slot across every store of the caller's variable); `?array` / untyped-two-kinds
  properties (`nullable_array_prop_join`, `object_cast_nullable_array_prop`: the null-array ceiling above);
  `array_sum : vec[unknown]` (3); the reflection trampoline's `$a[0]` by reference out of its borrowed `vec[cell]`
  args (`reflect_method_byref_invoke`, `reflection_method_invoke_variadic_byref`: natively a REF-cell element of a
  borrowed buffer should bind its box without the buffer being owned); a function whose every return is a call to
  a throw-only function (`backtrace_trace_string`).
- **LLVM impact**: `dump-llvm-mir` md5 over every AOT case against the base: 17 differ (array_pop / shift of erased
  arrays, the static `[]` join, Monomorphize's re-specialization) — all pass on LLVM, as do the subsets `callable`
  46, `array_walk` 2, `usort` 2, `sort` 23, `socket` 22, `refl` 87, `tramp` 5, `mono` 6, `infer` 3, `narrow` 15,
  `return` 78, `byref` 162, `static_local` 13.

## 16. Lifetime round (2026-11-20, `spike/native-life`)

Of the 15 cases that compiled natively after §14 and printed wrong output, this round takes destructor timing, the
cycle / leak measurements and three dynamic-call cases.

- **SplFixedArray element buffer was never freed.** Its elements live in the `__mcbuf` handle (the stdlib `__mc_nbuf_*`
  registry). LLVM frees the handle in the class drop (`EmitLlvmRuntime`, `isBufSlot`); the native drop fn did not, so
  every element stayed referenced until process exit: destructors ran at shutdown (`elem_read_into_unowned_param_no_retain`,
  `splfixed_setsize_and_discarded_pop_release`, `foreach_aggregate_iterator_released` were all this one cause, not
  element-read retains or the loop's iterator). Fix: `LowerObjects::classFunctions` calls `__mc_nbuf_free(handle)` for a
  class that is-a `SplFixedArray`; `Lower::walk` roots `__mc_nbuf_free` when the class exists, `Routes::REACH`
  (`splfixedarray`) demands it. `Manticore\Ds\*` already free through their PHP `__destruct`.
  Tests: `nat_splfixed_release`, `nat_foreach_aggregate_release`, `nat_elem_read_unowned_param`.
- **Cycle / leak measurements** (`cc_cycle_typed_array_buffer_leaks`, `ds_vec_cycle_leak`, `splfixed_cycle_leak`): each
  builds a genuine reference cycle (`$h->self = $h`; Holder <-> Vec; Holder <-> SplFixedArray) and calls
  `gc_collect_cycles()`. The cycle collector (#669) is out of scope natively, so they are a CEILING, not a leak to fix:
  the non-cycle variant of the SplFixedArray measurement is flat after the fix above.
- **`new $c(...$a)` with a string-keyed array** (`newdyn_spread_arm_helpers`): `LowerRefl::newDyn` wrapped the spread in
  a vec literal, which silently dropped the keys php binds by name (a positional misbind / "Undefined array key 0"). A lone
  spread argument is now passed as the array itself, and `__nat_new_dyn` refuses a string key at run time with an Error
  naming the constructor. CEILING: binding names needs the constructor's parameter names and defaults (the trampolines
  are positional); the case stays red with a clean Error. Test (positional half): `nat_newdyn_spread_positional`.
- **`$o->$m(args)` visibility** (`dyn_method_visibility`): MirFixups turned it into the callable array `[$o, $m]`, which
  ignores visibility. Now the callee is `__nat_dyn_vis($o, $m, <site class>)` (prelude/native/callables.php): a private /
  protected method out of the site's scope raises php's Error, or resolves through `__call` (a 3-element callee array
  makes `__nat_thunk_of` skip the direct row). Table 1 rows gained word 5 (`vis | holder cid << 2`, stride 6), table 4 is
  the parent relation for the protected check; the site's class goes into table 2. Test: `nat_dyn_method_visibility`.
- **`SplFileInfo::getPathInfo / getFileInfo / openFile`** (`spl_file_iterators_and_structures`): their `new $c` needs the
  reflection registry, which only a user `new $c` / `Reflection*` switched on ("Class SplFileInfo not found" at run
  time). A user method call of those names now sets `reflectAll` and demands `__nat_new_dyn`. Test:
  `nat_spl_fileinfo_pathinfo`.

## 17. Residue round 2 (2026-11-21, `spike/native-res2`)

- **Named arguments through `new $c(...$assoc)`** (`newdyn_spread_arm_helpers`, §16's ceiling): the registry already
  carried every method's parameter table (name, flags, default factory: what `ReflectionParameter` reads), so the
  constructor trampolines stay positional and `__nat_new_dyn` binds names first (`__nat_bind_named`,
  prelude/native/reflection.php): a string key takes its parameter's slot, a skipped parameter its default factory's
  value, php's Errors for an unknown name ("Unknown named parameter $x"), a name that overwrites a positional one,
  and a skipped required parameter (`ArgumentCountError: C::__construct(): Argument #1 ($a) not passed`). An
  inherited constructor's row is found up the parent chain. ponytail: named extras collected by a variadic
  constructor parameter are a clean Error (the trampoline has no keyed variadic binding). Test: `nat_newdyn_named`.
- **`call_user_func_array` with a runtime array** (shared front end): the argument array's `Spread_` is marked
  `bound` (`LowerExprs` records the AST spread it builds, `NodeClone` keeps the flag); natively a bound spread goes
  through `__nat_spread_bound` (prelude/native/callables.php), which raises php's "Cannot use positional argument after
  named argument" before unpacking. A literal array is now evaluated (every element, in order) before that Error.
  The LLVM path still says "... during unpacking" for a runtime array: repro
  `tests/aot/repro/wrong/cufa_runtime_array_positional_after_named.php`, #778. Test:
  `call_user_func_array_runtime_named`.
- **`method_call : unknown`** (MirFixups, native only): a method call on a cell receiver is typed `cell` (the cell
  walk boxes every arm's result; it was refused as a value: `closure_prop_erased_receiver`); a method no class the
  receiver can be has, nor `__call` (`method_call_no_impl_anywhere`), is typed `cell` too and lowers to php's
  "Call to undefined method C::m()" on the receiver's run-time class, arguments not evaluated; a receiver no class
  implements at all (`SessionUpdateTimestampHandlerInterface` in the session prelude) is a dead call (the existing
  trap arm). Test: `nat_method_undefined_and_cell_recv`.
- **A function whose every return calls a no-value function** (`backtrace_trace_string`: `return B::t()` where
  `t` only throws; `return v()` of a void helper): MirFixups `noValueReturns` turns `return f()` into `f(); return;`
  to a fixpoint over untyped user functions (a static call resolves through the class table, a method call when
  every candidate's target is one), so such a function returns no value either. Same case: `(string)$e` of a
  Throwable needs the prelude Throwables' `__toString`, which the class table left uncompiled
  (`ClassTable::userToString`); a program that converts a Throwable-typed value to a string (cast, concatenation,
  echo, `strval`/`sprintf`/`preg_replace`/`str_replace` argument) now compiles them (`ClassTable::$throwableStr`).
  ponytail: a Throwable reaching a string conversion only through a cell still raises "could not be converted".
- **By-ref out arrays initialised `[]`** (shared front end, `VivifyRefArgs::retypeNullInits`): `$pipes = [];
  proc_open(…, $pipes)` — an empty array literal is the same out-parameter idiom as `$x = null` when the parameter
  names its element type and nothing else writes the local's elements; the init takes the parameter's declared type,
  so the local is typed (it was `vec[unknown]` and every read `unknown`). The untouched-out `isset` semantics are
  not involved (the variable is defined by the user's init). Stdlib signatures that were bare got their element
  types: `exec` (`string[] $output`), `socket_create_pair` (`mixed[] $pair`). Tests: `nat_refout_empty_array_init`.
- **Reflection trampoline by-ref of a borrowed `vec[cell]`** (`reflect_method_byref_invoke`,
  `reflection_method_invoke_variadic_byref`): `LowerRefs::borrowedElemRef`, in `__mc_rtramp_*` only (a user function's
  `f($box[0])` of a by-value array must separate the array and see the write, `byref_array_param_dynamic_invoke`:
  still refused) — a REF element (`invokeArgs($o, [&$x])`)
  binds its box (the args buffer untouched, not owned); any other element is a value: a copy in a `__bd` temp the
  callee works on, dropped after the call (php warns "must be passed by reference, value given" and does the same).
  A typed by-ref param converts through the usual scratch (`refConvert`). Test: `nat_refl_byref_borrowed`.
- **`array_sum`** over elements the inline int / float sum does not take (cells, mixed, an erased array, a `vec[int]`
  the front end sums as a float or a cell): `__nat_array_sum` (prelude/native/arrays.php, php's `+` per element),
  demanded by `Routes`. Test: `nat_array_sum_cells`.
- **io2 items.** `foreach` over a value typed by an interface that only extends `Traversable` takes the run-time
  Iterator / IteratorAggregate switch (`travOnly`, `ClassTable::ifaceExtends`); test `foreach_iface_extends_traversable`.
  An int-backed enum `->value` read through a cell (`cellEnumProp`) is held by the site: past 48 bits the box was
  leaked per read.
- **`range()` past php's maximum array size** (stdlib `range`, both backends' body): php's ValueError with its message
  (int and float forms, `size >= 2^30 - 1`) before building; natively `range(0, PHP_INT_MAX)` ran away in memory
  (`range_int_bulk`, compiling once `array_sum` did). Test: `nat_range_max_size`.
- **Found, filed**: #777 (an exact `$i / 2` in a ternary arm beside an int arm is a float on both backends), #778
  (LLVM's runtime-array `call_user_func_array` message).
- **Exposed, not fixed** (compile now, wrong): `dyn_method_spread_forward` (`$o->$m(...$args)` of a by-value
  `$args` into a by-ref parameter: the thunk raises "must be passed by reference" where php binds a copy's element),
  `reflection_method_property_to_string` (`(string)` of a ReflectionProperty: "Undefined array key m"). Both were
  refused only for an earlier construct; both raise, neither prints silently wrong output.
- **Tally** (all `tests/aot`, 2945 cases, base = `spike/native-backend` 34d5eaa46, macOS arm64, `--run`): pass 2148 →
  2184 (+36), refused 654 → 617, wrong 124 → 125 (the +1: the two above, minus range/borrowed fixed after the run;
  `backtrace_trace_string` counts as wrong only because its expected file names another checkout's path),
  front-end 19 → 19. Refusals naming `unknown` 52 → 34 (`: unknown` 30 → 15). No case that passed on the base
  fails now. Sessions move on to `add : cell`.
- **LLVM impact**: `dump-llvm-mir` md5 over all 2945 AOT cases is unchanged (the dump links no stdlib, so the typed
  `[]` init and the stdlib docblocks do not show there; the literal `call_user_func_array` evaluation folds away).
  The shared changes were run on LLVM instead: subsets `exec`/`runtime_env`, `proc_` 3, `socket` 22, `preg` 14,
  `dns` 4, `refout` 1, `byref` 162, `ref` 341, `out` 50, `init` 19, `sum` 8, `call_user_func` 2, `cufa` 2, `image`
  1, `parse_str` 1, `openssl` 13, `spread` 89, `named` 26, `range` 9: all pass.
- **Demand**: `$o->{expr}(…)` demands `__nat_dyn_vis` (`Routes::constructHelpers`; only `$o->$m(` did): 8 corpus
  cases failed with "call to non-user function __nat_dyn_vis".

## 15. Null array slots, inaccessible properties, dynamic by-ref of borrowed params (2026-11-21, `spike/native-nul`)

Seven of the fifteen wrong outputs §14 uncovered, each fixed at its producer (the user rule: a wrong answer is worse
than a refusal).

- **Null in an array slot.** Natively `[]` is the null buffer, so a raw array word cannot carry php's null (LLVM's
  null pointer is distinct from its empty array). Every producer that put a null there is now a cell:
  - a local some stores type as an array and some set to the `null` constant (`$r = null; if ($c) $r = f();`, a loop
    that may not run, a `catch` that resets it) is a cell local (`MirFixups::nullArrayLocals`: every store and load
    of the name is retyped `cell`, the array stores box), but only where the null can be read: a load after the null
    store or in a loop around it (`$x = null` that only releases the array keeps the array slot; ownership ops are no
    reads). Not a parameter, a closure capture, a foreach variable, a reference name or a variable argument a callee may
    take by reference (`$w = null; stream_select($r, $w, …)`, `#[RefOut]` out arrays: unknown method / dynamic
    callees and `NarrowScalarGuards::BYREF_BUILTINS` count) — those keep the array slot and the old `[]` reading.
    Was `MirFixups` rewriting the null into `[]`. Cases `erased_value_join`;
  - `array_pop` / `array_shift` of an array of arrays is a cell natively (`InferCalls`, behind
    `CompileArgs::$backend === 'native'`: LLVM keeps the raw element, its null pointer is null). Case
    `array_shift_empty_int_list`;
  - a `?array` / `array|null` property is a cell slot (`Lower::eraseUnknownParams`, before the native inference
    run); a cell stored into it is checked against the hint (`LowerObjects::nullArraySlotCheck`: an array or null,
    else php's `TypeError` "Cannot assign string to property C::$p of type ?array"). Cases `rc_cell_slot_flavor`,
    and the §14 ceilings `nullable_array_prop_join`, `object_cast_nullable_array_prop` now compile and match.
  - two native gaps the cell slots exposed: re-boxing a typed buffer to cells (`__nrt_a_cellify`, `CellRuntime::boxElem`,
    a write through a cell slot) boxed a `?string` null element (the null pointer or `Runtime::NULL_STR`) as a string
    — now the null cell (`prop_elem_whole_store_and_append`); a cell handed to a cell-element array parameter
    (`array<string, mixed>`) of a user function, by value, whose buffer is typed (a string literal through an erased `array`) was read as cells —
    now a cell-hinted copy (`LowerCells::cellArg`; `trait_prop_array_hinted`, also wrong on the base compiler).
  Test: `nat_null_array_slots`.
- **Inaccessible properties.** A store to a private / protected property from a scope that may not see it raises
  php's `Error` ("Cannot access protected property B::$q": the receiver's class); a class with `__set` / `__get`
  writes / reads it through them (was: the slot written / read directly). The scope decision is one helper,
  `memberDenied` (shared with the read guard); a class's synthesized methods (`C____mc_defaults`, the default
  initializer that stores an ancestor's private defaults) act as internals. Case `access_props` (compiles under
  the default rounds; under `NBE_ROUNDS=1` its `ReflectionProperty` misses the demand, a compile error). Test:
  `nat_access_magic_props`.
- **Dynamic by-ref send of an element of a borrowed parameter.** When some callable target of the program takes
  a parameter by reference (a by-name mention of `uasort` — a label string `'uasort'` — is enough: its thunk is
  a target), a dynamic call `$cmp($a["v"])` hands the element as a REF cell, which promotes the element and
  separates `$a`'s array. For a by-value cell parameter the separation released the CALLER's count (the
  parameter is borrowed): `usort`'s comparator freed the pair under it, and `ArrayObject::uasort` printed
  "Undefined array key". `RefPlan` now boxes such a parameter (the box co-owns its value, as for a variable
  argument). Case `arrayobject_sort_methods`. Test: `nat_dyn_ref_borrowed_param`.
- **Shared front end: a by-ref argument to a Monomorphize clone keeps its type.** `scanByRefElemWiden` widened a
  caller's local to cell elements when the callee was a `$mono$` clone already specialized for the raw element
  (Monomorphize re-points calls by the generic's name only); the flag took effect at the next inference run — the
  native one after Monomorphize, NarrowReturns' full one — and the call handed boxed elements to a clone that
  reads them raw (SIGSEGV in `usort`). Widening is now skipped for a clone callee (`InferScans::widenIfForeign`).
  Test: `nat_mono_byref_clone`.
- **Enum defaults in parameter-default factories.** `__mir_to_cell(<enum case>)` boxed the case singleton and then
  retained a payload vreg that did not exist (`cellCoOwn` with no raw value): SIGSEGV in `__mc_pdef_*`. Case
  `tramp_defaults_single_call`. Test: `nat_pdef_enum_default`.
- **Ceilings (clean refusals, not wrong output).** A static `?array` property stored null (`null_const` into an
  array static); `$x = $a['k'] ?? null` into an array-typed local (`nullcoalesce : vec[...]`); the null-array
  local rule skips parameters, captures, foreach variables and reference names (those read null as `[]`; none in
  the corpus). A `__get` whose result disagrees with the front end's type of the read (the slot's type) raises
  the read's `TypeError` instead of handing the value through.
- **Tally** (all `tests/aot`, base = `spike/native-backend` 943ed38af, `tools/native_refusals.sh --run`): compiled
  2280 → 2289, pass 2156 → 2174, wrong 124 → 115. Wrong → pass: the seven above plus `fs_stat_scandir`,
  `stat_functions`, `nullable_typed_array_roundtrip`; refused → pass: `callsite_refine_erased_site`,
  `closure_elem_merge_cow`, `ctor_array_param_retain`, `denied_property_read_falls_back_to_get_with_other_type`,
  `nullable_array_prop_join`, `object_cast_nullable_array_prop`, `prop_elem_whole_store_and_append`,
  `trait_prop_array_hinted`, `var_doc_list_shape_from_json`. No case that passed on the base fails or refuses now.
- **LLVM impact**: `dump-llvm-mir` md5 over all 2944 AOT cases against the base compiler: 0 differ (the `InferCalls`
  change is native-only; the clone-widening skip never fires on the LLVM pipeline's corpus). Subsets `sort`,
  `nullable`, `access`, `tramp`, `array_shift`, `byref`, `unset`, `prop_elem`, `trait_prop` pass; `xfail.sh` 79 XFAIL,
  0 XPASS.
- **Gates**: `tests/native/run.sh` 362/362 plain, `NBE_CHECK=1`, `NBE_EH_ASSERT=1`, `--arch x86_64` (340, OpenSSL
  cases skipped), `--linux` (`leak_obj_printers` timed out under load once, passes alone); `bin/build` twice
  byte-identical. `--linux --arch x86_64` (qemu) fails 25 cases on the base compiler too (environment).

## 18. Wrong-output round (2026-11-21, `spike/native-wrong`)

Goal: drive down the cases that compile natively but print something other than php (silent wrong output is worse
than a refusal). Excluded: the null-in-array-slot family (agent nul, §15) and the known ceilings below.

- **Tooling** (`tools/native_refusals.sh`): now parallel (`-P`, default all cores) and compares the way
  `tests/aot/run.sh` does — the per-OS expected file, the `.sed` sidecar, a non-zero exit is wrong, a case with no
  expected file is `skip`, `@allow-undefined-traps` passes the flag; binaries run under `tools/native_watchdog.php`
  (60 s, 2 GB RSS); `--keep DIR` keeps each wrong case's output and each front-end failure's stderr. A crash of the
  backend's own code (`\Error`) is an internal compiler error with its trace (`CompileCommand::runNative`).
  `tests/aot/xfail.sh` / `tools/file_bug.sh`: a repro with a `// @native` line compiles with `--backend=native` (and
  the issue gets the `native-backend` label).
- **Probe reads** (`LowerArrays::probeRead`): an element read the front end marked `probe` (under isset / empty /
  `??`, or the base of one: `$a['x']['y'] ?? d`, `empty($v[$k = 'key'])`, `$m['w'] ??= v`) reads php's null in its
  own class on a missing key instead of raising. `??` over a field the front end typed while the buffer holds cells
  (a shape key over a mixed literal, `typedElemWord`) decodes the cell; a `vec[cell]` element type no longer proves a
  CELL buffer in `probeElem` either (a typed buffer passed to a bare `array` property).
- **Casts**: `(float)"-0"` keeps the zero's sign (strtod, sign only); `(int)` / `(float)` of an array is 0 / 1, not its
  count; `intval($s, $base)` with a run-time base 10 is the numeric-string reading.
- **Printers**: print_r / var_export with a run-time `$return` (`__nat_print_r_dyn`, `__nat_var_export_dyn`); print_r
  honours `__debugInfo` (SplPriorityQueue, a user class — the old refusal is gone); `get_debug_type` of a stream
  handle is `resource (stream)` / `resource (closed)`.
- **Diagnostics**: `#[\Deprecated]` notices before function / method / static calls and `#[\NoDiscard]` warnings for
  discarded results (`Lower::callDiag`, EmitLlvm's text and keys).
- **Assignment values**: `($o[$k] = v)` through offsetSet is the assigned value for every class (key, then value,
  then the container, as php evaluates them; a cell receiver's array arm too); `$c = $this->p = f()` with `f()` a cell
  reads the slot back.
- **Representations**: an object / string list written back through a bare by-ref array param (the callee cellifies,
  #776) converts back to the caller's class; a cell list stored into an `array<string, bool[]>` slot converts; a list
  of arrays spread into a variadic is a buffer of array words; `__nrt_a_cellify` of `[]` (the null buffer).
- **Objects**: enum cases get a handle at their first `spl_object_id` (serialize back-references only a repeat);
  two enum cases through cells are unequal and uncomparable; comparing a cyclic graph raises php's "Nesting level too
  deep - recursive dependency?" (`ocmpGuardFunction`, a stack of the left objects in flight); uninitialized typed
  properties compare as php does; `(array)` of a typed date is its public state (`__mcJson`); a FilesystemIterator /
  GlobIterator program has the reflection registry its `getFileInfo()` needs; `is_a($classString, 'Lit', true)` turns
  the registry on; an enum against a run-time `UnitEnum` / `BackedEnum` name.
- **Crashes that printed nothing or garbage**: `return (string)$t` of an owned local (the cast was the local's vreg,
  cleared by the return's drops: `Lower::retCopy`); exit() in a shutdown function after an uncaught fatal; a global
  that main only initialises to null (its static box took the cell layout); a static method with no parameters
  dispatched through an instance (`dispatch` read `params[0]`); LocalOpt folding a float `vs` compare; FFI ICU calls
  without the symbol version suffix (link failure); an f32 FFI result is refused (it came back in s0).
- **Math**: log1p / expm1 / asinh / acosh / atanh are libm calls (the bootstrap twins divided by zero).
- **Refused instead of wrong**: a dynamic by-ref call with an element of a by-value parameter that is neither boxed nor
  copied on entry (it aliased the caller's array). After the merge with §15 (`RefPlan` boxes such parameters) this is a
  fallback guard only.
- **Ceilings kept**: the cycle collector (#669: 17 `gc_*` / `cc_*` / `*_cycle_*` cases); a missing key read throws
  (#718, project rule) where the expected files hold LLVM's default (`assoc_missing`, `array_numeric_string_key_reads`);
  null into a non-nullable builtin parameter throws (§10, `nullable_string_builtins`); error-handler getters,
  `debug_backtrace` objects, builtin leaf frames, fiber backtrace depth.
- **Filed** (native backend, `tests/aot/repro/*/native_*`, `// @native`): #779 key evaluated after a variable base
  under `??`; #780 builtins called by run-time name; #781 by-ref spread through a dynamic method call; #782 a foreach
  variable rebound to objects keeps its last one; #783 no shape check at a parameter; #784 nested param conform;
  #785 a date through a cell (`(array)`, serialize state); #786 an invoked closure's result temp leaks; #787 a call as
  the base of a compound write; #788 a generator yielding into an array the caller rewrites; #789 array_shift of a
  slid object list.
- **Tally** (all `tests/aot`, 2948 cases, macOS arm64, `--run`, the new comparison): pass 2192 → 2244 (+52),
  wrong 118 → 75, front-end 12 → 1 (`spl_iterator_subclasses`: an undefined LSB-clone symbol at link), refused 624 →
  625 (+3 above). No case that passed fails; `dyn_callback_byref_by_value` passed only while its program had no REF
  cells (any stream use turned them on and it crashed) and is refused now.
- **After merging §15** (spike/native-backend f64206637): pass 2262, wrong 71 (before the prelude-callback fix below),
  refused 612. A prelude body and the closures it defines hand a callback element values (an internal function's
  semantics), REF cells on or not: `dyn_callback_byref_by_value` passes again (test `nat_prelude_callback_values`).
- **LLVM impact**: none by construction — every change is in `src/Compile/Native`, `prelude/native`, the native path of
  `CompileCommand` and the tools; the shared front end, MIR passes and the non-native prelude are untouched.

## 19. Extern / stdlib demand round (2026-11-21, `spike/native-ext`)

The refusal family "extern function (no PHP body)" / "call to non-user function" (128 cases at the start), by root
cause, biggest first:

| cluster | cases | root cause | fix |
|---|---|---|---|
| `__mc_hmap_tab` extern (every `Manticore\Ds` case) | 42 | `StdlibSource` took `function &name(` for no unit (the `&` token sat between `function` and the name), so the by-ref-return table function was never demanded; past that, the twin's `static $t` + by-ref return is a reference into a raw-channel element natively | unit scan skips the `&`; `src/Runtime/Stdlib/HMap.php` rewritten over table objects (`__McHMapT` per handle, registry `__McHMap::$t`): no by-ref plumbing, typed fields. The replaced value of an overwriting `put` dies after the store (its destructor may re-enter the map). LLVM still lowers every `__mc_hmap_*` as a builtin |
| `fn_to_ptr` (libxml silencer, curl trampolines, OpenSSL name walk, qsort) | 29 | not lowered natively | `LowerBuiltins::fnToPtr`: the address of a per-target trampoline `nrt_cc_<fn>`. The PHP function already takes int / pointer arguments in the C registers; the trampoline keeps C's x28 / r15 (callee-saved: inside a callback it holds C's value), skips the body when an earlier callback of the same C call threw (C keeps calling), parks a throw in bss `nrt_cc_exc`, gives C its register back and answers 0. Every FFI call of a program with a target then moves a parked exception into x28 and `chkexc`s (the design of `exceptions.md` §1, now built). The walk reaches the target (`Lower::$ccTargets`); `Routes::constructHelpers` demands a stdlib target from the literal. Float / string / array / by-ref / variadic signatures refused, as LLVM refuses them |
| `property_exists`, `get_object_vars`, `get_parent_class`, `get_class_methods` | 24 | LLVM emitter builtins with no body | routed (`Routes::ROUTES`) to `prelude/native/reflection.php` bodies over the reflection registry: `__nat_property_exists` (a declared or inherited row, a parent's private one excluded, then the object's `(array)` view for dynamic ones), `__nat_object_vars` (the hooked view with keys unmangled: the raw builtin, left in `__mc_*` helpers), `__nat_get_parent_class`, `__nat_get_class_methods` (public rows, own then ancestors', an enum's built-ins, Closure's fixed list). `ReflectAnalysis` roots the subject's class for the last two on the native backend only. Called inside a class scope or a closure (`get_object_vars` / `get_class_methods` there answer by that scope) they stay refused |
| `next` / `end` / `prev` / `reset` (and `current` / `key`, which compiled to the stdlib fallback that reads the first entry) | 13 | php's internal pointer did not exist natively | `StdRuntime::CURSOR` (`__nrt_x_cursor(a, mode)`) over the flags word's pointer field (`ArrayRuntime::ptrGet` / `ptrSet`, MemoryAbi bits 36-63, + 1 encoded); moving modes separate the lvalue and write it back (`separated`). `__nrt_a_compact` renumbers the pointer with the entries (onto the next live one, as php's delete moves it). `current` / `pos` / `key` have thunks for callable strings (`BI_SIGS`) |
| long tail | 12 | — | `__mir_throw_argcount_error` raised natively; `rad2deg` / `deg2rad` / `pi` and `__mir_untag_str` as `prelude/native` bodies; `__mir_init_map_ptr` / `_words` (lazy objects) per class id; `str_bytes` of a string cell; polyfill-guarded user functions (`if (!function_exists('f'))`) no longer keep the stdlib unit out (the front end folds the guard against the unit) |

Found on the way (same round): an ArrayAccess object received `$o['1']` as int 1 (the native `offsetCall` now passes
`IntConst::asWritten`, as LLVM does); `__nat_spread`'s message lacked php's `, T given`; `__McCurl::$cbErr` is typed
`array<int,\Throwable>` (a mixed slot read back as `void`: `throw : void`). A demand round that stops on a refusal
now says so under `MANTICORE_PHASE_TRACE=1` (`native stdlib round N stopped: …`).

- **Remaining in the family (9)**: `__mc_require_value` (5: runtime `require` of data files, the include-slot table
  is not native), `STRTOUPPER` (a constant-folded callable string keeps its case: the shared front end should
  lower-case it), `manticore_unbox_int` (debug builtin), FFI arguments that arrive as cells into an `Ffi\Ptr`
  parameter (`curl_easy_cleanup`, `udat_format`), and two externs behind an earlier refusal (`spl_dll_family`: the
  walk stops at an unsupported dynamic call target before the extern is demanded; `class_exists` of a runtime
  name reaching a prelude class's trampoline, `__mc_dt_str_zone`).
- **Exposed, filed** (compiled now, wrong; were refused): #790 array_shift of the last element leaves the array
  truthy (`array_shift_slide` loops), #791 array_unshift onto a range-built `list<int>` property reads float bits,
  #792 an enum's declared methods missing from its registry rows, #793 `is_subclass_of` of an implemented
  interface, #794 by-ref foreach over a null `?Ds\Map`. `ds_map_cycle_leak` is the cycle-collector ceiling (#669).
- **Tally** (all `tests/aot`, base = `spike/native-backend` f64206637, before the merge): pass 2199 → 2261, wrong
  120 → 126 (the six above), front-end 21 → 21, refused 607 → 539; family keys 128 → 9. No case that passed
  fails or refuses now.

## 20. Cell-read / typed-op refusal round (2026-11-21, `spike/native-cellr`)

Refusals where a node's value class disagreed with what the lowering took (`read of $x : cell`, `bitop : string`,
`ternary : cell`, `nullcoalesce : T`, …). Each fix is a missing native lowering mirroring EmitLlvm, or a native
MirFixups normalisation; one stdlib docblock is the only shared change.

| cluster (before) | root cause | fix |
|---|---|---|
| `read of $message` / `$ip` / `$host : cell` (31) | a by-value string param the front end holds in a REF box (`ref_cell` holds statement before a dynamic call) is read as a cell; only int / float refs were boxed on read | `Lower::exprOf`: a string / array / object reference read as a cell boxes its payload by the binding's type (`boxTyped`, borrowed) |
| `bitop : string` (18) | byte-wise `& \| ^ ~` of strings had no lowering (LLVM: `__mir_str_bitop`) | `__nat_str_bitop` (prelude/native/strings.php), `Lower::strBitop`; walk roots it on a string BitOp, `Routes::constructHelpers` demands it on `^ \| & ~ ^= \|= &=` |
| `get_class : string` (13) | `$cls::X` is `is_object($cls) ? get_class($cls) : $cls`; a string `$cls` kept the dead arm | MirFixups: `knownTest` answers `is_object` of a scalar / array local (false) and folds a `Ternary` on a known test (both arms the live one) |
| `load_local : string` (13+8) | `if ($s)`, `isset($s)`, `isset($s[$i])`, `1 / $s`, `$s instanceof C`, `$s[$i] ?? d` | string truthiness in `cond` (`numOf(..,'b')`); isset of a string / object local (null word, `NULL_STR`); `strOffsetSet`; string operands through the cell arithmetic helper (`numCellOperands`); instanceof of a scalar / array local or literal is false; string-offset `??` |
| `ternary : cell` (16) | TypeCheck's guard arm is a Block (message temp, then `__mir_throw_type_error`) that `borrowedArms` did not see through; the guarded cell then went into a typed-element `array` slot | `borrowedArms` looks at a Block's last statement; `coercedStore` converts a cell array into a slot typed `T[]` (`ArrayRuntime::TYPED`, the +1 copy given back after the store) |
| `ternary : void` / `throw : void` (12) | a void `$o?->m()` statement; `throw` of a cell | void conditional statements lower arm by arm (a null arm skipped); `throwCell`: php's "Can only throw objects" / "Cannot throw objects that do not implement Throwable" |
| `nullcoalesce : int / string / bool / vec / obj` (≈40) | only array-element and a few object shapes were lowered | an int / float / bool left never null (literal, a param, a local assigned before at top level and never unset); a left proved null (the default); a typed property (`propIsset`, then the read); a cell left into a typed result (`coalesceViaCell`: owned cell coalesce, `unboxTo` / `TYPED`, held by the site when the plan borrows); an object temp the front end spilled (`throw $a() ?? $b()`) |
| `mixed-result dispatch with a computed argument` (10) | `dispatchBoxed` lowers arguments per arm; bool / float literals and plain arithmetic were refused | `dupSafeArg`: literals, locals, `+ - *` / compares over those |
| `clone of : cell` (7) | no lowering for a cell receiver | `cloneCell`: php's TypeError for a non-object, "uncloneable" for an enum case, every instantiated class a `CLONE` arm, `__clone` by class id; walk: `__clone` / `__destruct` late-cell callees |
| `add : cell` (6) | a cell result stored into an int local (`$pos = $bar + 1` over a tested strpos) | `store`: `unboxTo` the local's type (php's coercion, else TypeError) |
| `array element : vec[unknown]` (7) | `__mc_mb_iconv_cells`' `$cells = []` untyped | stdlib docblock `array<int,\Ffi\Ptr>` (shared); an `Ffi\Ptr` element is an int-hinted word natively |
| `cell defined by mov` (14) | an element write through a cell local the front end narrowed to an array wrote the raw buffer back into the cell slot (tag lost: "Undefined array key" at the next read) | `writeBack` re-boxes the buffer with the ARRAY tag |
| `array_shift / array_pop : cell` (5) | a cell lvalue argument | MirFixups → `__nat_array_shift_ref` / `__nat_array_pop_ref(array &$array)` (prelude/native/arrays.php) for a cell local / property. ponytail: a cell element (`array_shift($a['q'])`) stays refused (its by-ref send into the typed parameter reads the wrong word) |
| `dyn_prop : cell` in isset (4) | no `isset($o->$name)` | `dynPropIsset`: per class, a visible declared name's slot isset, `__isset(name)`, the bag, else false; a nullable typed receiver stays refused |
| `cmp === : int, null` (6) | `$r === null` on an int-typed read | constant false (a nullable int is a cell) |

Found on the way and fixed: SplFixedArray `clone` shared the element buffer (the native CLONE now deep-copies through
`__mc_nbuf_clone`, made before the copy so a raise leaves nothing half-built); `isset($a[$k]->p)` over a missing element
read it (raw object elements and cell elements now probe); `__debugInfo` in var_dump / print_r (merged with §18's
print_r arm); a `readonly class` dynamic property raises php's "Cannot create dynamic property" (was the deprecation
text); `stdClass` reports `isInternal()`; an internal `new $cls` of a class named in a local roots that class in the
registry (`Filter\FilterFailedException`).

- **Tests**: `nat_str_bitops`, `nat_typed_tests`, `nat_cell_throw_clone`, `nat_coalesce_forms`, `nat_cell_into_typed`,
  `nat_shift_cell_debuginfo`.
- **Exposed, filed** (compile now, raise instead of printing php's output): #795 `?array` return of a null local, #796
  SplFixedArray element read keeps the element alive, #797 SplFixedArray subclass without the parent constructor, #798
  `session_start()`'s shutdown callable, #799 `filter_var("http://", FILTER_VALIDATE_URL)`, #800 `$o->$m()` of a prelude
  method nothing calls directly. `string_as_array` reads an out-of-range offset and raises by the project rule (#718).
- **Tally** (all `tests/aot`, 2947 cases, macOS arm64, `--run`; before = f64206637, after = the merged tree with
  spike/native-backend 0cc63cec7, so §18 and the ext round are in it): pass 2199 → 2439, refused 607 → 388, wrong 120 →
  112, front-end 21 → 8. This round alone (its tree before the merges): pass 2199 → 2316. No case that passed before
  fails now. Remaining keys of this family: `nullcoalesce : vec[int]` (7, `$a[$k] ?? null` into an array local: §15's
  null-array ceiling), `load_local : int` (5, `isset($i)` of an int local php may see unset), `string_const : string`
  (5), `ternary : vec[int] / string` (6), `dyn_prop` unset and isset on a nullable typed receiver.
- **Gates** (merged tree): `tests/native/run.sh` 416/416 plain, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`, `--linux`;
  `--arch x86_64` 386 (OpenSSL cases skipped); `bin/build` twice byte-identical; `xfail.sh` 103 XFAIL, 0 XPASS.
- **LLVM impact**: the only shared change is the `__mc_mb_iconv_cells` docblock (the dump links no stdlib, so
  `dump-llvm-mir` cannot show it); LLVM subset `mb` 24/24.

## 22. Wrong-output round 2 (2026-11-21, `spike/native-wrong2`)

The cases that compile natively and print something else (97 at the start, base 8bebffb53), clustered by root cause,
biggest first. Each fix is at the producer; shared front-end changes are listed under LLVM impact.

| cluster | cases | root cause | fix |
|---|---|---|---|
| array truthiness | `array_shift_slide*`, #790 | `if ($a)` / `!$a` / `(bool)$a` tested the buffer pointer; a buffer emptied by `array_shift` / `unset` stays allocated | `Lower::arrTruth`: the live count (`cond`, `Not_`, the bool cast) |
| array_shift cost | `array_shift_slide_owned`, #789 | every shift rebuilt the array (alloc, retain each, release each): a 40k queue ran past the watchdog | `StdRuntime::SHIFT_PACKED`: an unshared packed list without tombstones slides in place (memmove, keys renumber, pointer reset); hashed arrays keep the rebuild |
| typed claims over cell buffers | `array_param_widen_on_write`, `ctor_doc_list_param_cell_arg`, #791 | a stdlib body answering cell elements (`range(): array`) where the front end typed the call `vec[int]`; `array_unshift` into a buffer the front end widened to cells (`vec[int]` param stored as `vec[cell]`) copied raw words under the CELL hint | the call result converts (`ArrayRuntime::TYPED`, `userCall`); unshift cellifies the old buffer before joining cell values |
| enum arrays widened | `enum_array_param_store_foreign_kind` | a `vec[E]` clone stored as `vec[cell]` (a bare `array` param) kept ordinals, a later cell store re-kinded them as ints | `storeArray`: `ArrayRuntime::ENUM_CELLS` (the case singletons) at the widening store, self-store included |
| delayed key fetch | `coalesce_key_before_variable_base`, #779 | `$this->a[f()] ?? d` / `isset($m[k($m)])` read the base before the key | `LowerArrays::keysFirst`: over a variable base (`ArrayAccess_::keyBeforeBase`, EmitLlvm's rule) a key that can run code is evaluated first into a synthetic local (`expr`, `boxNode`) |
| probed property chains | `isset_*_element*` | `isset($a[$k]->l['x'])` / `??` read the property of a missing / null element | `probeObjElem` / `probedProp` (also through a `__fb_` spill): the element is probed first, a miss answers false / the default |
| per-statement temporaries | `clone_as_argument_released`, `splfixed_subclass_override`, #796 | an offsetGet / `__get` result was held by its site until the function returned (in main: the end of the program) | `dropHeldFrom`: a statement's held results die at its end (php's temporaries) |
| get hooks through a cell | `hook_get_fresh_value` | the read is the consumer's +1 when any class hooks the name (Ownership::hookFreshRead), natively a borrow: the big string was freed twice | `cellReadArm`: with `$fresh` every arm hands a +1 (slot values retained) |
| sessions | 6 `session_*`, #798 | `register_shutdown_function('session_write_close')` in prelude code: the name was not in the run-time function table | a literal internal code registers (`register_shutdown_function`, `set_error_handler`, `spl_autoload_register`, `ob_start`, …) is a table name too (`LowerClosures::REGISTERS`) |
| reflection / class queries | `class_alias_registry`, `reflection_tier1`, `method_exists_*`, `mysqli_stubs`, `refl_param_default_missing_factory`, `pdo_fetch_class…`, #792, #793, #800 | `class_alias` had only the stdlib's `false`; `is_subclass_of($o, 'Lit')` walked an empty registry; an enum ClassDef had no methodMeta (no registry rows); prelude classes never got method thunks; interface parameter defaults not rooted; PDO FETCH_CLASS names not rooted; `method_exists` of a class name in a mixed raised | `__nat_class_alias` + `__NatAlias` (registry lookups answer aliases); `instanceOf(…, strict)`; enum methodMeta (built on the native backend only: on LLVM it changed the IR of enum-method programs); literal-named prelude methods get thunks; ReflData roots interface defaults; ReflectAnalysis roots `fetchAll` / `setFetchMode` / `fetchObject` literals (shared); `__nat_method_exists_cls` (names, TypeError otherwise) |
| builtins by run-time name | `dyn_name_builtin_no_twin`, `dynf_stdlib_by_name`, #780 | fixed-arity typed wrappers (`BI_SIGS`) bound `max(1, 5, 3)` to two args, missed `sprintf` / `substr` / `pow` / mixed case | php-signature wrappers `__nat_bi_*` (prelude/native/callables.php, `Routes::BI_WRAPS`), demanded with any computed callee (`Routes::DYN_VAR`), thunked when user code computes one |
| object compare | `obj_compare_builtin_classes` | `#[Uncomparable]` / `#[CompareNone]` ignored natively | `ocmpFunction` honours both (`cmpMark`); native Fiber is CompareNone |
| redeclared properties | `redeclared_untyped_prop_keeps_parent_slot_type` | a child redeclaring an untyped property got its own slot class (typed by its default) while the parent's methods read a cell | `eraseUnknownParams`: a redeclaration takes the topmost declaration's slot class |
| runtime | `dtor_sweep_handler_multi`, `stdout_epipe`, `offload_pool_raw`, `ds_foreach_byref`, #794, #797, #799, `splfixed_cell_ownership` (order) | the shutdown sweep stopped after the first handled destructor throw; a broken stdout was ignored; the pool worker's NOP answered -1; `foreach` over a null object walked it; the nbuf twin read handle 0; `http://` reached `$host[0]`; the twin freed / shrank in the wrong order | the sweep re-dispatches each throw to the handler and resumes; `writeAll` on EPIPE runs the shutdown functions and exits 255 (php's aborted connection); NOP echoes; a null subject skips the loop; twin `len(0) = 0`, release last-to-first, shrink first-to-last; `filter` rejects an empty host |
| misc | `shape_nullable_raw`, `bigint_cell_no_leak`, `dyn_prop_store_fresh_cell_owned`, `datetime_serialize_state` | a `?string` shape field holding null read as a string; `array_key_first` retained a big-int key box it had just made (+2); a dynamic property bound by reference was replaced, not written through; `(array)` of a date in a cell listed slots | `coalesceStr` treats the null word / null string as null; a fresh box is not retained again (`KEY_END`), a borrowing consumer leaves it to the site; `BAG_SET` writes through a REF cell; `jsonView` (per date class, `__mcJson`) |

Refused instead of wrong: a user method a string literal names whose signature no thunk takes (`tramp_typed_array_args_conform`:
`grid(int[][])`) raises a compile-time refusal instead of php's "undefined method" at run time.

- **Tests**: `nat_wrong_round2`, `nat_dtor_sweep_handler`, `nat_splfixed_temp_release`; 14 repros moved to
  `tests/aot/cases` (they pass on LLVM too).
- **Filed**: #801 `foreach` over a null `?IteratorAggregate` parameter raises "Error: null" (also on the base; a
  concrete `?ArrayObject` subject now skips).
- **Tally** (all `tests/aot`, macOS arm64, `--run`; base 8bebffb53: 2947 cases): pass 2454 → 2503, wrong 97 → 61,
  front-end 1 → 1, refused 393 → 394 (2961 cases: the 14 moved repros are in; one refusal,
  `reflection_invokeargs_promoted_ctor`, was fixed after the tally: the "no thunk for a literal-named method" refusal
  fired on the native prelude's `Fiber::__construct`, now user methods only; the same pass narrowed what this round
  roots under reflect-all: no prelude magic methods, prelude interfaces' defaults or prelude enums' methodMeta, the
  builtin wrappers only for a name user code computes, internal callback literals only for registrations). `ds_push_pop` timed out under a machine load of 60+ and passes
  alone.
- **Remaining wrong (61)**: the cycle collector (#669, 18); nullable arrays (§15's representation, 5); by-ref
  parameters through FCC / spreads of interface methods (#781, 4); warnings-as-exceptions by project rule (4);
  backtrace frames, error-handler getters and exception argument lifetimes (7); leaks and handle numbering (#782,
  #786, 7); shapes (#783, #784, 4); TLS loopback (`ws_tls*`) and `openssl_cms` (4); #787, #788, DateTime keyed
  compare, `ReflectionMethod::__toString`, short spread packs into enum parameters, `method_exists` of enum
  built-ins on closures.
- **Gates** (final tree): `tests/native/run.sh` 419/419 plain, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`, `--linux`;
  `--arch x86_64` 386 + 33 OpenSSL skips; `bin/build` twice byte-identical; `xfail.sh` 90 XFAIL, 0 XPASS.
- **LLVM impact**: shared changes are `ReflectAnalysis` (PDO FETCH_CLASS literals rooted), the enum methodMeta
  (native backend only: built on LLVM it changed the IR of enum-method programs, so it is gated), `Filter.php`
  (empty URL host) and the `Buf.php` twin (LLVM shadows it with builtins). `dump-llvm-mir` md5 vs the base compiler:
  93 enum / PDO cases + a 148-case sample, identical except the 3 PDO FETCH_CLASS cases; LLVM subsets `pdo_` 30/30,
  `native_` 19/19, `filter_` 4/4, `splfixed` 14/14 and the touched cases' families all pass.
## 21. Self-compile (M15 start, 2026-11-21, `spike/native-m15`)

The probe: `bin/manticore compile --backend=native --no-analyze src -o <out>` (front end ~76 s, ~2 GB RSS). It stopped at
the first refusal; `NBE_REFUSE_ALL=1` (`debugging.md`) now records each function's first refusal and lowers the next
one (a refused extern still gets plain calls from its callers, so refusals do not cascade), then prints a histogram —
key = the message without function, `$names` and type, plus the lowering that refused (`@argFor`), three examples each —
and the 60 most frequent exact messages; `=all` lists every refused function. Default behaviour is unchanged.

| cluster (first tally, 1078 functions) | root cause | fix |
|---|---|---|
| `extern function` of `__mc_fast_list$mono$p0_vec_cell` (the first stop) | `src/` defines the stdlib's functions as user code; the stdlib `.sig`'s own Monomorphize clones stayed imported, so a call bound to an extern clone | `StdlibSource::frontEnd`: a clone whose base the program defines leaves the `.sig` imports (the module mints it) |
| `ternary / load_local @argFor` in `__mc_pset_*` (289) | ReflectionProperty's accessors were rooted for every class under `reflectAll`; their stores of a `mixed` into nested typed arrays / typed statics had no lowering | accessors are rooted only once `__mc_refl_prop_getter` / `_setter` is reached (`ReflData::roots($m, true)`); a cell into a typed static (array / object) is checked and stored; `typedElems` accepts nested typed arrays and `typedConv` converts them through `ArrayRuntime::TYPED_DEEP` (level by level, the outer copy made private by COW) — every former `TYPED` site goes through it |
| `call LirBuilder__call with 3 args` (+ `op`, `addi`, `ret`: 206) | a `-1` parameter default stayed a `neg` node (no ConstFold over defaults) | shared front end: `LowerFromAst::lowerUnary` folds `-<int literal>` |
| `magic __get over differing classes of Node` (106) | `$n->left` on an abstract base where only subclasses declare the property (the compiler's MIR / AST walkers) | `polyProp` / `polyPropRead`: a switch on the object's class id (`cellObjSwitch` over the object as a borrowed cell) restricted to the receiver's concrete classes — the slot as the result's class, a bag / `__get` / `?T` slot unboxed with php's TypeError, php's "Undefined property" (an Error by the project rule) for a class without it; stores / isset / unset / `??` route to the cell-receiver arms; a union receiver (`FunctionDecl\|ClassDecl`) takes the same path |
| `cast : string @cellCast` (82) | TypeCheck's keep-null `(string)` of a cell into a builtin's string parameter (`ord($c)`) | `cellCast`: null stays the null string (the builtin's own check answers), anything else php's conversion |
| `call Walk__children with 0 args` (+ `Effects__toString`: 34) | a cell receiver's dispatch over every class with that method name met a static method | the arm calls a static method without the object (ArgumentCountError for too few, surplus arguments dropped as php does) |
| `nullcoalesce` over arrays (≈40) | `$a ?? null` / `?? []` over arrays: natively `[]` is the null buffer | `?? null` over an array is a cell natively (`InferNodes`, behind `CompileArgs::$backend`); `$a ?? []` over an array value is the left; a `?array` return is a cell natively (`eraseUnknownParams`, #795) |
| `isset / ?? on a fresh array temp` (38) | `isset(self::MAP[$k])`, `self::MAP[$k] ?? d` | the temp is held, probed, released |
| `switch subject : string` (10) | only a string local was a switch subject | any string expression; a fresh one is released on the way into the picked body |
| `array arm of another element shape` (18) | `$c ? $ints : $cells` | a typed arm of a cell-element conditional is boxed (`CELLIFY`); the reverse stays refused |
| `property ParseError::$errLine` (7) | `@var ParseError[]` inside `namespace Parser` resolved to the global prelude class | shared front end: `resolveClassHint` tries the current namespace (and its ancestors) before a global class of the same short name |
| `mixed-result dispatch with a computed argument` (14) | per-arm argument evaluation | computed arguments are evaluated once into synthetic locals, fresh ones released after the dispatch |
| `call to non-user function error_log` (30) | a codegen builtin with no PHP body (the bootstrap rule) | `error_log` in `BuiltinTwins.php` (stderr after the echo buffer drains; type 3 appends to a file); LLVM still shadows it with its builtin |
| `unsupported builtin gettype / is_numeric / …` (11) | `src/` defines the twins as user code, so prelude/native's real bodies lost | a twin that only names the builtin is not the program's own (`StdlibSource`): the unit's body comes first and the walk takes it; a twin of a name native lowers inline is never walked |

Found on the way and fixed: a boxed (mixed-result) dispatch dropped the surplus arguments `func_get_args()` reads (every
arm now passes the written count); `$o->p ?? null` over a typed int property was typed int (LLVM printed garbage for an
uninitialized slot: now a cell, `coalesce_null_uninit_prop`), and the cell coalesce of a typed property asks isset
first; `Ffi\Ptr === 0` compares the address (the compiler's `fgets(…) === 0`).

- **Tests**: `nat_poly_prop`, `nat_poly_prop_bag`, `nat_poly_prop_coalesce`, `nat_union_prop`, `nat_typed_deep`,
  `nat_static_cell_store`, `nat_cell_static_method`, `nat_cell_str_param`, `nat_isset_fresh`, `nat_switch_str_expr`,
  `nat_tern_cellify`, `nat_coalesce_null_array`, `nat_coalesce_typed_uninit`, `nat_nullable_array_return`,
  `nat_doc_ns_shadow`, `nat_dispatch_computed_arg`, `nat_dispatch_boxed_fa`, `nat_error_log`; aot
  `coalesce_null_uninit_prop`, `native_nullable_array_return_null` (promoted, #795).
- **Filed**: #802 `$o->$m(…)` of a method taking a typed-element array by reference raises "Call to undefined method"
  natively (no thunk); #803 `$n->v ?? null` over a subclass-only property reads another class's slot (LLVM).
- **Tally**: refused functions 1078 → 138. **What blocks a native-built compiler now** (all small): `local $c : unknown`
  (9: an override's bare `array` return does not inherit the abstract method's `@return Node[]`, so `foreach
  ($n->children() as $c)` binds an unknown — a front-end docblock-inheritance job), `nullcoalesce` shapes (8), by-ref
  foreach keys a dynamic call may take by reference (7), `dispatch of __construct over differing signatures` (5),
  fresh-temp reads (`?? off a fresh cell temp`, `property read off a fresh object temp`: 8), by-ref element arguments
  (pinned-base rule, 4), dynamic by-ref arguments not boxed (4), prelude printer arms the self-compile does not demand
  (`__mir_var_dump`, `__mir_dump_object`, …: 4), `manticore_raw_str_bytes`, and singletons. Past the refusals the link
  and the run of the binary are untested.
- **LLVM impact**: `dump-llvm-mir` differs from the base compiler on 342 of the `tests/aot` cases: every one is the `-1`
  literal (no overflow-checked `0 - 1` at the site; a static `= -1` is a constant global instead of an init store; the
  dead `ArithmeticError` path gone), plus `coalesce_null_uninit_prop` (the fix). LLVM subsets `bitwise`, `coalesce`,
  `intl_`, `namespace`, `static_prop`, `dyn_method`: all pass.

## 23. Self-compile round 2 (2026-11-22, `spike/native-m15b`)

Same probe as §21 (`NBE_REFUSE_ALL=all bin/manticore compile --backend=native --no-analyze src`). The tally of this
round, function by function: 143 → 33 refused functions (the tree had grown since §21's 138: `DocblockNames` and
the LSP stubs landed in between, and the first walk stopped on a dynamic-call refusal the collector did not record).

| cluster | root cause | fix |
|---|---|---|
| `unsupported dynamic call target` (`DocblockNames::tag`, `stream_select`, …) | any string literal (`'tag'`) named a method of a class some literal names; a private method with by-ref typed arrays had no thunk; the program's own `src/Runtime` copies of stdlib functions counted as user functions | a private method is nameable only by a literal inside its declaring class (or a closure / static default); thunks bind by-ref typed-element arrays through the scratch conversion; a function the program defines that the stdlib index defines too (`StdlibSource::$ownStd`) is internal (no user thunk, values to its callbacks); a builtin twin that only names the builtin gets no thunk; walk-time refusals go through the collector |
| `$t` thunks of FFI bindings (13) | a dynamic call's thunk hands cells to `Ffi\Ptr` / double parameters; an `Ffi\Ptr` boxed as an OBJ cell | the binding takes them through php's boundary coercion; `Ffi\Ptr` boxes as an int cell (it was a SIGSEGV on a dynamic call of `free`) |
| printer arms (`__nat_dump_object`, …), `__nat_argv_rest$t`, `__mc_fntramp___nat_*` | the compiler's own tables spell `__mir_dump_object`, `__nat_str`, … as string data: computed-callee and computed-ReflectionFunction analyses took them as callables | a `__` name only user data spells is no callable and gets no reflection trampoline (php reserves the prefix); NAT / GEN / FIB / reflection natives never get a thunk |
| `local $c : unknown`, `reference $k in a by-value slot` | VivifyRefArgs held every local passed at a slot SOME by-ref-keeping function takes (one closure capturing `&$uses` made `$n` a ref cell in `RefPlan::scan`); prelude callers held too | a keeper counts only when the call passes as many arguments as it requires; prelude / stdlib callers pass values (`holdAnyStoring` as `holdRefSlots`); native `dynRefPos` filters by the same arity. `MANTICORE_REFSTORE_TRACE=1` lists the keepers |
| `ternary @rcTernary` (borrowed conditionals) | the plan left the conditional borrowed (closure classes, mixed arms) | borrowed arms selected as they are, fresh arms held by the site (`holdCellResult`); closures count as fresh; a cell-element arm of an owned typed conditional converts (`typedConv`) |
| fresh temps (`?? off a fresh cell temp`, `element read off a fresh cell temp`, `property read off a fresh object temp`) | the borrowed result outlives the temp | the site holds the temp (`heldBase`, `holdCellResult`); a property read off a fresh object only when no class it can be has a destructor |
| `property Node::$args @slotOf`, `property read over differing classes (bag)` | element store / typed array read over a property only subclasses declare | the cell receiver's class switch (`cellRecvStoreElement`); a bag / `__get` arm converts to the typed array, held |
| `break 2 out of a loop holding its subject` | the skipped inner loops' exit work | run inline before the jump: arena restore, owned subject release (an IteratorAggregate loop stays refused) |
| `nullcoalesce` shapes | `$this->p ?? []`, `$a[$k]->p ?? d`, `?string` chains `?? null`, `?array` params, cell string offsets | the isset path takes an empty-array default and element receivers under a pure key; `?? null` over a string is the null string; `?array` parameters are cells (`eraseUnknownParams`); a cell offset converts to int; a borrowed cell `??` is held |
| others | — | ReflectionMethod::invoke of `C::__construct` calls C's constructor (`MethodCall_::$direct`, no dispatch over subclasses); `sqrt` / `floor` / `ceil` / `poke_f64` take cells; array unions convert an operand of another element shape; loops binding arrays into a cell local; a cell local stepped as int; a `?Ffi\Ptr` slot from a cell; a cell into a string list converts non-strings; omitted `[]` defaults; `new` of a class the program lacks raises php's Error; `Ffi\Ptr` has no reflection accessors; `$classes[$k]->map[$p] = v` |

Found on the way and fixed: `$x = null; … $this->m($x)` treated every method call as a by-ref sink, so a null-start
array local stayed a typed array and `$x === null` answered true for `[]` (silent wrong output; MirFixups resolves the
method's by-ref positions by name). `Manticore\Attr\CellArg` / `RefOut` declared a variadic promoted property (a php
parse error). Debug knobs: `NBE_WALK_WHY=<substr>` prints how the walk reached each matching function; `NBE_MIR` takes a
`|`-separated list.

- **Tests**: `nat_private_lit_name`, `nat_ffi_dyn_call`, `nat_thunk_ref_typed_arr`, `nat_tern_borrowed_mixed`,
  `nat_probe_fresh_cell`, `nat_prop_fresh_obj`, `nat_poly_prop_elem_store`, `nat_poly_prop_arr_bag`,
  `nat_break2_owned_subject`, `nat_loop_var_array_kind`, `nat_coalesce_prop_empty_arr`, `nat_coalesce_str_chain_null`,
  `nat_nullable_array_param`, `nat_str_offset_cell_idx`, `nat_array_union_shapes`, `nat_cell_recv_typed_prop`,
  `nat_refl_ctor_invoke_exact`, `nat_elem_obj_prop_store`, `nat_null_array_local_meth_arg` (the silent-wrong one),
  `nat_cb_int_key_str_param`, `nat_closure_prop_fcc_byref`. (Most fail on the base compiler: a refusal, or the wrong output of `nat_null_array_local_meth_arg`.)
- **Fixed as a side effect**: #802 (`$o->$m(…)` of a method taking a typed-element array by reference: thunks bind it
  through the scratch conversion; promoted to `tests/aot/cases/native_dyn_method_byref_typed_array`).
- **Filed**: #804 `call_user_func_array($f, [&$m])` into an `array &$m` parameter raises "must be passed by reference"
  natively (repro `tests/aot/repro/wrong/native_cufa_ref_array_param.php`).
- **Tally**: 143 → 33 refused functions. The self-compile now lowers almost everything: peak RSS of the probe ~10.5 GB
  (the whole compiler's machine code in one process; the front end alone ~2 GB). **What blocks a native-built compiler
  now** (none links yet):
  - list destructuring of a tuple shape: `[$pbody, $pv] = $this->loadElemForCopy(…)` (`@return array{0: Block, 1: Value}`)
    binds cells, so `$pbody->call(…)` dispatches over every class with a `call` method (a prelude one takes `Event[]`):
    `UnifiedArrayRuntime::emit*Variant` (3) — front end: type destructured elements from the shape;
  - closures whose capture params stay `unknown` while their loads are typed (`__closure_74/85/128` in LowerBags /
    LowerCellObjects): `load_local obj<LirBlock> @argFor`;
  - erased foreach variables read as `unknown` (`LocalValueSets::scan`, `NothrowSummary::nodeRaises`, `VivifyRefArgs::walk`,
    `InlineClosures::dsSafeExpr`, `NarrowScalarGuards::branchKeeps`, `InferTypes::scanUnshiftClasses`: 6) and
    `RefPlan::scan`'s reference to a property call — the residue of `$n->children()` on a receiver the front end erased;
  - `parse_str`'s `__mc_nested_assign` (pinned-base by-ref element of a reference, step 7: 4) and `settype` (cell
    cast), both reached only because a string literal can name them for a computed callee;
  - singletons: `__nat_var_dump_r` / `__nat_print_r_dyn` (the prelude printers without `var_dump.php` / `print_r.php`),
    `InferTypes::inferFunctionOnce` (`null_const @cond`), `docListKeyArgsAt` / `callArgElemsAt` (`$args = null` then an
    array: a null-start array local the plan does not cellify), `Program::select` (`self::$xsel ??= new …`),
    `__mc_lazy_make` / `__mc_lazy_init` (element write through a static cell), `Dispatcher::handle` (a readonly
    property at a dynamic call's by-ref slot), `lower_module` (`STDIN` default of an untyped param), `LocalOpt::op`,
    `__closure_178`, `__mc_mb_case_simple_fix`, `EmitLlvm::collectWrittenNames`, `DocblockNames::useClause`'s trampoline.
  Past the refusals the link and the run of the native-built compiler stay untested.
- **LLVM impact**: `dump-llvm-mir` against the base compiler (810af9c38) on every 10th `tests/aot` case: 4 of 296 differ
  (`pdo_fetch_class_ctor_args_var_dump_garbage`, `pdo_sqlite_fetch`, `pdo_sql_scan`, `native_dyn_method_prelude_class`):
  ref boxes and by-ref dispatch arms gone where prelude code or a Closure-typed property makes the dynamic call
  (VivifyRefArgs), plus the inherited `@return` element types. LLVM subsets `pdo_s` (18) and
  `native_dyn_method_prelude_class`: pass.
- **Gates** (after `git merge spike/native-backend` @ 8708dfc99): `tests/native/run.sh` plain, `NBE_EH_ASSERT=1`,
  `NBE_CHECK=1`, `--linux`: 463 / 463 each; `--arch x86_64`: 428 / 428 (OpenSSL cases skipped); `bin/build` twice:
  byte-identical; `tests/aot/xfail.sh`: 91 XFAIL, 1 XPASS (#802, promoted), 3 skipped.

## 24. Refusal round 3 (2026-11-22, `spike/native-ref3`)

The REFUSED bucket (394 at the round start, base 810af9c38; 238 after the merge of `spike/native-backend` c2609f1c6,
whose M15 round 2 closed the overlapping nullcoalesce / thunk / break-N refusals). No big cluster was left: the work is
a long tail of missing lowerings, each fixed where every caller routes through.

| cluster | root cause | fix |
|---|---|---|
| spreads into builtins (`sprintf` / `printf` / `min` / `max` / `array_unshift`) | no pack | the array spread pack (`__nat_spread`) as the builtin's argument array |
| run-time `method_exists` | literal names only | `__nat_method_exists_dyn` over a per-program class / method table |
| `static::m()` in instance bodies, `static::$p[] = …` | lexical class only | dispatch on `$this` in a generic instance body (LLVM parity); element writes through an untyped static |
| `break N` past array loops | inner loops' subjects / arena marks not released | `leaveLoops` from the target depth (object loops stay refused) |
| mixed bitwise ops, `!` of a string / mixed | no lowering | `__nat_cell_bitop` / `__nat_cell_bitnot`; integer-string literals as int operands |
| `??` over ArrayAccess, receiver chains, borrowed objects; `?:` over strings / arrays | shapes not lowered | offsetExists then offsetGet; a quiet isset of the chain; php truthiness of the one evaluation (a fresh falsy value released) |
| array `+` of differently typed / mixed operands, fresh-object property reads, Closure-typed `$f()` | no lowering | CELLIFY / the cell `+`; the read held to the statement end; the dynamic call / bind |
| string keys after a spread, `new C(args)` without a constructor | refused | the trailing literal's spread keeps string keys; the arguments are evaluated and dropped |
| `#[TypeDef]` narrow property slots (u8 … f32) | LIR has byte loads only | a word per slot natively (`ClassTable::widenNarrowSlots`); the TypeDef constructor already range-checks and rounds f32 |
| `implode($array)`, `count($x, COUNT_NORMAL)`, `count()` of a Countable in a mode | default missing / mode arg / object | `__nat_implode` with php's one-argument form and TypeErrors; MirFixups drops a literal mode 0; the stdlib mode walkers answer `->count()` |
| `min` / `max` of strings, arrays, objects, mixed | inline path took int / float only; the variadic cell path handed back a borrowed winner | the stdlib's php bodies: `__mc_minmax2` (two operands: max keeps the left on `l >= r`, min on `l < r`), `__mc_minmax_n` (the variadic loop's int / double / `<=>` modes), `__mc_minmax_of` (one array; a non-array its TypeError); the inline two-operand path follows the two-operand rule |
| comparisons of different kinds (`bool <=> int`, `null < float`, `null == []`, `[1] == 'a'`, `1 === 1.0`) | refused | the cell helpers (php's juggling: a bool beside a number compares as two bools, an array is greater than a scalar) |
| float array keys | refused | MirFixups casts a float key of an array to int (and in `array_key_exists`); an ArrayAccess `offsetSet` gets the float |
| `goto` / labels | refused | a block per label; the loops left are released (`leaveLoops`); refused inside a try with a finally |
| `switch` over bool / cell / object subjects | int / string only | over a side-effect-free subject: php's loose `==` per case |
| too few arguments, an omitted variadic | refused | php's ArgumentCountError after the passed arguments; an empty pack |
| `unset($o->p)` of a typed declared property | refused | the property gets an init bit (ClassTable, by name); unset clears it and releases the value |
| `==` / `<=>` with a null `?C` | SIGSEGV in `nrt_ocmp` | null against an object compares as bools before the property walk |
| `array_unshift` of a cell local / property | refused | `__nat_array_unshift_ref(array &$array, mixed ...$values)` |
| `Closure::bind(...)` returned by an untyped function | the return stayed `unknown` | shared front end: a function whose returns are all Closure-typed returns `Closure` (`InferNodes`) |
| undefined functions under `--allow-undefined-traps` | refused | php's run-time "Call to undefined function f()" (a name no unit, stdlib body or emitter builtin defines) |
| `STRTOUPPER` folded from a callable string | case-sensitive lookup | MirFixups lower-cases a call whose name is a known function in another case |
| `is_a` / `is_subclass_of` with a run-time `allow_string`, a class-name subject; `instanceof $var` | IS_A_ANY not demanded / interface lists not built | the walk and `Routes::constructHelpers` demand it; `PreludeDemand::dynClassArg` includes the reflection factories for a string subject or a third argument |
| `strlen` / `strtoupper` / `str_repeat` of a scalar, `strlen('a', 'b')` | refused | php's non-strict coercion; one-parameter internals raise php's ArgumentCountError |
| `new C(...$xs)` | refused | the constructor through its thunk (`spreadMethod`); the walk keeps a NewObj with a spread for the thunk tables |
| `new $cls` in a closure capturing a literal | class not rooted | MirFixups follows the capture to its creating function (Async\Pool::pdo) |
| unpacked named arguments | positional-after-named checked before unknown names | `__nat_call_arr` binds in order: the first offending key raises |

- **Tests**: `nat_refused_round3`, `nat_refused_round3b`, `nat_refused_round3c`, `nat_refused_round3d`, `nat_refused_round3e`.
- **Exposed, filed**: #805 a string offset write on a by-value string parameter mutates the caller's string (shared front
  end), #806 a string / array callable passed to a `callable` parameter answers `instanceof Closure` true natively, #807
  WeakMap / WeakReference never learn of their object's death natively.
- **Tally** (all `tests/aot`, 2964 cases, macOS arm64, `--run`): round start (810af9c38) refused 394; after the
  merge of c2609f1c6 and round 3c: pass 2668, wrong 55, refused 238, front-end 1; final: **pass 2718, wrong 56, refused
  187**, front-end 1, skip 2. The one new wrong is `ds_push_pop`, a watchdog kill under the tally's load (passes alone,
  as in §22). No case that passed fails or refuses now.
- **Remaining** (refused, 187, no key above 21): `load_local : T` (21) and `local $x : unknown` (11), each a different
  front-end typing gap (a cell static joined with an int is `unknown` in `Type::unionWith`; an arrow fn capturing a
  name its enclosing scope never assigns; untyped method returns); pinned-base by-ref element of a reference (6, step 7);
  by-ref arguments through erased receivers / properties of `load_local` (≈12); `__mc_require_value` (5, the include-slot
  table); nested array writes with a computed key over a null level (4); by-ref foreach over ArrayAccess / static
  (4); spreads into a variadic constructor whose thunk takes no cells; `#[Struct]` (2); an untyped property unset;
  readonly unset; float keys of an ArrayAccess object in a cell (`arrayaccess_offset_not_canonicalised`).
- **LLVM impact**: shared changes are `InferNodes` (Closure-typed returns), `src/Runtime/Json.php` (JsonNumber digits),
  `src/Runtime/Stdlib/Arrays.php` (Countable in the count mode walkers, which LLVM intercepts by name) and
  `PreludeDemand::dynClassArg` / Main.php (native backend only). `dump-llvm-mir` md5 vs the base compiler (c2609f1c6)
  over all 2964 `tests/aot` cases: one differs, `closure_bind_this_not_owned` (`mk()` now returns `Closure`); LLVM subsets
  `closure_bind` 8/8, `count_` 11/11, `json` 37/37.
- **Gates** (6f710cad6, epic c2609f1c6 merged): `tests/native/run.sh` plain, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`,
  `--linux`: 468 / 468 each; `--arch x86_64`: 432 / 432 (OpenSSL cases skipped); `bin/build` twice: byte-identical;
  `tests/aot/xfail.sh`: 94 XFAIL, 0 XPASS, 3 skipped.

## 25. Wrong-output round 3 (2026-11-22, `spike/native-wrong3`)

The WRONG bucket (56 at the round start, base f7563f9bd; 2964 cases) plus the one front-end failure, clustered by root
cause. Each fix is where every caller routes through; shared front-end changes are listed under LLVM impact.

| cluster | cases | root cause | fix |
|---|---|---|---|
| list-default property elements | `base_evaluated_twice` (+ a SIGSEGV on LLVM too) | `public array $a = ['a']` typed the slot `vec[string]` from the default; `$o->a[] = 5` stored a raw int a later read took for a string pointer | shared: the element is a GUESS (`ClassDef::$propertyElemGuessed`), and `scanPropElemFromStores` widens it to cells on a store of another kind |
| string params written by offset | `cell_string_offset_write`, #805 | `function b(string $s) { $s[0] = 'x'; }` wrote the caller's rc-1 buffer in place | shared: a string param with an element store owns a +1 at entry (OwnershipFlow `entryRetain`, as a mutated cell param); STR_SET then separates. Fixes #805 |
| spreads into by-ref parameters | `dyn_method_spread_forward`, `erased_spread_*` (2) | a value reaching a by-ref parameter through a call site's `...$xs` raised "must be passed by reference" (php binds the unpacked element) | `__nat_call_arr(…, $spread)` sets argc bit 40 (`LowerClosures::SPREAD_ARGC`); every thunk masks it at entry and a by-ref parameter given a value binds a fresh box of it. `call_user_func_array` / internal callbacks keep the Error |
| typed slots after erased by-ref calls | `deadstore_yield_array_operand` | `array_splice($this->a, …)`: the prelude's `array &$input` left a CELL buffer in a `string[]` property | a post-call entry (`PROP_BACK`) converts the slot back like a local's (`cellHintBack`) |
| nested cell lists into typed slots / params | `decellify_ternary_prop_shared`, `nested_arg_conform_bool_masks` | `vec[cell]` stored into `array<int, array<string, T>>` / passed to `array<string, bool[]>`: only scalar inner classes were converted | the store converts any `typedElems` inner class; a param converts when cells sit at ANY level (`cellsBelow`) |
| compare | `obj_compare_kinds` | `#[CompareKey]` ignored (DateTime across zones / against DateTimeImmutable); static enum `<` / `<=>` compared ordinals; `E::A == F::X` (same ordinal) was true | `nrt_ocmp` compares the keyed classes by their keys, across keyed classes too; enum orderings are uncomparable (`<=>` 1 unless the same case), cases of two enums never equal |
| quiet reads | `array_numeric_string_key_reads`, `reflection_method_property_to_string` (part) | `@$a[$k]` raised the missing-key exception; an inner level of `isset($a['m'][$k])` raised | `ArrayAccess_::$silenced` / inner isset levels read as probes (cell bases too) |
| is_null / temps | `temp_compare_no_leak`, `ternary_null_arm_objarray` | `is_null($o->m())` answered by the static type (a `?C` null pointer is null) and kept the fresh object | the pointer is tested; a fresh value read to a scalar is released at once |
| class roots | `pdo_sqlite_fetch_obj`, `pdo_sqlite_bound_modes` | `makeObject('stdClass')` names its class through a parameter: not rooted, "Class stdClass not found" | MirFixups `paramStrings`: literal arguments the callers pass for a `new $cls` parameter root the class |
| globals | `ref_globals_prop_array_append_ref_raw_elem` | `unset($h)` of a main-scope object global stored int 0 into an object slot (TypeError); `$GLOBALS['h']->r[] = &$x` left `r` typed `vec[int]` | the unset stores null; shared: a reference appended through a receiver of no known class cells that property in every class declaring it |
| link failures | `spl_iterator_subclasses` (the FE case), `private_property_shadowing_views` | `nrt_tostr` named `__toString` bodies never compiled (a class only a clone's arms name; a raised Throwable) | raised classes reach their `__toString`; the dispatcher skips bodies not compiled |
| private shadowing | `private_property_shadowing_views` | a child's untyped `private $previous` took the slot class of `Exception`'s private `?Throwable $previous` (the redeclared-slot rule matched by name) | an ancestor's private the class redeclares (its shadow slot exists) is skipped |
| exception handlers | `error_handler_getters` | `get_exception_handler()` read the prelude's stack, which native `set_exception_handler` never fills | MirFixups routes it to `__nat_xh_stack(0)`; named handlers are pushed by name |
| leaks | `invoke_result_temp_no_leak`, `foreach_mutated_typed_array_snapshot_leaks`, `http_no_compat_no_leak` | a discarded `$f()` object result and a popped closure were never released; `$a = []` into a `vec[int]` local converted the arena literal into a heap buffer nobody dropped; the arena allocator inserted a fresh chunk ahead of a bigger free one on every scope | the statement drops both; an empty literal needs no conversion; `arenaAlloc` reuses the first free chunk big enough |
| returns | `spread_short_pack_enum_param` | `mixed[]` returning a `vec[int]` pack handed raw ints to a caller reading cells (a short pack read garbage instead of raising ArgumentCountError) | the return copies and boxes a typed buffer (stamping an unstamped literal by its static class) |
| rekinded foreach bindings | `loop_rekind_foreach_binding` | MirFixups' typed-binding rewrite co-owned the value in its new store while the body's `own_retain` co-owned it again | the retain is dropped with the rewrite |
| json | `json_decode_strict` | `json_encode([[1]], JSON_PARTIAL_OUTPUT_ON_ERROR, 1)` answered `[null]`; php sets the depth error and keeps encoding | shared stdlib (`src/Runtime/Json.php`) |
| method_exists | `method_exists_enum_closure_builtin_methods` (part) | enum built-ins (`cases` / `from` / `tryFrom`) and Closure's methods were not methods | `hasMethod` knows them |
| builtin frames | `trace_builtin_leaf_frame_missing` | a raise inside `intdiv()` had no `intdiv` frame in the trace | `captureSite` writes the builtin's frame first (`raiseFrame`) |
| `?array` returns | `error_clear_last` (part) | NarrowReturns re-narrowed a `?array` return the backend had made a cell; a return still `unknown` at erasure was skipped | shared, native-gated: NarrowReturns keeps it; the erasure no longer needs an array-typed return |

- **Tests**: `prop_list_default_widened_by_store` (new, both backends); `string_param_offset_write_shares_caller` moved from
  `tests/aot/repro` (Fixes #805).
- **Filed**: #809 — four `tests/aot` expected files encode LLVM behaviour that php and the project rule disagree with
  (`assoc_missing`, `string_as_array`, `nullable_string_builtins` (#751), `var_dump_closure_nested`).
- **Tally** (all `tests/aot`, macOS arm64, `--run`): round start (f7563f9bd, 2964 cases) pass 2718, wrong 56, refused 187,
  front-end 1; at faaa6a06a (2966 cases): **pass 2744, wrong 33, refused 187, front-end 0**, skip 2; the last commit
  closes `trace_builtin_leaf_frame_missing` and `error_clear_last` (the `?array` return): final **pass 2747, wrong 30, refused 187, front-end 0** (ds_push_pop passed this run).
- **Remaining wrong**: expected files vs the project rule (#809: 4); backtrace frames (`debug_backtrace_object` (frame
  objects), `debug_backtrace_limit_and_callee_temps`, `fiber_backtrace_depth`, `dyn_name_call_error_site` (a dispatch
  hop's line)); temporaries php frees mid-statement (`doc_var_array_over_mixed_value`: the front end's `__fb_` spill drops
  at the statement end); exception argument lifetimes (`leak_fresh_obj_arg_on_throw`); shapes (5, #783 / #784: native has
  no shape checks); cycle collector (`ds_map_cycle_leak`, `ds_vec_cycle_leak`, `splfixed_cycle_leak`, #669) and
  `splfixed_cell_ownership`; lazy ghosts (2: no init maps / lazy read hook natively); `instanceof Closure` of a callable
  string (#806); by-ref through spreads / FCC forwarders (`spread_byref_array_writeback`, `fcc_implementers_disagree`,
  #781); WeakMap / WeakReference death (#807: a free-path hook into the prelude crashed in the release slow path, left out); `get_class_methods` of a backed enum (BackedEnum not in the registry's interface rows); the docEntry isset in
  `reflection_method_property_to_string`; TLS loopback (`ws_tls*`, 3); `ds_push_pop` (watchdog under load).
- **LLVM impact**: shared changes are `ClassDef::$propertyElemGuessed` + `InferScans::scanPropElemFromStores` (guessed
  list-default elements widen), `InferTypes::collectPropElemStores` (a reference through an untyped receiver),
  `OwnershipFlow` (string params written by offset own a +1), `src/Runtime/Json.php` (partial-output depth) and the
  native-gated NarrowReturns guard. LLVM subsets `offset` 16/16, `prop_elem` 9/9, `property` 74/74, `param_` 110/110,
  `string_param` 7/7, `cell_string` 4/4, `deadstore` 2/2, `json` 37/37, `ref_globals` 1/1; the #805 repro passes on
  LLVM too (promoted).
- **Gates** (each commit): `bin/build` (self-host, stdlib by the new compiler), `tests/native/run.sh -P 4` 468 / 468.

## 26. Self-compile round 3: refusals to 0, a linked native compiler, backend memory (2026-11-23, `spike/native-m15c`)

Probe as §21 (`MANTICORE_PHASE_TRACE=1 NBE_TIME=1 NBE_REFUSE_ALL=1 /usr/bin/time -l bin/manticore compile --backend=native
--no-analyze src -o <out>`, macOS arm64, cold part cache). The round merged the epic twice (f7563f9bd, then 42e9a4fef).

**Refusals 33 → 0, the link.** The last refusals closed with the epic's round 3 merged in. Past them the self-compile
stopped twice more: `branch to .L2 out of range (cbnz)` in `Sig::classDeclsFromJson` — a function past 1 MB of code —
and two undefined symbols at the link, `manticore_cli_argc` / `manticore_cli_argv`, which the LLVM preamble defines and
the compiler's `Manticore\argc()` / `argv()` bind through `#[Symbol]`.

| problem | root cause | fix |
|---|---|---|
| `cbnz` / `b.cond` out of range | arm64 conditional branches reach ±1 MB | `Arm64\Encoder::relax` (from `Program::emitCode`, so the encoder and the `--emit-asm` text both see it): a far `bcond` / `cbz` / `cbnz` becomes the inverted branch over a `b`, iterated until every branch reaches; a function under 2^18 insts is returned untouched |
| `manticore_cli_argc` / `_argv` undefined | native has no preamble symbols | `ffiCall` routes the two bindings to `__mir_argc` / `__mir_argv_at` (the words `StdRuntime::START` saves); a cell index (a dynamic call's thunk) converts |
| 42 × `foreach over a fresh cell` (after the leak fix below) | an erased receiver's typed-array read is now a fresh +1 | `foreachCell` holds a fresh subject at the site (`holdCellResult`): every exit of the loop is covered |

The native-built compiler (`mc_native`, 275 MB with symbols) links and runs: `mc_native --version` prints `manticore
0.18.0`. Compiling a hello-world with it fails: with analysis, a SIGSEGV in `Analyze\Index::liveFirst`; with
`--no-analyze`, `Undefined array key "__mc_scoped_object_vars#"` thrown from `InferTypes::candPrefixIndex`
(`$idx[$k][] = $ck` on a missing key — the same function compiled standalone is right, so a whole-program typing of
`$idx` decides it). Debugging recipe: `codesign -s - -f --entitlements <get-task-allow plist>` a copy, then
`lldb -o "breakpoint set -n 'Exception::__construct'" -o run -o bt`.

**Memory.** Before the round the self-compile peaked at 17.3 GB RSS (29 GB footprint) and was jetsam-killed once at 31
GB. Three causes, measured with `heap -s` (node counts by malloc size; objects / arrays live in pools, strings and big
arrays in malloc):

1. **An LLVM leak in the compiler binary itself** (`c22e4f5c5`, shared): reading a typed-array property through an erased
   receiver (`$o->srcs` with `$o` a cell) boxes a *cellified copy* of the array (`boxRawValue`), which no consumer
   released — one 64–80-byte block per read. `PartCache::encodeLir` / `encodeInsts` did it for every op and every
   instruction (31 M blocks for the parked text alone, ~150 M in the optimizer phase). Fix: `Ownership::hookFreshRead`
   also answers for such a read (`anyCopiedSlot`): the class-id switch goes through the fresh reader helper, whose slot
   arms retain only a borrowed box (`fixedPropLoadBorrows`), so every arm hands the consumer a +1 it drops; the
   sort-family write-back path seeds its usual extra count. Test: `tests/aot/cases/cell_receiver_typed_array_prop_read`.
2. **`LirBlock::$ops` erased to `vec[cell]` program-wide**, which made every op read a cell read (and fed the leak). Two
   independent erasers, found by tracing `setPropType` / `scanCellElemProps` / `scanDocListKeyPromote`: a `T[]` doc slot
   is re-keyed to cells by the first cell-keyed array stored into it (`array_reverse`, `array_slice`, `array_merge` —
   prelude bodies that, in a program this big, answer cell-keyed cell arrays), and `$lf->blocks[0]->ops ?? []` types a
   cell (the null-safe chain joins `null` with the array). Fix in the native tree: the slot is `list<LirOp>` (`LirOp::$srcs`,
   `Inst::$r` `list<int>`), stores go through typed loops (`LirBlock::slice` / `concat`), `Program::entryOps`.
3. **Every lowered body alive as objects until its inline turn** (30 M LirOps ≈ 8 GB). `Program::park`: a lowered body is
   kept as `PartCache::encodeLir` text (869 MB for the whole compiler) and its blocks keep a *skeleton* — every call,
   `adr`, `setexc` / `takeexc`, terminator, the op after each call and before each `chkexc`, each block's full size in
   `LirBlock::$w` — which is exactly what the passes before the inline loop read (EhVerify leaves / check / strip /
   tolerate, the inliner's call graph, references, hot blocks, budget). Skeleton ops are shared per call shape (op,
   symbol, argument count, variadic start; `skelOp`), terminators keep only their targets. `unpark` decodes the body at
   its turn and replays tolerate / strip over the leaves they read, then `NBE_EH_ASSERT`'s checks.

| run (same tree) | lowering peak (stats) | max RSS | peak footprint | wall |
|---|---|---|---|---|
| before (full12, m15c start) | 8.1 GB | 17.3 GB | 29.1 GB | 755 s, encoder error |
| parking only | 9.2 GB | killed (31 GB footprint) | — | — |
| + leak fix + typed ops | 7.2 GB | 10.8 GB | 23.2 GB | 1163 s, link error |
| + shared skeleton ops | 5.3 GB | **10.7 GB** | 22.7 GB | 1191 s, **linked** |

What is left: the optimizer loop still climbs back to ~10 GB (`ps` samples: 3–4 GB right after lowering, 7 GB mid-loop)
while `heap -s` counts ~80 M live 64/80-byte blocks there — another erased-receiver consumer that leaks, or marks held
by the `Text` — and the front end's MIR (1.5 GB) stays until all bodies are lowered.

- **Tests**: `nat_foreach_fresh_cell`, `nat_cli_argv_ffi`; LLVM `cell_receiver_typed_array_prop_read`.
- **Gates** (after the merge of 42e9a4fef): `tests/native/run.sh` 486 / 486; `tests/aot/run.sh -k` prop 267, erased 142, leak 114; before it hook 12, mixed 84,
  cell_ 132 — all pass; `bin/build` twice after the LLVM change.

## 27. Self-compile round 4: the native-built compiler compiles (2026-11-23, `spike/native-m16`)

Probe as §26 (`bin/manticore compile --backend=native --no-analyze src -o <out>`, ~20 min, 7.1 GB max RSS, 22 GB peak
footprint), then `mc_native compile hello.php` with `MANTICORE_PRELUDE` pointing at the tree's `prelude/` (a binary
outside the tree finds no prelude beside it: `prelude: cannot read filter.php`).

Debugging recipe that worked: re-sign a copy with `get-task-allow`, then find the throw by descending the error-return
chain — break at the function's entry, then set conditional breakpoints `-c '$x28 != 0'` at every `cbnz x28` of it
(offsets from `disassemble --force`, set as `$pc + off` after the entry stop: addresses taken from the file do not
resolve), and read the instruction before the site that fires; repeat in the callee. An inlined constructor never hits
an `Exception::__construct` breakpoint; `__nrt_bt_capture` does (every inline `new Throwable`), a runtime raise
(`__nrt_a_typed`'s TypeError) neither.

| failure in `mc_native` | root cause | fix |
|---|---|---|
| `Undefined array key "__mc_scoped_object_vars#"` from `InferTypes::candPrefixIndex` (`$idx[$k][] = $ck`) | the program has an `ArrayAccess` class, so a store through a cell base goes `cellOffsetSet` → `cellObjFork`, which read the nested level `$idx[$k]` strictly (`cellOf`) to test for an object; `isset($c[$a][$b])` the same via `cellOffsetProbe` | `cellObjFork(..., write: true)` probes a nested level (`probeElem`): an object takes the protocol call, a missing / null / array level goes to the array path with the base itself, whose walk vivifies (keys pure: `pureChain`); `cellOffsetProbe` probes a nested base |
| `compile failed (emit): , null` | `$this->sigs->paramDefaults[$fn->name] = $pdefs` — the slot is `array<string, array<int, ?Node>>`, which the front end types `vec[obj<Node>]`; the cell list is converted to an object buffer (`storeElement` → `typedConv`), and `__nrt_a_typed` refused the null element with a TypeError | a null cell converts into an object buffer as the null word 0 (php checks no element class) |
| SIGSEGV in `Progress::redraw` (only on a tty) | `array_splice(self::$stack, $at, 1)`: a typed-element static (`string[]`) by reference into the prelude's erased `array &$input` came back CELL-hinted, then read as raw string pointers | `refArg`: a static root converts back after the call, as a property already did (`PROP_BACK`) |
| `ehMark(): Argument #2 ($live) must be of type MemoryOp_, null given (in __mc_iter_any)` | `NothrowSummary::ownLive` returns `self::asMethodCall($n)->ownLive` (a typed `array<string, MemoryOp_>` property) from an `array<string, mixed>` function: `Ownership::returnRetain` answers RET_NONE (`needsCellify`: the boxed copy is the +1), and `Lower::ret` copied, then released the *borrowed* source — the node's array freed on the first call, read freed on the next | the source is released after the copy only when its count is ours (retained, fresh, a moved owned local) |
| SIGSEGV in `Manticore\weak_undef_flags` (`__nrt_str_retain`) | `CompileArgs::$weakSyms = \array_keys($emit->weakSyms)` stored the cell-hinted `array_keys` result into a `string[]` static unconverted; `$weak[] = …` / `foreach` then read cell words as string pointers | `storeStaticProp` converts a cell-element array into a typed-element static (`typedConv`), as a typed local / property already did |

**hello-world compiles and runs** with the native-built compiler after the five fixes above (`mc_native compile hello.php`
3.3 s wall, 1.1 s user; the binary prints `hello`). Then a sample of `tests/aot/cases` (every 60th case, 40 cases) built
by `mc_native` and run against `tests/aot/expected`:

| failure | root cause | fix |
|---|---|---|
| 10 of 40: `Undefined property: Compile\Mir\Invoke_::$srcArgc` | a tree bug: `EmitLlvmObjects` sets `$iv->srcArgc = -2` on an `Invoke_` (a dynamic property) and `EmitLlvmCalls` reads it on every invoke; the LLVM-built compiler answers null silently, native raises php's warning as the project's exception | `Invoke_::$srcArgc` declared (last, `-1` as on `Call`) |
| shape warnings with cut keys (`array{en?:string,debu?:bool}`) | `SourceType::OPT` is `"\0"`; the stdlib's `str_ends_with` / `str_starts_with` (native has no builtin for them) measured with libc `strlen`, so a NUL needle was empty and matched every key | the stdlib bodies use `\strlen` |
| `Attempt to read property "kind" on null` (`unset(C::$s[$a][$b])`, curl's slist registry) and `NBE CHECK: use of a freed object (retain)` in `InferTypes::findRefElemProps` (mysqli) | one root: `$b = $acc; while ($b instanceof ArrayAccess_ && …) { $b = $b->array; }` — the front end types the loop-head read of `$b` from its entry value (`obj<ArrayAccess_>`; `localTypesWidened` re-infers the head only for int → float), and native folded `instanceof` on a final class to `$b !== null`, walking `->array` off a `PropertyAccess_` / `StaticProp_` | `instanceOf` always tests the class id against every class that is-a T (LLVM's test is a runtime one too); the front-end head typing stays (no observable LLVM failure, so no repro to file) |

A second sample (every 25th case, 119 cases) with the next `mc_native`: 116 pass; `printf_basic` differs only by the
newline the comparison script's `sed` added. The two real failures:

| failure | root cause | fix |
|---|---|---|
| `erased_value_join`: `UnhandledMatchError` on a `match` with a `default` arm | the natively built `LowerFromAst::lowerMatch` lost the default: `$conds = null` (default) / `$conds = [...]` is an array local, which `MirFixups` turns into a null-or-array *cell* local (`nullArrayLocals`) — unless the local is an argument a callee may take by reference, and a `new C(...)` argument always counted as one; the null store then became `[]` | `nullArrayLocals` resolves a `new C(...)`'s own constructor and keeps by-value arguments in the rewrite (ponytail: an inherited constructor is still not looked up) |
| `ds_map_inline`: SIGSEGV in `uksort$mono$p0_vec_obj_Compile_Mir_Type…` | `uksort($order, …)`: Monomorphize bound the call to a specialization for `Type[]` while `FunctionDef::$claimParams` was typed; the property later erased to `vec[cell]` (the program-wide erasure, §26), the call kept its target, and the by-ref argument handed a cell buffer to a body reading object words | `refArg`: a cell-element local into a typed-element by-ref param is converted for the call (`typedConv`) and boxed back after (`__nrt_a_cellify`) |

A third sample (every 25th case, offset 11): 116 / 119, `deprecated_function` a path-normalisation artefact of the
script. Two compile failures (`generics_reified_misfit_arg`: a null among `NewObj::$args` in `ConstFold::foldNewObj`;
`spread_byref_array_param_writeback`: `Undefined array key 0` in `vdArmSpread`) — the second was one more
null-or-array slot:

| failure | root cause | fix |
|---|---|---|
| `[$fsym, $cnt] = $fill` on a cached null (`EmitLlvmObjects::spreadFillHelper`) | the cache is `array<string, array{0: string, …}|null>`; `LowerTypes` keeps `array<K,V>|null` a cell but not a *shape* `|null`, so the element is a raw array whose null is native's `[]` (LLVM keeps them apart: its empty array is a singleton, not 0) | **open**. Counting a shape in `isSourceArrayLike` fixes the case and kept AOT `-k shape / docblock / nullable / null_ / spread / cache` green, but the compiler it builds builds a compiler whose *native* lowering is wrong (`imm12 out of range` in the `ref_nested_*` cases: `LowerRefs::$chainOpen`, an `array{…}|null`, turns cell and the LLVM path mishandles it, two generations after the change). Withdrawn; the LLVM-path bug needs its own round |
| the same function, first call: the cached array freed by the caller's drop | `$result = null; … $result = [...]; $cache[$k] = $result; return $result;` — `MirFixups` makes `$result` a cell local after OwnershipFlow planned `box.retain=veccell` sinks for an array; the native sink retained only a typed payload (`raw >= 0`) | `boxSinkRetain`: a planned sink retain on a cell value retains the cell (store, return, conditional arm) |
| `mc_native build manifest.json`: `Undefined array key "exclude"` | a tree bug: `BuildCommand` read `$app["exclude"]` / `$app["extensions"]` unguarded (php warns and iterates null; the LLVM-built compiler is silent) | `?? []` |

Sweep over all of `src`: `mc_native analyze src` prints byte-identical diagnostics to `bin/manticore analyze src`.

| failure | root cause | fix |
|---|---|---|
| a foreach over `$frontier` crashing in `SplitModule::closePart` (`__nrt_str_retain`) | `$frontier = $mine; for (…) { $next = []; foreach ($frontier as $s) { … $next[] = $r; } $frontier = $next; }` — the front end types the loop-head reads of `$frontier` from the pre-loop store (`string[]`) while the body stores a cell list (`InferNodes` re-infers the head only for int → float widening); native's typed foreach read cell words as string pointers (LLVM decodes by the buffer hint) | `MirFixups::mixedElemLocals`: a foreach whose subject local is stored both a typed and a cell-element array walks cells, each decoded by the buffer's hint (ponytail: only a foreach subject) |

**Stretch: `mc_native` building the compiler.** `mc_native build --apps-only` over a copy of `manticore.json` (output
redirected to scratch) runs the analyzer, the whole front end and `EmitLlvm` over all of `src/` (164 s, 433 MB of IR),
the split assembler and clang, and links: **the native-built compiler builds the compiler** (253 s wall, 3.6 GB RSS; the
first run crashed in the split assembler on the `$frontier` loop above). The compiler it built prints `--version`,
compiles hello-world, and its `dump-llvm-mir` is byte-identical to `bin/manticore`'s on 22 `tests/aot/cases` (every
150th case, plus `printf_basic`, `erased_value_join`).

Open after the round: `generics_reified_misfit_arg` (a null among `NewObj::$args` in `ConstFold::foldNewObj`, not
reduced), the `array{…}|null` element row above, and the analyzer / emit paths not reached by the samples.

- **Tests** (tests/native): `cell_nested_arrayaccess_vivify`, `arr_typed_obj_null_elem`, `ref_static_typed_splice`,
  `ret_typed_prop_cell_array`, `static_typed_from_cell_array`, `str_edge_nul_needle`, `obj_instanceof_loop_carried`,
  `null_array_local_ctor_arg`, `ref_cell_local_typed_param`, `cell_null_array_local_sink`, `arr_local_mixed_elem_loop`.
- **Gates**: `bin/build` per commit (twice after a front-end change: the next generation is the one that shows it);
  `tests/native/run.sh -P 4` 497 / 497; `tests/aot/run.sh -k` invoke 24, func_get_args 5, closure 122, callable 47,
  str_ 29, shape 55, docblock 13, nullable 21, null_ 46, spread 89, cache 5 — all pass.

## 28. Backend memory round (2026-11-23, `spike/native-mem2`)

Probe as §26, cold part cache, macOS arm64: `MANTICORE_PHASE_TRACE=1 NBE_TIME=1 /usr/bin/time -l bin/manticore compile
--backend=native --no-analyze src -o <out>`, with a 5 s sampler of RSS and of `top`'s MEM (the physical footprint). Another
agent's self-compile ran beside most probes, so RSS is noisy (the compressor takes idle pages) and the **footprint is the
number to read**: it counts compressed pages, and it is what the 23 GB of §26 really was.

**What the 23 GB was.** Not the inline loop's working set: the loop *leaked*. A `leaks` run on a debuggable no-pool build
(`MANTICORE_POOL=0 MANTICORE_FRAME_POINTERS=1 bin/build`, then `codesign --entitlements <get-task-allow>`; pooled objects are
invisible to `leaks` / `heap` otherwise) over a 40-function, 2.2 M-op program (`MallocStackLogging=lite`, the process
stopped 20 s into the loop) named the allocator: `__mc_prop_read_srcs__fresh__chk_mapp` → `__mc_cellify_*`, from `Dce`,
`Retarget`, `Sink`, `Gcse`, `Ranges` — every `foreach ($op->srcs as $s)`.

| cause | root | fix |
|---|---|---|
| a fresh cellified copy per `foreach ($op->srcs …)` never released (LLVM, shared) | §26's fix made an erased receiver's typed-array read a +1 (`Ownership::hookFreshRead`); `implode` consumed it, a `foreach` subject did not (only call / conditional subjects get an owner, `LowerStmts::hoistForeachSubject`, and that runs before typing) | `SpillFreshBases` spills a `foreach` subject that is a fresh property read (a get hook's value too): the spill local owns it, released after the loop. Test `cell_receiver_typed_array_prop_foreach` |
| `$op` was a cell at all: `LirBlock::$ops` erased to `vec[cell]` again | `MANTICORE_PROP_TRACE`-style tracing (a temporary `setPropType` / `findCellElemStores` print) showed the first stores from `LirBlock::concat` / `slice` users; their parameters took a **cell floor** from the reflection trampolines `__mc_rtramp_Compile_1Native_1LirBlock__concat` (every method gets one, and its `mixed[]` arguments count as call sites, `InferScans::scanCallSiteArrayElems`), so the helpers answered `vec[cell]` | no ops list travels through a method's array parameter: `LirBlock::slice` is an instance method over `$this->ops`; `Sink` / `Retarget` work on the block in place; `Inline::inlineAt` appends to the block; `Program::queueEntry` takes the saved entry ops in a `LirBlock`; prepends are typed loops; `Licm` / `LowerGenerators` read the popped op as an element, not `array_pop`'s cell; `Inline` builds a direct call's args by a loop, not `array_slice` |
| strings of every reachable call site leaked in `Lower::walk` (lowering, ~1.3 M blocks on the 40-function probe) | the erased (unspecialized: more than `Monomorphize::SPEC_CAP` argument shapes program-wide) `array_merge` takes its argument literal's elements buffer-only (`EmitLlvmArrays`, documented there as the safe direction) | the walk appends the callee lists instead of merging them |

**Memory by design**, measured with `NBE_MEM`-style peak prints around each phase of a function (temporary) and the probe:

1. *Skeleton blocks* (8.1 M of them): a terminator per block was its own `LirOp`, a list per block its own array. Terminators
   are shared per (op, cond, targets) like call ops, and blocks of the same shape share one list (`Program::park`); a store
   into one (EhVerify::strip) separates it. Lowering peak 5.3 → 3.7 GB.
2. *MIR*: each function's body and OwnershipFlow's statement lists are dropped as soon as it is lowered
   (`Lower::releaseMir`); a later body asks only whether an untyped callee returns a value (memoized), and an enum
   default initialiser keeps its body.
3. *Selection output*: a function no caller inlines is encoded to bytes as soon as it is selected (`Text::piece`, a
   `CodePiece` placed in layout order by `Text::put`), not kept as `Inst` text and decoded again. `Text` keeps relocations
   as three parallel lists (10 M `Reloc` objects before) and marks as offsets plus interned `Inst`s (2.3 M pairs before).
   The selectors drop the last function's `Inst`s and allocation; `Ranges` drops each vreg's events once its ranges are
   built.
4. *Object writers*: Mach-O streams the object to the file piece by piece (it was built as one string, with a padded
   copy of the text on the way); ELF writes header, body and section table separately; neither builds a list of every
   relocation target.
5. *Parked text*: an op's symbol is an index into the function's symbol table (`PartCache::encodeLir`, FORMAT `npc5`):
   871 → 788 MB.

Footprint (primary) / RSS per phase, sampled (lowering end, inline-loop peak, end of selection + emit); the totals are
`/usr/bin/time -l`'s peak footprint and max RSS:

| run | lowering end | loop peak | selection + emit | **peak footprint** | max RSS | wall |
|---|---|---|---|---|---|---|
| base (183d79080) | 5.6 / 5.4 GB | climbing, leak | — | **24.1 GB** | 9.3 GB | 1447 s |
| + shared skeleton blocks, MIR release | 4.6 / 3.4 GB | 15 GB+ (leak) | — | **23.0 GB** | 6.7 GB | 1124 s |
| + foreach spill, typed `LirBlock::$ops`, pieces | 4.3 / 3.7 GB | 6.4 / 4.0 GB | 6.9 GB RSS | **7.7 GB** | 7.3 GB | 909 s |
| + compact relocs / marks, streamed writers, parked symbols | 4.1 / 4.2 GB | 5.2 / 5.0 GB | 5.5 GB RSS | **6.0 GB** | 5.8 GB | 965 s |
| + int-keyed skeleton, lowering released before link, `walk` without `array_merge` (b341cc04e) | 4.1 / 3.2 GB | 5.3 / 3.0 GB | 3.8 / 4.2 GB | **5.1–5.6 GB** | 4.4–6.3 GB | 902–926 s |

The last row is two runs (another self-compile beside each). Footprint above RSS is compressed dirty memory: what the
process wrote and does not touch again, here the parked text (788 MB at lowering end, consumed as bodies unpark), the
skeleton blocks, the front end's leftovers; before the round the same gap was the leak.

**Where the rest is** (a `heap -s` snapshot of the no-pool build at lowering end, `MallocStackLogging=lite`, 4.4 GB in
malloc): parked text 0.86 GB (`__mir_str_alloc`), growable arrays 0.79 GB (`__mir_realloc_tagged`: block op lists,
per-function maps, front-end arrays), 8.1 M `LirBlock`s 0.62 GB, the skeleton sharing maps' string keys 0.5 GB (int
keys since b341cc04e), 2 M unique skeleton terminators 0.3 GB (a `cbr` / `chkexc`'s target pair is nearly unique), the
front end's AST still alive (`Parser\Ast` nodes, ~0.17 GB) and MIR nodes OwnershipFlow / LowerFromAst made that something
still holds (~0.1 GB). The loop peak adds one giant function's working set: `BuildCommand::execute` and `lower_module`
lower to ~1.1 M ops each (~1 KB / op through decode, passes, ranges and selection).

- **Tests**: LLVM `cell_receiver_typed_array_prop_foreach`; repro `tests/aot/repro/leak/erased_array_merge_literal_elements`
  (XFAIL, issue not filed yet).
- **Gates** (b341cc04e): `tests/native/run.sh -P 4` 486 / 486; `tests/aot/run.sh -k` foreach 95, hook 12, cell_receiver 4,
  leak 114, erased 142 — all pass; native output byte-identical to the base compiler on two synthetic programs (one byte
  of the Mach-O differs between any two runs), ELF object identical; `bin/build` many times over the LLVM change.
- **What remains toward ≤ 4 GB**: the front end's ~1.3 GB stays for the whole compile (AST and MIR leftovers, InferTypes
  state — not the backend's to free); the skeleton (blocks, lists, terminators ≈ 1.4 GB) could become a per-function
  summary of what EhVerify / Inline read; a giant function costs ~1 KB / op transient (`LirOp` + `srcs` ≈ 230 B, the
  rest in pass / range / Isel structures); parked text could be compressed.

## 29. Compact data round (2026-11-23, `spike/native-mem3`)

Probe as §28 (`MANTICORE_PHASE_TRACE=1 NBE_TIME=1 /usr/bin/time -l bin/manticore compile --backend=native --no-analyze
src -o <out>`, macOS arm64, empty part cache), no other self-compile beside it, plus `top`'s MEM every 2 s. Design and
representations: [compact-ir.md](compact-ir.md).

**Bytes per item** (a compiled program creating 1 M of them, RSS delta): `LirOp` + 2-element `srcs` 220 B, `Inst` +
3-element `r` 186 B, the same four fields as typed lists 20–32 B. On syn1 (one function of 772 k ops, 484 k vregs), RSS
high-water added by each phase of that function: unpark +238 MB (≈ 308 B / op, unchanged: the LIR op layer), passes
+20 MB, `RangeScan` +184 → +69 MB, `Isel` +191 → +6 MB; syn1's peak footprint 1342 → 832 MB.

| change | what it cut |
|---|---|
| `InstList`: selection output as parallel lists; the encoders build one `Inst` at a time; relax copies only when a branch is far; relocations / marks leave the encoder as lists | ~186 → ~32 B an instruction |
| `Ranges`: events (CSR) and segments in flat lists indexed by vreg | 4–5 arrays per vreg |
| `Skel`: a parked body's skeleton as one `list<int>`, transient blocks for the link-start passes, released after the `Inline` constructor | 8 M `LirBlock`s + op lists + terminators |
| parked text deflated (zlib level 1, FFI libz) | 787 → 214 MB |
| relocation targets and liveness names interned; a relocation's offset and type in one int | a decoded copy of every named symbol per function, kept by its 10 M relocations |
| `PartCache`: op names / conditions shared on decode; LIR and machine code decoded block by block / line by line; machine code encoded into one growing string | per-op name strings; a giant body's text again as pooled small strings |

| run | **peak footprint** | max RSS | wall |
|---|---|---|---|
| base (§28, b341cc04e) | **5.1–5.6 GB** | 4.4–6.3 GB | 902–926 s |
| + `InstList`, flat ranges, `Skel` (64cb05998) | **5.0 GB** | 5.1 GB | 953 s |
| + deflated text, interned symbols, streamed codec, packed relocations (eba1e9d5d), two runs | **3.2–3.9 GB** | 3.1–4.6 GB | 851–930 s |

Lowering end (RSS) 3.2 → 2.8 GB. The footprint's shape now: the front end (~1.4 GB at the stdlib round) and the
lowering's residue, the loop's retained machine code / relocations / inlinable LIR (to ~0.7 GB at the loop's end), and
one giant function's working set on top — the samples peak at ~3.0 GB while `lower_module` / `BuildCommand::execute`
(1.1 M ops each) go through unpark → passes → ranges → selection (3.0–3.7 GB in the two runs), and drop back after each
(the big lists are `malloc` blocks, returned); the end of the link (text, object writer) sits at ~2.3 GB. The two runs of
the same compiler differ by 0.7 GB in footprint and 1.4 GB in RSS (macOS keeps freed `malloc` pages resident as
reusable, counted in RSS, not in the footprint; another agent's processes ran on the machine). `regalloc` (`RangeScan` over those bodies, coarse mode) is ~250 s of the wall.
Two more runs with a temporary in-loop sampler (what the loop holds, every 2000 functions) read 3.5 / 4.1 GB; they are
left out of the table, the sampler walked every live function and handed arrays through a method parameter (§28).

- **Gates**: `tests/native/run.sh -P 4` 486 / 486; `--arch x86_64` 449 / 450 (`nat_cell_dispatch_std_default` cannot link
  x86_64 libssl under Rosetta: it lacks the `@nbe-openssl` marker; its objects are byte-identical to the base);
  `--asm -k arr_` 12 / 12; ELF objects of every native case (arm64 + x86_64, 1488) and of two synthetic programs
  byte-identical to the base compiler after every commit; `tools/native_cache_test.php` codec PASS. The Linux VM run
  was not repeated (objects identical). `tools/native_probe_encoder_test.php` / `native_x64_encoder_test.php` stop at
  `Manticore\write_file` under Zend before and after the round.
- **What remains toward ≤ 3 GB**: the LIR op layer (compact-ir.md §6) — a giant body's `LirOp`s at unpark (~300 MB for
  1.1 M ops) and the optimized LIR kept for inlining through the loop; it waits for the lowering rework (m16) to merge.

## 30. Speed round: the parallel inline loop (2026-11-24, `spike/native-speed`)

Probe: `MANTICORE_PHASE_TRACE=1 NBE_TIME=1 [NBE_PROFILE=<tsv>] /usr/bin/time -l bin/manticore compile --backend=native
--no-analyze --no-cache [-j 9] src -o <out>`, macOS arm64 (10 cores, other sessions on the machine, load 6–13).
Design and mechanics: [parallel.md](parallel.md).

**Where the time went** (`-j 1`, per-caller budget, before the giant-function work): front end ~75 s, lowering 65 s
(of it parking 21 s), link start 30 s (EhVerify leaves / tolerate + strip / check, the inliner's call graph), inline loop
~477 s (inline + opt 117 s, range scan + selection 258 s, encoding and bookkeeping the rest), emit + link 10 s. `regalloc`
was 244 s, a third of it in three bodies: `Sig::classMetaFromJson`, `BuildCommand::execute`, `PreludeIndex::fromArray`.

| change | what it does |
|---|---|
| parallel inline loop (`Program::linkParallel`) | `-j N` forks N workers after the link start (≥ 200000 lowered ops, `NBE_PAR_MIN`); a function goes to a worker once its `Inline::deps` are final, highest caller chain first; copyable bodies travel as LIR text, selected code as `CodePiece::wire` |
| per-caller inline budget (`Inline::$growPct` 40, `$growAdd` 100) | replaces the program-wide budget, the one order-dependent input; output byte-identical for any `-j`; cache format `npc6` |
| hull-only liveness (`Ranges::hulls`) | bodies past `COARSE_VREGS` get start / end from the exact live-out blocks, long-lived vregs walked 62 at a time as bits; `classMetaFromJson` 50 s → 3 s, every start / end identical |
| rematerialized constants (`RangeScan::rematConsts`) | the same bodies re-emit each single-def integer constant beside its use |
| EhVerify check per function (`step`) | out of the serial link start, into the workers |
| one skeleton view for the inliner's graph, `hotBlocksOf` | link start |

The long-lived values of `classMetaFromJson` are not hoisted constants (no pass moves them): 3.6 k multi-def locals set
to the null cell or 0 in 36 k places and 4 k `mov` locals, each live across the body's one big `foreach`. They are
what the code is; the fix is in the liveness, not in a producer.

**Measured** (self-compile; the produced compiler prints `--version` in every row):

| run | wall | user | lowering | link start | inline loop | regalloc (CPU) | peak footprint (parent) |
|---|---|---|---|---|---|---|---|
| base (§29) | 851–930 s | | | | | ~250 s | 3.2–3.9 GB |
| `-j 1`, per-caller budget | 670 s | 662 s | 65 s | 30 s | ~477 s | 244 s | 3.6 GB |
| `-j 9`, parallel loop | 265 s | 736 s | 59 s | 29 s | 83 s | 326 s | 4.1 GB |
| `-j 9`, + hulls, remat, check per function | **214 s** | 528 s | 60 s | 18 s | **43 s** | 116 s | 4.2 GB |
| `-j 1`, same | 722 s (machine contended) | 521 s | 61 s | | | 103 s | 3.4 GB |

Backend (wall − front end ~71 s): ~800 s (base) / 598 s (`-j 1`) → **143 s** at `-j 9`: 5.6× against the base, 4.2×
against `-j 1` of the same tree (whose CPU time fell 662 → 521 s with the giant-function work). The RSS of all processes summed peaked at ~9.8 GB (shared copy-on-write pages
counted once per process). The loop is no longer bound by one function (critical path ~10 s: `BuildCommand::execute`).

**Checks**: `tests/native/run.sh -P 4` 497 / 497; `NBE_PAR_MIN=0 … -j 4` (parallel loop on every case) 497 / 497;
`--linux` (lima VM) 497 / 497; `--arch x86_64` 460 / 461 (`nat_cell_dispatch_std_default`: no x86_64 libssl under
Rosetta, as in §29); ELF objects `-j 1` vs `-j 4` forced, every case, byte-identical (arm64 on the final tree, x86_64 on the parallel
loop commit); benches (`tests/native/bench`, best of 5) equal to the base compiler (acc 0.13, concat 0.12, dispatch
0.09 / 0.08, fib 0.17, list 0.12, mandel 0.43, vec 0.07 s), binaries within 50 bytes.

**Remains** (the serial ~150 s): the front end (~71 s); lowering ~57 s, of it parking (`encodeLir` + deflate) ~19 s
and `LowerExceptions::pad`'s key building ~5 %; the link start ~18 s (tolerate + strip 7 s, inliner graph 6 s, leaves
3 s); emit + link 9 s. Parallel lowering needs Lower's program-wide state (literal numbering, data, late functions) made
order-independent; `NBE_RA_BENCH` / `NBE_DUMP_LIR` (debugging.md) are the tools for the next giant body.

## 31. Corpus round m17: wrong answers and refusals (2026-11-24, `spike/native-m17`)

Base: epic `004b494d6` (tally 2971 cases: pass 2759, wrong 34, refused 176, skip 2). The one wrong more than the round
before (2760 / 33 → 2759 / 34) was **not** a flake: `ds_push_pop` ran 126 s (66 s CPU) and met the tally's 60 s
watchdog. The native backend links the PHP twin of the `__mc_nbuf_*` builtins, whose resize sliced the whole block
for a one-element shrink: `pop()` was O(n), 100 000 pops quadratic. Each cluster below is fixed where every caller
routes through.

| cluster | cases | root cause | fix |
|---|---|---|---|
| nbuf pop | `ds_push_pop` | `__mc_nbuf_op(3)` `array_slice`d the kept prefix on every pop | shared stdlib twin: a one-element shrink is `array_pop` |
| `[]` local, two element classes | `dom_basic` | `$hits = []` read `vec[unknown]` in a loop and `vec[int]` after it; natively unknown is a cell, so a by-ref call cellified the buffer and the later read took cell words for ints | MirFixups `unknownElemLocals`: the local's unknown-element nodes take the one class the others agree on |
| callable shims | `instanceof_closure_runtime` (#806) | `cb('strlen')` passes a shim closure; native answered `instanceof Closure` true | `Module::$callableShims` (as EmitLlvm): a shim is no Closure |
| null-or-array local element read | `omitted_ref_default_no_leak` (SIGSEGV) | `new Box(4, $c)` made `$c` a cell local (MirFixups null-array rule) while `$c[0]` stayed typed `string`; the cell element was used as a string pointer | `arrayGet` of a cell base unboxes to the node's class |
| method_exists / get_class_methods | `method_exists_enum_closure_builtin_methods` | closures had no `__invoke`; backed enums lost `from` / `tryFrom` (no BackedEnum row) | closure receivers answer by `Closure`; `RMETA_FLAG_BACKED` on native records; shared: enums list `UnitEnum` / `BackedEnum` in their interface factories (`class_implements` / `is_a` on both backends) |
| surplus arguments | `call_surplus_args` | plain / static calls refused past the arity | `surplusSplit` / `dropSurplus` (as method calls) |
| variadics without a known callee | `invoke_variadic_object`, `erased_receiver_variadic_method`, `erased_call_variadic_first_holder` | `$f(1, 2)` of an object, erased-receiver sites: the written arguments reached a packed signature | `packRaw` builds the pack (a front-end pack, an ArrayLit at the pack position, is kept) |
| interface / undeclared property reads | `coalesce_undeclared_prop_on_iface`, `sibling_prop_join_via_base`, `instanceof_narrow_keeps_class`, `spl_observer_subject`, `undefined_prop_on_class_typed_reads_first_field` | `slotOf` of an interface / of a class without the slot | `polyProp` routes interfaces and nothing-answers reads to the class switch (null under `??` / isset; a nullsafe chain spilled under `??` and a spilled `isset($this->x[$k])` read quietly: `MirFixups::$quietReads`) |
| by-ref properties of erased receivers | `byref_*_erased_receiver` (5), `erased_receiver_prop_*` | `propSlotAddr` took typed receivers only | a class switch hands each class's slot address; a typed-element array slot is converted back after the call (PROP_BACK) when every class holds that slot type |
| by-ref dynamic properties | `closure_byref_stdclass_prop`, `closure_byref_arg_stdclass_prop_invalid_ir` | bag properties had no address | the bag element promoted to a REF box (`__nrt_a_ref_box_s` on the bag slot) |
| include / require values | `require_*` (4), part of `extract_scope` | `__mc_require_value` has no native body (EmitLlvm builds the chain as IR) | Main synthesizes `__mc_incl_resolve` per program from the include-slot table; MirFixups points the calls at it; Routes demands `__mc_require_runtime` / `realpath` on the keywords |
| isset of locals | `isset_zero`, `unset_binding`, `compact_runtime_names`, `superglobals` | int / float / array / static / global / cell static targets refused | EmitLlvm's rule (set unless the function unsets it or it is a null static); statics / globals carry an "unbound" flag set by `unset`, cleared by a store |
| element references with `[]` | `ref_elem_append_nested`, `ref_elem_relocation`, `foreach_ref_var_captured_by_closure_ref` | `&$a['k'][]` key was the append | `refKey`: the array's next integer key |
| cell references read narrowed | `pcntl_waitpid_no_child`, `ws_codec`, `intl_locale` | a `while (($r = f($st)) > 0)` body lowered before its condition read `$r` unallocated; cell refs read as int | the local is allocated at the read; a cell reference converts like a cell local |
| scalar-bound globals | `globals_cell_repr`, `w4_globals_view_array` (part) | `$GLOBALS['n'] = $GLOBALS['n'] + 1` stored a cell into an int binding | converted as into a typed static |
| dynamic property isset / unset / `??` | `dyn_prop_visibility`, `property_exists_stdclass_dynamic_prop`, `dyn_prop_ops`, `dyn_prop_dim_write_unset` | any object receiver refused (nullable); inaccessible names raised under `??`; `unset($o->$n)` refused; a REF rebinding of a bag entry wrote through the old box | a null test then the class switch; quiet arms; `dynPropUnset`; `BAG_SET` replaces when the value is a REF |
| postfix step of a cell reference | `byref_untyped_via_closure` | value context refused | the old cell held to the statement end |
| `break N` past IteratorAggregate loops | `foreach_aggregate_early_exit_released`, `foreach_erased_shared_body` | the iterator would be stranded | the crossed loops' iterators (and fresh subjects) released (`loopHeld`) |
| enum arrays into cells / erased slots | `enum_case_in_array`, `var_export_enum`, `enum_array_erased_slots` | nested enum arrays refused; `array_values($enums)` / an erased static got raw ordinals | `ENUM_CELLS2` (one level down); `enumCellsOf` at erased parameters and statics |
| cell / unknown joins | `static_local_null_init` (part), `closure_static_cell`, `arrowfn_assigns_own_local` (part) | `static $c; … $c = 10;` joined cell|int to `unknown`; an unknown-returning function whose returns are cells | `MirFixups::cellJoinedLocals` (after the callable erasure), `unknownReturns`, `nullStatics` |
| misc | `dyn_spread_fallback_tableless`, `callable_array_dispatch`, `precedence_not_instanceof_pow`, `access_new`, `branch_join_rekind_local` (part), `spl_dll_family`, `serialize_object_generic` | a method answering another class than the site; `(!$x) instanceof C`; `new I` / `new E`; enum property writes; cell string offsets; `__debugInfo` mangled keys; unserialize through set hooks | converted / evaluated / php's Errors; `strSet` cell offsets; property-view keys; hooks skipped in `__mc_unser_set*` frames (EmitLlvm's rule) |
| `?string` params of clones | `intl_locale` | Monomorphize clones dropped `Param::$nullHinted`: null raised TypeError | shared: the clone keeps the flag (read only natively) |

- **Tests**: `nat_m17_wrong`, `nat_m17_refused`, `nat_m17_refused2`, `nat_m17_refused3` (tests/native).
- **Filed**: #816 — an undefined variable passed to a typed by-ref `int` parameter raises no TypeError (both backends;
  repro `tests/aot/repro/wrong/byref_typed_int_undefined_var_no_typeerror.php`).
- **Tally** (all `tests/aot`, 2971 cases, macOS arm64, `--run`): base pass 2759, wrong 34, refused 176; after the
  first commit pass 2796, wrong 36, refused 137; final (deacd88d2 + the literal-only array isset) **pass 2814, wrong
  28, refused 127**, skip 2, front-end 0. 55 cases pass that did not; none that passed fails.
- **Refusal classes** (before → after, message with names folded): `load_local` 24 → 22, `local $x` 11 → 5,
  reference to a property of an erased receiver 7 → 0, `property C::$x` 6 → 0, `__mc_require_value` 5 → 0, surplus /
  variadic `call … with N args` 3 → 0, `read of $x` 3 → 0, enum array into a cell 3 → 0, nested write with a computed
  key 4 → 1, `property type stdClass::$p` 2 → 0, postfix `++` of a reference 2 → 0, `isset` of a dynamic property 2 → 0,
  `global … stored as cell` 2 → 0, `dyn_prop` 2 → 0, `break 2` past a held subject 2 → 0, `method C::count into` 2 → 0;
  unchanged: live / pinned-base by-ref references (step 7) 7, by-ref argument of another value class 6,
  `property_access` 5, `array_access` 4, `cell vN defined by mov` 3, goto in a finally 2, `Ffi\Ptr` receivers 2.
- **Remaining wrong** (28): expected files vs the project rule (#809 on `fix/issue-809`, not merged: `assoc_missing`,
  `string_as_array`, `nullable_string_builtins`, `var_dump_closure_nested`); backtrace frames (4); shapes (5, #783 /
  #784); cycle collector (3, #669) and `splfixed_cell_ownership`; lazy ghosts (2); WeakMap death (#807); TLS loopback
  (3); by-ref through spreads / FCC (#781, 2); `doc_var_array_over_mixed_value`, `leak_fresh_obj_arg_on_throw`
  (temporaries); `enum_array_erased_slots` (an enum literal returned through an erased `array` return).
- **LLVM impact**: shared changes are the nbuf twin (`src/Runtime/Stdlib/Buf.php`), enum interface factories
  (`LowerFromAst::orderedInterfaceNames` / `synthIfaceFactories`: `class_implements` / `is_a` of enum names now answer
  php's list on LLVM too), `Param::$nullHinted` kept by Monomorphize clones (read by the native backend only),
  `MemoryAbi::RMETA_FLAG_BACKED` (set by native records only) and Main's native-only `__mc_incl_resolve`. LLVM subsets
  `enum` 45/45, `class_implements` 2/2, `reflection` 71/71, `intl` 19/19, `unserial` 4/4, `ds_` 92/92.
- **Gates**: `bin/build` (self-host, stdlib by the new compiler) and `tests/native/run.sh -P 4` per commit (final
  501 / 501); `--arch x86_64` 463 / 465 (`nat_cell_dispatch_std_default`, `nat_m17_refused`: no x86_64 libssl under
  Rosetta — the include resolver's run-time reader pulls the stream layer); fixpoint: three `bin/build` generations,
  gen2 and gen3 byte-identical (72 342 160 bytes).

## 32. Compact-IR round: the codec and the passes' per-op state (2026-11-24, `spike/native-lirop`)

Probe as §30 over a frozen copy of the base tree (`git archive 6dd4c82bc src` + its generated files), so every row
compiles the same input: `MANTICORE_PHASE_TRACE=1 NBE_TIME=1 /usr/bin/time -l <compiler> compile --backend=native
--no-analyze --no-cache -j 9 <frozen src> -o <out>`, macOS arm64, 10 cores, other sessions on the machine (load 8–20).
Design, measurements of a `LirOp` against an arena, and why the arena did not ship: [compact-ir.md](compact-ir.md) §6.

**Measured first.** The plan (compact-ir.md §6: an int-list arena per function) assumed the per-op object and its
refcounting were the largest cost. Per op the base spent ~7.5 µs through inline + opt and ~7 µs through range scan +
selection, flat across function sizes (100 to 1 M ops) — far beyond what allocating an object costs (~120 ns). The
samples named hash maps keyed by vreg and block id, malloc / free / memmove, the text codec's number parsing and
deflate. A compiled micro-benchmark: counting uses into a vreg-keyed map 148 ns an op, into a vreg-indexed list 41,
into an arena's lists 28; building objects 122 ns an op, an arena 137. So the round replaced the maps and the codec.

| change | effect |
|---|---|
| binary LIR codec (LEB128 per field, line / scope only on change; npc8) for parking, the `-j` pipe and the cache; no deflate | parking 19.1 → 12.8 s; parked 222 MB deflated → 257 MB; decode without `explode` / `strtod` |
| per-vreg / per-block state in lists (`LirFunc::vregZeros`, lists over `nextBlock`) in Dce, Sink, Retarget, LocalOpt, Gcse, CfgClean, EhVerify::strip, RangeScan, Ranges, the selectors | opt 96 → 60 CPU s |
| range scan: lazy register probes in preference order, counting sort by start, no copy-on-write of a register's list (a local still held it) | scan 3007 → 447 ns/op (bench) |
| Ranges: one-def single-block vregs in one step, block sets stamped, ordered without the prelude sort | ranges 1327 → 995 ns/op |
| Gcse: pairs per vreg as linked lists, flat gen / kill / in / out words updated in place | 675 → 555 ns/op |
| LocalOpt: switch on small ints (a string `switch` compares loosely per case), per-block state stamped, CSE hits packed in an int | 1208 → 622 ns/op |
| link start: `Skel::strip` on the int list, `Skel::ops` for the call graph (no transient skeleton blocks) | tolerate + strip 7.6 → 1.2 s, inline graph 7.7 → 4.2 s |

**Per pass** (`NBE_OPT_BENCH`, one thread, 10 296 functions / 6.72 M ops dumped from the self-compile, ns an op;
digest of every optimized body and its instructions identical in every row; before = the codec commit, whose passes are the base's):

| pass | before | after |
|---|---|---|
| CfgClean (×2) | 376 | 227 |
| LocalOpt | 1208 | 622 |
| Dce (×2) | 412 | 207 |
| Gcse | 675 | 555 |
| Sink | 181 | 134 |
| Retarget | 308 | 259 |
| Licm | 116 | 108 |
| Ranges | 1327 | 995 |
| range scan | 3007 | 447 |
| arm64 selection | 655 | 593 |
| **sum** | **8265** | **4147** |

**Self-compile, `-j 9`** (base 6dd4c82bc vs this round's final tree, the same frozen input; both produce the same
sections — 15 bytes differ outside the code signature, all in LC_UUID):

| | base | this round |
|---|---|---|
| wall / user CPU | 210.7 s / 519.8 s | **182.0 s / 382.1 s** |
| front end | 71.1 s | 71.9 s |
| lowering (wall; CPU of it parking) | 59.0 s (19.1 s) | 53.3 s (12.8 s) |
| link start (MIR release, leaves, tolerate + strip, inline graph) | 26.8 s (5.7 / 3.2 / 7.6 / 7.7) | 16.2 s (5.9 / 2.6 / 1.2 / 4.2) |
| inline loop wall | 41.9 s | 27.9 s |
| workers' CPU: inline (of it unpark) / opt / regalloc (of it ranges) / isel | 41.9 / 96.2 / 113.7 / 16.0 s | 22.5 (10.5) / 59.9 / 45.3 (32.4) / 14.6 s |
| per lowered op (22.28 M): lowering w/o parking / parking / inline + unpark | 1589 / 857 / 1880 ns | 1625 / 574 / 1011 ns |
| per final op (24.1 M): opt / regalloc | 3990 / 4718 ns | 2485 / 1880 ns |
| emit + link | 9.0 s | 9.5 s |
| peak footprint / max RSS | 3.40 GB / 3.92 GB | 3.94 GB / 3.03 GB |

An earlier base run on the live tree (load 15) read 240.6 s / 562 s, footprint 4.02 GB; this round's runs read
3.94–4.07 GB — the footprint moves by ±0.6 GB between runs of one compiler here (§29), the parked bodies grew 35 MB.

- **Found on the way**: a one-element list literal holding an int local, popped with `array_pop`, read its element back
  as null in the compiled compiler (the write through it appended to a list): repro
  `tests/aot/repro/wrong/array_pop_literal_int_local_null` (XFAIL, not filed); the walks use an append-only queue.
- **Gates** (final tree): `tests/native/run.sh -P 4` 501 / 501 after every commit (suite wall 242 → 244 s, CPU 884 →
  797 s: small programs are front end and link); ELF objects of every native case, arm64 + x86_64 (1002), byte-identical
  to the base after every commit, and with `-j 4` + `NBE_PAR_MIN=0` (parallel loop forced) against the base's `-j 1`;
  the self-compile's sections identical to the base's; `NBE_OPT_BENCH` digest unchanged; `--arch x86_64` 463 / 465
  (`nat_cell_dispatch_std_default`, `nat_m17_refused`: no x86_64 libssl under Rosetta, as §31);
  `tools/native_cache_test.php --e2e` PASS (format `npc8`); `tools/native_refusals.sh --run` 2971 cases, 2814 pass /
  28 wrong (the base's tally); fixpoint: three `bin/build` generations byte-identical (72 438 944 bytes).

## 33. Lowering-speed round: the profile's cheap fixes, the parallel-lowering audit (2026-11-24, `spike/native-lower-par`)

Probe as §32: the frozen base tree (`238309c54`'s `src`) compiled by the base compiler and by this round's, `MANTICORE_PHASE_TRACE=1
NBE_TIME=1 /usr/bin/time -l <compiler> compile --backend=native --no-analyze --no-cache -j 9 src`, macOS arm64, another
agent on the machine (load 14–38), two runs each in alternating order. Fixes picked from `sample` self time of the main
process and of workers (base: 139 k main samples).

| fix | evidence |
|---|---|
| `CellVerify` opt-in (`NBE_CELL_VERIFY=1`; `tests/native/run.sh`, `tools/native_refusals.sh` set it) | 1579 main samples → 0 |
| `ClassTable::concrete` / `idsOf` memoized (closed class table) | concrete + isA + ancestorSet 2425 → 71 |
| `fnDisplay`: owning class from the name's rightmost `__`, not a scan of every class | 650 → 0 |
| encoders: `switch` on an int op code (a string `switch` compares loosely, `strtod` in the worker profile); words with four `chr()` instead of `pack('V')` (181 → 26 ns a word, compiled microbench) | worker-side; within the noise of the loop's CPU |
| `Ranges::hulls`: a dense touched set scanned in block order instead of the prelude sort over cells | worker-side, giant bodies only |
| object writers: relocation entries via `Text::le32` / `le64`, not `pack()` (~10 M entries) | emit 9.7 / 8.9 → 4.1 / 4.2 s |
| `runtimeRoots` over `Skel::ops` (three passes over every function built a block and a terminator object per skeleton block) | lowered → link start 8.9 / 9.1 → 2.1 / 2.1 s |

| phase | base (2 runs) | after (2 runs) |
|---|---|---|
| front end | 75.4 / 79.7 s | 74.0 / 76.7 s |
| lowering (of it parking) | 58.9 / 60.8 s (15.5 / 15.8) | **36.7 / 37.3 s** (14.0 / 13.8) |
| lowered → link start (MIR release, runtime roots) | 8.9 / 9.1 s | 2.1 / 2.1 s |
| link start → inline graph | 8.7 / 9.2 s | 8.6 / 9.1 s |
| inline loop wall | 46.4 / 47.9 s | 22.0 / 36.7 s (load) |
| emit + link | 9.7 / 8.9 s | 4.1 / 4.2 s |
| **wall** | 217 / 224 s | **158 / 177 s** |
| **CPU (user)** | 412 / 417 s | **308 / 318 s** |
| peak footprint | 3.90 / 3.94 GB | 3.64 / 3.97 GB |

Lowering lost more (−22 s) than the removed self samples account for: the class-table scans and the verifier also drove
the hash lookups (`__mir_array_index_find`, `hash_str`) attributed to the runtime. Still in the main process: parking
(`PartCache::encodeLir` + `uv` ~4 k samples, `pack` gone from it), `Lower::pad`'s string keys (~1 k), the link start's
`Skel::view` in EhVerify / the inliner.

Output byte-identical: ELF objects (arm64 + x86_64) of all 501 native cases against the base compiler after every fix;
the self-compiled binaries differ only in `LC_UUID` and the code signature (49 bytes).

Parallel lowering (roadmap row 4) was audited, not built: [parallel.md](parallel.md) §8 lists what blocks a chunked
lowering merged in chunk order. Caching lowered functions (#814 part 2) waits on the same work.

## 34. Runtime port of PR #819 (2026-11-24, `spike/native-rt-port`)

Three LLVM-runtime fixes from `perf/runtime-hot`, checked against the native helpers (layouts come from `MemoryAbi`;
no offset is hard-coded):

| Fix | Native state |
|---|---|
| Bucket index: double in place (`6f1dc58ed`) | **Ported** (`ArrayRuntime::ixAdd`). Past 0.7 load the new side-array (2x, `bucketsAlloc`: arena or malloc) is filled by rehashing the old bucket words alone (each carries its home, `h32`); the old one is freed unless the array is an arena array. No entry, key or hash is read. Before: `IX_DROP`, then `ixBuild` re-read every entry on the next lookup. |
| `rc_release` skips `cc_add_root` for PURPLE / GREEN (`40c361cee`) | **Already so.** `ObjectRuntime::release` calls `CycleRuntime::ROOT` only when the colour bits of the just-decremented word are 0 (BLACK), a stricter test than LLVM's PURPLE/GREEN mask; `RefRuntime` reaches `ROOT_*` through the same helpers. |
| `php_strtod`: no libc call for a non-number (`1e3a4b509`) | **Already so.** `CellRuntime::strNum` is a hand parser (whitespace, sign, digits); libc `strtod` runs only over an already validated fraction / exponent / overflow prefix, never for a word. `strStr` reads `y` only when `x` is numeric. No `localeconv`. |

Measured (`--backend=native`, 1.2 M `isset`+insert of string keys into 1 M-key arrays x4, user CPU, 5 runs each):
0.75-0.78 s before, 0.72-0.76 s after (about 3 %). A pure append-and-lookup loop has only log2(n) doublings, so the
gain is small; the LLVM figure (15 M -> 6.7 M index rebuilds) comes from many mid-size arrays under churn.

Tests: `nat_rt_index_grow` (several doublings with interleaved lookups, unset, copy, order, int keys),
`nat_rt_cycle_purple` (repeated release of a shared object, cycles, destructor order), `nat_rt_str_loose_eq`
(leading-byte edge cases of `==`, `<=>`, `is_numeric`, casts).

## 35. Parallel lowering (2026-11-25, `spike/native-lower-par2`)

Design and mechanics: [parallel.md](parallel.md) §8. Probe: a frozen copy of the tree's `src` (same path every run),
`MANTICORE_PHASE_TRACE=1 NBE_TIME=1 /usr/bin/time -l bin/manticore compile --backend=native --no-analyze --no-cache -j 9
<src-copy>`, macOS arm64, another session on the machine.

| commit | what |
|---|---|
| `2b44cd614` | class-id / shape tables and generator descriptors named by content; the program-wide sets the loop fills settled in key order (`Lower::settle`) — output changes once (names, data and late-function order) |
| `288990371` | no lowered body depends on the one lowered before it: a static default's literal by symbol only (no dead `adr`), post-loop functions at line 0, `__mc_*` cell returns set before the loop, per-function `spl_object_id` sets |
| literal-map key | the literal → symbol map keyed `"\0" . literal`: a numeric literal was an int key, the map mixed int and string keys, and the natively compiled compiler read them back wrong when the merge iterated it (found by the merge's conflict check) |
| forked lowering | `-j N` lowers in workers after `__main` over content-derived chunks, the parent unions the workers' additions to the program-wide sets |

**Measured** (self-compile, `-j 9`; serial = `NBE_LOWER_PAR=0`; the produced compiler prints `--version`):

| phase | serial lowering | parallel lowering (2 runs) |
|---|---|---|
| front end (to stdlib rounds) | 69.6 s | 68.6 / 68.7 s |
| lowering (stdlib rounds → lowered) | 41.9 s | **15.2 / 15.0 s** |
| of it `Lower` from the loop on (`lower=`) | 35.8 s | 9.1 / 8.7 s |
| workers: lowering CPU / parking CPU (summed) | — / 13.2 s | 26.7 / 14.4 s, 26.1 / 13.8 s |
| lowered → inline graph (MIR release, link start) | 10.5 s | 9.8 / 10.0 s |
| inline loop | 23.0 s | 22.4 / 23.2 s |
| emit + link | 6.3 s | 6.4 / 6.3 s |
| **wall** | 151.4 s | **122.6 / 123.3 s** |
| **CPU (user)** | 316.0 s | 318.2 / 321.4 s |
| peak footprint (parent) | 4.73 GB | 4.57 / 4.52 GB |

Lowering is 2.8× faster; the wall falls by the same 27 s. Workers' CPU (~41 s summed) is the serial loop's plus the
fork's page copies; the rest of the 15 s is serial: the work before the loop (`eraseCallables`, reachability, the
`Lower` constructor, ~6 s), the post-loop functions, the merge. The peak falls a little: the parent no longer builds
the LIR of the bodies it parks.

**Byte identity**: the self-compiled binaries of both parallel runs and of the serial run have identical sections (the
files differ only in `LC_UUID` and the code signature, whose size follows the output name); ELF objects of all 501
native cases, arm64 and x86_64 (2 × 501), byte-identical three ways: serial, `NBE_PAR_MIN=0 -j 4` (forked lowering on
every case), and the compiler of `288990371`, all with `NBE_CACHE=0`. (A first arm64 pass with the compile cache on,
run while the base tree's `bin/build` ran, differed from the base on every case and matched neither a later cached nor
an uncached run of the same compiler; not reproduced since. Object comparisons now run without the cache.)

**Not built**: pipelining lowered chunks into the inline-loop workers. The inline loop starts from whole-program
answers (the EhVerify leaves fixpoint, every function's callers, `Inline::deps`); overlapping it with lowering means
making those incremental, which roadmap row 4b (an object per chunk) replaces with per-chunk summaries.

**Checks**: `tests/native/run.sh -P 4` 501 / 501; `--arch x86_64` 463 / 465 (`nat_cell_dispatch_std_default`, `nat_m17_refused`: no x86_64 libssl under Rosetta) + OpenSSL skips; `bin/build` three times, byte-identical binaries; `native_cache_test.php --e2e` PASS; `native_refusals.sh --run` 2814 pass / 28 wrong (unchanged). The `var_export(PHP_INT_MIN)` repro the WIP carried passes on both backends (XPASS): dropped, not filed.

## 36. Objects per chunk (2026-11-25, `spike/native-objchunk`)

Design: [object-chunks.md](object-chunks.md). Probe: the frozen `src` copy of §35, `MANTICORE_PHASE_TRACE=1 NBE_TIME=1
/usr/bin/time -l bin/manticore compile --backend=native --no-analyze -j 9 <src-copy>`, cache on, a fresh cache directory
per series; edit = one string literal in one method (`Program::runJob`), same line count. macOS arm64, load 4–6, base
(ee666e893) and new back to back. Every produced compiler prints `--version`.

| run | wall | user CPU | front end | lowering | link start (+ chunk keys) | inline loop | objects + emit + link | parent peak |
|---|---|---|---|---|---|---|---|---|
| base, cold | 129.9 s | 330 s | 70.3 s | 16.1 s | 10.1 s | 28.3 s | 5.1 s | 4.50 GB |
| **new, cold** | **125.2 s** | 325 s | 69.4 s | 14.7 s | 10.9 s (1.1 s) | 25.5 s | 3.6 s | **3.85 GB** |
| base, warm | 104.0 s | 152 s | 68.8 s | 14.8 s | 9.8 s | 6.0 s | 4.6 s | 4.29 GB |
| **new, warm** | **97.3 s** | 130 s | 68.9 s | 14.8 s | 10.9 s (1.2 s) | 0.6 s | 2.0 s | **3.58 GB** |
| base, warm after the edit | 104.7 s | 153 s | 69.5 s | 14.7 s | 9.8 s | 6.0 s | 4.6 s | 4.32 GB |
| **new, warm after the edit** | **97.6 s** | 130 s | 68.9 s | 14.7 s | 11.1 s (1.2 s) | 0.6 s | 2.2 s | **3.54 GB** |

- The self-compile is 1073 chunks (+ the program object). Warm: all 1073 hit, 38713 functions final before the loop;
  the loop runs the program object's 2779 functions (all per-function hits). After the edit: 1071 of 1073 hit (the
  edited file's chunk and one file-less group), 1 function misses the per-function cache.
- The backend after the front end: cold 59.6 → 55.8 s, warm 35.2 → 28.4 s, after the edit 35.1 → 28.6 s. What is left
  of a warm build is lowering (14.8 s) and the link start (9.7 s + 1.2 s of chunk keys): both still whole-program
  (object-chunks.md §2.1, §2.4) — the target "front end + one chunk + link" (~72 s) needs them.
- Parent peak footprint −15 % cold, −17 % warm: no liveness walk, no copyable body decoded back, no whole-program text
  (the program object's text is 2 MB of the 224 MB).
- Every function selected (object-chunks.md §2.2): `__TEXT` 263.96 → 264.09 MB (+0.05 %); the file 274.2 → 280.8 MB
  (the private-extern symbols' table). The cache holds 1.1 GB for the self-compile (per-function entries + chunk
  objects + bundles).
- Linux (Lima VM, arm64, GNU ld): the self-compile's chunk objects link in 3.0 s; the single object no longer links at
  all (`relocation truncated to fit: R_AARCH64_CALL26` — one 224 MB `.text` exceeds a branch's ±128 MB and ld.bfd places
  veneers only between input sections; several objects give it the room). lld is not installed in the VM, so `-fuse-ld=lld`
  was not measured; the driver uses it when `ld.lld` is on the PATH.

**Runtime** (`tests/native/bench`, best of 5, then dispatch / vec best of 7 twice): equal — acc 0.13, concat 0.13,
dispatch 0.08, fib 0.17, list 0.12, mandel 0.43–0.44, vec 0.07 s both; each function's code is the cold one (same keys),
only the layout across objects differs. Binaries 3–19 KB larger (functions inlined everywhere now kept).

**Determinism**: ELF objects (program + chunk objects, 5711 files) of all 504 native cases, `--no-cache` `-j 1` against
`NBE_PAR_MIN=0 -j 4`, byte-identical, arm64 and x86_64; `tools/native_cache_test.php --e2e` (now comparing every object:
`--no-cache`, cold, warm, `-j 4` cold / warm, warm after an edit against `--no-cache` of the edited source; Mach-O arm64,
ELF arm64, ELF x86_64) PASS.

**Checks**: `tests/native/run.sh -P 4` 504 / 504 (also `NBE_PAR_MIN=0 -j 4` cold and warm: 504 / 504 each, warm with
every chunk a hit); `--arch x86_64` 466 / 468 (`nat_cell_dispatch_std_default`, `nat_m17_refused`: no x86_64 libssl under
Rosetta); `--linux` 504 / 504; `bin/build` three times, binaries identical; `native_refusals.sh --run` 2814 pass / 28
wrong (unchanged).

## 37. Front end: the reflection API a `new $c` turned on (2026-11-25, `spike/native-fe`)

Question: the native self-compile's front end cost ~69 s against ~35 s CPU quoted for the LLVM path (#817 step 1,
`docs/design/front-end-modules.md`). Leading hypothesis: the stdlib compiled from source (§1) doubles what the front end
infers. **Rejected.** Probe: the frozen `src` copy of §35, `MANTICORE_PHASE_TRACE=1`; the LLVM side through `build
--apps-only` of a manifest with the application redirected (a plain `compile src` refuses: the stdlib classes are
declared twice); macOS arm64, a loaded host (load 6–60), so pairs run back to back.

**What enters the passes** (functions after `LowerFromAst`, top-level statements of their bodies):

| | functions | statements |
|---|---|---|
| LLVM path | 11 853 | 84 216 |
| native, base | 32 239 | 122 870 |
| of the native surplus: reflection functions the front end synthesized | 19 659 | 39 329 |
| of it: stdlib / `prelude/native` unit (one round, 5 124 lines, 586 declarations) | ~470 | |
| of it: `Reflection*` prelude classes | ~270 | |

The synthesized ones: `__mc_rtramp_*` 8 681 (an invoke trampoline per method), `__mc_pget_*` / `__mc_pset_*` 3 583 each
(property accessors), `__mc_pdef_*` 1 158 (parameter defaults), `__mc_uninit_*` 651, `__mc_cdoc_*` 517, `__mc_cfile_*`
508, `__mc_fntramp_*` 360, `__mc_consts_*` 191, attributes, interface lists. Cause: `PreludeDemand::dynClassLookup`
(`new $cls`, `new (…)`) / `dynInstanceof` turned `$useReflection` on for every native program, because the native
backend builds `new $c` through the reflection registry's constructor trampolines. The compiler's own source does
`new $cls`, so its native front end synthesized, inferred and narrowed the whole reflection API for 651 classes, and the
backend lowered most of it (38 800 functions lowered, against ~12 000 bodies of program). The stdlib unit is ~2 % of
the input.

**Fix** (`297f81c88`, `cdd7b6618`): `new $c` / `instanceof $t` / is_a / class_exists of a run-time name read only the registry's
class rows (`__nat_new_dyn`, `__nat_is_a_str`, `__nat_class_exists`: flags, name, parent, the constructor's row and
trampoline, the interface list; `__nat_bind_named` the constructor's parameter defaults). Without a reflection API
mention the front end now synthesizes the class registry only (`LowerFromAst::$includeClassRegistry`): a constructor
trampoline per class (`TrampolineSynth::ctorSourceFor`), the constructor's `__mc_pdef_*`, the interface lists. No method
trampolines, accessors, allocator, enum case tables, constant / file / doc / attribute factories, closure reflection
metadata, `Reflection*` prelude. The dynamic-method table's own trampolines still come from `sourceFor`, minus the
constructor ones (`TrampolineSynth::$noCtor`). The records point at the absent functions with a 0 field, as before for
non-rooted ones. A program that mentions a `Reflection*` class keeps the full set. Found on the way: `foreach` over a
generator a program never creates (a reached prelude helper taking a `Generator`) referenced the `Generator`
descriptor without marking the class used (`LowerGenerators::genIterHandle`); the reflection roots had hidden it. And
(`cdd7b6618`, found by the tally: `dyn_ctor_defaults` crashed) `$o->__construct()` on a cell receiver boxed the
constructor's return register as the call's cell (an untyped method returning no value is `unknown`), and the site's
drop released garbage; it is php's null now (`LowerCellObjects::cellMethodCall`). It passed before on what the register happened to hold.

**Front-end CPU** (run killed after `native stdlib rounds` / the LLVM `precision:` line; two interleaved series):

| | CPU s | functions at `Verify` |
|---|---|---|
| LLVM path | 54.6 / 51.5 | 12 005 |
| native, base | 73.6 / 70.2 | 32 523 |
| **native, new** | **63.4 / 60.6** | 21 335 |

Per pass, the base surplus over the LLVM path (one pair): every full `InferTypes` run +1–2.5 s (×12), `LowerFromAst`
+1.6 s, `SpillFreshBases` / `OwnershipFlow` +1.3 s; native-only: `InferTypes native` (after `eraseUnknownParams`)
4.6 s, `Lower::externCallees` after `Verify` 6.0 s, the stdlib index 1.4 s (`--no-cache` only; on disk otherwise).
After the fix the gap to the LLVM path is ~9 s CPU: `InferTypes native` ~4.5 s, the `externCallees` walk ~3.5 s, the
index, the unit. The ~35 s of #817 is an idle-host figure; on this host the LLVM front end takes 51–55 s CPU.

**Whole self-compile** (`NBE_TIME=1 /usr/bin/time -l … --backend=native --no-cache -j 9`, two back-to-back pairs, load
16–18 and 6–33; base = `48d1e2c02` built in a scratch worktree; every produced compiler prints `--version`):

| | wall | user CPU | front end (to `rounds`) | lowered | backend after it | parent peak |
|---|---|---|---|---|---|---|
| base | 138.3 / 124.5 s | 330 / 320 s | 75.0 / 70.0 s | 38 800 fns, 23.0 M ops | 57.6 / 52.4 s | 4.28 / 3.97 GB |
| **new** | **101.9 / 91.6 s** | **210 / 201 s** | 66.5 / 61.1 s | 18 580 fns, 17.2 M ops | 33.9 / 29.2 s | **2.94 / 2.92 GB** |

The backend win is larger than the front-end one: the reflection functions were reachable (the registry roots every
rooted class's members), so lowering, inlining and selection ran them too.

**Prebuilt native stdlib**: not built. The unit is ~470 functions per self-compile, its share of the front end ~2 %,
and native inlines stdlib bodies into callers (the slow bench cases — `json_*`, `explode`, `strops` — are stdlib-body
quality, which a prebuilt object would freeze behind a call boundary).

**Runtime** (best of 5, base = `48d1e2c02`): every program without a run-time class name compiles to the same text
(`otool -t` identical): acc 0.13, concat 0.13, dispatch 0.09, fib 0.17, list 0.12, mandel 0.43, vec 0.07, explode
0.64, json_decode 0.69, strops 0.32, json_utf8 1.43–1.45 s both. `bench/cases/dyn_dispatch` (`new $c`) changes code:
3.88 → 3.77 s.

**Checks**: `tests/native/run.sh -P 4` 504 / 504; `bin/build` three times, binaries identical; `native_refusals.sh --run`
2815 pass / 28 wrong (base 2814 / 28; the first run of the registry change alone was 2814 / 29: `dyn_ctor_defaults`, fixed
by `cdd7b6618`). The compile cache is untouched (no `native_cache_test.php`).

## 38. The stdlib on an unsafe surface, round 1 (2026-11-25, `spike/native-unsafe`)

Design, decisions and rules: [unsafe-stdlib.md](unsafe-stdlib.md); emitter inventory: [unsafe-inventory.md](unsafe-inventory.md);
plan row: `gaps.md` §8 item 7b (#821). Host: macOS arm64, best of 3, `/usr/bin/time`; outputs compared to
`php -d xdebug.mode=off` (timing lines dropped). Bench cases run with nine extra arguments (10× their loop).

**Why native was slow.** Profiles (`sample`) of the explode and str_replace micros: `strpos`'s stdlib body allocated a
`substr` per haystack position to `memcmp` it (malloc / free / memcmp were 60 % of explode), and `explode`,
`str_replace` (`__mir_str_replace_one`) and `substr_count` all search through `strpos`. Then: native string allocation
went straight to malloc (LLVM has two size-class free lists), and `str_replace__str`'s `array|string` parameters made
every use a cell helper (`__nrt_cell_same` / `__nrt_cell_str`, ~25 % of str_replace after the search fix).

**Changes.** `Runtime\Unsafe` (addr, load/store u8 / i64, find_byte = memchr, find = memmem, copy = memcpy, str_from,
str_alloc); `strpos`, `substr_count`, `__mir_str_replace_one`, `__nat_explode` on it; shared `__mc_count_hits` /
`__mc_replace_hits`; a typed `str_replace__s3` overload; `__unsafe_str_alloc` builtin on both backends (+ twin);
native string free lists (`Runtime::poolPop` / `reclaim`, LLVM's classes and cap); `strtoupper` / `strtolower`
bodies on the surface (`__mc_ascii_case`, then SWAR, vector `Runtime\Unsafe\flip_case` since) for calls by run-time name.

| case | LLVM | native before | native after | after / LLVM |
|---|---|---|---|---|
| `bench/cases/explode` (10×) | 0.44–0.45 s | 6.61 s | 0.69–0.70 s | 1.57× |
| `bench/cases/strops` (10×) | 0.17–0.18 s | 3.30 s | 0.24–0.26 s | 1.33–1.44× |
| micro: explode only, 2 M calls | 0.27 s | 2.67 s | 0.42 s | 1.56× |
| micro: str_replace only, 3 M calls | 0.14–0.16 s | 3.24 s | 0.15–0.19 s | ~1.0–1.19× |
| micro: implode only | 0.10 s | 0.11 s | 0.09 s | 0.9× |

Steps (explode micro / str_replace micro, native): the new `strpos` body alone 2.67 → 0.57 s / 3.24 → 0.25 s; the
string free lists → 0.41 / 0.25 s; the typed overload with the two-pass replace in PHP → 0.14 s for str_replace. The
shipped `str_replace__s3` calls `__mir_str_replace_one` (LLVM builtin, PHP body natively) plus a count pass when the
sizes are equal (0.15–0.19 s natively), because the all-PHP version cost LLVM 0.14 → 0.18 s (next paragraph).

**LLVM on the PHP bodies (the deletion test, unsafe-stdlib.md §9).** Not at parity, so no emitter is deleted:

| | LLVM emitter | LLVM on the PHP body |
|---|---|---|
| explode micro (`my_explode` = `__nat_explode` over `Runtime\Unsafe`) | 0.27 s | 0.47 s (1.74×) |
| str_replace micro (`str_replace__s3` all PHP) | 0.14 s | 0.18 s (1.29×) |
| strtoupper byte loop over `Runtime\Unsafe` / the same loop over `peek_u8` in one module | 0.16 s (builtin) | 0.60 s / 0.17 s |

The last row is the cause: the ops are free, the call into the stdlib object is not. A user program calls stdlib
functions across the `.o` boundary and LLVM does not inline `Runtime\Unsafe\load_u8` & co. into it; inside one module
the same loop is at the builtin's speed. Native compiles the stdlib with the program and inlines.

**What native still lacks, with evidence.**

1. *Array small-object pool* (runtime, not optimizer): LLVM allocates array blocks through `__mir_pool_alloc`, native
   through malloc / realloc / free. Micro "build a 9-element list per iteration": LLVM 0.18–0.19 s, native 0.29 s
   (1.6×). It is the whole explode residual: 0.42 vs 0.27 s, the same 0.11–0.15 s gap; after the fixes ~40 % of the
   explode profile is malloc / realloc / free / `malloc_zone_size` of array blocks.
2. *Byte loops.* A PHP strtoupper over `Runtime\Unsafe` natively, 12 M calls of 19–27 bytes (LLVM builtin 0.16 s):
   byte loop 0.38 s (2.4×), SWAR 8 bytes a step 0.25 s (1.56×); the existing native LIR helper 0.21 s (1.31×), so the
   helper stays (migration rule: route only at 1.2×). Causes visible in the code: every `+` on an int is checked
   (native raises `ArithmeticError` on overflow — the SWAR needed `Manticore\wrapping_add`), so `$i + 8`, `$p + $i`
   and the increment each carry a branch; one `ldb` / `stb` per byte, no unrolling, no vectorization. Needed: range /
   induction-variable analysis that drops the overflow check of a bounded index (`$i < $n` with `$n` a string length),
   and the add folded into the addressing mode.
3. *Inlining of the search helper*: `Runtime\Unsafe\find` stays a call in explode's loop (`php_Runtime$5cUnsafe$5cfind`
   in the profile, ~4 %); minor.
4. *Ownership / in place*: `#[Consumed]` on str_replace's subject would let strops replace in place (its subject is
   strtoupper's fresh result, last use). Upper bound: one alloc + copy of ~20 bytes, measured as `substr($u, 1)` added
   to the strtoupper loop: +8 ns of the 68–80 ns strtoupper + str_replace iteration natively (~10 %). Explode gains
   nothing (subject is an array element, parts are fresh anyway).

**Other bench cases, for round 2** (default size, LLVM / native): implode_int 0.02 / 0.07, json_utf8 0.06 / 0.79
(was 21×, now 13×), json 0.05 / 0.31, crc32 0.03 / 0.11, in_array_int 0.02 / 0.11, sort 0.01 / 0.08,
htmlspecialchars 0.09 / 0.13, sprintf 0.08 / 0.24, strcat 0.11 / 0.07.

**Bootstrap incident.** The first LLVM `__unsafe_str_alloc` passed `len` where `__mir_str_alloc` counts the NUL.
A compiler that knew it compiled the tree's `str_replace` into the next compiler, whose library build then cut the
tails off substituted IR templates (clang: `expected instruction opcode`). Recovered with one generation calling
`str_repeat` instead of the builtin; rule recorded in unsafe-stdlib.md §7.

**Checks**: `tests/native/run.sh -P 4` 505 / 505 (504 + `str_search_unsafe`, also in tests/aot); `tests/aot/run.sh -j 0 -k`
explode, str, substr, strpos, strtoupper, strtolower, implode, upper, lower, unsafe, replace, count, case, json: all pass
(311 under `str`); `bin/build` three times, `bin/manticore` and `lib/manticore_stdlib.o` identical (`e76afd72` /
`53c996c7`); `native_refusals.sh --run` 2816 pass / 28 wrong (base 2815 / 28; +1 = the new case).

## 39. Native self-host: the loop closes (2026-11-25, `spike/native-selfhost`)

Question: does the compiler the native backend builds (`mc1` = `bin/manticore compile --backend=native --no-analyze
-j 9 src`) build itself with `--backend=native` (`mc2`), and that one again (`mc3`), with gen2 == gen3? A compiler
under `bin/` finds `prelude/`, `src/Runtime` (the native stdlib source) and `lib/` beside it, so `bin/mc1` needs no
environment; the probes ran under a 10 GB RSS watchdog.

**Answer: yes.** `mc2` and `mc3` (`mc2 compile --backend=native --no-cache -j 9 src`) have identical sections
(`__text` 114 774 816 B, `__TEXT,__const` 21 563 917 B, `__DATA*`, `__unwind_info`); the files differ in 47 bytes: the
16 of `LC_UUID` and 31 in the code signature (its identifier names the output file, and the hash of the page holding
the UUID). As compilers, `mc1` and `mc2` give byte-identical ELF objects (program + chunk objects) for all 510
`tests/native` cases. `mc1` itself differs from `mc2` in 528 bytes of `__TEXT,__const`: cycle-collector edge tables of
closures that capture another closure, which the LLVM-built `bin/manticore` leaves out — an LLVM-path miscompile,
filed as #824 (a null `?array` compares `!== []` as equal; `LowerCycles::ccTargets` answers null for a closure class,
the LLVM-built compiler reads it as `[]`). Commit of the fixpoint: `94b83a823`.

`generics_reified_misfit_arg` (the m16 blocker) passes when built by `mc1`.

### What the native-built compiler got wrong, and the fixes

Each found by running `mc1` on hello-world, the `tests/native` suite (`MC=bin/mc1 bash tests/native/run.sh`) and the
self-compile; located with `MANTICORE_FE_TRACE`, `NBE_CHECK`, `NBE_MIR(_EFFECTS)`, lldb on a `get-task-allow` copy and
temporary prints in the compiler's own source.

| symptom in `mc1` | root cause | fix |
|---|---|---|
| `count(): … float given` in `InferTypes::buildForeignElemMap` (`\count($map[$key] ?? [])`) | `probeElem` (`??` / isset of `$a[$k]`) read an element of a typed array-of-arrays (`assoc[string, assoc[…]]`) the front end typed `cell` as if the slot held a cell: a raw array word read as a float | a cell-typed probe always goes through `__nrt_x_elem_cell` (the buffer's hint decides) |
| `, float` TypeError, then a len > capacity buffer, in `scanCallSiteArrayElems` | `__nrt_a_cellify` / `__nrt_a_typed` / `__nrt_a_enum_cells` / `StdRuntime`'s cellify loaded the flags word before `LIVE_LEN` compacted the copy, then stamped the hint on the stale word: the tombstone count came back, the next append compacted nothing and wrote past the capacity | the hint is stamped on the flags read after the compaction; `NBE_CHECK` now asserts length ≤ capacity in `push`, `set_s`, `copy` |
| `Attempt to read property "isExtern" on float` in `Lower::walk` (`$byName[$fd->name]->isExtern`) | `erasedRead` returned the raw word of a typed element (`obj<FunctionDef>`) the front end typed `cell` | a cell-typed read of any non-enum element is made by the buffer's hint |
| `__nrt_str_retain` crash in `Lower::ccCyclic` (`foreach ($r[2] as $tc)`) | `$r[2]`, a `?string[]` row field of a `vec[cell]` row, unboxed to the payload of a cell-hinted array and walked as strings | a typed array read out of a cell buffer is converted to its class (`__nrt_a_typed`, the same buffer when the hint already fits) and held to the statement's end |
| `Cannot assign , null to property Program::$assertLeaves` | `self::$s = $c ? $a : null` into a `?array` static raised on the null cell | a nullable array static stores the null buffer (`staticAllowsNull` reads the property meta) |
| `use of a freed object` (`NBE_CHECK`) releasing a MIR node, from `Lower::exprOf` | `$r = $n->right` where only some `Node` subclasses declare `right` (the class switch boxes the slot, a borrow) into `$r`, a cell local (int elsewhere in the function): the store took no count, the exit dropped one | `storeCell` retains such a polymorphic property read for an owned local |
| `uasort` crash in `Lower::cellObjSwitch` (103 of the 111 `tests/native` failures under `mc1`) | `uasort`'s `$pairs` (`vec[assoc[…]]`) handed to the erased, non-specialized `usort(array &$arr)` came back cell-hinted; `refArg` converted back only object / string lists | an array-element list converts back too (`cellHintBack`) |
| `Object of type object is not callable` (`$quiet = $on ? fn() => … : null`, then `$nonObj()`); the reified `generics_reified_misfit_arg` failure (`$arm = $c ? [...] : [...]` in `LowerReify`) | the fresh arm of a conditional the ownership plan leaves borrowed was held by the site and dropped at the statement's end, while the local it was stored into still pointed at it | `holdFrameResult`: such a hold lives to the frame's exit (dropped when the site runs again or at return); also for `??` results the consumer borrows |
| `Skel::ops` crash: an OBJ cell in a `LirBlock::$ops` list | `$f->blocks[0]->ops = $ops` in `Lower::staticInits` (an erased `$f`): a cell-element array stored through a cell receiver into a typed-element slot, unconverted | `needsCoerce` routes it through the converting store |
| `leak_box_sinks` leaked under `mc1` | `OwnLattice::join` saw a cell-boxed int: `foreach ($a as $n => $x)` over an `array<string, int>` whose buffer came cell-hinted read raw words; every match arm "mismatched", the flow gave up and left the function's locals unowned | a typed foreach over a scalar / string / object list walks the buffer converted to its class (`__nrt_a_typed`, a retain when the hint already fits) |

Tests (`tests/native`): `coalesce_typed_nested_elem`, `ref_typed_conv_tombstones`, `cell_row_typed_list_read`,
`static_nullable_array_null_cell`, `cell_local_poly_prop_store`, `tern_fresh_arm_borrowed_local`. The erasedRead,
`refArg` array-list, cell-receiver store and typed-foreach fixes have no small repro: the shapes that trigger them
in the compiler (a property the front end keeps typed while a cell array reaches it through a cell receiver, a prelude
`usort` left unspecialized) did not form in reduced programs; the self-host is their test.

Debug knobs added (debugging.md): `MANTICORE_FE_TRACE=1` (a front-end failure prints its trace), `NBE_MIR_EFFECTS=1`
(the `NBE_MIR` dump shows allocation kinds), `NBE_CC_TRACE=1` (the cycle-collector graph and verdicts); the AOT runner
takes `MANTICORE=<compiler>`.

Ceilings seen on the way: the trace of a native-built program names, for every frame, the file of the throwing
function (no per-frame file); a trait method's line table and trace frames name the host class's file.

### Speed and memory of the native-built compiler

macOS arm64, `/usr/bin/time -l`, the two compilers back to back. The host carried other agents' gates (load 160–340
during the pairs), so absolute times are noisy; ratios of user CPU are the signal.

| workload | `bin/manticore` (LLVM-built) | `mc1` (native-built) | user CPU ratio |
|---|---|---|---|
| hello, `--backend=native --no-cache` | 2.3 s wall, 1.7 s user, 109 MB | 3.6–7.2 s, 2.9–4.0 s, 152 MB | 1.7–2.4× |
| hello, LLVM backend | 0.4–0.6 s, 0.25–0.30 s, 97 MB | 0.9–1.2 s, 0.73–0.80 s, 103 MB | 2.7× |
| `tests/aot/cases/dead_path_rekind_local.php` (528 lines), native | 3.0–3.2 s, 2.4 s, 125 MB | 5.7–6.3 s, 4.4–4.5 s, 172 MB | 1.8× |
| the same, LLVM backend (object cache warm) | 0.6 s, 0.43 s, 121 MB | 1.6 s, 1.24 s, 125 MB | 2.9× |
| self-compile, `--backend=native --no-cache -j 9` | 159 s, 232 s, 2.50 GB | 779 s, 1969 s, 2.42 GB | 8.5× |
| self-compile, quieter host (`mc2` → `mc3`) | 106 s, 214 s, 2.70 GB (round start) | 529 s, 2121 s, 3.56 GB | 9.9× |

Self-compile phases (`NBE_TIME`, `MANTICORE_PHASE_TRACE`): front end to the stdlib rounds 95 → 379 s; lowering CPU
12.5 → 16.3 s; the inline loop 42 → 2715 s CPU (summed over the workers; 344 s wall). The slowdown is not the stdlib
bodies (#821): `sample` of the parent in the front end and of an inline-loop worker shows conversion at the boundary
between erased and typed arrays.

- Front end (top of stack): `__nrt_cell_same` (`Type::unionWith`, `InferTypes::unionTypes` comparing cells),
  `__nrt_a_typed` (`Walk::children` converting each `children()` result, a cell-hinted list, into its typed `Node[]`
  return: a copy per call), `__nrt_a_cellify` / `__nrt_a_copy` / `__nrt_a_elem_dup`, string retain / release, `memmove`.
- Inline loop: `EhVerify::check` → `callLeaves($op, $leaves)` hands a cell-held `?array $leaves` (the whole program's
  leaves map, `$leaves ??= self::leaves($fns)`) to a typed `array<string, bool>` parameter: `__nrt_a_claim` +
  `__nrt_a_cellify` + `__nrt_a_copy` of the whole map per call op — quadratic in the program. Then `__nrt_cell_drop`,
  string rc and `memmove` of those copies.

Both have one remedy: convert once, not per use — a cell local converted for a typed parameter keeps the converted
buffer (its hint then fits and the next call is a retain), and a producer whose declared element type is typed should
build a typed buffer instead of a cell-hinted one.

### `tests/aot` under `mc1`

`MANTICORE=bin/mc1 bash tests/aot/run.sh -j 0` (the runner now takes `MANTICORE=`; the default LLVM backend, so it
exercises `mc1`'s front end and LLVM emitter) was stopped by user decision at 1 877 of 2 907 cases (the host carried
three all-core gates; CI covers the LLVM path): 1 861 pass, 16 fail. Each failure, rerun alone, is one root cause:
`compile failed (emit): Undefined array key 0` in `EmitLlvmObjects` (`[$fsym, $cnt] = $fill` after
`spreadFillHelper` returned a cached null) — the open `array{…}|null` element row of §27. The cache
`$spreadFillSyms` is `array<string, array{0: string, …}|null>`; `LowerTypes` keeps `array<K, V>|null` a cell element
but not a shape `|null`, so the element is a raw array and a stored null reads back as native's `[]`. Native repro
(passes on the LLVM backend, so not an xfail case): a class caching `?array{0: string, 1: int, 2: string, 3: string}`
results by key, `$result = null; if (…) { $result = [...]; } $this->syms[$key] = $result; return $result;`, read
back through `array_key_exists`. Cases: `async_pool_basic`, `byref_erased_receiver_disagreeing_holders`,
`dyn_method_{arm_helpers, inline_fallback_shared, leading_spread, spread_forward, spread_result_owned}`,
`erased_spread_{method_typed_pack, ctor_with_byref_class}`, `mysqli_{fq_probe, stubs, fq_reflection, string_probe,
surface}`, `native_dyn_method_prelude_class`, `new_dynamic_name_sorted_table` — every program that reaches a
dynamic call with a spread. `tools/native_refusals.sh` was not run this round (stopped with the suite, same reason).

**Checks**: `tests/native/run.sh -P 6` 510 / 510 with `bin/manticore`, and 510 / 510 with `MC=bin/mc1`; ELF objects of
all 510 cases byte-identical from `mc1` and `mc2`; `bin/build` three times after the last compiler change (below).

### Before native self-host can be the default

1. The `array{…}|null` element row (above, §27): the 16 `tests/aot` failures under `mc1`. The front-end fix tried in
   §27 exposed an LLVM-path bug two generations on; it needs that bug found first, or a native-side representation of a
   nullable shape element.
2. The rest of `tests/aot` under `mc1` (stopped at 1 877) and the native tally with `mc1` as the compiler.
3. Speed: the native-built compiler is ~2× slower on small programs and ~9× on the self-compile (conversion at
   erased / typed boundaries, above); `bin/build --native` is ~2 min while the installed compiler is LLVM-built, ~10 min
   once it is native-built.
4. #824 on the LLVM path (the closure edge tables) — harmless to the native loop, which drops the LLVM-built
   generation after one step.
5. The Linux gate (amd64 and arm64 self-host) and difftest, then the `BOOTSTRAP_VERSION` two-step for the from-pin
   bootstrap.

`bin/build --native` (prototype, `94b83a823`): pass 1 is `bin/manticore compile --backend=native --no-analyze -j 0 src`;
smoke test, pass 2 (`lib/*.o` through the new binary's LLVM path) and the stubs are unchanged; refuses `--fast` /
`--pgo`. Not run end to end this round (the host was saturated); its pass 1 is the command the fixpoint used.
## 40. The stdlib on an unsafe surface, round 2 (2026-11-25, `spike/native-unsafe2`)

Design: [unsafe-stdlib.md](unsafe-stdlib.md) (updated as built); inventory: [unsafe-inventory.md](unsafe-inventory.md); plan row:
`gaps.md` §8 item 7b (#821). Host: macOS arm64 (shared, loaded), best of 3, LLVM and native run back to back; outputs
compared to `php -d xdebug.mode=off` (timing lines dropped). "native before" is the compiler one step earlier (kept as a
copy), so each row isolates one commit.

**1. Native array block pool** (`ArrayRuntime::blockAlloc` / `blockFree` / `blockRealloc`). LLVM's size classes
(`MemoryAbi::POOL_GRAIN` multiples up to `POOL_MAX_SMALL`), one free list of malloc blocks per class, capped at
`STRING_POOL_MAX`. The class follows from the header (capacity × entry size), so free needs no span table and a pooled
block stays a malloc chunk (libc `realloc` stays valid; a small-to-small resize moves between lists). `NBE_CHECK`
bypasses it. Buckets (the hash index) still use malloc.

| case | LLVM | native before | native after | after / LLVM |
|---|---|---|---|---|
| micro: `mk($i)` returns a 9-element list, 30 M | 0.18 s | 0.54 s | 0.23 s | 1.31× |
| micro: explode only, 2 M calls | 0.28 s | 0.43 s | 0.30 s | 1.07× |
| `bench/cases/nested_array_local` | 0.014 s | 0.028 s | 0.016 s | 1.14× |
| `bench/cases/explode` (10×) | 0.45 s | 0.71 s | 0.71 s | 1.58× |

`bench/cases/explode` does not move: natively `implode("|", explode(",", $s))` is fused (FuseSplitJoin) into a
`str_replace`, so no array is built; its profile is `__mc_replace_hits` + `__mc_count_hits` + one `memchr` call per hit
(short subjects, a hit every ~6 bytes). `assoc_small` / `alloc_churn` (2.2× / 2.9×) are hash-lookup bound
(`__nrt_a_find_str`, `__nrt_str_eq`), not allocator bound.

**2. Byte loops.** (a) A one-byte `peek` / `poke` at a run-time offset lowers to an indexed `ldb` / `stb` (arm64
`ldrb` / `strb [xn, xm]`; x86_64 adds into rdx, the encoder has no SIB form); (b) `while ($i < N) { …; $i = $i + 1; }`
(also `$i++`, `++$i`, `$i += 1`) with no other store to `$i` in the body steps without an overflow check, like the
existing `for` rule; (c) `Manticore\wrapping_add / _sub / _mul` lower to the plain op: natively they were calls into
the 32-bit-limb PHP twins, which is what made round 1's SWAR strtoupper slow. The byte loop of a strtoupper is now
`ldrb; cmp; b; cmp; b; eor; strb; add; cmp; b.lt` with no overflow branch. Range / induction-variable analysis over LIR
was not needed for the shapes the surface produces: with `Ffi\Ptr` (step 3) the address add is not a PHP `+` at all, and
the remaining index step is covered by (b).

| micro (12 M calls, 19–27 bytes) | LLVM | native before | native after |
|---|---|---|---|
| byte loop, branchy ternary | 0.10 s (vectorized) | 0.28 s | 0.28 s (mispredicts, not checks) |
| byte loop, branch-free with `wrapping_sub` | 0.14–0.15 s | 1.02 s | 0.21 s |
| SWAR `__mc_ascii_case` called directly | 0.11–0.13 s | 0.25 s | 0.14 s → 0.13 s with step 3 |

**Int overflow: what each path does** (same answers on LLVM and native, checked case by case): `+ - *`, `++ --`, unary
`-`, `abs()` on int operands throw `ArithmeticError: Integer overflow`; a result consumed as a float (float return /
parameter / cast / float arithmetic) is computed in double like php; constant expressions fold to float;
`Manticore\wrapping_*` wraps. php promotes all of these to float. That is the documented rule (`docs/differences.md`
"Integer overflow throws", ROADMAP); README "Limitations" and AGENTS.md still said "wraps" and are corrected here. One
disagreement between the backends: `int ** int` wraps on LLVM and promotes to float on native and php — repro
`tests/aot/repro/wrong/int_pow_overflow_wraps.php`, issue #823. No semantics changed in this round.

**3. `Ffi\Ptr` surface, checked mode, gate.** `Runtime\Unsafe` takes and returns `Ffi\Ptr` (`addr`, `offset`, `diff`,
`load_u8 / load_i64 (Ptr, off = 0)`, `store_* (Ptr, off, v)`, `find_byte`, `find`, `copy`, `str_from`); the five bodies
moved mechanically. `MANTICORE_UNSAFE_CHECK=1`: each op tests `__unsafe_checked()` (new codegen builtin, constant on both
backends, twin `false`; landed and tested one generation before `Unsafe.php` used it) and then `Runtime\Unsafe\check()`,
a PHP side table of string ranges (writable for `str_alloc` results); an access outside every range prints `UNSAFE CHECK:
read|write of N bytes at 0x… is outside every [writable] string range` and exits 134. Checked natively: the whole native
suite passes under the flag (507 / 507), a deliberate read at `[len]` and a write into a literal trap. Analyzer rule
`unsafe.outside-runtime` and stubs without the surface (unsafe-stdlib.md §2.1). Then native `strtoupper` / `strtolower`
switched to the PHP body and the `__nrt_strtoupper` / `__nrt_x_strtolower` LIR helpers were deleted; a stdlib body's
TypeError no longer gets php's user-function ", called in" suffix (`LowerCells`), which the switch exposed.

| case | LLVM | native before (LIR helper) | native after (PHP body) | after / LLVM |
|---|---|---|---|---|
| micro: `strtoupper`, 12 M calls | 0.106 s | 0.205 s | 0.131 s | 1.24× |
| micro: `strtolower`, 12 M calls | 0.105 s | — | 0.127 s | 1.21× |
| `bench/cases/strops` (10×) | 0.19 s | 0.27 s | 0.23 s | 1.21× |

At the edge of the 1.2× rule; switched because the helper it replaces was 1.9×. What is left in the body's code: the
three string-identity tests on entry (`addr` of a possibly empty literal), the `str_alloc` call, and 8-byte `ld` / `st`
still computing `base + i` in a register (the indexed form exists for bytes only).

**4. Next functions.** crc32: slicing-by-8 on the surface (eight 256-entry tables in one 16 KiB string, built on first
use; LLVM builtin's shape).

| case | LLVM | native before | native after | after / LLVM |
|---|---|---|---|---|
| `bench/cases/crc32` | 0.032 s | 0.115 s | 0.037 s | 1.16× |
| micro: short keys only, 3 M | 0.035 s | 0.104 s | 0.055 s | 1.57× |

Not done: json escape / encode, in_array_int, implode_int, sort (round 3 plan below). No `StringBuilder` / `ByteWriter`
yet: no second function needed it in this round. `#[Consumed]` / `#[Fresh]`: not landed (nothing measured needs them yet).

**Full `bench/cases` table, after** (default size, native / LLVM; geomean **1.70×** over 57 cases, was 2.11× before round 1):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.032 | 0.092 | 2.88 | json_records | 0.224 | 1.578 | 7.04 |
| array | 0.092 | 0.060 | 0.65 | json_utf8 | 0.068 | 0.854 | 12.56 |
| assoc_small | 0.043 | 0.093 | 2.16 | json | 0.056 | 0.328 | 5.86 |
| assoc | 0.079 | 0.084 | 1.06 | ksort_asort | 0.019 | 0.020 | 1.05 |
| bcmath_big | 0.010 | 0.008 | 0.80 | loop | 0.077 | 0.100 | 1.30 |
| bcmath_money | 0.134 | 0.498 | 3.72 | mandelbrot | 0.044 | 0.044 | 1.00 |
| bcmath_number | 0.184 | 0.533 | 2.90 | mathf | 0.026 | 0.024 | 0.92 |
| closures | 0.038 | 0.013 | 0.34 | matmul | 0.016 | 0.013 | 0.81 |
| crc32 | 0.035 | 0.040 | 1.14 | nbody | 0.056 | 0.040 | 0.71 |
| dijkstra | 0.030 | 0.019 | 0.63 | nested_array_local | 0.020 | 0.021 | 1.05 |
| dyn_dispatch | 0.646 | 3.769 | 5.83 | net_bulk | 0.031 | 0.038 | 1.23 |
| explode | 0.053 | 0.075 | 1.42 | net_lines | 0.109 | 0.115 | 1.06 |
| fib | 0.142 | 0.162 | 1.14 | oop | 0.066 | 0.052 | 0.79 |
| fiber_pingpong | 0.042 | 0.056 | 1.33 | refslot | 0.015 | 0.010 | 0.67 |
| fiber_switch | 0.069 | 0.089 | 1.29 | sieve | 0.047 | 0.039 | 0.83 |
| foreach_assoc | 0.032 | 0.031 | 0.97 | sort | 0.018 | 0.083 | 4.61 |
| funcarr | 0.046 | 0.057 | 1.24 | spectralnorm | 0.024 | 0.031 | 1.29 |
| generator_yield | 0.030 | 0.047 | 1.57 | sprintf | 0.085 | 0.254 | 2.99 |
| htmlspecialchars | 0.100 | 0.133 | 1.33 | strcat | 0.113 | 0.081 | 0.72 |
| http_parse ¹ | 1.021 | 2.253 | 2.21 | strops | 0.027 | 0.027 | 1.00 |
| http_scale ¹ | 1.143 | 3.025 | 2.65 | throw_catch | 0.033 | 0.023 | 0.70 |
| implode_int | 0.027 | 0.082 | 3.04 | tokenize ¹ | 0.049 | 0.045 | 0.92 |
| in_array_int | 0.030 | 0.129 | 4.30 | typed_coerce | 0.753 | 0.897 | 1.19 |
| in_array | 0.077 | 0.090 | 1.17 | unset_churn | 0.009 | 0.006 | 0.67 |
| json_decode_object | 0.020 | 0.109 | 5.45 | variadic_pack | 0.052 | 0.062 | 1.19 |
| json_decode_records | 0.075 | 0.572 | 7.63 | wordcount | 0.024 | 0.034 | 1.42 |
| json_decode | 0.116 | 0.735 | 6.34 | json_escape_heavy | 0.029 | 0.143 | 4.93 |
| json_deep | 0.030 | 0.060 | 2.00 | json_objects | 0.094 | 1.051 | 11.18 |
| json_pretty | 0.023 | 0.116 | 5.04 | | | | |

¹ `@php-skip` (prelude-only classes / own timing lines): no php parity check; both backends agree.

**Round 3 plan, by expected gain.**
1. *json* (json_utf8 12.6×, json_objects 11×, json_records 7×, json_decode* 5–8×, json_escape_heavy 4.9×): the escaper
   is a per-byte `$out = $out . …` loop with `ord($s[$i])` reads; encode builds through string concatenation. Port
   `__mc_json_escape` to a two-pass exact-size writer on the surface (scan → size → `str_alloc` → fill), then the encoder
   onto a `ByteWriter` (reserved capacity, append without copy) — that is the second user that justifies extracting it,
   with `#[Consumed]` on the builder if the measurement shows the copy. Decode: the parser's byte reads onto `load_u8`.
2. *in_array_int* (4.3×), *sort* (4.6×), *implode_int* (3.0×): LLVM vectorizes / unrolls the scans; native's LIR loop
   is scalar. Needs native optimizer work (unrolling, 8-byte indexed `ld` / `st` with scaled index, LICM of the
   array header loads), not a body; implode_int needs a native int → string join (sized once) like the string one.
3. *dyn_dispatch* (5.8×), *bcmath_money / number* (3–3.7×), *sprintf* (3×), *alloc_churn / assoc_small* (2.2–2.9×,
   string-key lookup): profile first; outside the stdlib-body scope for the first.
4. *Byte loops, rest*: indexed 8-byte `ld` / `st`, `bic` for `& ~x`, the empty-string identity tests `addr` pays on
   entry, the str_replace residual (explode bench 1.4×: a `memchr` call per hit on short subjects; a byte loop below
   ~16 bytes).
5. *Checked mode*: drop a range on string release (lifetime-exact table), run the LLVM stdlib under it in CI.

**Checks**: `tests/native/run.sh -P 4` 507 / 507 (+ `byte_loop_ptr`, `unsafe_checked_builtin`), also 507 / 507 with
`MANTICORE_UNSAFE_CHECK=1`; `tests/native/run.sh --arch x86_64` `-k byte_loop_ptr` and `-k str` (29) and `--asm -k byte_loop_ptr` pass; `tests/aot/run.sh -j 0 -k`
str (311), upper, lower, case, explode, replace, unsafe, implode, hash: all pass; `tests/analyze/run.sh` 31 / 32 (the
miss, `ds_element_width`, is a line-number drift unrelated to this round); `bin/build` three times, `bin/manticore` and `lib/manticore_stdlib.o` identical (`04ee35cb` / `f18666a1`); `native_refusals.sh --run` 2817 pass / 28 wrong (base 2816 / 28; +1 = the new `unsafe_checked_builtin` case).

## 41. The stdlib on an unsafe surface, round 3 (2026-11-25, `spike/native-unsafe3`)

Design: [unsafe-stdlib.md](unsafe-stdlib.md); inventory: [unsafe-inventory.md](unsafe-inventory.md); plan row: `gaps.md` §8 item
7b (#821). Method as §40 (macOS arm64, shared host, best of 3, outputs checked against `php -d xdebug.mode=off`). "before" /
"after" are native, one commit apart; LLVM is unchanged unless noted (its json / sort / sprintf / strcspn are emitters).

**Profile first.** The round 2 guesses held only for json_utf8 / json_escape_heavy (the escaper). The other big gaps had
causes nobody had looked at: json_decode* spent 60 % in the stdlib `strcspn` (a mask walk per byte), bcmath_* 75 % in
`__trim_table` (a `str_repeat` + 256 offset writes per `ltrim($x, '0')`), dyn_dispatch's `new $c` / `$c::$f()` in a
linear scan of the reflection / callable tables per call (each compare through `__nrt_cell_same`).

| step (commit) | case | LLVM | native before | native after |
|---|---|---|---|---|
| 1. json escape: two-pass exact-size writer on the surface (256-byte class table, size pass, `str_alloc`, fill pass; UTF-8 fast path for well-formed sequences) | json_utf8 | 0.066 | 0.840 | 0.288 |
| | json_escape_heavy | 0.030 | 0.145 | 0.046 |
| 2. json encode: one by-ref `string &$out` for the document (`__mc_json_put`), escapes appended in place, one Ryu run per float (packed form; the core called it twice), JsonSerializable identity by object id, `__mc_public_object_vars` returns the cast when no key is mangled, the default class table a literal | json_objects | 0.090 | 0.937 | 0.578 |
| | json_records | 0.216 | 1.483 | 0.958 |
| | json | 0.055 | 0.310 | 0.233 |
| 3. json decode: `Runtime\Json\Parser` byte reads on `load_u8` (plain-ASCII string literal = one loop + one copy, `skipWs`, `ascii`) | json_decode_records | 0.082 | 0.611 | 0.263 |
| | json_decode | 0.116 | 0.735 | 0.279 |
| | json_decode_object | 0.020 | 0.109 | 0.047 |
| 4. strspn / strcspn: one `__mc_span` scan over a 256-bit mask set (memchr for a one-byte strcspn mask) | json_decode_records | 0.082 | 0.263 | 0.218 |
| 5. trim: a one-byte mask scans without a table; the table built on the surface (stdlib: LLVM gains too) | bcmath_money | 0.134 → 0.089 | 0.482 | 0.099 |
| | bcmath_number | 0.184 → 0.136 | 0.514 | 0.195 |
| 6. native dynamic dispatch: the function / class / method / reflection-record lookups memoized by name | dyn_dispatch | 0.646 | 3.609 (2.881 after 5) | 1.493 |
| 7. sprintf: format scanned by byte codes, literal runs appended whole | sprintf (200 k) | 0.085 | 0.254 | 0.241 |
| 8. native `implode` of non-string elements: an int / float appends its digits in place | implode_int | 0.027 | 0.079 | 0.061 |
| 9. native array walk (`in_array`, `array_sum`, string `implode`): one loop per layout, four elements per trip with constant offsets | in_array_int | 0.024 | 0.129 | 0.075 |
| 10. `__mc_sort_native` body: all-int list → raw-word merge sort on the surface (runs of 16 insertion-sorted, then bottom-up merges between two `str_alloc` buffers); LLVM keeps its builtin | sort | 0.018 | 0.083 | 0.029 |

dyn_dispatch by phase (ms, LLVM / native before / after): method-name mono 37 / 401 / 308, static-name 265 / 1523 / 219,
new-cls poly 16 / 777 / 97, callable-array 68 / 197 / 160.

Not done: a `ByteWriter` object. The by-ref string is the writer: `$out .= …` on a by-ref local string appends in place on
both backends (micro, 4 M appends: 82 ms LLVM, 88 ms native), while `$w->buf .= …` on an object property **copies the
whole buffer per append natively** (quadratic; did not finish in 2 min where LLVM takes 81 ms) — round 4 item. No
`#[Consumed]` / `#[Fresh]`: no measured copy needed one. A memo of escaped object keys (`array<string,string>` static)
was measured and dropped: slower than re-escaping 4-byte keys (a static array lookup natively costs more than the scan).
A string `===` against a literal still goes through `__nrt_cell_same` when the front end types one side as a cell (a
`?string` local, a native builtin's result): ~10 % of json_objects and most of the remaining dyn_dispatch compare cost;
the fixes above avoid it in the bodies, the root cause is native `Lower::cmp` (round 4).

**Where the rest is (profiles after).** json_objects 6.5×: the generic walker's cell traffic per member (`mixed` param
retain / drop, foreach key cells, `is_*` dispatch on a cell), `__mc_dtoa_scal` (Ryu in PHP, ~15 %), `__mc_public_object_vars`
building an array per object; LLVM's encoder is one IR pass with a tag switch. json_records / json 4.4–4.5×: the same
walk over assoc arrays. json_pretty 3.5×: the same. in_array_int 3.1×: four compares per trip, LLVM compares four lanes
per instruction (NEON); next is `ldp` pairs + vector compare, or a `memchr`-like word scan. implode_int 2.5×: the float
half (`__nrt_dtoa14` via snprintf-style formatting). sprintf 2.4×: libc `snprintf` per conversion plus the C format string
built per conversion; LLVM builds it at compile time. assoc_small / alloc_churn 2.5–2.9×: a string-keyed literal array is
built by `a_set_s` (hash insert) per key each iteration; LLVM copies a prebuilt hash template — ArrayRuntime / Lower work.

**Full `bench/cases` table, after** (default size; geomean **1.36×** over 57 cases, was 1.70× after round 2):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.032 | 0.092 | 2.88 | json_records | 0.209 | 0.947 | 4.53 |
| array | 0.091 | 0.060 | 0.66 | json_utf8 | 0.065 | 0.211 | 3.25 |
| assoc_small | 0.037 | 0.093 | 2.51 | json | 0.052 | 0.226 | 4.35 |
| assoc | 0.079 | 0.085 | 1.08 | ksort_asort | 0.017 | 0.017 | 1.00 |
| bcmath_big | 0.011 | 0.007 | 0.64 | loop | 0.070 | 0.095 | 1.36 |
| bcmath_money | 0.089 | 0.103 | 1.16 | mandelbrot | 0.040 | 0.040 | 1.00 |
| bcmath_number | 0.136 | 0.187 | 1.38 | mathf | 0.022 | 0.020 | 0.91 |
| closures | 0.035 | 0.015 | 0.43 | matmul | 0.015 | 0.009 | 0.60 |
| crc32 | 0.033 | 0.039 | 1.18 | nbody | 0.047 | 0.035 | 0.74 |
| dijkstra | 0.027 | 0.019 | 0.70 | nested_array_local | 0.014 | 0.016 | 1.14 |
| dyn_dispatch | 0.523 | 1.339 | 2.56 | net_bulk | 0.019 | 0.018 | 0.95 |
| explode | 0.052 | 0.076 | 1.46 | net_lines | 0.027 | 0.025 | 0.93 |
| fib | 0.142 | 0.156 | 1.10 | oop | 0.061 | 0.046 | 0.75 |
| fiber_pingpong | 0.037 | 0.051 | 1.38 | refslot | 0.010 | 0.006 | 0.60 |
| fiber_switch | 0.067 | 0.086 | 1.28 | sieve | 0.042 | 0.029 | 0.69 |
| foreach_assoc | 0.032 | 0.031 | 0.97 | sort | 0.017 | 0.028 | 1.65 |
| funcarr | 0.046 | 0.058 | 1.26 | spectralnorm | 0.023 | 0.029 | 1.26 |
| generator_yield | 0.030 | 0.046 | 1.53 | sprintf | 0.079 | 0.192 | 2.43 |
| htmlspecialchars | 0.101 | 0.136 | 1.35 | strcat | 0.106 | 0.074 | 0.70 |
| http_parse ¹ | 0.996 | 1.392 | 1.40 | strops | 0.025 | 0.027 | 1.08 |
| http_scale ¹ | 1.048 | 1.426 | 1.36 | throw_catch | 0.031 | 0.022 | 0.71 |
| implode_int | 0.025 | 0.063 | 2.52 | tokenize ¹ | 0.044 | 0.043 | 0.98 |
| in_array_int | 0.025 | 0.078 | 3.12 | typed_coerce | 0.718 | 0.843 | 1.17 |
| in_array | 0.073 | 0.079 | 1.08 | unset_churn | 0.008 | 0.006 | 0.75 |
| json_decode_object | 0.020 | 0.047 | 2.35 | variadic_pack | 0.050 | 0.059 | 1.18 |
| json_decode_records | 0.066 | 0.215 | 3.26 | wordcount | 0.022 | 0.032 | 1.45 |
| json_decode | 0.109 | 0.273 | 2.50 | json_escape_heavy | 0.026 | 0.041 | 1.58 |
| json_deep | 0.027 | 0.058 | 2.15 | json_objects | 0.089 | 0.575 | 6.46 |
| json_pretty | 0.021 | 0.073 | 3.48 | | | | |

¹ `@php-skip` (prelude-only classes / own timing lines): no php parity check; both backends agree. LLVM moved on some rows
since §40 (bcmath: trim is stdlib on both; net_*: host noise), so compare the × columns with care.

Migration rule: no function crossed it this round on both backends; none of the LLVM emitters can be deleted yet (json,
sort, sprintf, strcspn emitters beat the bodies over the `.o` boundary). Native switched bodies where it had none faster.

Found on the way, not filed (no user-level repro yet): a prelude function that stores its `string` parameter as a key
of a static array keeps memory it does not own natively when the caller's string is a loop temp (`new ("K$i")()` in a
loop): the block is reused for the next name, which then hits the stale row (four `native_refusals` cases went wrong with
the first version of step 6: `uninit_by_name_many_classes`, `dyn_method_leading_spread`, `dump_dispatch_many_classes`,
`erased_spread_method_call`). The memos now store a copy of the name (`str_from`); the same store from user code passes
(tried three shapes), so the root cause is in how the native caller hands a loop-arena / borrowed string to a prelude
callee — round 4 item 0.

Bug filed on the way: LLVM `strcspn($s, $m, $o, null)` answers 0 (the emitter reads an explicit null length as 0) —
repro `tests/aot/repro/wrong/strcspn_explicit_null_length.php`, issue #825.

**Round 4 plan, by expected gain.**
0. *Ownership of a string a native caller passes to a prelude callee that keeps it* (above): find the minimal repro, file
   it, fix it at the producer, then drop the `str_from` copies in `callables.php` / `reflection.php`.
1. *Native string `===` without cells*: `Lower::cmp` sends a string compare through `__nrt_cell_same` whenever one side is a
   cell-kinded string (`?string` local, builtin result); a nullable-string compare against a non-null literal is a null
   test + `strictStrCmp`. Shows in json, dyn_dispatch, sprintf profiles.
2. *Native property `.=` in place* (quadratic today): reserve on the property slot like a local; then a `ByteWriter` object
   becomes possible.
3. *json walker without cells*: split `__mc_json_put` by static type where the front end knows it (typed object properties:
   json_objects), a native `__mc_dtoa` (Ryu in LIR or the `__nrt_ftoa` path with shortest digits), object members read
   from the class layout instead of `(array)` + filter.
4. *in_array_int*: `ldp` + a 2-lane compare (or NEON) in the walk; *implode_int*: shortest-float digits in place.
5. *assoc_small / alloc_churn*: a string-keyed literal array copied from a prebuilt index template (LLVM's shape).
6. *sprintf*: parse the format once per call site when it is a literal (compile-time spec list), integer / `%.Nf`
   conversions without libc.
7. *dyn_dispatch method-name*: resolve `$o->$m()` to a thunk by (class id, name) directly instead of building `[$o, $m]`
   and re-parsing it (`__nat_dyn_vis` → `__nat_call_dyn` → `__nat_thunk_of`).
8. Leftovers from round 3's list not reached: indexed 8-byte `ld` / `st`, `bic`, the empty-string identity test `addr`
   pays, str_replace byte loop for short subjects, checked mode dropping a range on release; the native regalloc spilling
   loop-carried values when a call sits in the loop body (seen in the one-function escaper; split into size / fill as
   the workaround in PHP, the allocator is the root).

**Checks**: `tests/native/run.sh -P 4` 511 / 511 (+ `strspn_mask`, `trim_masks`, `walk_unroll`, `sort_int_raw`), also 511 / 511
with `MANTICORE_UNSAFE_CHECK=1`; `--arch x86_64 -k walk_unroll` passes; `tests/aot/run.sh -j 0 -k` json (37), sort (23), trim,
strspn, strcspn, printf (18), implode, in_array, bcmath, object_vars, float (65): all pass on LLVM; the AOT json / float /
trim / bcmath / callable / reflection cases also compiled natively and compared (no new failure). `bin/build` three times:
`bin/manticore` and `lib/manticore_stdlib.o` identical (`d89c24c0` / `c0c78041`). `native_refusals.sh --run` (on a host at load
~600–900 from another agent's runs): 2813 pass / 34 wrong of 2975; each wrong case rerun alone against the base sources:
four were this round's (the memo above, fixed after the run), the rest wrong on the base too.

## 42. The native-built compiler at LLVM speed: convert once, not per use (2026-11-25, `spike/native-conv`)

Question: why is the self-compile with `mc1` (§39) ~10× the user CPU of the LLVM-built compiler, and can it come within
~2×? Base: the merge `7f0494fd3` (`spike/native-selfhost` into `spike/native-backend`), verified first: `bin/build`
three times, gen1 == gen2 == gen3 (`72f2b870`), `tests/native/run.sh -P 4` 513 / 513.

**Answer: yes, 1.6×.** Two root causes, both an erased (cell-element) array meeting a typed one on every call; fixed
in the native lowering and in the shared front end, not at `src/` call sites.

### Measurements

macOS arm64, `--backend=native --no-cache -j 9 src`, `/usr/bin/time -l`, `NBE_TIME=1`, `MANTICORE_PHASE_TRACE=1`
(front end = the `native stdlib rounds` stamp); the host carried another agent's `-P 4` run part of the time, so user
CPU is the signal.

| compiler | wall | user | RSS | front end (wall) | inline loop (CPU, summed) |
|---|---|---|---|---|---|
| LLVM-built, base tree | 107 s | 220 s | 2.90 GB | 69 s | 25.6 s |
| `mc1`, base tree | 554 s | 2 149 s | 3.83 GB | 240 s | 2 300 s |
| LLVM-built, this tree | 93 s | 205 s | 2.96 GB | 63 s | 19.1 s |
| `mc1`, this tree | 147 s | 325 s | 3.99 GB | 97 s | 20.2 s |

`mc1` / LLVM-built on this tree: 1.59× user, 1.58× wall, 1.55× front end; the inline loop is at parity. One
intermediate run (the read-only fix below without its `MemoryOp_` case, which made it miss every real callee) measured
2 358 s user: no change, so the two fixes were measured together; the profiles attribute them.

### Profile (`sample`, before)

- Inline loop (a worker, 15 031 samples): 86 % under `EhVerify::check` — `__nrt_a_cellify` + `__nrt_a_copy` called from
  `check` (6 471 + 5 444) and `__nrt_a_claim` from `callLeaves` (915). `check(array $fns, ?array $leaves)` holds the
  whole program's leaves map in a cell (a `?array` param); handing it on to `callLeaves(LirOp, array $leaves)` was a
  bare-cell call site, which floors the param to `vec[cell]` (`InferTypes::callArgElemsAt`); every call op then
  cellified the typed `bool` map into a fresh cell-hinted copy (`LowerCells::cellArg`: "the callee reads its elements
  as cells") and the entry claim check walked that copy. Quadratic in the program.
- Front end (the parent, 30 s window in InferTypes #1, 23 165 samples): ~78 % in `InferTypes::scanCallSiteArrayElems`
  — `__nrt_a_typed` (8 535) and `__nrt_a_cellify` (6 169) called from it directly. It passes six maps by reference to
  `callArgElemsAt` per call site; the callee's params are docblock-typed (`array<string, bool>`, `array<string, Type>`)
  while the caller's locals were `vec[cell]` / `assoc[string, cell]`, so each call converted all six maps in
  (`refArg`: `__nrt_a_typed`) and back out (`refLoadBack`: `__nrt_a_cellify`). `scanByRefElemWiden` had widened the
  locals: the callee stores "foreign" elements (`true`, a `?Type` out of `$a->type->element`), and the rule assumed
  the callee is cloned to the caller's type — but a concrete-element param is never a Monomorphize dimension.
  The rest: `__nrt_cell_same` from `Type::unionWith` / `InferTypes::unionTypes` (5 %), `Walk::children`' typed
  conversion of each `children()` result (< 1 %).

### Fixes

| # | where | change |
|---|---|---|
| 1 | `LowerCells::cellArg`, `readsOnly` / `roWalk` | A cell argument into a user function's cell-element param no longer gets a cell-hinted copy when the callee only reads the param — element reads, isset, count, a by-value foreach (through its `__fe_subj_` temp); no write, no store elsewhere, no argument, return, reference, capture, `get_defined_vars` / `func_get_args` / `compact` / `extract`; the ownership plan's `MemoryOp_` bookkeeping is neutral. Native reads of a cell-element array go by the buffer's hint (§39), so the typed buffer is retained and passed; the entry claim check of a typed buffer is O(1). Memoized per callee and param. |
| 2 | `InferScans::widenIfForeign` | A by-ref argument to a param of a concrete element (not cell, not unknown, no shape) is not widened when the caller's element already equals the param's: the callee writes that representation (each store converted to the element), so the caller's buffer already speaks it. |
| 3 | `InferScans::scanByRefElemWiden`, `InferNodes::inferStoreLocal`, `Module::$inferByRefAdoptLocals` | A `[]`-built local (no param, no `@var`) handed by reference to such a param takes the param's type at its empty literal — the `@var` the binding does not spell — instead of cell elements. Kept on the module across InferTypes runs like `inferByRefCellElemLocals`. |

2 and 3 change the LLVM path's types too (the same locals are typed there); `tests/aot -k ref` (347) passes. A
repro's MIR (`byref_empty_local_adopts_param_type`): `$observed` (`@var array<string, T>`, the callee storing a
`?T`) `assoc[string, cell]` → `assoc[string, obj<T>]`; `$conflict = []` `vec[cell]` → `assoc[string, bool]`.

Tests: `tests/native` `cell_param_read_only_typed_buffer` (the `check` / `callLeaves` shape: 10.9 s → 5.6 s at 20 000
keys, php 5.5 s; the leaves-map repro 14 s → 3 ms), `byref_empty_local_adopts_param_type` (also in `tests/aot`).

### What remains

- Front end 1.55×: `__nrt_cell_same` (~24 % of the front end's samples after the fixes: `===` with a cell operand in
  `InferTypes::inferNode`, `InferAllocKind::traverse`, `Type::unionWith`, `walkLocalFacts`, `fpCallTypes`),
  `Flow\Forward::expr` converting its `assoc[string, cell]` result per node and `Walk::children` converting each
  `children()` (`vec[unknown]` from the overrides, which carry no `@return Node[]`), string-key lookups
  (`__nrt_a_find_str`).
- Fix 1 is a callee-side analysis; a callee that writes its param still gets the copy. The general remedy (cell-element
  writes that cellify a typed-hinted buffer lazily, so no boundary copies eagerly) needs every consumer that assumes a
  CELL hint audited.
- Fix 3 adopts the first concrete param a local is handed to; a local handed to two params of different element types
  converts at the other one, as before.

**Checks** (HEAD `78ee2406d` + these docs): `bin/build` three times, gen2 == gen3 (`afc5c88f`); `tests/native/run.sh -P 4`
515 / 515, and 515 / 515 with `MC=bin/mc1` (the compiler `mc1` builds); `tests/aot/run.sh -j 4 -k` ref (347), sort (23),
splice (8), push (4): all pass. **Not run**: `tools/native_refusals.sh --run` (started, stopped by the coordinator's
end-of-day call before its summary; baseline 2 817 pass / 28 wrong) — run it first next round, alone on the machine.

**Next**: the refusals tally; then the front end's `__nrt_cell_same` (find why those `===` operands are cells — NBE_MIR
of `InferAllocKind::traverse` shows `$k` a string, so the cell side is elsewhere in the body), `Flow\Forward::expr`'s
per-node `assoc[string, cell]` conversion, `@return` inheritance for `children()` overrides; the `array{…}|null`
element row (§27 / §39) was not attempted.

**Merged into the epic** (`8bc6a82ca`, 2026-11-26): `bin/build` three times, gen2 == gen3 (`545f1b47`, stdlib `585c760d`); `tests/native/run.sh -P 4` 519 / 519; `native_refusals.sh --run` alone on the host: 2819 pass / 28 wrong (base 2817 / 28).

## 43. The stdlib on an unsafe surface, round 4 (2026-11-26, `spike/native-unsafe4`)

Plan: §41's round 4 list, in order. Method as §41 (macOS arm64, shared host, best of 3 wall per case, native vs LLVM
compiled by the same compiler, outputs compared). "base" is the epic's compiler (`6c5d8262f`), re-measured on the same
host and day; §41's 1.36× geomean reads 1.37× there (dyn_dispatch and http_* re-run past a harness cap).

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 0. `new $c(…)` / `$o->{$expr}()`: a name the native resolver memoizes is heap, not loop arena (`InferAllocKind::nameKept`, native only); `new $c($arg)`'s arguments escape on both backends (the constructor may keep one: an LLVM bug too, `K2 u2` for `K0 t0`); the `str_from` copies in `callables.php` / `reflection.php` dropped (`7563588c8`, `f09734d29`) | `new_dyn_loop_name_and_arg_kept` (aot) | wrong (args) | wrong (memo) | pass / pass |
| 1. string `===` without `__nrt_cell_same`: a string against a literal or against a string cell (tag PTR) compares bytes (`__nrt_str_eq`); a null string (Runtime::NULL_STR or a never-written 0), a reference, another kind go to the helper boxed (`0f56b0a4d`, `71532d6c3`) | json_objects / json_records / bcmath_number / htmlspecialchars / sprintf | 89 / 210 / 133 / 99 / 81 ms | 584 / 934 / 181 / 133 / 193 | 506 / 855 / 138 / 118 / 179 |
| 2. `$o->s .= …` on a plain string slot appends in place (`Lower::propSelfAppend`: parts first, as php reads the slot after the right-hand side; `reserve` on the slot; a borrowed part that is the slot's own string is counted so `reserve` copies) (`75d89ebfc`) | micro, 12 M bytes in 8 M appends | 0.25 s | did not finish (quadratic) | 0.19 s |
| 5. string-keyed literal arrays (distinct non-numeric literal keys) written entry by entry, no find-then-push per key; the index is built by the first lookup that wants one (`9a246612d`) | assoc_small / alloc_churn | 41 / 37 | 90 / 89 | 56 / 44 |
| 3a. json: a short decimal (`m / 10^k == f`, m < 2^52, 1e-4 <= abs < 1e15) formatted without Ryu (`__mc_dtoa_dec`; fuzzed against php's `json_encode`, 3 M values, 0 diffs) | micro, json of 100 k floats × 20 | 0.23 s | 0.43 | 0.32 |
| 3b. json: an object's keys escaped once per class (`__mc_json_obj_keyed`, kept while the escaping flags are the defaults; the object's keys checked against the class's first), the recursion bookkeeping (`static $open` set / unset per container) only where a cycle can change the answer (`__mc_json_track`: depth >= 32, PARTIAL_OUTPUT, or a depth limit <= 64) (`63f4c7c56`) | json_objects / json_records / json / json_pretty | 89 / 212 / 54 / 24 | 506 / 855 / 205 / 74 | 437 / 782 / 174 / 63 |
| 3c. native `(array)` / property view of an object writes its entries in place (no `set_s` per property) (`343f5fdb7`) | (in 3b's numbers: the get-hook-correct view through `__mc_public_object_vars` cost 416 → 493 before it) | | | |
| 7. `$o->$m(args)`: `__nat_call_meth(o, m, scope, argc, argv)` calls a public method by its row's thunk (one memo lookup, no `[$o, $m]` array, no second lookup in `__nat_thunk_of`); the rest as before through `__nat_dyn_vis` + `__nat_call_dyn`; a backtrace hop like `__nat_call_dyn` (`c01e17b94`) | dyn_dispatch method-name mono / whole case | 36 / 498 ms | 285 / 1346 | 78 / 867 |
| 6. sprintf `%d` / `%s` with at most a width, sign, zero / space pad: formatted in PHP, no C format string, no snprintf (`a0c4fd1a3`) | sprintf | 81 | 179 | 150 |

Not done this round: 4 (NEON / `ldp` in the walks: the encoder has neither vector registers nor `ccmp`; the 4-way
unrolled scalar walk is 4.5 instructions per element against LLVM's vector compare, in_array_int 2.8×; implode_int's
float half stays `dtoa14` + its strip loop), sprintf's per-site parsed format (6 proper), 8 (leftovers). A `ByteWriter`
object was not added: one user (json) and it now writes through the by-ref string.

**Full `bench/cases`, after** (geomean **1.29×** over 57 cases; base 1.37×):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.037 | 0.044 | 1.19 | json_objects | 0.089 | 0.439 | 4.93 |
| array | 0.090 | 0.064 | 0.71 | json_pretty | 0.024 | 0.063 | 2.62 |
| assoc_small | 0.041 | 0.056 | 1.37 | json_records | 0.212 | 0.782 | 3.69 |
| assoc | 0.071 | 0.082 | 1.15 | json_utf8 | 0.065 | 0.192 | 2.95 |
| bcmath_big | 0.014 | 0.012 | 0.86 | json | 0.054 | 0.174 | 3.22 |
| bcmath_money | 0.086 | 0.087 | 1.01 | ksort_asort | 0.018 | 0.020 | 1.11 |
| bcmath_number | 0.133 | 0.144 | 1.08 | loop | 0.070 | 0.097 | 1.39 |
| closures | 0.036 | 0.015 | 0.42 | mandelbrot | 0.042 | 0.042 | 1.00 |
| crc32 | 0.034 | 0.040 | 1.18 | mathf | 0.024 | 0.023 | 0.96 |
| dijkstra | 0.029 | 0.021 | 0.72 | matmul | 0.017 | 0.011 | 0.65 |
| dyn_dispatch | 0.498 | 0.867 | 1.74 | nbody | 0.049 | 0.037 | 0.76 |
| explode | 0.052 | 0.076 | 1.46 | nested_array_local | 0.018 | 0.017 | 0.94 |
| fib | 0.138 | 0.153 | 1.11 | net_bulk | 0.019 | 0.021 | 1.11 |
| fiber_pingpong | 0.039 | 0.053 | 1.36 | net_lines | 0.025 | 0.026 | 1.04 |
| fiber_switch | 0.067 | 0.084 | 1.25 | oop | 0.063 | 0.047 | 0.75 |
| foreach_assoc | 0.033 | 0.032 | 0.97 | refslot | 0.013 | 0.009 | 0.69 |
| funcarr | 0.046 | 0.058 | 1.26 | sieve | 0.044 | 0.032 | 0.73 |
| generator_yield | 0.031 | 0.047 | 1.52 | sort | 0.020 | 0.031 | 1.55 |
| htmlspecialchars | 0.099 | 0.121 | 1.22 | spectralnorm | 0.024 | 0.031 | 1.29 |
| http_parse ¹ | 0.961 | 1.245 | 1.30 | sprintf | 0.081 | 0.150 | 1.85 |
| http_scale ¹ | 0.997 | 1.251 | 1.25 | strcat | 0.107 | 0.076 | 0.71 |
| implode_int | 0.026 | 0.063 | 2.42 | strops | 0.026 | 0.029 | 1.12 |
| in_array_int | 0.027 | 0.076 | 2.81 | throw_catch | 0.033 | 0.025 | 0.76 |
| in_array | 0.072 | 0.077 | 1.07 | tokenize ¹ | 0.047 | 0.046 | 0.98 |
| json_decode_object | 0.021 | 0.045 | 2.14 | typed_coerce | 0.714 | 0.853 | 1.19 |
| json_decode_records | 0.065 | 0.199 | 3.06 | unset_churn | 0.010 | 0.010 | 1.00 |
| json_decode | 0.105 | 0.262 | 2.50 | variadic_pack | 0.052 | 0.061 | 1.17 |
| json_deep | 0.028 | 0.060 | 2.14 | wordcount | 0.025 | 0.035 | 1.40 |
| json_escape_heavy | 0.028 | 0.043 | 1.54 | | | | |

¹ `@php-skip` / own timing lines: no php parity check; both backends agree.

**Self-compile** (gaps.md 7c; `--backend=native --no-cache -j 9 src`, `/usr/bin/time -l`, back to back; host load 5–9 from other sessions):

| compiler | wall | user | peak RSS |
|---|---|---|---|
| LLVM-built (`bin/manticore`, this tree) | 88 s | 197 s | 2.78 GB |
| `mc1` (built by it with `--backend=native`) | 108 s | 211 s | 3.85 GB |

`mc1` / LLVM-built: **1.07× user** (§42: 1.59×), 1.22× wall, 1.38× RSS. Step 1 is most of it: the front end's
`__nrt_cell_same` share (§42: ~24 %) was `$n->kind === Node::KIND_*`, a string against a class constant the front end
folds to a string literal, which went through the boxed helper. RSS is the remaining gap (cell-element arrays and the
native allocator's free lists); not looked at this round.

**What remains** (by expected gain): json decode (2.1–3.1×) and the generic json walker over arrays (records 3.7×: a
`mixed` per member, cell retain / drop, `is_*` dispatch on a cell); NEON + `ccmp` in the encoder for the scans
(in_array_int 2.8×) and implode_int's float half (2.4×); sprintf's per-site parsed format (1.85×); dyn_dispatch's
callable-array / call_user_func / static-name rows (the thunk lookup through nested static memos); the native
regalloc spilling loop-carried values around calls; mc1's RSS.

**Checks** (HEAD `a0c4fd1a3` + these docs): `bin/build` three times, gen2 == gen3 (`58db78aa`, stdlib `335f2f69`);
`tests/native/run.sh -P 4` 523 / 523 (+ `str_same_cell`, `prop_self_append`, `assoc_lit_template` (NBE_CHECK),
`json_obj_keys_cache`), also 523 / 523 with `MANTICORE_UNSAFE_CHECK=1`; `tests/aot/run.sh -j 4 -k` (LLVM) new_dyn (14),
dyn_ (93), append (25), concat (9), json (37), float (65), array_lit (10), literal (37), printf (18), format (10),
str (312), object_vars (10), hook (12), cast (45), uninit_by_name (1): all pass; `new_dyn_loop_name_and_arg_kept` added
(LLVM was wrong on the constructor argument). `native_refusals.sh --run` alone on the host: **2820 pass / 28 wrong** of
2977 (baseline 2819 / 28); every wrong case seen in the subsets this round was rerun against the base compiler and is
wrong there too.

## 44. The native-built compiler's memory and wall (2026-11-26, `spike/native-mem`)

Question: why does `mc1` (the compiler the native backend builds) need 1.38× the memory and 1.22× the wall of the
LLVM-built compiler at ~equal CPU on the self-compile (§43), and can both come within ~1.10? Base: the epic at
`c873a5838`.

### Measurements

macOS arm64, `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, `MANTICORE_PHASE_TRACE=1`, the
two compilers back to back on a shared host (load 6–14). "RSS" is `maximum resident set size`, "footprint" the
`peak memory footprint` (dirty memory, compressed pages included; under memory pressure the RSS of a process that
dirtied more than the other can read the same, so the footprint is the honest memory figure). Per-process RSS was
sampled every second over the tree (parent + forked workers).

| tree | compiler | wall | user | RSS | footprint | front end (wall) |
|---|---|---|---|---|---|---|
| base | LLVM-built | 87.9 s | 201.6 s | 2.74 GB | 2.96 GB | 53.0 s |
| base | `mc1` | 106.4 s | 216.1 s | 2.73 GB | 3.76 GB | 63.6 s |
| final | LLVM-built (2 runs) | 93.9 / 93.9 s | 206.8 / 210.0 s | 2.57 / 2.84 GB | 2.94 / 2.96 GB | 59.6 / 59.0 s |
| final | `mc1` (2 runs) | 106.5 / 103.3 s | 215.2 / 212.9 s | 2.25 / 2.25 GB | 2.12 / 2.13 GB | 65.4 / 63.3 s |
| final | `mc2` (built by `mc1`) | 105.5 s | 214.0 s | 2.26 GB | 2.13 GB | 64.7 s |

`mc1` / LLVM-built, final tree (best of two each): **footprint 0.72×**, RSS 0.79×, user CPU 1.03×, **wall 1.10×**
(1.13× on the first pair). Base: footprint 1.27×, wall 1.21×. The forked workers are equal on both (9 × 0.35–0.65 GB,
copy-on-write of the parent; the inline loop's user CPU 86 s vs 92 s); the gap was the parent.

### Memory: one nullable array re-typed a recursive group, and every node kept a converted copy

The parent's RSS by phase showed it: `OwnershipFlow` added 1.57 GB in `mc1` (0.17 GB LLVM-built), which the lowering
then reused. `malloc_history` (`MallocStackLogging=lite`) snapshots before and after the pass: 1.40 GB of live blocks
allocated by `Flow\Forward::expr`, 1.23 GB of them by `__nrt_a_typed`. `Forward::expr`, `ternary`, `seq`, `stmt`,
`ifStmt`, … (`@param` / `@return array<string, int>`) were typed `assoc[string, cell]` in `mc1`'s source: `tryCatch`
does `$catchIn = \array_pop($this->thrAcc)` (a list of states), which is a CELL natively (an empty pop answers php's
NULL and natively `[]` is the null buffer, so `InferCalls` keeps it boxed); `$cin` (a state or that cell) handed to
`seq` was a bare-cell call site, and `InferTypes::callArgElemsAt` floors the parameter to cell elements for one; the
floor ran around the recursion. Each typed caller then converted its `assoc[string, int]` state into a cell copy per
call, and `note()` kept one copy per MIR node (`$this->before[id] = $s`) where the LLVM-built compiler shares one
buffer. The LLVM backend types `array_pop` of an array element as the element, so the LLVM-built compiler never saw
the floor.

Fix (`2ec556aab`): natively a bare cell argument does not floor a docblock element claim (`Param::$docElemClaim`, by
value): the native call converts the cell's array to the claimed class at the site (`LowerCells::cellArg`, a TypeError
when it breaks the claim, php's on null), so the claim stands for every typed site. Test `claim_cell_site_keeps_typed`
(the shape above, 5 000 keys × 2 000 recorded states): 267 MB → flat (< 1 MB growth), TypeError on null.

### Wall: the serial parts, ~1.1–1.5× slower code

With memory settled the wall gap is the parent's serial code, spread over every phase (front end +5.8 s of 59.6 s; the
stdlib index 2.1 → 3.3 s, stdlib rounds 3.4 → 4.8 s, `eh tolerate + strip` 0.9 → 1.9 s, `eh leaves` 1.4 → 2.0 s, the
inline graph 2.2 → 3.0 s). Profiles of the front end (`sample`, 40 s, both compilers) agree on the shape; the native
excess was:

| what | share before | fix (`00d0672d0`) |
|---|---|---|
| virtual dispatch over > 4 classes: an inline binary search over the sorted shape table (`Walk::children` over 72 `Node` classes, 2 801 self samples against 1 690 for LLVM's table) | 9 % | a table indexed by `cid - min` when the ids are dense (span ≤ 4n + 16), 0 in a hole as a search miss answers; the sorted table and `__nrt_find` otherwise |
| `__nrt_a_find_str` calling `__nrt_str_eq` (+ `memcmp`) for every string entry of a small (< 8) table | ~4 % | the lengths compared inline first |
| `__nrt_canon_int` called by every string-key get / set / has / unset | 2 % | an empty key or one opening with a byte above `'9'` (an identifier) skips the call |

Left: `__nrt_a_typed` from `Walk::children` (3.7 %): four `children()` overrides return `vec[cell]` because the
`Node[]` properties they read (`Block::$stmts`, the arms' bodies, `TryCatch_`'s) are cell-element in the compiler's own
types (both backends): `InferScans::scanCellElemProps` widens `Block::$stmts` from a whole-property store of a
cell-element list in `OwnershipFlow::finish` (`$body->stmts = $list`); renaming the reused locals there (`$op` as a
`MemoryOp_` and as a string, foreach variables) did not remove it, and its first-scan source was not found this round.
A native `array_values` that keeps the element type (Monomorphize clones the stdlib body natively instead of the LLVM
builtin's cell list) was tried and dropped: it did not reach `Block::$stmts` and exposed #826 in `sort_int_raw`.

### Scaling guard (gaps.md 7c b)

`tests/native/scaling.sh` (run at the end of a full host `tests/native/run.sh`; `NBE_SCALING=0` skips it,
`SCALE_N` sizes it): a generated program of N/2, N and 2N classes + functions (props, constructor, array / string
methods, a call each), `--backend=native --no-cache`, best of two per size; growth = (cost(2N) − cost(N)) / (cost(N) −
cost(N/2)), 2 for a linear compile, 4 for a quadratic one; fails above 2.6 for CPU time or peak RSS. N = 240: ~35 s,
measured 2.15–2.45 CPU, 2.07–2.16 RSS (N = 480: 2.05 / 1.99). Checked with a fake compiler adding CPU quadratic in
the input lines: 3.31, FAIL. N = 120 was too small for RSS (allocator steps: 2.54–2.72).

### Bugs filed

- #826 (native): `array_sum` over an int list whose sum overflows wraps instead of promoting to float
  (`tests/aot/repro/wrong/native_array_sum_int_overflow_wraps.php`).
- #827 (native self-host): the LLVM-built compiler and `mc1` disagree on `LirOp::__construct`'s `@param list<int> $srcs`
  on the self-compile (`vec[int]` vs `vec[cell]`, from lowering on; small programs agree) — the whole `mc1` / `mc2`
  difference below. Present at the base `c873a5838` too.

### The full `mc1` check (final tree, `2062c1647` + these docs)

- (a) **Fixpoint**: `mc2` (built by `mc1`) and `mc3` (built by `mc2`) have identical sections; the files differ in 49
  bytes: the 16 of `LC_UUID` and 33 in the code signature (its identifier is the output name).
- (b) `MC=bin/mc1 bash tests/native/run.sh -P 4`: **524 / 524**, scaling ok (CPU 2.58, RSS 2.22: the CPU figure is near the 2.6 bar under `mc1`; N = 480 reads 2.05 on the LLVM-built compiler, so a flaky red there is the small N, not a quadratic).
- (c) `mc1`'s self-compile output (`mc2`) against the LLVM-built compiler's (`mc1`): 614 functions of 19 717 differ in
  size, `__text` −147 168 B, `__TEXT,__const` +22 032 B, `__unwind_info` +72 B, all in `Compile\Native\*`. Not only
  §39's #824 bytes: the cause is #827 (`LirOp::$srcs` cell-typed under `mc1`; every `new LirOp(…, [], …)` lowers
  differently). Both outputs are deterministic (two runs each, per-function sizes identical) and work (`mc2` passes as
  a compiler, (a)); the same 614-function difference reproduces at the base. Filed, not fixed (out of this round's
  scope; the type differs from lowering on, its source not found).
- (d) The self-compile pair: the table above (wall 1.10–1.13×, user 1.03×, footprint 0.72×, RSS 0.79×).

**Checks**: `bin/build` four times after the last compiler change, gen1 == gen2 == gen3 == gen4 (`7ddf3576`, stdlib
`33f822e6`); `tests/native/run.sh -P 4` 524 / 524 + scaling ok (2.41 / 2.16); `native_refusals.sh --run` alone on the host: **2820 pass / 28 wrong** of 2977 (baseline 2820 / 28; a first run read 2819 / 29, the second with `--keep` 2820 / 28: one timing-sensitive case under host load). tests/aot (LLVM) was
not run: every change is native-only (`CompileArgs::$backend === 'native'` in the front end, `Compile\Native\*`).

**Next** (by expected gain): the serial native code of the parent (~10 % of wall: the stdlib index, stdlib rounds,
eh strip, inline graph run 1.3–2× slower than LLVM's code — the optimizer / allocator rounds of gaps.md item 8);
`Block::$stmts`' cell elements (find the first-scan store in `OwnershipFlow::finish`); #827; #826.

## 45. Codegen quality and runtime tails, round 5 (2026-11-26, `spike/native-codegen`)

Plan: gaps.md items 8 / 9 (native within ~10 % of LLVM `-O2` on runtime and on the self-compile wall), the
round-4 leftovers, #826, #827. Base: the epic at `1c4dc0392`. Method as §43 (macOS arm64, shared host, best of 5
wall per case through a PHP `hrtime` wrapper — `/usr/bin/time -p` rounds to 10 ms, too coarse for these cases —
native vs LLVM `-O2` built by the same compiler, outputs compared; the cases printing their own timing lines differ
by those lines only). Host noise between two runs of the same binaries: ±3 % per case, ~1 % on the geomean.

### What was measured first

- **Allocator.** `RangeScan` already was a linear scan over exact live ranges with lifetime holes; a value live
  across a call could only take x19–x27 (x86_64: rbx, r12–r14; no callee-saved xmm), and with none free the
  interval ending last was evicted or the value spilled whole-interval. The bench cases' hot loops hold few
  values: a static count of `sp`-relative loads / stores in the native binaries was 0.1–5 % of the instructions,
  mostly prologue / outgoing-argument traffic. The fix below measured within noise on `bench/cases` (native
  geomean 0.976× of before while the LLVM column moved 0.968× on the same re-run: no signal).
- **loop (1.35×)** is not the allocator: the body is 11 instructions, the excess is the overflow checks on
  `$acc * 3 + ($i & 7)` that LLVM drops by value range (it knows `$argc` is an int32 and `& 0x3FFFFFFF` bounds the
  loop-carried value; it also strength-reduces `* 3`). Native has no range analysis on loop-carried values.
- **The json family is most of the geomean gap**: by log ratio the ten json cases sum to ~9.8 of the ~12.2 total
  (57 cases at 1.24×). A json_records profile is flat — `__mc_json_obj` (key loop), `memmove` / `memcpy` stubs
  (short appends), key escaping per record (`__mc_json_esc_into` + `esc_size`), cell retain / drop per member,
  loop-arena enter / leave per call. LLVM's encoder is an IR emitter with a tag switch; the PHP walker cannot
  reach it by local fixes. A native LIR encoder (the `ArrayRuntime` walk with a tag switch, ints / floats
  formatted into the buffer, object members through the class's key cache) is the next lever — not built here.
- **sprintf** (200 k `"%05d-%.2f-%s"`): 21 % `__mc_format`'s own scan, ~15 % the argument pack (cell drop / string
  release per argument), the rest libc's `snprintf` for `%.2f` (LLVM pays it too).

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. regalloc: spill choice by cost (uses + defs, 8^loop depth from layout back edges) instead of furthest end; a value live across calls with no callee-saved register free takes a free caller-saved one, stored to its slot before each call it crosses and reloaded after, when those calls cost less than a reload per use (`Alloc::$save`, both Isels) (`cfa150cf5`) | `bench/cases` native geomean | — | 1.000 | 0.976 (noise: LLVM column 0.968 on the same re-run) |
| 2. #826: `array_sum` / `array_product` over an int list go on in float after an overflow (the prelude body catches the checked op's `ArithmeticError`, then `(float)` partial + the rest); native's wrapping inline int sum dropped (`123c47f1c`) | repro | ArithmeticError | `int(-67000202)` | `float(-66998272)` (php) |
| 3. #827: no LLVM prologue copy of a cell-typed array param (`VecCopyOnAssign::paramCopiedOnEntry`) (`d29f7444d`) | `mc1` vs LLVM-built output | | 614 functions differ | see the `mc1` check |
| 4. sprintf / printf with a literal format parsed at compile time (`LowerBuiltins::formatSite`: literal runs + `__mc_fmt_d` / `__mc_fmt_f` / the string / the engine on one spec) (`4dd34db08`) | sprintf | 0.082 | 0.151 | **0.066** |
| 5. LIR `eqany` (arm64 `cmp` + `ccmp #4, ne` chain + `cset`; x86_64 `cmp` / `sete` / `or`): the int-list walk tests four words per branch (`8f065b953`) | in_array_int | 0.026 | 0.077 | **0.041** |

**#827, the root cause.** Hashes of every function's MIR after each pass, under the LLVM-built compiler and under
`mc1`, first differ after `InferTypes #1` (70 functions; `LowerFromAst` .. `DeadStore` identical). `MANTICORE_STATS`
named the step: `rescan byref_elem_second fns=0` under the LLVM-built compiler, `fns=21181` under `mc1`. The call
is `inferFunctionsForScope($module, 'byref_elem_second')` — `?array $only = null` omitted, with an
`@param array<string, bool>|null $only` docblock and `$only[$u] = true` in the body. The param lowers to a cell; the
LLVM prologue copied it anyway as an array param the body writes (`paramCopiedOnEntry`): the null cell's payload
became an empty array stored back untagged, `$only !== null` held, and the rescan selected nothing. `mc1` ran the
source as written. Small form (`tests/aot/cases/nullable_array_param_doc_default_null.php`): the LLVM build printed
`r1:arr1 … other:arr1 r3:arr1`, php `r1:null … other:null r3:null`. A cell param's writes already separate
through the cell COW after the entry retain (OwnershipFlow never owned a cell copy, so the copy also leaked).
With the rescan running under both compilers, the one `vec[cell]` literal handed to `LirOp::__construct`'s
`list<int> $srcs` (the new `eqany` sources, built from a closure's untyped `array $ws`) floored the param for the
whole compiler; that literal is typed `list<int>` now. The fix needs a generation to take effect in the compiler
itself (a compiler built by a buggy one still skips the rescan): `bin/build` twice.

**Not done:** general LICM / GVN / SCCP beyond the existing `LocalOpt` (const-prop, local CSE, strength), `Gcse`,
`Licm` (constants / addresses in call-free loops): no profile pointed at a missing redundancy elimination; the
measurable code-quality gaps were the overflow checks (needs value ranges on loop-carried values), the json walker
and libc formatting. NEON was not added: the `ccmp` chain took in_array_int from 2.87× to 1.54× without vector
registers in the encoder. implode_int's float half (2.4×) and json decode are untouched.

**Full `bench/cases`, after** (geomean **1.22×** over 57 cases; base re-measured the same day **1.24×**):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.035 | 0.046 | 1.30 | json_decode_records | 0.066 | 0.190 | 2.90 |
| array | 0.094 | 0.063 | 0.67 | json_decode | 0.105 | 0.249 | 2.36 |
| assoc_small | 0.044 | 0.046 | 1.06 | json_deep | 0.029 | 0.061 | 2.12 |
| assoc | 0.075 | 0.081 | 1.09 | json_escape_heavy | 0.029 | 0.043 | 1.49 |
| bcmath_big | 0.012 | 0.010 | 0.79 | json_objects | 0.090 | 0.429 | 4.77 |
| bcmath_money | 0.091 | 0.088 | 0.96 | json_pretty | 0.025 | 0.065 | 2.56 |
| bcmath_number | 0.134 | 0.152 | 1.13 | json_records | 0.212 | 0.785 | 3.70 |
| closures | 0.036 | 0.015 | 0.41 | json_utf8 | 0.065 | 0.190 | 2.91 |
| crc32 | 0.035 | 0.040 | 1.15 | json | 0.054 | 0.172 | 3.21 |
| dijkstra | 0.028 | 0.020 | 0.71 | ksort_asort | 0.019 | 0.019 | 0.99 |
| dyn_dispatch | 0.498 | 0.832 | 1.67 | loop | 0.076 | 0.102 | 1.34 |
| explode | 0.053 | 0.075 | 1.42 | mandelbrot | 0.043 | 0.041 | 0.97 |
| fib | 0.139 | 0.153 | 1.11 | mathf | 0.025 | 0.023 | 0.94 |
| fiber_pingpong | 0.040 | 0.052 | 1.32 | matmul | 0.018 | 0.011 | 0.63 |
| fiber_switch | 0.067 | 0.083 | 1.24 | nbody | 0.050 | 0.039 | 0.78 |
| foreach_assoc | 0.033 | 0.032 | 0.99 | nested_array_local | 0.018 | 0.020 | 1.09 |
| funcarr | 0.046 | 0.058 | 1.25 | net_bulk | 0.020 | 0.020 | 1.03 |
| generator_yield | 0.031 | 0.048 | 1.54 | net_lines | 0.031 | 0.028 | 0.92 |
| htmlspecialchars | 0.100 | 0.121 | 1.21 | oop | 0.064 | 0.048 | 0.75 |
| http_parse ¹ | 0.958 | 1.204 | 1.26 | refslot | 0.013 | 0.010 | 0.75 |
| http_scale ¹ | 1.001 | 1.228 | 1.23 | sieve | 0.044 | 0.033 | 0.75 |
| implode_int | 0.026 | 0.062 | 2.42 | sort | 0.020 | 0.030 | 1.51 |
| in_array_int | 0.026 | 0.041 | 1.54 | spectralnorm | 0.026 | 0.032 | 1.22 |
| in_array | 0.073 | 0.078 | 1.06 | sprintf | 0.082 | 0.066 | 0.80 |
| json_decode_object | 0.021 | 0.043 | 2.01 | strcat | 0.108 | 0.076 | 0.70 |
| strops | 0.026 | 0.028 | 1.05 | throw_catch | 0.037 | 0.025 | 0.69 |
| tokenize ¹ | 0.046 | 0.045 | 0.96 | typed_coerce | 0.720 | 0.856 | 1.19 |
| unset_churn | 0.011 | 0.010 | 0.84 | variadic_pack | 0.054 | 0.061 | 1.13 |
| wordcount | 0.025 | 0.028 | 1.10 | | | | |

¹ own timing lines: no php parity check; both backends agree.

**Self-compile** (gaps.md 7c; `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, back to back,
two runs each, final tree `8f065b953`):

| compiler | wall | user | peak RSS | footprint |
|---|---|---|---|---|
| LLVM-built (`bin/manticore`) | 95.5 / 94.3 s | 213.3 / 211.2 s | 2.57 / 2.83 GB | 2.78 / 2.71 GB |
| `mc1` (built by it, native) | 105.0 / 102.6 s | 216.6 / 212.6 s | 2.26 / 2.26 GB | 2.13 / 2.13 GB |

`mc1` / LLVM-built: **wall 1.09×** (§44: 1.10–1.13×), user 1.01×, footprint 0.77×. Both front ends now run the
`byref_elem_second` rescan over the whole module (~0.9 s: the LLVM-built compiler skipped it before #827's fix,
which also costs it that second). The parent's serial code is still the wall gap; the allocator change did not
move it measurably.

**The `mc1` check** (final tree): (a) `mc2` (built by `mc1`) and `mc3` (built by `mc2`) differ in 49 bytes
(`LC_UUID` and the signature). (c) `mc1`'s output (`mc2`) against the LLVM-built compiler's (`mc1`): `__text`
identical in size (116 347 728 B; §44: 614 functions differed, −147 KB) — #827 is gone. `__TEXT,__const` differs
by +528 B (= 33 rows of 16 B), the first difference in a closure's cycle-collector table (`nrt_cct_clo_25`: 1 row
under the LLVM-built compiler, 2 under `mc1`). `LowerCycles::ccClosureRows` adds an object row when `ccTargets()`
(`?string[]`, null = any class) `!== []` — the shape of #824 (natively a null `?array` and `[]` compare equal),
open; not confirmed nor fixed this round. (b) `MC=bin/mc1 tests/native/run.sh -P 4`: see Checks.

**Checks** (HEAD `8f065b953` + these docs): `bin/build` three times after the last compiler change, gen1 == gen2 ==
gen3 (`b6eb252e`, stdlib `5fa050da`); `tests/native/run.sh -P 4` 528 / 528 + scaling ok (2.41 / 1.85; new cases
`regalloc_split_calls`, `sprintf_literal_site`, `in_array_quad`, `array_sum_int_overflow_promotes`);
`MC=bin/mc1 tests/native/run.sh -P 4` 528 / 528, scaling ok (2.17 / 2.26); `tests/aot/run.sh -j 4..6 -k` (LLVM)
array_sum (2), sprintf (13), printf (18), format (10), in_array (7), nullable (22), default_null (2), param (171),
copy (14), cow (10), mixed (84), cell_ (133): all pass; new `nullable_array_param_doc_default_null` (LLVM printed
`arr1` for the omitted / null arguments before the fix). `native_refusals.sh --run` alone on the host: **2822 pass /
28 wrong** (baseline 2820 / 28).

**What remains** (by expected gain): a native LIR json encoder and decoder (json ≈ 80 % of the remaining runtime
log gap); value ranges on loop-carried ints (overflow checks: loop 1.34×); the parent's serial code for the
self-compile wall (1.09×) — profile `mc1`'s front end phase by phase again now that the two compilers compute the
same thing; #824 (null `?array` vs `[]` natively; the last `mc1` / LLVM-built output difference); implode_int's
floats; dyn_dispatch's callable-array / static-name rows.

## 46. Runtime round 6: json in LIR, value ranges, short floats (2026-11-26, `spike/native-json`)

Plan: gaps.md items 8 / 9 (native runtime within ~10 % of LLVM `-O2`), §45's list: json first (≈ 80 % of the log gap),
value ranges for the overflow checks (`loop`), implode_int's floats, dyn_dispatch. Base: the epic at `8614b1df2`. Method
as §45 (macOS arm64, shared host, best of 5 wall per case through a PHP `hrtime` wrapper, native vs LLVM `-O2` built by
the same compiler, outputs compared); "base" re-measured the same day with the epic's compiler.

### What was measured first

json_records natively (profile of the base): flat over the PHP walker — `__mc_json_obj` (key loop),
`__mc_json_esc_into` / `esc_size` per key and value, memmove stubs for short appends, `__mc_dtoa_dec` (a `(string)$m`,
`substr`, concat per float), cell retain / drop per member, loop-arena enter / leave per call, `array_is_list`. No local
fix reaches LLVM's encoder (one IR pass with a tag switch); the walk itself had to leave PHP. The decoder (json_decode*)
spent its time in `$this->src[$this->pos]` one-byte strings (their release was the top symbol), property traffic for
`pos`, `skipWs`, and the per-key `set_s`.

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. json_encode: a LIR walker (`JsonRuntime`, builtin `__mc_json_walk` from `__mc_json_enc`): one buffer passed and handed back by every helper (`reserve` on growth, length in its header), dispatch by element hint / cell tag, ints written in place, `true` / `false` / `null` / punctuation as one word store, list-or-object decided on the buffer (packed, or keys 0..n-1), JSON_PRETTY_PRINT / FORCE_OBJECT in LIR; strings: 8 bytes per trip (SWAR: no control, no byte >= 0x7F, no `"` `/` `\`), else one pass with `\x` / `\u00xx` / well-formed UTF-8 → `\uXXXX` or raw (UNESCAPED_UNICODE / LINE_TERMINATORS / SLASHES), malformed UTF-8 and the JSON_HEX_* flags to the stdlib escaper; floats: the short-decimal path in LIR, the rest `__mc_json_float`; objects: `__mc_json_props` answers the `(array)` view (read through the hooks) or the JsonSerializable / `Ds\JsonNumber` text, the view walked as `{…}` with its NUL-led (non-public) keys skipped; a big int, a reference past depth 32 and every container at depth >= 32 go to `__mc_json_enc` (its recursion check); no walk under NUMERIC_CHECK, PARTIAL_OUTPUT_ON_ERROR or a depth limit <= 64 (`916edd063`) | json_records / json_objects / json / json_pretty / json_utf8 / json_escape_heavy | 210 / 89 / 54 / 22 / 65 / 28 ms | 793 / 424 / 172 / 62 / 190 / 42 | 206 / 144 / 62 / 22 / 63 / 17 |
| 2. json_decode: a LIR decoder (builtins `__mc_json_dec` / `__mc_json_dec_ok`, flags 0 / OBJECT_AS_ARRAY / THROW_ON_ERROR): position in a bss word between helpers, whitespace by a 4-way `eqany`, string literals scanned once for the closing quote (no escape and no byte >= 0x80: one `memcpy`), escapes and `\uXXXX` / surrogate pairs decoded, raw UTF-8 checked by php's strict rules, ints up to 18 digits accumulated, floats by libc `strtod` over the checked span, lists by `append`, object keys found / pushed directly (a key php reads as an int through `lookup_s` / `set_s`; a repeated key keeps its slot and drops the old value), stdClass through `__mc_json_object` (`(object)`); anything else (an error, the depth limit, 19+ digits, a NUL-led property name, a control byte) bails and the PHP parser decodes from the start, so php's error codes stay the parser's (`916edd063`) | json_decode / json_decode_records / json_decode_object / json_deep | 105 / 65 / 21 / 28 | 249 / 191 / 43 / 60 | 141 / 85 / 24 / 45 |
| 3. value ranges on LIR (`ValueRange`, after `LocalOpt`): a forward dataflow of int intervals over blocks (non-SSA; join at entry, a range still changing after 4 visits of a block becomes unknown); sources: constants, non-negative masks, logical shifts, byte loads, `cset` / `eqany`, the argc word; `+ - *` on known ranges within ±2^62; an `ovf` whose operands cannot overflow becomes the plain op and a branch to its no-overflow arm (`e5025d41e`); only the vregs that can reach an `ovf` operand are tracked — tracking every constant in every block was quadratic in a big `__main` and failed the compile-scaling guard (2.63×, 2.47× after) (`5c2763d6f`) | loop (50 M iterations; the body is 7 instructions, was 11 with two checks) | 72 | 97 | 85 |
| 4. short-decimal floats shared (`FloatRuntime::short`, `SHORT_J` / `SHORT_P`): json and echo / string casts (`ftoa_buf`: precision 14, \|x\| in [1e-4, 1e14), at most 14 digits) write `m / 10^k` directly; `implode` of an int / float array in place (`ArrayRuntime::IMPLODE_N`: digits, `ftoa_buf` into the buffer; any other hint through the cell's string form) (`bea5127c7`) | implode_int | 26 | 62 | 28 |

**Parity.** Every encoder / decoder step fuzzed against php 8.5 (`-d xdebug.mode=off`): random nested values (ints,
short and random-bit floats, strings over a pool of escapes / UTF-8 / malformed bytes, assoc and list arrays, stdClass)
under 13 flag sets, 10 seeds × 3000 documents: identical; 3 M floats through json (with and without
PRESERVE_ZERO_FRACTION) and 300 k through echo / implode / json: identical; 20 000 UTF-8 strings (well-formed, truncated,
overlong, surrogates, > U+10FFFF, U+2028 / U+2029) under 8 flag sets: identical; decode over 450 documents (random
encodes, their truncations, 50 fixed edge inputs) × 7 option sets: identical but for #829 (below, both backends, the
parser's). Native cases `json_walk`, `json_dec_native`, `value_range_ovf`, `implode_num`, `float_short_str`.

**Bugs found on the way.** Filed: #828 (an exact division of two int locals yields float on both backends;
`tests/aot/repro/wrong/int_div_exact_locals.php`), #829 (json_decode of an unterminated string reports
JSON_ERROR_CTRL_CHAR where php reports JSON_ERROR_SYNTAX, both backends; `…/json_decode_unterminated_string_code.php`).
Fixed: a risky-denormal float cell (`FLOAT_DENORM_TAG`) read as raw bits is a NaN (the walker decodes it through
`CellRuntime::floatBits`, now public); a resource is an object natively and must not take the object view (error 8 as
php). Not filed (no small repro): the first `ValueRange` kept intervals as `?array` elements of `array<int, int[]>`
states (`$r = $st[$k] ?? null; … $st[$d] = $r;`, by-value array params mutated, `foreach` over an array it unset from):
the LLVM-built compiler over-released in `__mir_array_release` (heap corruption, a SIGTRAP in libmalloc); a small user
program of the same shape passes; the pass now keeps one flat int map per state. A class with two methods of one name
(`word` twice in `JsonRuntime` during the work) passes the front end and fails at clang (`invalid redefinition`).

**Full `bench/cases`, after** (geomean **1.03×** over 57 cases; §45: 1.22× on the base tree, whose numbers this round's morning re-run of the 13 target cases matched within noise — the epic worktree's installed compiler was older than its tree and read 1.33×, so it is not quoted as the base):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.033 | 0.043 | 1.30 | json_objects | 0.090 | 0.144 | 1.60 |
| array | 0.090 | 0.060 | 0.67 | json_pretty | 0.025 | 0.022 | 0.88 |
| assoc_small | 0.042 | 0.044 | 1.06 | json_records | 0.213 | 0.206 | 0.97 |
| assoc | 0.073 | 0.087 | 1.20 | json_utf8 | 0.066 | 0.063 | 0.96 |
| bcmath_big | 0.012 | 0.010 | 0.86 | json | 0.055 | 0.062 | 1.13 |
| bcmath_money | 0.089 | 0.087 | 0.98 | ksort_asort | 0.021 | 0.020 | 0.92 |
| bcmath_number | 0.132 | 0.147 | 1.11 | loop | 0.072 | 0.085 | 1.18 |
| closures | 0.035 | 0.015 | 0.42 | mandelbrot | 0.043 | 0.042 | 0.97 |
| crc32 | 0.034 | 0.039 | 1.15 | mathf | 0.025 | 0.024 | 0.96 |
| dijkstra | 0.027 | 0.020 | 0.74 | matmul | 0.019 | 0.012 | 0.63 |
| dyn_dispatch | 0.500 | 0.831 | 1.66 | nbody | 0.050 | 0.037 | 0.74 |
| explode | 0.052 | 0.075 | 1.44 | nested_array_local | 0.017 | 0.019 | 1.07 |
| fib | 0.138 | 0.153 | 1.11 | net_bulk | 0.017 | 0.017 | 0.99 |
| fiber_pingpong | 0.039 | 0.052 | 1.32 | net_lines | 0.031 | 0.029 | 0.94 |
| fiber_switch | 0.067 | 0.084 | 1.26 | oop | 0.062 | 0.048 | 0.76 |
| foreach_assoc | 0.032 | 0.031 | 0.99 | refslot | 0.013 | 0.011 | 0.84 |
| funcarr | 0.046 | 0.058 | 1.25 | sieve | 0.044 | 0.033 | 0.74 |
| generator_yield | 0.031 | 0.046 | 1.47 | sort | 0.020 | 0.030 | 1.49 |
| htmlspecialchars | 0.100 | 0.122 | 1.22 | spectralnorm | 0.027 | 0.033 | 1.24 |
| http_parse ¹ | 0.958 | 1.204 | 1.26 | sprintf | 0.084 | 0.067 | 0.80 |
| http_scale ¹ | 0.997 | 1.219 | 1.22 | strcat | 0.108 | 0.076 | 0.71 |
| implode_int | 0.026 | 0.028 | 1.07 | strops | 0.028 | 0.029 | 1.04 |
| in_array_int | 0.026 | 0.041 | 1.55 | throw_catch | 0.035 | 0.025 | 0.71 |
| in_array | 0.072 | 0.077 | 1.07 | tokenize ¹ | 0.048 | 0.046 | 0.97 |
| json_decode_object | 0.023 | 0.024 | 1.07 | typed_coerce | 0.710 | 0.861 | 1.21 |
| json_decode_records | 0.065 | 0.085 | 1.30 | unset_churn | 0.013 | 0.010 | 0.83 |
| json_decode | 0.104 | 0.141 | 1.35 | variadic_pack | 0.053 | 0.059 | 1.11 |
| json_deep | 0.030 | 0.045 | 1.47 | wordcount | 0.026 | 0.029 | 1.13 |
| json_escape_heavy | 0.028 | 0.017 | 0.61 | | | | |

¹ own timing lines: no php parity check; both backends agree.

**What remains** (by expected gain): dyn_dispatch (1.66×: callable-array / call_user_func / static-name rows through the
prelude dispatch helpers; prop-read and `new $c` rows 3–4×), in_array_int (1.55×: NEON), sort / generator_yield / explode
(1.45–1.5×), json_objects (1.6×: the `(array)` view built per object and dropped; a LIR walk over the class's property
table would skip it), json_deep / json_decode_records (1.3–1.5×: per-level `alloc` / `release` of one-element lists),
fiber_* (1.3×), the self-compile wall (not measured this round).

**Checks** (HEAD `bea5127c7` + these docs): `bin/build` three times, gen1 == gen2 == gen3 (`f97edda2` / stdlib
`87fced5b`); `tests/native/run.sh -P 4` 533 / 533, scaling ok (2.47 / 2.07); `tests/aot/run.sh -j 4 -k` (LLVM) json (37),
float (65), implode (6), overflow (7), arith (15): all pass; the AOT json / object_vars cases compiled natively: 45 pass,
`json_encode_enum_shapes` refused and `shape_nested_raw_json` wrong on the base too. `native_refusals.sh --run` alone on the host: **2822 pass / 28 wrong** (baseline 2822 / 28).

## 47. The native-built compiler as the compiler (2026-11-26, `spike/native-mc1`)

Question (gaps.md item 7): is `mc1` (`bin/manticore compile --backend=native --no-analyze -j 9 src`, §39) good enough
to be the default compiler: all of `tests/aot`, output identical to the LLVM-built compiler's, `bin/build --native`
with no LLVM step?

**Answer: yes, on macOS arm64.** `MANTICORE=bin/mc1 bash tests/aot/run.sh -j 4` (the whole suite, `mc1`'s front end
and LLVM emitter): **2 991 pass / 0 fail** of 2 993 (two cases without an expected output skip, as under
`bin/manticore`); §39 stopped at 1 877 with 16 failures. `mc1`'s self-compile equals the LLVM-built compiler's
byte for byte except `LC_UUID` (16 B at 1209) and the code signature (33 B past `dataoff`): 49 differing bytes in
145 926 864, `cmp -l`, all sections identical. Self-compile, `--no-cache -j 9`: LLVM-built 101 s wall / 228 s user /
2.63 GB; `mc1` 109 s / 221 s / 2.27 GB.

### Root causes and fixes

| symptom | root cause | fix |
|---|---|---|
| 16 `tests/aot` cases under `mc1` (every dynamic call with a spread): `Undefined array key 0` after `spreadFillHelper` returned a cached null | `$spreadFillSyms` is `array<string, array{…}\|null>`; `LowerTypes` lowered `array{…}\|null` (and `?array{…}`) to the bare shape — the null is not in the type at all — so natively the element was a raw array word and a stored null read back as `[]` (native `[]` is the null buffer) | under `--backend=native` a nullable shape lowers to a cell, as `array<K,V>\|null` already does on both backends and as `eraseUnknownParams` does for `?array` params / returns. Native only: LLVM's empty array is a buffer and its null pointer the null, so its shape stays typed (§27's attempt changed both backends and exposed an LLVM-path bug two generations on) |
| #824: `$tg !== []` false for a null `?array` (LLVM); `mc1`'s closure cycle-collector tables had rows the LLVM-built compiler dropped (`LowerCycles`: `ccTargets()` null `!== []`) — the last +528 B of `__TEXT,__const` | the empty-literal fold compared the live count only, and the count of a null pointer is 0 | a strict `===` / `!==` against `[]` also tests the pointer: null is not identical to `[]`. That exposed a second null word: a library's `static array $x = []` (stdlib `__McHtmlTables::$dec`) was the zero word, because a library runs no runtime initialiser — it now starts as the immortal empty singleton, a link-time constant (`globalInit`) |
| #825: `strcspn($s, $c, 0, null)` answered 0 (LLVM) | the builtin passed "length given" for any fourth argument | a null-typed length is no length; a cell length tests for the null cell at run time |
| #823: `int ** int` wrapped (LLVM) | `__mir_ipow` multiplied without an overflow check | `__mir_ipow_ovf` (`llvm.smul.with.overflow`) on the run-time exponent paths (`biPowIntRuntime`, `biPowCell`): an overflow branches to the float arm. Ceiling: `$x ** 2` with a constant exponent is typed `int` by InferCalls and still wraps (AGENTS.md: int overflow wraps without value ranges) |

Tests: `tests/native/arr_shape_null_elem_cache`; promoted `tests/aot/cases/nullable_array_null_not_identical_empty`
(#824), `strcspn_explicit_null_length` (#825), `int_pow_overflow_wraps` (#823).

Shared LLVM emitter changes (Linux gate owed): `EmitLlvmExpr` (the `[]` strict fold), `EmitLlvmObjects`
(`globalInit` of an empty array literal), `EmitLlvmBuiltins` (`biStrcspn`, `biPow*` + `ipowOvfIr`),
`RuntimeLibrary::ipow` (`__mir_ipow_ovf`).

### `bin/build --native`

The native backend end to end: pass 1 is `bin/manticore compile --backend=native --no-analyze -j 0 src`, the smoke
test compiles hello with `--backend=native`, and there is no pass 2 and no stubs refresh — no LLVM IR, no clang. A
native program compiles the stdlib it needs from source (`src/Runtime` beside the compiler) and never links
`lib/*.o`; those stay what the last plain `bin/build` wrote, and the binary's LLVM backend (still its default)
reads them, so run a plain `bin/build` before relying on that backend. Usage:

```bash
bin/build --native     # from an LLVM-built bin/manticore: gen1, a native-built compiler
bin/build --native     # gen2: built by a native-built compiler
bin/build --native     # gen3: byte-identical to gen1 and gen2
bin/build              # back to an LLVM-built compiler and fresh lib/*.o
```

Run three times from the LLVM-built compiler (`bin/build --native` ×3, 108 / 129 / 117 s wall, 228–235 s user):
gen1 (built by the LLVM-built compiler), gen2 and gen3 are **byte-identical files** (`cmp`), `LC_UUID` and signature
included — the UUID is a hash of the content, and the signature's identifier names the output file, which
`bin/build` always writes as `manticore_new` (the 49 bytes above are `bin/mc1` vs `bin/mc2`, two names).

**Checks**: `bin/build` three times from the native-built compiler after the last compiler change: `bin/manticore`
and `lib/manticore_stdlib.o` identical in all three (`e4d8c6cc` / `26f4f29d`) — the LLVM-built generation a
native-built compiler produces equals the next; `tests/native/run.sh -P 4` 529 / 529 with `bin/manticore` and with
`MC=bin/mc1`, scaling ok; `tests/aot/run.sh -j 4 -k` (LLVM) nullable_array (8), identical (2), empty (18),
null_ (47), shape (55), spread (89), static (108), compare (28), cache (5), str_ (30), preg (14), html_ (4), pow (5),
strcspn (2), strspn (1), dyn_method_ under `mc1` (27): all pass; the full suite under `mc1` above;
`native_refusals.sh --run` **2 825 pass / 28 wrong** (baseline 2 822 / 28; +3 = the promoted cases).

**What remains** for native as the default compiler: the Linux gate (amd64 and arm64 self-host, `mc1` included) and
difftest over the shared LLVM emitter changes above; then the `BOOTSTRAP_VERSION` two-step. `$x ** <const int>`
still types `int` and wraps on overflow (both backends).

**Rounds 6 + 7 merged into the epic** (`eb3f12a7a`, 2026-11-26): `bin/build` five times from the older installed compiler: gen1 `71601a3f`, gen2 `6671efd9`, gen3 == gen4 == gen5 `4670f784` (stdlib `33da3b4b` from gen1 on). One extra generation is expected: round 7 fixed LLVM-emitter bugs (#824 `=== []`, library static `[]`) that changed how the compiler itself runs, so gen1 (new source, old codegen) still behaves like the old compiler. `tests/native/run.sh -P 4` 534 / 534, scaling ok (×2.42 cpu, ×2.29 rss); `native_refusals.sh --run` 2825 pass / 28 wrong of 2982.

## 48. Runtime round 8: vector scans, inline caches, runtime tails (2026-11-26, `spike/native-simd`)

Plan: gaps.md items 8 / 9 (native runtime about equal to or better than LLVM `-O2` on every bench case, not only the
geomean), §46's list: SIMD in the encoder for the scans, dyn_dispatch, sort / generator_yield / explode, json_objects'
per-object view, json_deep's per-level free. Base: the epic at `eb3f12a7a`. Method as §45 (macOS arm64, shared host,
best of 5 wall per case through a PHP `hrtime` wrapper, native vs LLVM `-O2` built by the same compiler, outputs
compared); the base re-measured the same day with the epic's compiler (geomean 1.010×; §46 quoted 1.03× on its host).

### What was measured first

- **explode** is not explode: FuseSplitJoin turns `implode('|', explode(',', $s))` into a one-byte `str_replace`, which
  natively was a `memchr` (through the `find` PHP wrapper and a dyld stub) per hit in `__mc_count_hits` and again in
  `__mc_replace_hits`, plus a `memcpy` stub per run: ~45-byte strings, ~7 hits, all call overhead.
- **in_array_int**: the four-word `eqany` loop of §45 at ~4.4 words / ns; LLVM's vectorized loop ~7.
- **dyn_dispatch** (per row, ms, native / LLVM): method-name 124 / 72 and 126 / 47, callable-array 216 / 91,
  call_user_func 320 / 157, static-name 281 / 200, new-cls 104 / 21. Every dynamic call went through the prelude
  resolvers (`__nat_call_meth`, `__nat_call_dyn` → `__nat_thunk_of`: `is_*` tests, the callable array's elements as
  cells, two-level memo lookups, `__nat_recv` repeating them); `new $c` ran `ltrim`, the record lookup, a linear
  method-table scan for `__construct` and the parent chain on every call.
- **sort**: the sort itself was not on the profile — `array_is_list` (the stdlib body behind `__mc_array_reindex`,
  a foreach with key cells) and `__mc_sort_native`'s PHP path (`foreach` + `is_int` over cells, `$a[$i] = …` per
  element) were. The int list reaches `sort(array &$arr)` cellified (a by-ref `mixed[]` boundary).
- **json_objects**: ~40 % building, walking and dropping each object's `(array)` view (`nrt_hview`, `__mc_json_props`,
  `__mc_json_ser`, `is_resource`, the view's alloc / element drops / release).
- **json_deep**: half the time in the release chain: `a_release` → `a_elem_drop` → `cell_drop` → `a_release` per level.
- **generator_yield**: three calls per iteration (`Generator::current`, `next` → `__nat_gen_go` → resume); the
  value's cell conversion and the `%` stay in `main`.

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. Vector scan ops in the encoders, isels and LIR (`e8de5b722`): `veqw` (eight words against a needle), `vfindb` (first byte c in 16), `vcntb` (count of byte c in 16), `vrepb` (16 bytes with c replaced by r). Each expands inside one LIR op over scratch vector registers that are never allocated (arm64 v0–v7, x86_64 xmm0–xmm7), so the allocator gains no vector class. arm64 NEON: `dup`, `ldr q` / `ldp q` / `str q`, `cmeq` .2d / .16b, `orr`, `bsl`, `addp d`, `addv b`, `shrn #4` (a 4-bit mask per byte lane), `rbit` / `clz`. x86_64 SSE2 only (the baseline): `movdqu`, `pcmpeqb`, `pcmpeqd` + `pshufd` + `pand` (no `pcmpeqq` before SSE4.1), `por` / `pand` / `pandn` / `pxor`, `punpckl*` + `pshufd` broadcasts (no `pshufb`), `pmovmskb` + `bsf` (bit 16 forced: no match answers 16), `psubb` + `psadbw` for the count. Every new instruction is cross-checked against the system assembler (`tools/native_probe_encoder_test.php`, `tools/native_x64_encoder_test.php`; both Zend-hosted tests were broken by the libc-FFI file helpers and get `tools/lib/zend_shims.php`). in_array over a packed list: eight words per `veqw` before the §45 four-word / one-word tail | in_array_int | 23 | 37 | 25 |
| 2. The unsafe surface's byte scans as vector loops (`6d1e45ab1`): `Runtime\Unsafe\find_byte` (16 bytes per `vfindb`, libc `memchr` past 64), new `count_byte` and `replace_byte` (PHP bodies over `find_byte`: the LLVM path and the bootstrap) lowered natively to StdRuntime helpers (`vcntb` / `vrepb`, the last block once more overlapping); `__mc_count_hits` / `__mc_replace_hits` of one byte for one byte call them | explode / strops | 48 / 23 | 70 / 24 | **14** / 16 |
| 3. Dynamic calls through a per-site inline cache (`8c0879ccc`): `$o->$m()` keyed by (class id, name address), `[$o, 'm']` and `['C', 'm']` (a cell list or a string list) by (class id or the class name's cell word, name address), a string callable by (−1, its address); four entries per site in bss, filled round-robin by `__nat_call_meth` / `__nat_call_dyn` (`__nat_ic_put`), each entry `(k0, k1, thunk, receiver mask)`. A hit calls the thunk with no prelude call at all. The key strings are held (`__NatDyn::$icKeep`, per entry) while an entry names their address, so an address cannot come back as another string; only public methods are cached for `$o->$m()` (visibility depends on the scope), never `__call` / `__callStatic`. Both arms meet at one `calli` (target and argument registers set per arm: a thunk ignores the extra ones) so the caller's `chkexc` follows the call (EhVerify). `__nat_new_dyn` memoizes the constructor row of a class instantiable from any scope | dyn_dispatch | 492 | 821 | **313** |
| 4. sort() of an int list in LIR (`528bc2372`): `__mc_sort_ints_raw` (stdlib twin: false) sorts a packed raw-int or inline-int-cell list in its separated buffer (runs of 16 by insertion, bottom-up merges through one malloc'd buffer; cells sorted as `w << 16` and boxed back); `__mc_sort_native` tries it first. `array_is_list` over a typed array is a buffer scan (ArrayRuntime::IS_LIST; any other argument keeps the stdlib body) | sort | 16 | 26 | **15** |
| 5. json_encode writes a plain user object from its slots (`9415f3e99`): a late per-class writer (`JsonRuntime::viewFunction`, `nrt_jview`) for user classes without JsonSerializable, hooks, a bag, virtual or enum-typed properties — public properties in order, uninitialized ones skipped, identifier keys as literal text, values through the walker's word writer by the slot's element hint, JSON_PRETTY_PRINT's layout; any other class answers 0 and takes `__mc_json_props` | json_objects | 86 | 140 | **54** |
| 6. Array destruction by hint (`512fe8567`): packed buffers get one loop per counted hint calling the release directly, a cell's nested array released without `cell_drop`, scalars skipped inline; hashed values the same per entry | json_deep / json_decode_records | 25 / 62 | 41 / 84 | 31 / 81 |
| 7. foreach over a generator reads the current word (+1) instead of calling `Generator::current()` (`3145e6e7d`) | generator_yield | 27 | 42 | 40 |

**Bugs found on the way.** Filed: #830 (a class with two methods of one name reaches clang: `invalid redefinition`;
php: Cannot redeclare), #831 (native `new $c(...)` passes named arguments positionally, so a class without a constructor
accepts `x: 1`). Seen, already filed: #589 (json_encode of an ArrayObject is `{}`, both backends). Pre-existing, not
new: `dyn_name_call_error_site` (native: the error's line is the prelude throw's) is one of the 28 wrong.

dyn_dispatch per row (ms, native after / LLVM, the final binaries on a quieter host): method-name mono 26 / 35, poly
28 / 36, callable-array 17 / 67, call_user_func poly 49 / 118, static-name 33 / 142, prop-read mono 21 / 7, poly 27 / 5,
prop-write 5 / 5, new-cls 35 / 15 (native before: 104). Property reads by a run-time name and `new $c` are the rows left.

**Full `bench/cases`, after** (geomean **0.919×** over 57 cases; base re-measured back to back **1.009×**):

| case | LLVM | native | × | case | LLVM | native | × |
|---|---|---|---|---|---|---|---|
| alloc_churn | 0.030 | 0.040 | 1.33 | json_escape_heavy | 0.025 | 0.013 | 0.53 |
| array | 0.086 | 0.056 | 0.65 | json_objects | 0.086 | 0.054 | 0.63 |
| assoc | 0.068 | 0.082 | 1.21 | json_pretty | 0.020 | 0.017 | 0.85 |
| assoc_small | 0.038 | 0.037 | 0.99 | json_records | 0.206 | 0.199 | 0.97 |
| bcmath_big | 0.009 | 0.006 | 0.70 | json_utf8 | 0.061 | 0.059 | 0.96 |
| bcmath_money | 0.083 | 0.077 | 0.93 | ksort_asort | 0.015 | 0.015 | 1.00 |
| bcmath_number | 0.128 | 0.134 | 1.05 | loop | 0.068 | 0.082 | 1.20 |
| closures | 0.032 | 0.011 | 0.35 | mandelbrot | 0.039 | 0.038 | 0.97 |
| crc32 | 0.031 | 0.036 | 1.18 | mathf | 0.020 | 0.019 | 0.94 |
| dijkstra | 0.024 | 0.017 | 0.69 | matmul | 0.013 | 0.007 | 0.52 |
| dyn_dispatch | 0.499 | 0.313 | 0.63 | nbody | 0.046 | 0.033 | 0.71 |
| explode | 0.048 | 0.014 | 0.29 | nested_array_local | 0.013 | 0.014 | 1.06 |
| fib | 0.132 | 0.146 | 1.11 | net_bulk | 0.012 | 0.011 | 0.94 |
| fiber_pingpong | 0.035 | 0.046 | 1.29 | net_lines | 0.023 | 0.023 | 1.04 |
| fiber_switch | 0.063 | 0.080 | 1.28 | oop | 0.059 | 0.042 | 0.72 |
| foreach_assoc | 0.029 | 0.027 | 0.96 | refslot | 0.009 | 0.005 | 0.55 |
| funcarr | 0.042 | 0.052 | 1.23 | sieve | 0.040 | 0.027 | 0.70 |
| generator_yield | 0.027 | 0.040 | 1.49 | sort | 0.016 | 0.015 | 0.93 |
| htmlspecialchars | 0.094 | 0.115 | 1.22 | spectralnorm | 0.021 | 0.028 | 1.32 |
| http_parse ¹ | 0.948 | 1.190 | 1.26 | sprintf | 0.077 | 0.061 | 0.80 |
| http_scale ¹ | 0.989 | 1.193 | 1.21 | strcat | 0.103 | 0.072 | 0.70 |
| implode_int | 0.021 | 0.024 | 1.10 | strops | 0.022 | 0.016 | 0.75 |
| in_array | 0.068 | 0.073 | 1.07 | throw_catch | 0.030 | 0.020 | 0.68 |
| in_array_int | 0.022 | 0.025 | 1.11 | tokenize ¹ | 0.043 | 0.039 | 0.89 |
| json | 0.050 | 0.055 | 1.10 | typed_coerce | 0.702 | 0.846 | 1.21 |
| json_decode | 0.101 | 0.136 | 1.35 | unset_churn | 0.008 | 0.005 | 0.63 |
| json_decode_object | 0.017 | 0.021 | 1.19 | variadic_pack | 0.048 | 0.054 | 1.13 |
| json_decode_records | 0.062 | 0.081 | 1.32 | wordcount | 0.021 | 0.024 | 1.14 |
| json_deep | 0.025 | 0.031 | 1.26 | | | | |

¹ own timing lines: no php parity check; both backends agree.

**Self-compile** (gaps.md 7c; `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, back to back,
two runs each, final tree):

| compiler | wall | user | peak RSS | footprint |
|---|---|---|---|---|
| LLVM-built (`bin/manticore`) | 97.2 / 96.5 s | 213.7 / 212.2 s | 2.90 / 2.95 GB | 2.57 / 2.63 GB |
| `mc1` (built by it, native) | 108.9 / 104.2 s | 225.5 / 221.4 s | 2.53 / 2.55 GB | 2.40 / 2.41 GB |

`mc1` / LLVM-built: **wall 1.10×** (§45: 1.09×), user 1.05×, footprint 0.92× (§47 measured 2.27 GB for `mc1`; the host
was loaded by other sessions through this round, load 10–30). The compiler's own hot paths are not dynamic calls or
byte scans, so this round was not expected to move the pair.

**Checks** (HEAD `3145e6e7d` + these docs): `bin/build` three times after the last compiler change, gen1 == gen2 == gen3
(`1c1e5523`, stdlib `81e38e59`); `tests/native/run.sh -P 4` **540 / 540**, scaling ok (2.58 / 2.00 on a loaded host;
2.40 / 2.04 on the mid-round run); new cases `simd_in_array_int`, `simd_byte_scans`, `dyn_call_inline_cache`,
`new_dyn_ctor_cache`, `sort_int_raw`, `json_obj_slots`, `gen_foreach_current_inline`; `MC=bin/mc1 tests/native/run.sh -P 4`
**540 / 540**, scaling ok (2.23 / 2.26); x86_64 under Rosetta (`--arch x86_64 -k`): simd_ (2), sort (1), json (6), gen_ (9), new_dyn (1), str_ (14),
in_array (2), arr_ (15) pass, dyn_ 26 / 27 — `leak_clo_dyn_args` prints another sum under Rosetta with the epic's
compiler too (pre-existing, x86_64 only); the encoder cross-checks (`tools/native_probe_encoder_test.php`,
`tools/native_x64_encoder_test.php`, 6 652 x86_64 instructions) pass. `tests/aot/run.sh -j 4 -k` (LLVM) str_replace (3),
substr (4), explode (3), strpos (7), implode (6), str_ (30), string (178), callable (47), dyn (184), call_user (2),
new_ (28), refl (88), sort (23), is_list (1): all pass. `native_refusals.sh --run` alone: **2 825 pass / 28 wrong**
(baseline 2 825 / 28).

**Linux gate owed**: the x86_64 SSE2 expansions ran only under Rosetta on macOS and in the encoder cross-check; the
Linux amd64 / arm64 native gates (`tests/native/run.sh --linux [--arch x86_64]`) and the stdlib change on the LLVM path
(`Runtime\Unsafe\count_byte` / `replace_byte`, `__mc_sort_ints_raw`'s twin) need the Linux run.

**What remains** (by expected gain): json_decode / json_decode_records (1.32–1.35×: string allocations past the small pool, `find_str` per key),
alloc_churn (1.33×), spectralnorm (1.32×), fibers (1.28–1.29×: untouched this round), json_deep (1.26×: the per-level
list alloc), http_parse / http_scale (1.21–1.26×), funcarr / htmlspecialchars / assoc / typed_coerce (1.21–1.23×),
loop (1.20×), dyn_dispatch's property reads by a run-time name (3–5× per row) and `new $c` (2.3×), generator_yield (1.49×: the value's cell conversion and `%` in the loop, three calls became two), and
the self-compile wall (1.10×). "Every case at or under ~1.1×" is not reached: 14 cases are above 1.2×, 22 above 1.1×.

**Round 8 merged into the epic** (`8ba67b03f`, 2026-11-27): `bin/build` three times, gen1 == gen2 == gen3 (`f9d787d6`, stdlib `3cfd76c6`, `0.19.0-dev`); `tests/native/run.sh -P 4` 540 / 540, scaling ok (×2.45 cpu, ×2.10 rss).

## 49. Runtime round 9: runtime tails (2026-11-27, `spike/native-rt9`)

Plan: gaps.md items 8 / 9 (every bench case at or under ~1.1× of LLVM `-O2`), §48's list. Base: the epic at
`fbefeb27e`. Method as §45 (macOS arm64, shared host, best of 5 wall per case through a PHP `hrtime` wrapper, native
vs LLVM `-O2` built by the same compiler, outputs compared; the cases that print their own timing lines differ by
those lines only); the base re-measured back to back with the epic's compiler (load 7–15 through both runs: the host
was shared with a Docker gate and another agent's builds all round). Profiles: `sample` on runs scaled by `$argc`.

### What was measured first

- **json_decode / json_decode_records**: ~3× LLVM's malloc / free traffic. Every object key was a fresh string
  (`dstr` per key, 5 keys × 5 000 rows a decode), past the 8 192-entry small-string free list, so most came from
  libc; LLVM's `__mir_jd_key` interns keys. `find_str` then called `memcmp` for each same-length key (`name` /
  `tags` / `note`).
- **generator_yield**: `valid()` and `next()` per iteration as calls (`next` → `__nat_gen_init` → `__nat_gen_go`),
  and the yielded value's `__nrt_cell_int` call.
- **fibers**: the switch itself was even; the loop's `($sum + $v) % M` on a cell went to `__nrt_arith` (`%` had no
  inline path, `+ - *` did), plus two `memcpy` calls per switch parking the arena marks.
- **spectralnorm**: `A()` was not inlined (size 115 against the loop cap of 32 at depth 2): ~90 of its ops are the
  overflow / division-by-zero raise paths; its int constants converted with `scvtf` at run time.
- **http_parse / http_scale**: `memmem` was the top symbol (macOS libc: setup per call heavier than a short
  needle's search) behind `strpos` → `Runtime\Unsafe\find`; LLVM's `__mir_strpos` scans for the first byte.
- **typed_coerce**: `$cells[3]->get($i)` retained and dropped the receiver per call (`cellRecv`: a borrowed
  receiver that is not a local is retained); `takeInt($cells[0])` called `__nrt_cell_arg_int` for an inline int.
- **alloc_churn / assoc**: `ix_build` called `__nrt_hash_str` per key (literal keys carry their hash), the dtor
  called `__nrt_str_release` for immortal literal keys, and the index buckets were malloc / free (LLVM: its pool).
- **json_deep**: two calls per level of the release chain (`a_release` → `a_dtor`).
- **htmlspecialchars**: `$out = $out . substr($s, $a, $n)` made the substring, copied it, released it.
- **loop**: the multiply by 3 stayed a `mul` (LocalOpt's strength reduction runs before ValueRange drops the check).
- **dyn_dispatch prop-read**: a `__nrt_str_eq` call per declared property in `nameSwitch`.

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. json_decode interns object keys (`JsonRuntime::dkey`: a plain key — no escape, control or byte >= 0x80, not empty — hashed during its scan, looked up in a 1024-slot direct-mapped table, the held string retained; a miss makes the string and takes the slot; the LLVM path's `jd_key`); `find_str` compares the first byte before `str_eq`; `ix_build` reads a key's cached hash inline; the dtor skips immortal keys and releases a nested array inline (rc − 1, the dtor at 0) (`d83d90f9d`) | json_decode / json_decode_records / json_deep | 110 / 69 / 30 | 145 / 89 / 38 | 115 / 70 / 33 |
| 2. `Runtime\Unsafe\find` (strpos, substr_count, str_replace's scans): the first byte by `find_byte` (a vector scan natively), the rest compared in place; libc `memmem` only past 8 false starts, so a periodic haystack keeps its linear bound (`05cb840df`) | http_parse / http_scale (s) | 1.01 / 1.03 | 1.22 / 1.23 | 1.06 / 1.05 |
| 3. Inliner: a call in a loop whose body is small once its raise paths are left out (`Inline::hotSize`: blocks that raise, trap, or only lead there are cold) takes the loop tier by that size, the cold part counting a quarter against the caller's growth; int constants into float arithmetic are float constants (`c603ec62c`) | spectralnorm | 28 | 33 | 26 |
| 4. Int cells inline: `__nrt_cell_int` and `__nrt_cell_arg_int` test for an inline INT first (in `Lower::call`, so every site); `cell % cell` with two inline ints and a non-zero divisor is `mod` inline (`c603ec62c`) | fiber_switch / fiber_pingpong (also: the marks parked by a word loop, not `memcpy`) | 71 / 43 | 86 / 53 | 70 / 43 |
| 5. foreach over a generator: `valid()` is the state word (rewind started it; it is never 0 again), `next()` one `__nat_gen_go` call, inlined (`c603ec62c`) | generator_yield | 33 | 46 | 46 (44 on a rerun) |
| 6. A cell receiver read from a plain local array (`$a[k]->m(...)`, no reference, arguments that only read and compute) is borrowed, not retained / dropped; property names chosen at run time compared by literal address, length and first byte before `str_eq` (`c603ec62c`) | typed_coerce (s) / dyn_dispatch prop-read mono, poly (ms) | 0.72 / 8, 5 | 0.88 / 22, 29 | 0.66 / 8, 15 |
| 7. A `substr($s, $start[, $len])` part of a concat (plain string, int arguments) is copied from its source, clamped inline as `substr` clamps: no string made (`52d764f14`) | htmlspecialchars | 103 | 123 | 111 |
| 8. A multiply by a constant that ValueRange proves cannot overflow (the check dropped after LocalOpt ran) becomes a shift and an add (`52d764f14`) | loop | 88 | 88 | 86 |
| 9. Hash index buckets from the array block pool (build, copy, growth, drop) (`45c751e1e`) | alloc_churn / assoc | 34 / 79 | 45 / 89 | 36 / 88 |

The crash trace of a fault in a generator body lost its `Generator::next` frame (`crash_generator.err`): the loop
calls `__nat_gen_go` directly.

**Bugs found on the way.** Filed: #832 (native: a method argument that reassigns the receiver's variable,
`$a[0]->add($a = 5)`, passes the int argument as its raw cell word; `tests/aot/repro/wrong/native_cell_recv_arg_rebinds_receiver.php`,
`@native`), #834 (`NBE_EH_ASSERT=1` compiles fail to link on a warm object cache: the `nrt_ea_*` message data is a
side effect of compiling a function, a cache hit does not re-emit it; pre-existing, debug mode only). Seen, pre-existing
(the epic's compiler too): `NBE_POOL_POISON=1` fails `leak_fiber`.

**Full `bench/cases`** (geomean **0.886×** over 57 cases; base back to back **0.949×**; LLVM and native "after" from
the final compiler, native "before" from the epic's):

| case | LLVM | native before | native after | × before | × after |
|---|---|---|---|---|---|
| alloc_churn | 0.034 | 0.045 | 0.036 | 1.29 | 1.06 |
| array | 0.093 | 0.061 | 0.062 | 0.67 | 0.66 |
| assoc | 0.079 | 0.089 | 0.088 | 1.19 | 1.11 |
| assoc_small | 0.044 | 0.043 | 0.038 | 1.03 | 0.86 |
| bcmath_big | 0.013 | 0.010 | 0.010 | 0.77 | 0.80 |
| bcmath_money | 0.090 | 0.083 | 0.080 | 0.93 | 0.88 |
| bcmath_number | 0.137 | 0.142 | 0.140 | 1.05 | 1.02 |
| closures | 0.039 | 0.016 | 0.017 | 0.43 | 0.44 |
| crc32 | 0.036 | 0.041 | 0.041 | 1.15 | 1.14 |
| dijkstra | 0.030 | 0.022 | 0.023 | 0.75 | 0.75 |
| dyn_dispatch | 0.509 | 0.323 | 0.268 | 0.64 | 0.53 |
| explode | 0.055 | 0.019 | 0.020 | 0.36 | 0.36 |
| fib | 0.144 | 0.155 | 0.157 | 1.10 | 1.09 |
| fiber_pingpong | 0.043 | 0.053 | 0.043 | 1.29 | 1.00 |
| fiber_switch | 0.071 | 0.086 | 0.070 | 1.26 | 0.98 |
| foreach_assoc | 0.037 | 0.033 | 0.036 | 0.98 | 0.98 |
| funcarr | 0.050 | 0.056 | 0.054 | 1.16 | 1.07 |
| generator_yield | 0.033 | 0.046 | 0.046 | 1.43 | 1.40 |
| htmlspecialchars | 0.103 | 0.123 | 0.111 | 1.21 | 1.08 |
| http_parse | 1.012 | 1.222 | 1.058 | 1.26 | 1.05 |
| http_scale | 1.034 | 1.232 | 1.054 | 1.23 | 1.02 |
| implode_int | 0.027 | 0.029 | 0.029 | 1.04 | 1.07 |
| in_array | 0.074 | 0.080 | 0.079 | 1.06 | 1.06 |
| in_array_int | 0.028 | 0.030 | 0.029 | 1.11 | 1.04 |
| json | 0.057 | 0.060 | 0.061 | 1.09 | 1.07 |
| json_decode | 0.110 | 0.145 | 0.115 | 1.33 | 1.04 |
| json_decode_object | 0.023 | 0.026 | 0.022 | 1.13 | 0.95 |
| json_decode_records | 0.069 | 0.089 | 0.070 | 1.30 | 1.01 |
| json_deep | 0.030 | 0.038 | 0.033 | 1.23 | 1.09 |
| json_escape_heavy | 0.030 | 0.017 | 0.018 | 0.61 | 0.60 |
| json_objects | 0.091 | 0.060 | 0.059 | 0.66 | 0.65 |
| json_pretty | 0.025 | 0.022 | 0.021 | 0.89 | 0.86 |
| json_records | 0.242 | 0.209 | 0.229 | 0.98 | 0.95 |
| json_utf8 | 0.069 | 0.065 | 0.067 | 0.96 | 0.97 |
| ksort_asort | 0.025 | 0.020 | 0.029 | 0.97 | 1.15 |
| loop | 0.088 | 0.088 | 0.086 | 1.19 | 0.97 |
| mandelbrot | 0.048 | 0.043 | 0.045 | 0.98 | 0.94 |
| mathf | 0.033 | 0.024 | 0.029 | 0.92 | 0.89 |
| matmul | 0.026 | 0.012 | 0.016 | 0.66 | 0.61 |
| nbody | 0.061 | 0.038 | 0.044 | 0.76 | 0.71 |
| nested_array_local | 0.018 | 0.019 | 0.019 | 1.08 | 1.04 |
| net_bulk | 0.032 | 0.019 | 0.033 | 0.95 | 1.03 |
| net_lines | 0.040 | 0.031 | 0.040 | 1.07 | 1.01 |
| oop | 0.079 | 0.049 | 0.060 | 0.75 | 0.77 |
| refslot | 0.016 | 0.010 | 0.014 | 0.75 | 0.88 |
| sieve | 0.060 | 0.034 | 0.040 | 0.74 | 0.67 |
| sort | 0.022 | 0.020 | 0.021 | 0.92 | 0.98 |
| spectralnorm | 0.028 | 0.033 | 0.026 | 1.26 | 0.95 |
| sprintf | 0.087 | 0.068 | 0.069 | 0.81 | 0.80 |
| strcat | 0.114 | 0.081 | 0.079 | 0.72 | 0.70 |
| strops | 0.027 | 0.022 | 0.021 | 0.78 | 0.77 |
| throw_catch | 0.035 | 0.030 | 0.025 | 0.83 | 0.72 |
| tokenize | 0.048 | 0.045 | 0.044 | 0.92 | 0.91 |
| typed_coerce | 0.723 | 0.878 | 0.655 | 1.21 | 0.91 |
| unset_churn | 0.012 | 0.009 | 0.009 | 0.80 | 0.76 |
| variadic_pack | 0.054 | 0.060 | 0.059 | 1.10 | 1.09 |
| wordcount | 0.026 | 0.033 | 0.026 | 1.26 | 1.00 |

**Above 1.1× after:** generator_yield (1.34–1.40×: the resume is one call per value; the body's per-yield work
— boxing, the auto key, the current / key swap — matches LLVM's within a few instructions, so the gap is the
call and the generator object's traffic), assoc (1.11–1.16×: `__nrt_hash_str` per fresh key, the `ix_add` probe),
crc32 (1.13×). ksort_asort read 1.15× in one run and 0.97–1.01× in two reruns (noise). `new $c` (31 ms vs 15) and
prop-read poly (15 vs 5) are the dyn_dispatch rows left: `new $c` goes through `__nat_new_dyn` (registry lookup,
`__nat_bind_named`, the generic constructor trampoline; a per-site cache would sit in `LowerRefl::newDyn`, which #831's
fix rewrote in parallel), prop-read poly keeps one join cell per class arm alive across the loop (spills).

**Scaling guard** (`tests/native/scaling.sh`): on macOS the work is the compiler's *instructions retired* (`time -l`;
they count the process and what it execs, not its children, so the compiles run `-j 1` — one process at these sizes
anyway) and the memory its *peak footprint* (compressed pages count); elsewhere user + sys CPU and peak RSS as before.
CPU time had read 2.45–2.58 against the 2.6 limit on a loaded host; instructions read **2.16–2.17** in five runs at
load 6–73, footprint 2.02–2.17 (RSS under memory pressure read 1.47 and 3.26 in two runs of the same build).
`SCALE_SELFTEST=1` wraps the compiler in a fake that burns work quadratic in the input's lines in-process, then execs
the compiler: **3.37, FAIL** (§44's fake: 3.31).

**Self-compile** (gaps.md 7c; `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, alternating,
two runs each, final tree):

| compiler | wall | user | peak RSS | footprint |
|---|---|---|---|---|
| LLVM-built (`bin/manticore`) | 105.8 / 100.5 s | 223.2 / 223.5 s | 2.49 / 2.81 GB | 2.75 / 2.68 GB |
| `mc1` (built by it, native) | 116.4 / 111.9 s | 229.9 / 221.0 s | 2.48 / 2.52 GB | 2.48 / 2.45 GB |

`mc1` / LLVM-built: wall **1.11×**, user **1.01×**, footprint **0.91×** (host load 12–32 through the four runs).

**The footprint drift (task 3): real, not load, and not this round.** `mc1` compiled from the epic's base tree
(`fbefeb27e`, built by the epic's compiler) against this round's `mc1`, alternating on the same input (this tree's
`src`): 2.49 / 2.48 GB vs 2.41 / 2.45 GB. The LLVM-built compiler's footprint is 2.57–2.75 GB across §48 and here,
`mc1`'s went 2.12 (§44) → 2.27 (§47) → 2.40 (§48) → 2.45 GB: the ratio moved with `mc1`, between §45 and §48.
To split source from codegen, each older tree's `src` was compiled by **this** round's compiler into an `mc1` (same
codegen for all) and run on the same input (this tree's `src`), alternating, two runs each: `8614b1df2` (§45) 2.25 /
2.19 GB, `f67713abc` (round 7, `mc1`) 2.30 / 2.17, `eb3f12a7a` (round 6) 2.16 / 2.15, `091bc74b4` 2.22 / 2.21,
**`8c0879ccc` 2.43 / 2.46** (round 8's per-site inline caches for dynamic calls), `512fe8567` 2.47 / 2.43, this round
2.41–2.47. So the ~0.25 GB step is in the compiler's own source at `8c0879ccc`, not in how it is compiled. Not found
yet: it does not show on the generated scaling programs (104 / 218 MB at N/2 / 2N for both sides of the step: no
dynamic call in the input), and a destructor-counting probe of every dynamic-call shape (`$o->$m()`, `[$o, $m]()`,
`call_user_func`, a fresh receiver each time) and a peak-memory probe with array / string arguments stay flat on
both. Next: a heap diff of the parent at its peak with and without the inline cache (the parent's own dynamic calls
in `Program` / the passes are the suspects: `__NatDyn::$icKeep` and the cached entries are bounded per site).

**Checks** (HEAD `45c751e1e` + these docs): `bin/build` three times after the last compiler change, gen1 == gen2 ==
gen3 (`2e5ee741`, stdlib `78d5e88f`); `tests/native/run.sh -P 4` **542 / 542**, scaling ok (×2.17 instr, ×2.17
footprint); `MC=bin/mc1 tests/native/run.sh -P 4` **542 / 542**, scaling ok (×2.16 instr, ×2.39 footprint); the four modes over rt9 / strpos / gen / json / fib / dyn / cell_ cases (`--asm`, `NBE_EH_ASSERT=1`,
`NBE_OFF=inline`, `NBE_POOL_POISON=1`): pass but for #834 (EH_ASSERT, warm cache) and `leak_fiber` (POOL_POISON),
both pre-existing; `NBE_CHECK=1` / `NBE_POOL_POISON=1` over arr / assoc after the bucket pool: pass. New cases
`rt9_tails`, `strpos_find_scan`. `tests/aot/run.sh -j 4 -k` (LLVM: the `Unsafe\find` change is on both backends)
strpos (7), str_replace (3), explode (3), json (37), generator (55), fiber (14), htmlspecial (1): all pass.
`native_refusals.sh --run` (alone among the gates; other sessions' builds on the host): **2 825 pass / 28 wrong** (baseline
2 825 / 28).

**Linux gate owed:** everything here is backend-generic LIR / stdlib PHP, but the x86_64 isel sees new op mixes
(the inline cell tests, the substr clamp, the bucket pool), and `Unsafe\find` changes strpos on both backends:
`tests/native/run.sh --linux [--arch x86_64]` and the LLVM suite on Linux.

**Round 9 + #829–#831 merged into the epic** (`4d51e2f30`, 2026-11-27): `bin/build` three times, gen2 == gen3 (`d6bd7f4a`, stdlib `3d17c8ce`); `tests/native/run.sh -P 4` 543 / 543, scaling ok (×2.17 instructions, ×2.10 footprint).

## 50. The unboxed `int|float` (2026-11-27, `spike/native-num`)

Plan: #828 made a non-literal `int / int` php-exact (an int when exact, else a float) through `__mc_int_div`, typed
`int|float` — a NaN-boxed cell. Every result was boxed, every following operator went through the tagged helpers
(`__manticore_tagged_*` / CellRuntime `ARITH`, `TO_FLOAT`), every fresh temp and every store into a cell local paid
a drop: a division loop ran 12× slower on LLVM, 5× natively, spectralnorm tripled. Design:
[`docs/design/numeric-union.md`](../numeric-union.md) — the value is a 64-bit payload plus a subtype bit, never a cell
until it leaves for a genuinely mixed slot; the subtype is narrowed per path and carried only where paths join.
Base: the epic at `c1c2e4b2f` + the three #828 commits (`5397ecf44`, `da49c90ad`, `4da1308b8`). Method: macOS arm64,
shared host (another agent's runs in parallel; hot cases timed with the host otherwise idle, load ~8), best of 5 wall,
base and new compiler binaries side by side, outputs compared with php.

### Changes (`d3d980830`)

- **Shared**: `Type::isNumUnion` / `isNumPure`; `int|float / int` (any mix where both sides may be an int) is typed
  `int|float` from the first inference, `abs(int|float)` is `int|float`; `MaterializeBoxes` leaves the operands of a
  pure-numeric `int|float` operator unboxed; `Ownership::cellArithMints` counts `/` and unary `-`;
  `Compile\Mir\NumLocals` picks the locals both backends keep as a pair.
- **LLVM** (`EmitLlvmNum`): `(i64 payload, i1 bit)` SSA pairs; `+ - * /`, unary `-`, `abs`, compares and float
  consumers split on the bit, joins are two phis, LLVM's jump threading versions the paths. Num locals are two
  allocas. Boxing (`box_int` / `box_float`) only where a cell is wanted.
- **Native** (`LowerNum`): arms — an int arm and a float arm per expression, each operator continued per arm (an int
  overflow branches into the float arm), a pair only where an operand must be read twice; a typed operand is a single
  arm in the open block (constants stay constants: `/ 2` strength-reduces). Num locals: kind `'n'`, payload vreg +
  bit vreg. New LIR pass `Thread`: constant-condition jump threading (a predecessor that set the tested vreg by a
  `const` jumps to the target), the native twin of LLVM's jump threading; it removes the bit re-test after a join.

### Results

| measure | LLVM before | LLVM after | native before | native after | float `/` (pre-#828) |
|---|---|---|---|---|---|
| micro `$s += $i/($i%7+1) + ($i*3)/2`, 60M | 0.793 | **0.087** | 0.499 | **0.209** | 0.06 / 0.09 |
| locals loop (`$q = $i/($i%5+1); $r = $q*3-$i; if ($r > 100) …`), 30M | 0.657 | **0.046** | 0.509 | **0.106** | 0.036 / 0.045 |
| spectralnorm | 0.062 | **0.029** | 0.095 | **0.033** | 0.02 / 0.02 |
| mandelbrot / nbody / sieve / loop | 0.041 / 0.048 / 0.042 / 0.071 | same | 0.040 / 0.037 / 0.029 / 0.084 | same | |

Whole `bench/cases` (57, interleaved per case): geomean native / LLVM **0.931 → 0.913**; new / base 0.997 on LLVM,
0.977 natively — spectralnorm is the mover, every other case within the noise of a 10–30 ms run (re-timed the
outliers: generator_yield, unset_churn, bcmath_big, refslot identical). Self-compile (`compile --backend=native -j 9
src`): base 102 / 120 s, new 100 / 105 s — no change beyond the host's noise.

The native micro stays 2.3× the float version: one `sdiv` + exactness check per iteration in a loop LLVM unrolls
and interleaves; the native backend runs it straight. The LLVM spectralnorm is 1.45× the float version: `A()` is
inlined (it was a call with the boxed result), but its int path runs three overflow-checked adds, a multiply and the
exactness test of `/ 2` where the float version ran one `fdiv` chain.

**Semantics fixed on the way** (both backends unless noted): `(16 / 2) / 2` was `float(4)` (php: `int(4)`); unary
`-` of an `int|float` holding `0.0` was `0` on LLVM (php: `-0`); a closure capturing an `int / int` local saw a
float (`fn () => $w * 2` printed `float(8)` on LLVM) because the capture was typed before InlineClosures retyped
the division.

**Gates**: `bin/build` three times, gen1 == gen2 == gen3 (`66eab9c2`, stdlib `8151d3dd`); `tests/native/run.sh -P 4`
542 / 542 (new case `num_union_unboxed`, also in tests/aot), scaling ok; `tests/aot/run.sh -k` div 8, arith 15,
float 66, int_ 92, pow 5, abs 14, overflow 8, numeric 25, compare 28, cast 45, bcmath 4, overload 3, sum 9, math 9,
json 38, printf 18, closure 122: all pass. `native_refusals.sh --run`: **2 830 pass / 28 wrong** (the known 28;
`mysqli_surface` / `mysqli_fq_reflection` refuse on `PDOStatement__buildRow`'s cell verifier with the base compiler
too).

**Linux gate owed**: every change on the LLVM path and the front end (`Type`, `InferNodes::inferDiv`, `InferCalls`
abs, `MaterializeBoxes`, `Ownership`, `NumLocals`, `LocalSlots`, `EmitLlvmNum` and its hooks in
`EmitLlvmExpr` / `Locals` / `Memory` / `Module` / `Builtins`) and the native `Thread` pass need the Linux runs.

**What remains**: `int|float` parameters and returns still box at the call boundary (a pair in two registers would
change every signature table; no profile asks for it yet); a float-typed return / argument of an `int|float` on LLVM
still goes through `tagged_to_double` after a box; `**` of two ints (`__mir_ipow`) still yields a cell, read
unboxed by its consumer; native loops are not unrolled.

**Merged into the epic** (`9c14b0716`, 2026-11-27): `bin/build` three times, gen3 `694ad2dd` (stdlib `0d8fa36a`); `tests/native/run.sh -P 4` 544 / 544, scaling ok (×2.16 instructions, ×1.90 footprint); LLVM aot `div` 8, `num_union` 1, `bcmath` 4: all pass.

## 51. Refusal round 10: references and the single refusals (2026-11-27, `spike/native-refusals`)

Plan: gaps.md item 8's removal criterion "tests/aot refused 0 / wrong 0 on native". Base: the epic at `4d51e2f30`.
Method: `tools/native_refusals.sh --run` over all of `tests/aot` (macOS arm64), each refusal traced with
`NBE_REJECT_TRACE=1`, each wrong case compared against the LLVM backend and against `php`.

### Tally

| | base `4d51e2f30` | final |
|---|---|---|
| pass | 2826 | **2867** |
| wrong | 28 | 29 (the extra one was refused before: `closure_container_no_leak`, #835) |
| refused (incl. front-end / extern) | 127 | **85** |
| skip | 2 | 2 |

No case that passed before fails now.

### What closed (by group)

- **References (the step-7 group, 18 cases).** A by-ref foreach over an element or a static property is bound per element
  like a property subject (front end, shared: `LowerFromAst::rebindRefTakenForeach`; `LowerStmts::foreachBindRef`
  keeps a static subject live instead of copying it into a temp); natively the element subject is re-read (a borrow)
  at each test and step (`LowerRefs::bindRefSubject`). `$w = &$p` across value classes: the typed side of an alias
  with a cell becomes a cell local (`refKinds` / `widensToCell`, binding and `cellBound` updated so the box release
  matches). A REF cell of a global (`["g" => &$g]` after `global $g`): every function's declaration of that global is
  a cell (`MirFixups::refCellGlobals`), so the static box holds a cell as a REF cell's box must (reference-cells.md).
  A typed element of a reference (a by-ref param's `$p[1]` into a by-ref param): a cell element through its REF box,
  a typed one through `a_ref_slot` from the box's value word. A cell property / cell static into a typed by-ref
  param (`sort($this->v)` of `mixed $v`, `array_pop(static::$stack)`): converted through a scratch (`refConvert`). A
  typed local into a cell by-ref param (`$inc($s)` of `function (&$v)`): a temp box read back in the local's class
  after the call (`BOX_BACK` post entry, the dynamic-call write-back `dynWriteBack`). A second element of one array
  by reference (`swap($xs[0], $xs[2])`): through the slot the first one separated, a missing key raising before
  anything grows. A reference to an uninitialized nullable / `mixed` typed property binds its null (`refInit`).
- **Arrays.** An element write initializes an uninitialized typed array property (`propWriteBack` sets the init
  bit); `unset($a[k1][k2])` through a typed scalar level walks php's FETCH_DIM_UNSET (absent: nothing; present: php's
  Error) without writing (`unsetScalarLevel`); a nested write through a cell element the front end narrowed to an
  array unboxes it (a REF element through its box) and boxes it back (`separated` / `writeBack`); a typed array
  param re-kinded to cells (`$p = $p : vec[cell]`) is cellified; `reset` / `end` / … of a cell local;
  `array_shift` / `array_pop` / `array_unshift` of a cell element or static route to their by-ref prelude bodies, and
  `array_unshift_ref` gets its variadic pack.
- **Dispatch / objects.** Targets that agree on the result but not on the parameters dispatch per arm, each arm
  converting to its own parameter list (`dispatchBoxed` with a raw result class); 8.5 clone-with (property stores on
  the copy); `Ffi\Ptr` `isNull()` / `offset()` / `->address` inline; an interface-typed `$x[$k]` is offsetGet's
  cell; a global read as a cell answers null when its string / object binding was unset (`unset($GLOBALS['x'])`
  stores the binding's null).
- **Control flow.** `goto` out of a try with a finally runs the finally blocks it leaves (`labelFinDepths`); a label
  inside a finally body is a block per inlined copy.
- **Dead arms of monomorphized clones.** `if (!is_array($x))` over a typed object / scalar local is decided by the
  type and the dead arm dropped (`MirFixups::pruneTypeConds`); what is left unreachable raises php's error instead of
  refusing: an object / array key, `??` / isset on a non-ArrayAccess object, an object into an array parameter.

### Wrong cases (29): all native-only

Every one passes on the LLVM backend. Checked against `php` too: `var_dump_closure_nested` prints exactly what php 8.5
prints natively; its expected file encodes the LLVM deviation, which is #811. The rest, by cause: TLS WebSocket
listener (`ws_tls*`, 3: the client cannot connect), cycle collection of Ds / SplFixedArray containers (4 leak
checks), array shapes not checked at the boundary (`shape_*`, 6), fresh temps freed at the statement end instead of
at once (`doc_var_array_over_mixed_value`, `debug_backtrace_limit_and_callee_temps`, `leak_fresh_obj_arg_on_throw`),
a resumed fiber's frames at their first-entry depth (`fiber_backtrace_depth`: the shadow ring keeps absolute
indices), backtrace object / class fields, the error site of a by-name call, by-ref spread through a dynamic call,
lazy objects, enum arrays through erased returns, `assoc_missing` / `string_as_array` / `nullable_string_builtins`
(hand-written superset expectations), a closure-array alias freed by its source's unset (#835, newly unmasked).

### Still refused (85)

Long tail, mostly one case per reason: front-end typing gaps a local read meets (`load_local` of `unknown` /
`string` / `float` / objects, 22), erased receivers and dynamic calls (`method_call : unknown`, `$ref = &invoke`,
`new_dyn_obj : cell`), ternary arms of a type guard (`typecheck_dead_guard_arm`), `#[Struct]` value classes (2: the
struct layout is not ported), FFI `f32` results, `manticore_unbox_int`, by-ref foreach over SplFixedArray, references
to elements of an unknown-element array (`closure_cell_elem_unbox`), the `mysqli` reflection cell producer (2).

**Linux gate owed:** the shared front-end change (by-ref foreach over element / static subjects bound per element)
changes LLVM IR for those programs; LLVM `-k foreach` / `-k ref` / `-k static` passed on macOS (95 / 347 / 108).

## 52. Runtime round 11: crc32, the int|float accumulator, the footprint step (2026-11-27, `spike/native-rt11`)

Plan: gaps.md items 8 / 9 (every bench case at or under ~1.1× of LLVM `-O2`), §49's list: crc32, int / int after #828
(§50: a float-context shortcut, constant divisors, loop unrolling), generator_yield, assoc, dyn_dispatch's `new $c` and
prop-read poly, and the ~0.25 GB self-compile footprint step at `8c0879ccc`. Base: the epic at `9c14b0716`. Method as
§45 (macOS arm64, shared host, load 5–12 through the bench; best of 5 wall per binary through a PHP `hrtime` wrapper,
the base compiler's and this round's binaries interleaved case by case, LLVM `-O2` built by each compiler).

### What was measured first

- **The division micro was not the division.** `$s += $i/($i%7+1) + ($i*3)/2` with `$s = 0` (an int) never reached §50's
  pair: the loop merge of an int entry and an `int|float` body pinned `$s` a plain cell (`loopMerge` → `joinDisagrees`),
  so every iteration boxed, ran the tagged add and dropped the old cell (LLVM 0.79 s, native 0.34 s for 60 M). §50's
  0.087 / 0.209 s micro starts from `$s = 0.0`: there the gap was two `sdiv` + exactness tests per iteration (the `/ 2`
  not strength-reduced: its constant sat in another block than the `div`) and a double crossing to a general register
  and back on the loop-carried chain (the pair's payload is a general register; `numPairs` joined a float arm by
  `fbits` and split it by `bitsf`).
- **The footprint step was the inline caches' target lists.** Each dynamic-call site's `calli` named every thunk of the
  program, comma-joined (`LowerClosures::dynCallIc`): one fresh string of every thunk's name per site, carried by the
  parked LIR, each part's symbol table and the inliner's / liveness walks' `explode`. A program with many thunks and
  many dynamic sites (the compiler itself) pays their product; the generated scaling programs have no dynamic call (§49
  saw no growth there). Confirmed by the fix: `mc1`'s footprint fell back to the pre-step level (below).
- **generator_yield**: per value, the consumer runs ~40 instructions (LLVM ~22: the running-flag test and update, the
  value's drop tests) and the resume function about as many as LLVM's (§49). A running-flag word of its own (no
  read-modify-write of the flags word on both sides of the call) measured 0.0457 → 0.0464 s: not the cost, not kept.
  Samples resume / consumer 397 / 179 against LLVM's 348 / 104.
- **assoc**: `__nrt_a_find_str` and `__nrt_hash_str` 47 % of the samples; every hit on a fresh `"key" . $i` called
  `str_eq` → `memcmp`.
- **dyn_dispatch `new $c`**: 64 ns per `new` in the bench's closure: `__nat_new_dyn` (registry lookup by name, `$ready`,
  `__nat_bind_named`, `__mc_refl_invoke`), arena enter / leave, cell retains and drops.

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. crc32() / hash('crc32b') (`__mc_crc32b`): arm64 the ARMv8 CRC32 instructions, 8 bytes per `crc32x`, the tail per `crc32b` — native: LIR op `crc32` (imm 1/2/4/8), encoder + AsmText (cross-checked against the system assembler), StdRuntime `CRC32`; LLVM: `llvm.aarch64.crc32x` / `crc32b` in `__mir_crc32b` (`"target-features"="+crc"`); x86_64 zlib's `crc32()` in chunks under its 32-bit length (both backends ask for `-lz`); the PHP slicing-by-8 body stays the bootstrap (`8ad7a0902`) | crc32 | 0.034 → 0.018 | 0.040 | **0.014** |
| 2. Loop accumulators: an int (or float) entry the body turns into `int\|float` is pinned `int\|float` — a numeric cell, not a plain one (`InferTypes::loopMerge`, `$numLoopLocals`) — so §50's unboxed pair takes it; a pair local may be returned (`NumLocals`: boxed fresh at the return, no retain on either backend). Native: a pair local keeps its double in an fvreg of its own and `numPairs` joins a float arm in an fvreg (no `fbits` / `bitsf` on the loop-carried chain); a division by a constant stays in the operand's block (LocalOpt's multiply-high); `numFast`: an `int\|float` tree of `+ - * /` over int leaves (constants, int locals, `%` by a constant) with a division, whose consumer reads a double, is computed in doubles behind one run-time range test of the leaves (each int php sees stays below 2^53, so the double is php's value converted; a `-0.0` php cannot have is normalized by `+ 0.0` at the root where one can arise), the exact arms from the same leaf values otherwise (`063afd006`) | micro, `$s = 0` / `$s = 0.0`, 60 M | 0.79 → 0.36 / 0.08 | 0.34 / 0.19 | **0.28 / 0.11** |
| | `$s = $s + $i / 3`, 30 M | 0.25 → 0.18 | 0.12 | **0.05** |
| 3. The inline cache's `calli` names `resolver,*` (LirOp: a last target `*` = others not named; EhVerify, the inliner and liveness treat it as unknown) instead of every thunk; the thunks stay live and hot through the resolver (`ab7cfcb02`) | self-compile footprint, `mc1` | | 2.41–2.48 GB (§49) | **2.22–2.23 GB** |
| 4. A generator's resume-function word read by `ldh` (immutable: the load goes once the inliner makes the call direct) (`a97cd25d7`) | generator_yield | 0.031 | 0.043 | 0.043 |
| 5. String-key probes (`find_str`'s match) compare keys of up to 16 bytes in place: two overlapping words, below 8 bytes the word ending at the last byte shifted past the header bytes it starts in (`ca2516726`) | assoc | 0.074 | 0.086 | 0.082 |
| 6. `new $c()` (no arguments, the name in a local) through a per-site four-way cache of (name address, constructor trampoline), the dynamic call sites' layout, filled by `__nat_new_dyn` (`__nat_ic_put`, the name held while cached) once the class is instantiable from any scope; a hit calls the trampoline with the empty list (`965783061`) | dyn_dispatch new-cls (10 M in the bench's closure) | | 637 ms | **183 ms** |

**Full `bench/cases`** (57 cases, interleaved per case): geomean native / LLVM **0.883 → 0.870**; LLVM new / base 0.987.

| case | LLVM | native before | native after | × before | × after |
|---|---|---|---|---|---|
| crc32 | 0.034 → 0.018 | 0.040 | 0.014 | 1.16 | **0.78** |
| dyn_dispatch | 0.508 | 0.264 | 0.244 | 0.52 | 0.48 |
| assoc | 0.074 | 0.086 | 0.082 | 1.12 | 1.11 |
| generator_yield | 0.031 | 0.043 | 0.044 | 1.39 | 1.42 |
| spectralnorm | 0.031 | 0.035 | 0.034 | 1.11 | 1.09 |
| fib / variadic_pack / implode_int / json_deep / nested_array_local | | | | 1.04–1.10 | 1.09–1.11 |

Every other case moved within the noise of a 10–60 ms run. **Above 1.1× after**: generator_yield (1.42×), assoc /
json_deep / nested_array_local (1.11×, the last two read 1.04–1.09× in other runs). The rest is at or under 1.10×.

**Self-compile** (gaps.md 7c; `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, alternating,
host load 15–38 from other sessions):

| compiler | wall | user | peak RSS | footprint |
|---|---|---|---|---|
| LLVM-built (`bin/manticore`) | 108.6 / 111.4 s | 223.3 / 222.5 s | 2.42 / 2.84 GB | 2.63 / 2.63 GB |
| `mc1` (built by it, native) | 115.1 / 114.3 s | 223.0 / 222.5 s | 2.37 / 2.35 GB | **2.23 / 2.22 GB** |

`mc1` / LLVM-built: wall **1.04×**, user **1.00×**, footprint **0.85×** (§49: 1.11×, 1.01×, 0.91×; `mc1` 2.41–2.48 GB).

**Not done.** Native loop unrolling (task 2c): the micro's remaining 1.4× (0.11 vs 0.08 s) is two `fdiv`s, the
leaf range test and the constant materializations Licm leaves in a loop whose layout span holds a call (the cold raise
paths): unrolling is a general LIR change with its own code-size and scaling budget, not started. The float-context
shortcut on the LLVM path (LLVM is at 0.08 s on the micro, its exact path already jump-threaded). prop-read poly (one
join cell per class arm across the loop). generator_yield's gap is not located: per-value work matches LLVM's, the
running-flag protocol is not it.

**Bugs found on the way**: none new. Under Rosetta the x86_64 native cases that call hash() fail to link (no x86_64
OpenSSL on the host): `crc32_hw` and `num_local_return` carry `// @nbe-openssl`; `crc32_plain` covers zlib's path.

**Checks** (HEAD `965783061` + tests): `bin/build` three times, gen1 == gen2 == gen3 (`8fbb4dad`, stdlib `ee2f3a09`);
`tests/native/run.sh -P 4` **548 / 548**, scaling ok (×2.17 instructions, ×2.03 footprint); `MC=bin/mc1
tests/native/run.sh -P 4` **549 / 549** (with `crc32_plain`), scaling ok (×2.16, ×2.38); `--arch x86_64` (Rosetta):
num_ (15), crc32 (2), new_dyn (3), gen_ (9), assoc (3), dyn_call (8) pass; the encoder cross-check
(`tools/native_probe_encoder_test.php`, the four CRC32 forms added) passes. `tests/aot/run.sh -j 4 -k` (LLVM) div 8,
arith 15, float 66, int_ 92, num 83, generator 55, abs 14, overflow 8, compare 28, cast 45, closure 122, dyn 184,
json 38, bcmath 4, sum 9, math 9, pow 5, loop 46, foreach 95, printf 18, num_ 46, crc32 1, new_ 28, hash 12: all pass.
New cases `crc32_hw` (both suites), `crc32_plain`, `num_float_ctx`, `num_local_return` (both), `new_dyn_site_cache`.
`native_refusals.sh --run` (alone among the gates): **2 833 pass / 28 wrong** (baseline 2 830 / 28; the known 28).

**Linux gate owed**: shared front end (`InferTypes::loopMerge` / `InferNodes`, `NumLocals`), the LLVM path
(`EmitLlvmModule::emitReturn`, `__mir_crc32b` — its x86_64 zlib arm untested here: no x86_64 LLVM run on this host),
and the native x86_64 paths (StdRuntime `CRC32` through zlib, the new op mixes) ran only under Rosetta:
`tests/native/run.sh --linux [--arch x86_64]` and the LLVM suite on Linux. A CPU without ARMv8 CRC32 (optional in v8.0)
would trap on crc32(): no run-time check.

**Merged into the epic** (`1e5bdabd6`, 2026-11-27): `bin/build` three times, gen2 == gen3 `cc7a28fd`; `tests/native/run.sh -P 4` 549/549, scaling ok (×2.17 instructions, ×1.99 footprint).

## 53. Runtime round 12: the callee-saved slots, Licm over cold paths, dynamic reads (2026-11-27, `spike/native-rt12`)

Plan: §52's leftovers — generator_yield (1.42×, cause unknown), assoc (1.11×), native loop unrolling and Licm out of loops
with cold raise paths (division micro 1.4×), the float-context shortcut on LLVM, dyn_dispatch's prop-read poly (3×).
Base: the epic at `1e5bdabd6`. Method as §52 (macOS arm64, shared host; best of 5 wall per binary, the base compiler's
native, this round's native and LLVM `-O2` binaries interleaved case by case).

### What was measured first

- **generator_yield was not the code, it was the stack.** `/usr/bin/time -l` on 20 M values: LLVM 107 instructions and
  14.2 cycles a value, native 108 instructions and **23.6 cycles** (IPC 7.5 vs 4.6). Same work, a latency chain. Edited
  `--emit-asm` text, relinked by `cc`, bisected it: dropping the running-flag protocol on both sides −1 %, the
  per-yield store of an unchanged frame word 0, `mov sp, x29` in the epilogue 0; saving and restoring the resume
  function's callee-saved pairs by **sp instead of x29** −37 % (124 → 78 M cycles, below LLVM's 86 M). The consumer's
  `$sum` lives in x20 across the resume call; the callee stores x20 on entry and loads it on exit. Apple cores forward
  a store to a later load through the same sp slot without the memory round trip; by x29 the reload waited the full
  forwarding latency, on `$sum`'s loop-carried chain every value. Every native function with a frame record had it.
- **The division micro's constants stayed in the loop** because the loop had more than one outside entry: the
  overflow arms of `$i * 3` and `+` go on in floats in cold blocks Lower lays out at the function's end and jump back
  into the span. Licm took a loop only with one entry and a call-free span.
- **prop-read poly**: `$o->$p` on a 4-class receiver held one cell per class and name (9) in words live across the
  whole function (the closure's loop counter spilled to the stack), and the class switch ran before the name compare
  even though three of the four classes read every name alike (`$w` redeclared at the same slot).

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. arm64: callee-saved pairs saved and restored by sp (`[sp, #frame − 16(k+1)]`, the same addresses compact unwind expects below x29); x29 stays the base past a pair's imm7 reach (`b12140ce9`) | generator_yield | 0.0328 | 0.0472 | **0.0305** |
| | assoc (find_str / ix_add prologues) | 0.0751 | 0.0833 | **0.0738** |
| 2. Licm: a loop is its back edge's span, plus the cold blocks that leave and come back without passing the preheader (when every other entry is one of them and they have no entry of their own), minus the span's blocks that leave for good; the call-free test and the candidates look at the blocks that reach the back edge again (spans with a call or a cold entry walked up to 512 blocks, cold paths up to 32) (`49408a0c9`) | division micro (`$s = 0.0`, 60 M) | 0.085 | 0.109 | **0.085** |
| 3. `$o->$name`: every arm answers +1, the site holds the joined cell once; classes whose reads lower alike (`readSig`: slot offset, init map, get hook, slot type, init test, display name — not the declaring class unless the init test names it) share one arm, for dynamic and fixed names (`6e98380f1`) | dyn_dispatch prop-read poly (2 M) | 5 ms | 15 ms | **9 ms** |

Loop unrolling (task 3) was not needed for the division micro: with the constants hoisted it equals LLVM. Not built.
The float-context shortcut on the LLVM path (§52 2a): not done — it speeds up LLVM, not native, and needs its own port of
`numFast` into `EmitLlvm`; not cheap.

**Full `bench/cases`** (57 cases, interleaved per case): geomean native / LLVM **0.873 → 0.863** (http_parse /
http_scale / tokenize print timings: their outputs differ by design).

| case | LLVM | native before | native after | × before | × after |
|---|---|---|---|---|---|
| generator_yield | 0.0328 | 0.0472 | 0.0305 | 1.44 | **0.93** |
| assoc | 0.0751 | 0.0833 | 0.0738 | 1.11 | **0.98** |
| sort | 0.0215 | 0.0202 | 0.0183 | 0.94 | 0.85 |
| tokenize | 0.0496 | 0.0463 | 0.0432 | 0.93 | 0.87 |
| unset_churn | 0.0118 | 0.0094 | 0.0087 | 0.80 | 0.74 |
| fib | 0.1408 | 0.1580 | 0.1572 | 1.12 | 1.12 |
| spectralnorm / json_deep / nested_array_local / in_array / htmlspecialchars / funcarr | | | | 1.04–1.08 | 1.07–1.08 |

Every other case moved within the noise of a 10–60 ms run. **Above 1.1× after**: fib (1.12×, also before; 1.04–1.10 in
§52's runs). Its native body checks `$n - 1` / `$n - 2` for overflow (`mov` of the constant, `subs`, `b.vs`) where
LLVM knows `$n >= 2` from the branch: ValueRange has no edge refinement and no half-bounded ranges.

**Self-compile** (gaps.md 7c; `--backend=native --no-analyze --no-cache -j 9 src`, `/usr/bin/time -l`, alternating):

| compiler | wall | user | peak footprint |
|---|---|---|---|
| LLVM-built (`bin/manticore`) | 110.6 / 98.4 s | 215.6 / 206.3 s | 2.63 / 2.46 GB |
| `mc1` (built by it, native) | 105.9 / 98.4 s | 201.6 / 196.0 s | 2.14 / 2.05 GB |

`mc1` / LLVM-built: wall **0.96–1.00×**, user **0.94–0.95×**, footprint **0.81–0.83×** (§52: 1.04×, 1.00×, 0.85×).

**Bugs found on the way** (repros, not filed): `tests/aot/repro/wrong/dyn_prop_union_get_magic.php` (LLVM: a dynamic-name
read on a class-union receiver answers 0.0 for a class whose `__get` answers it; the subclass-slot half is #710) and
`tests/aot/repro/wrong/native_dyn_prop_vis_names_declaring_class.php` (`// @native`: the Error of a dynamic-name read of
an inherited protected property names the declaring class, php names the object's class).

**Checks** (HEAD `b038f80d8`): `bin/build` three times, gen1 == gen2 == gen3 (`bfd25c46`, stdlib `6386f080`);
`tests/native/run.sh -P 4` **551 / 551**, scaling ok (×2.18 instructions, ×2.17 footprint); `MC=bin/mc1
tests/native/run.sh -P 4` **551 / 551**, scaling ok (×2.17, ×2.23); `tests/native/run.sh --asm -P 4` (AsmText through
`cc`: the sp-based `stp` / `ldp` / `ldr`) **551 / 551**; `--arch x86_64` (Rosetta): gen_ (9), dyn_prop (3), licm (2), num_ (14),
prop (37), new_dyn (3), dyn_call (8) pass; the encoder cross-check (`tools/native_probe_encoder_test.php`) passes.
`native_refusals.sh --run` (alone among the gates): **2 833 pass / 28 wrong** (the known 28; one earlier run read
2 832 / 29 with a ws_tls case flaking under host load). New cases `dyn_prop_poly_arms`, `licm_cold_rejoin`.
No shared front-end or LLVM file changed: the Linux gate owed is the native one (`tests/native/run.sh --linux [--arch
x86_64]`) for the Licm and dynamic-read changes; the arm64 frame change is target code shared by Mach-O and ELF.

## 54. Refusal round 13: shapes at the boundary, string offsets, #835 (2026-11-27, `spike/native-ref13`)

Plan: gaps.md item 8's removal criterion "tests/aot refused 0 / wrong 0 on native". Base: the epic at `873a842a4`
(round 10 merged). Method: `tools/native_refusals.sh --run -v` over all of `tests/aot` (macOS arm64), each refusal
traced with `NBE_REJECT_TRACE=1`, each wrong case against php and the LLVM backend. All changes are in
`src/Compile/Native/` (no shared front-end or LLVM emitter file changed).

### Tally

| | base `873a842a4` (2 990 cases) | final (2 992 cases) |
|---|---|---|
| pass | 2874 | **2891** |
| wrong | 29 | **25** |
| refused (incl. front-end / extern) | 85 | **74** |
| skip | 2 | 2 |

No case that passed before fails now (the two new cases, `native_closure_vec_alias_unset` and
`string_offset_mixed_key`, pass). Closed: 11 refusals, 4 wrong cases (`closure_container_no_leak` = #835,
`shape_typeerror`, `shape_nullable_raw`, `shape_mono_arg`). A first cut of the never-stored null static took
`global $x` declarations too (the same `StaticLocalDecl_`, `@g_` cell) and turned 9 global counters into float bits:
caught by the tally, the rule now asks for a `__sl_` cell and no `++` / `--`. The first shape guard took only the inline
int tag for an int claim: `mc1` (the compiler built natively) refused its own `array{0: int, …}` rows whose int had
left 48 bits ("key 0 must be of type int, int given"); a BIGINT box passes an int or float claim, as in
`__mir_elem_kind_is` (`shape_bigint_field`).

### What closed

- **#835: a closure-array alias freed by its source's unset.** `$z = $a` between `Closure[]` locals: OwnershipFlow
  co-owns the store by a retain (`InsertMemoryOps::arrayAliasCoOwns` answers yes for two closure element types) and
  schedules no `ownNew`, the emitter takes the +1. Native asked the same predicate after `eraseCallables` had rewritten
  both types to `vec[cell]`, got no, and stored a borrow: `unset($a)` freed the buffer the copy walked. The answer is
  now taken before the erasure (`LowerClosures::$closureAliasStores`). Repro promoted to
  `tests/aot/cases/native_closure_vec_alias_unset`.
- **Array shapes at the boundary (EmitLlvm's `__mir_elem_kind_is`).** A field read the front end marked
  (`ArrayAccess_::$shapeCheck`) over a cell buffer now checks the claim against the cell's tag (an int passes a float
  claim, null only a nullable field) and raises php's `array{…} key k must be of type T, U given`
  (`Lower::shapeGuard`). A read-only parameter declared as a shape whose fields typed its buffer
  (`array{name: string, hits: int}` as `assoc[string, …]`, `array{get: ?string}` as `assoc[string, string]`) keeps the
  argument's own buffer (`MirFixups::shapeParams`): converting the whole argument at the call raised the argument's
  error instead of the field's, read a null field as its class's zero (`?? 'x'` never fired) and converted a
  non-numeric string to 0.
- **String offsets of any key type.** `$s[$k]` / `isset($s[$k])` / `$s[$k] ?? d` / a write with a key that is not an
  int (a cell, a string, null, a float) go through php's key rules in the prelude (`__mir_str_offset`,
  `__mir_str_offset_isset_key`, `__mir_str_offset_coalesce_key`, reached by `Lower::reachable`), an int cell inline
  (`strKey` / `strKeyed`); a fresh base (`sb()[si()] ?? d`) is held in a temp. Was: int cells only, everything else
  refused.
- **Single refusals.** `static $u = null; return $u;` (never stored: a cell, `nullStatics`); `$c ??= f()` on a static
  declared null (the zero word is null, isset's rule); an enum conditional with a null arm boxed into a cell
  (`$k === null ? null : $a[$k]`); `(object)$o` of an object (itself, retained: the cast is owned on every path),
  `(object)$cell` (php's per-kind rules, `cellToObject`), `(array)$scalar`; FFI `float` (f32) results widened to the
  double in LIR (`f32ToF64`: exponent rebase, infinities / NaN, subnormals by an exact multiply); `Enum::from` /
  `tryFrom` of an erased or other-scalar argument (coerced as php's `int|string` parameter, evaluated once);
  `isset()` of a desugared cell call (`isset($GLOBALS[$k])`); a cell element read off a fresh array temp (held to the
  statement end); a `mixed` property the front end narrowed (`$b->v instanceof A` then `$b->v->n`); a call the front
  end typed null boxed into a cell (run for its effects).

### Still refused / wrong

Wrong (25, all native-only): TLS WebSocket listener (`ws_tls*`, 3), cycle collection of Ds / SplFixedArray containers
(4 incl. `splfixed_cell_ownership`), fresh temps freed at the statement end (`doc_var_array_over_mixed_value`,
`debug_backtrace_limit_and_callee_temps`, `leak_fresh_obj_arg_on_throw`), backtrace fields (`fiber_backtrace_depth`,
`debug_backtrace_object`, `dyn_name_call_error_site`), lazy objects (2), `spread_byref_array_writeback`,
`enum_array_erased_slots`, `fcc_implementers_disagree`, `weakmap_weakreference`, the hand-written superset
expectations (`assoc_missing`, `string_as_array`, `nullable_string_builtins`), `var_dump_closure_nested` (php-exact,
#811 is the LLVM side), and two shapes: `shape_nested_raw_json` (a shape inside a container parameter,
`array<int, array{0:int,1:int}>`, is still converted at the call: the nested field's error and a non-numeric string
read as 0) and `shape_container_field_erased` (a string-keyed `$g[$w][] = $i` local the front end types `vec[cell]`,
read through a shape field as `assoc`: SIGSEGV in `lookup_s`).

Refused (74), by cause: front-end typing gaps a local read meets (~18: `load_local` of unknown / float / string /
objects — nullable arrays typed as their array, `static $t;` holding a string, a bool local `??=` before any store,
narrowed unions); erased receivers (`method_call : unknown` of Closure methods on a cell, `new_dyn_obj : cell`, a
`void`-typed dynamic static call in a condition, `$ref = &invoke`); `#[Struct]` (2); `manticore_unbox_int`; by-ref
foreach / bound-class iteration over SplFixedArray (3); REF cells of unknown-element arrays (`closure_cell_elem_unbox`,
`byref_erased_array_element`, `byref_typed_param_vivified_null_no_typeerror`); the `mysqli` cell producer (2); a float
key into a cell base (`arrayaccess_offset_not_canonicalised`); the nested string fetch `$s[$k][0]` under `??` / isset
(`branch_join_rekind_local`); a null-typed local read (`null_only_return_is_null`); single shapes (array union of a
typed and an unknown operand, `(object)` of an int, reflection defaults that are expressions, etc.).

### Gates

`bin/build` three times after the last compiler change: gen1 == gen2 == gen3 (`627c59f8cb83`, sha256 of
`bin/manticore`); `tests/native/run.sh -P 4` 549 / 0 (scaling guard ok); `mc1` (`compile --backend=native -j 9 src`)
the same 549 / 0; the tally above (no case that passed fails); every touched `tests/aot` case natively with
`--arch x86_64` under Rosetta passes (`closure_container_no_leak` links OpenSSL, which this host lacks for x86_64).
No shared front-end or LLVM emitter file changed: the Linux gate is owed only for the native backend itself
(`tests/native/run.sh --linux [--arch x86_64]`).

## 55. Runtime round 14: branch-learned ranges, name-first dynamic reads (2026-11-27, `spike/native-rt14`)

Plan: §53's leftovers — fib (1.12×: ValueRange cannot learn `$n >= 2` from the branch) and dyn_dispatch's prop-read poly
(1.8×). Base: the epic at `ba79b13ca` (round 13 runs concurrently and takes §54). Method as §53 (macOS arm64, shared
host; best of 5 wall per binary, the epic compiler's native, this round's native and LLVM `-O2` binaries interleaved case
by case).

### What was measured first

- **fib**: the native body was LLVM's but for `mov` of the constant, `subs`, `b.vs` on `$n - 1` and `$n - 2`.
- **prop-read poly** (`$poly[$i & 3]->$p` over four subclasses, a 20 M micro: native 134 ms, LLVM 58): per read, the
  class id loaded (two loads) and compared, then the name compared per class arm (address, length, first byte for `n`
  before `w`), and — the largest item — `$s += $cell` dropped the old `$s` through an unconditional call to
  `__nrt_cell_drop`: an ownership `drop` of a cell local (`memoryOpNoZero` / `dropFirstZeroes`) called the helper
  without the inline tag test every other cell rc step has.

### Changes

| step (commit) | measure | LLVM | native before | native after |
|---|---|---|---|---|
| 1. ValueRange: half-bounded ranges (`PHP_INT_MIN` / `PHP_INT_MAX` as open bounds, closed bounds within ±(2^62 − 1)); a `cbr` narrows both operands on its taken / not-taken edge (`lt le gt ge eq ne`, unsigned `lo ls` under a non-negative bound; compare operands are tracked vregs); an `ovf`'s result keeps its range on the no-overflow edge only; an overflow test is exact on open sides (`$n - 1` on `[2, +∞)` cannot cross, `$n + 1` on `[1, +∞)` can); widening opens each bound that moved; a dropped check with a small constant becomes `addi` / `subi`. Fix on the way: a widened state equal to the last exit no longer requeues the successors (an edge-learned range absent from the old state looped forever) (`ea31019fa`) | fib | 0.1448 | 0.1598 | **0.1567** |
| 2. Ownership drops / retains of cell locals through `cellRc` (`ownCall`): a number or null skips the call (`23a062328`) | prop-read poly micro | 58 ms | 134 ms | (with 3) |
| 3. `$o->$name` name first (`dynReadByName`): the name's address against every literal the receiver's classes declare, then their bytes (`strIsLitBytes`), then per name one arm per class group (`readSig`; `cidSwitch`, shared with `cellObjSwitch`): one group — the typical inherited slot — loads no class id and tests nothing; classes lacking the name go to the shared miss (`__get(name)` / bag / "Undefined property" per class). The class id is loaded per arm that needs it. Sites whose classes declare more than six names probe a per-site cache first (bss, four 32-byte entries `(class id, name address, offset, kind)`, round-robin): a hit loads the word at the offset and boxes it by kind (untyped cell: retained; int: `boxInt`); only a literal name's address fills it (immortal, never another string's), only for a visible hookless int / untyped slot with no init test. A non-object receiver's Error names the property (`Attempt to read property "a" on string`, as php) (`09ce98eff`) | prop-read poly micro | 58 ms | 134 ms | **58 ms** |
| | dyn_dispatch prop-read poly / mono (2 M) | 5 / 8 ms | 15 / 9 ms | **6 / 4 ms** |

fib's rest (1.08×) is the frame: native `stp x29, x30, [sp, #-16]!; mov x29, sp; sub sp; stp` against LLVM's three `stp`,
and LLVM fuses the `cmp $n, #2` with `$n - 2` (`subs`). Not done.

**Full `bench/cases`** (57 cases, interleaved per case): geomean native / LLVM **0.875 → 0.862** (base re-measured the
same day; §53 read 0.873 → 0.863).

| case | LLVM | native before | native after | × before | × after |
|---|---|---|---|---|---|
| fib | 0.1448 | 0.1598 | 0.1567 | 1.10 | **1.08** |
| dyn_dispatch | 0.5096 | 0.2462 | 0.2265 | 0.48 | **0.44** |
| assoc | 0.0804 | 0.0882 | 0.0743 | 1.10 | 0.92 |
| generator_yield | 0.0330 | 0.0453 | 0.0309 | 1.37 | 0.94 |
| implode_int | 0.0280 | 0.0296 | 0.0310 | 1.06 | 1.11 |
| typed_coerce | 0.7317 | 0.6879 | 0.7127 | 0.94 | 0.97 |

assoc and generator_yield moved by the base binary (the epic worktree's `bin/manticore` evidently predates round 12's frame change: §53
 measured them at 0.98 / 0.93 already); implode_int and typed_coerce are within a 30 ms run's noise
(no code on their paths changed). **Above 1.1× after**: implode_int (1.06–1.11 across runs).

**Self-compile**: `mc1` built by this round's compiler in 112 s wall / 227 s user / 2.46 GB peak footprint (host shared
with another round's builds; no paired LLVM-built measurement this round).

**Checks** (HEAD `09ce98eff`, docs aside): `bin/build` three times, gen1 == gen2 == gen3 (`ecbe1f16`, stdlib
`92a12751`); `tests/native/run.sh -P 4` **553 / 553**, scaling ok (×2.19 instructions, ×2.06 footprint); `MC=bin/mc1
tests/native/run.sh -P 4` **553 / 553**, scaling ok (×2.17, ×2.56); `--arch x86_64` (Rosetta): value_range (2),
dyn_prop (4), prop_ (24), num_ (14), fib (13) pass, dyn_ 30 / 31 — `leak_clo_dyn_args`, the known Rosetta-only sum
(§48); `native_refusals.sh --run`: **2 874 pass / 29 wrong** (epic baseline 2 867 / 29). No isel or encoder change
(no `--asm` / encoder cross-check). New cases `value_range_branch` (fib, the negative cases where the check stays:
`$n - 1` below 2, `$n + 1` above 0, `$n - PHP_INT_MAX` below 0, a doubling loop) and `dyn_prop_name_first` (one
offset, a name only some classes have, `__get`, private / protected, uninitialized typed, `??`, a built name, the
inline cache over five classes and eight names, a big int through it, non-object receivers).
No shared front-end or LLVM file changed: the Linux gate owed is the native one (`tests/native/run.sh --linux [--arch
x86_64]`).

## 56. Refusal round 15: front-end typing gaps, shapes in containers, consumed temps (2026-11-27, `spike/native-ref15`)

Plan: gaps.md item 8's removal criterion "tests/aot refused 0 / wrong 0 on native". Base: the epic at `ec2bc9de7`
(round 13 merged; round 14 takes §55). Method as in §54: `tools/native_refusals.sh --run -v` over all of `tests/aot`
(macOS arm64), each refusal traced with `NBE_REJECT_TRACE=1`, each wrong case against php and the LLVM backend.

### Tally

| | base `ec2bc9de7` (2 993 cases) | final (2 993 cases) |
|---|---|---|
| pass | 2892 | **2912** |
| wrong | 25 | **22** |
| refused (incl. front-end / extern) | 74 | **57** |
| skip | 2 | 2 |

No case that passed before fails now.

### What closed

Front-end typing gaps (shared front end; the LLVM IR changes too):

- **`static $t;` in a function named `g`** (`static_local_holds_object`): the static's cell was `@<fn>__sl_<name>`, so a
  function `g`'s cell `@g__sl_t` started with the global prefix `@g_` and every scan took it for the global `$_sl_t`:
  the static kept its hard-lowered `int` and its string stores were refused. The cell is now `@__sl_<fn>__<name>`
  (`LowerFromAst::lowerStaticLocal`), never a global's prefix.
- **`$g[$w][] = $i` with a string `$w`** (`shape_container_field_erased`): only a direct `$g[$w] = v` marked the local
  string-keyed; a nested store's key on the root now does too (`InferScans::scanAssocNode`), so `$g` is
  `assoc[string, cell]`, not `vec[cell]` (the shape field read it as `assoc`: SIGSEGV in `lookup_s`).
- **`array|float` returns** (`std_runtime_info`, `gettimeofday`): the int → float return coercion wrapped every return
  in one shared `__i2f` temp, so the array return and the float return joined in one local (and the array arm was
  `(float)`-cast in the dead branch). An array literal return is no longer wrapped, and each wrapped return has its own
  temp, named by its position (`LowerFns::lowerReturnValue`; the same text in every program).
- **`$show ??= …` before any store** (`fused_map_cell_key_converges`): a local whose `??=` read meets no store (a
  loop's first pass) and whose stores there put a scalar is a cell (`InferNodes::collectCoalesceScalarLocals`, into
  `refCellLocalsCur`): a raw `false` cannot be told from the null start. Natively an array store counts too (`[]` is the
  null buffer).

Native, at the consumers the front end's types meet:

- **Shapes inside containers** (`shape_nested_raw_json`): a parameter `array<int, array{0:int,1:int}>` only walked by a
  value foreach erases like a shape parameter (`MirFixups::shapeParams`): the container takes cell-buffer elements,
  the foreach value var the erased shape, so the field read checks its claim (php's `array{0: int, 1: int} key 1 must be
  of type int, string given`) instead of the whole argument converting at the call (a non-numeric string read as 0).
  A memory op's naming of a local is no read. A field the front end typed over a cell buffer inside a `??` / isset probe
  (`$t[0]['a'] ?? []`) is the element cell, checked, its payload the next level's word (`probeElem`).
- **Consumed temps freed at once** (`consumed_temp_freed_before_next_arg`, `doc_var_array_over_mixed_value`): EmitLlvm's
  `consumedSpillDrop` ported: a `__fb_` spill that `(bool)`, `!`, a comparison, `instanceof` or a one-argument bool call
  consumed is released right after the consumer answers (`Lower::expr`), a spent ternary condition before its arms.
- **Nullable values of other classes**: a function whose array return the front end narrowed past a `return null;` is
  a cell return (`eraseUnknownParams`, as `?array`); a null-typed call into a `?string` local runs for its effects and
  stores the null string; `is_null` / `is_string` of a string local test the null string; a local proven null at a type
  test is not read; a function the front end typed `null` returns nothing a caller reads.
- **Cell locals read under another type**: `isset()` of a cell local typed otherwise at the read (extract()'s
  rebinding), a `??` left of an untyped read of a cell local, a borrowed cell narrowed to a string stored into a string
  local (its payload, co-owned), a store into a cell local used as a value (its payload; the null string for a null
  string cell).
- **Closures**: a by-value capture of a name the enclosing scope never assigns (an arrow fn's own `$parent = …`) is a
  null cell slot; a param reassigned another pointer class (`use ($pipe)` then `$pipe = new Mw`) is a cell boxed at
  entry; a reference whose box holds a cell boxes typed stores.
- **Singles**: `!$obj` / `(!$o) instanceof C` (object truthiness); an int parameter of an internal function given a
  float or a cell (`str_repeat('-', $f)`: php's coercive rule, `intArg`); `cstr_to_str` / `str_from_buffer` of a
  `Ptr|false|null` cell; a union of classes into a string parameter (`__toString`); `/** @var C */ $o = new $class()`
  (a cell local).

### Still refused / wrong

Wrong (22, all native-only): TLS WebSocket listener (`ws_tls*`, 3), Ds / SplFixedArray cycles (4 incl.
`splfixed_cell_ownership`), backtrace fields (`fiber_backtrace_depth`, `debug_backtrace_object`,
`dyn_name_call_error_site`) and `debug_backtrace_limit_and_callee_temps` (a callee's temp released after the trace
line), lazy objects (2), `leak_fresh_obj_arg_on_throw` (below), `spread_byref_array_writeback`,
`enum_array_erased_slots`, `fcc_implementers_disagree`, `weakmap_weakreference`, `var_dump_closure_nested` (php-exact,
#811 is the LLVM side), and the hand-written superset expectations (3, below).

Refused (57), by cause: erased receivers (`method_call : unknown` of Closure methods on a cell, a `void`-typed dynamic
static call in a condition, `$ref = &invoke`, `invoke result obj<TT> as cell`); `#[Struct]` (2); SplFixedArray (3:
by-ref foreach, bound-class iteration, `offsetGet` into a class); nested writes / probes through an ArrayAccess object
(`weakmap_nested_element_write*`, `intl_rb`, `ref_to_dynamic_property_array_writes_lost`); REF cells of
unknown-element arrays (`closure_cell_elem_unbox`, `byref_erased_array_element`,
`byref_typed_param_vivified_null_no_typeerror`); the `mysqli` cell producer (2); a by-ref out array tested by isset
(`openssl_cms_read`); a by-ref argument of an untyped capture (`openssl_throws_more`); by-ref array builtins on a
property of a union receiver (`polymorphic_receiver_prop_inplace`); a float key into a cell base; the nested string
fetch under `??` / isset (`branch_join_rekind_local`); reified claim routing (`reified_arrayaccess_claim_routes`,
`ds_reified_claim_routes`); single shapes (array union of a typed and an unknown operand, `(object)` of an int,
reflection defaults that are expressions, `manticore_unbox_int`, a dead guard arm's `unset`, etc.).

Investigated, not fixed here:

- **Ds / SplFixedArray cycles (4 wrong) and the SplFixedArray refusals (3)**: natively `__mc_nbuf_*` / `__mc_hmap_*`
  have no codegen builtins; the PHP twins (`src/Runtime/Stdlib/Buf.php`, `HMap.php`) keep each block's elements in a
  static registry keyed by the handle, so the collector sees them as held by a global and never as an edge of the
  owning object. Closing it needs native buffer builtins (the `BUF_*` / `HMAP_*` layouts of `MemoryAbi`) and an
  `E_NBUF` / `E_HMAP` edge row for `__mcbuf` (`LowerCycles::ccClassRows` skips it today).
- **`leak_fresh_obj_arg_on_throw`**: php's exception trace holds the call's arguments (`exception_ignore_args=0`), so
  the `D` passed to the throwing call dies with `$e` at the script end; natively the trace holds no arguments.
- **Hand-written superset expectations** (`assoc_missing`, `string_as_array`, `nullable_string_builtins`): the native
  output follows the warnings-are-exceptions rule (a missing key / an uninitialized string offset raises
  `OutOfBoundsException`, `strlen(null)` a `TypeError`); the `.out` files hold the LLVM path's older lenient output,
  which is not php's either (`assoc_missing.out` prints `5,0`, php prints `5,` and a warning). The expected files
  were not edited: the LLVM path and the expectations need one decision.

### Gates

`bin/build` three times after the last compiler change: gen1 == gen2 == gen3 (`18755248dae60fda`, sha256 of
`bin/manticore`); `tests/native/run.sh -P 4` 551 / 0 (scaling guard ok); `mc1` (`compile --backend=native -j 9 src`)
the same 551 / 0 (scaling ok); the tally above (no case that passed fails); the 20 newly passing `tests/aot` cases
natively with `--arch x86_64` under Rosetta: 17 pass, 3 (`cell_promoted_string_no_leak`, `extract_scope`,
`std_runtime_info`) link OpenSSL, which this host lacks for x86_64.

**Linux gate owed** for the shared front-end files: `src/Compile/Mir/Passes/LowerFromAst.php` (static cell name),
`InferScans.php` (nested-store key), `LowerFns.php` (per-site int → float temps), `InferNodes.php` (`??=` scalar
cells). LLVM `tests/aot/run.sh -k` static / coalesce / nested / float / return / shape / assoc / null passed on macOS
(108 / 26 / 76 / 67 / 80 / 56 / 26 / 89, 0 failed).

## 57. Round 16: main-merge fallout, the native repro sweep (2026-11-28, `spike/native-r16`)

Base: the epic at `db4fd5af8` (main merged: #812 missing-key / string-offset reads throw and null into internal scalar
params is a TypeError, #819 runtime hot paths, #822 the front end's property hop). Method: the native tally
(`tools/native_refusals.sh --run -v -P 4`, all of `tests/aot`, macOS arm64), `tests/aot/xfail.sh -k native`, each repro
against php and the LLVM backend.

### The merge broke the LLVM-built compiler, not only the native backend

After the merge every native compile aborted, segfaulted or raised `Undefined array key <address>` inside the compiler
(the tally and the native suite were all noise). An ASan build of the compiler (`MANTICORE_ASAN=1 build -O 0`) named
it: a heap use-after-free of an inner `string[]` list in `Lower::cidSwitch` → `cellObjSwitch`. The cause is on the LLVM
side (`EmitLlvmModule::paramEntryCopyIr`): a by-value array param copied on entry adopts its elements by
`releaseFlavor`, which says `assoc` (the repr walk) for `array<string, string[]>`, while the frame drops the copy as
`release_ownel_arrstr` (`Ownership::arrayRetainFlavor`'s nested rule). The repr adopt reads elements no producer
stamped and took the buffer alone, so the drop freed the caller's inner lists. #822's sharper parameter types made the
compiler's own `cidSwitch($groups, …)` (uasort on the param) take that path. The copy now uses the nested flavor
(`copy_deep_arrstr`); `tests/aot/cases/param_copy_nested_list_co_owned.php` printed `| ` (the freed list) before.

### Merge fallout in the native backend

- **One owner for a quiet read.** Main's `ArrayAccess_::$missThrows` (a source read outside `@`) replaces the epic's
  `$silenced`: natively a probe or a read the compiler made is quiet (null / `""`), a source read raises; native
  rebuilds of an access (`heldBase`, the cell-object switches, the string-key retry) carry the flag. `Param::$nullHinted`
  (the hint admits null, any type) and main's `Param::$nullRejectHint` (an internal function's scalar hint refusing null,
  carried in the `.sig`) are different facts and both stay.
- **`__str_byte_at`** (DemoteCharLocals): the native body loaded `s[i]` with no bounds or end-relative offset; it is now
  `__mir_str_byte_at`'s rule (0 out of range), and #812's third operand raises `Uninitialized string offset N`
  (OutOfBoundsException's constructor kept reachable).
- **#822's `dropSettledBoxBacks`** dropped a parameter's box-back (`$v = $v` stored cell) because the local had settled on
  cell; a parameter arrives in its declared representation, so the box-back is what boxes it (a by-ref dynamic call on a
  retyped `string $v` was refused). Parameters arriving non-cell keep theirs.
- `foreach` over a cell holding null walks nothing (another scalar stays the TypeError); `explode()` takes php's
  parameter names (#751's message prints them); `check_string_rc` no longer reads the poked string through `strlen`,
  whose #751 null guard now retains it around the call.

### Repros closed

| issue | repro | root cause |
|---|---|---|
| #787 #782 #786 | already fixed on the epic | promoted |
| #788 #784 | already fixed on the epic | promoted |
| #783 | `native_shape_param_claim` | both backends now check the shape claim at the field read (TypeError naming the key): promoted with that expectation, a difftest known divergence (php checks only the return type) |
| #832 | `native_cell_recv_arg_rebinds_receiver` | a scalar stored into a cell local answered the box word as the assignment's value; it answers the scalar now |
| #801 | `native_foreach_null_interface_aggregate` | a `Traversable`-only subject went through `cellForeachObj`, whose non-object arm raised `Error: null`; LLVM called `getIterator()` on null. Both walk nothing |
| #804 | `native_cufa_ref_array_param` | `call_user_func_array($f, [&$m])`: a positional by-ref entry fell to the runtime spread, refused on both backends; it is the variable itself, bound by a by-ref parameter |
| #781 | `native_spread_byref_method` | a spread into a callee known only at run time never bound by reference: `invokeArr` asks `dynRefPos` when no target is known |
| #807 | `native_weakmap_no_free_hook` | `__mc_weak_arm` natively stores `__mc_weak_forget` into `nrt_weak_hook`; `__nrt_obj_release_slow` calls it before the drop (the cycle collector's free path does not yet) |
| #836 (filed) | `native_dyn_prop_vis_names_declaring_class` | an inaccessible property's Error named the declaring class; php names the object's |
| #834 | NBE_EH_ASSERT warm cache | a chunk hit replays no body, so the `nrt_ea_*` data its object references was never emitted; an assert build's bundle carries it |

#829 (json unterminated string) and #831 (native `new $c(name: v)`) were already fixed on the epic; their issues
close when it merges.

### Skipped

- **#808** (`native_dyn_ref_prop_of_ref_local`, still XFAIL): a reference to a property of an erased receiver for a
  dynamic call whose target takes `mixed &`: `propSlotAddr` switches on the class only for a typed wanted class; a cell
  slot box per class (promoting each class's typed slot to a cell) is a design step of its own.
- **#806 / #615** (a string / array callable through a `callable` param becomes a Closure): the `callable` parameter's
  representation is a closure object on both backends; keeping the original value is an ABI change of every callable
  boundary.
- **#833** (LLVM `new $c(b: 7)` binds positionally): the LLVM dynamic-new chain (`newDynChainIr`) passes arguments per
  arm by position; named binding needs each arm to reorder against its constructor's parameter names (and
  `ReflectionClass::newInstanceArgs` with string keys fails the same way on LLVM).
- `foreach_non_array` (tally `wrong`): `pick("str")` over a `mixed` param: native raises the warnings-as-exceptions
  TypeError (`tests/native/cases/cell_arrayaccess_iter` expects it for an int), the expected file holds php's / the LLVM
  path's skip. One decision for both.

### Tally

| | R15 (`ec2bc9de7`, 2 993 cases) | after the merge fallout (3 002) | final (3 011) |
|---|---|---|---|
| pass | 2912 | 2922 | **2933** |
| wrong | 22 | 20 | **18** |
| refused (incl. front-end / extern) | 57 | 58 | **58** |
| skip | 2 | 2 | 2 |

The merge brought 9 cases (2 of them refused natively: `missing_key_read_throws`, a REF cell of an unknown-element
array; `arrayobject_nested_write_quiet`, main's `__mcGetW` quiet fetch through an ArrayAccess object); the superset
expectations R15 listed (`assoc_missing`, `string_as_array`, `nullable_string_builtins`) pass with main's new expected
files. The repro sweep moved 9 repros into `tests/aot/cases` (all pass) and fixed `spread_byref_array_writeback` and
`weakmap_weakreference` on the way. No case that passed before fails now (the non-pass lists diffed by name).

### Gates

`bin/build` four times on the final tree: gen0 == gen1 == gen2 == gen3 (`97e3e1290fc369f2`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 553 / 0 (scaling ok); `NBE_EH_ASSERT=1 tests/native/run.sh -k fib` 13 / 0 on a warm cache;
`tests/aot/xfail.sh -k native`: 1 XFAIL (#808), no XPASS; the tally above. LLVM `tests/aot/run.sh -k` for the
promoted cases and call_user_func / cufa / aggregate / iterator / weak / spread passed (2 / 3 / 9 / 22 / 4 / 90).

**Linux gate owed** for the shared files: `EmitLlvmModule.php` (param-entry copy flavor), `EmitLlvmControl.php`
(null aggregate foreach), `LowerExprs.php` (call_user_func_array by-ref entry), `InferTypes.php` (kept param
box-backs), `prelude/array_fns.php` (explode names).

## 58. Round 18: erased-receiver references, `callable` keeps its value, named `new $c` on LLVM (2026-11-28, `spike/native-r18`)

Base: the epic at `6ba583509` (§57's "Skipped" list). Method as §57 (macOS arm64, the tally, the native suite, each
repro against php and both backends). A round agent ran in parallel (heavy jobs behind one lock).

### #808: a reference to a property of an erased receiver

`$u($n->call)` where `$n` is `mixed` and some target of `$u` takes its argument by reference: the dynamic call hands a
REF cell (`LowerClosures::dynRefArg` → `refCellExpr`), and `propBox` refused any receiver not typed one class. The
contract (`docs/design/reference-cells.md`, references.md §10) is that a reference agrees with its target's
representation, and a typed slot a reference is taken to is stored as a cell (`Program::$tref`) — decided per class,
program-wide, before lowering (`trefScan`). An erased receiver can be any class, so:

- `LowerRefs::trefMarkErased` (from the dynamic-call scan of `trefScan`): a property of a `cell` receiver some dynamic
  target may take by reference marks `X::p` for every class `X` declaring a typed, non-readonly `p` — each such slot is
  a cell slot, the per-class "cell slot box" §57 asked for. Untyped slots are cells already.
- `LowerRefs::erasedPropRef`: a switch on the receiver's class (`cellObjSwitch`); a class whose `p` is a cell slot hands
  its box (`T_SLOT` with the slot's type source for a typed one, so the callee's stores are checked and coerced as php
  does through a typed reference; `SLOT_BOX` for an untyped one), any other class (readonly, hooked, invisible,
  dynamic / magic) a fresh box of the property's value.
- the stdlib demand (`Lower::dynArgProp`) loads the typed-reference helpers for such a call.

Ceiling: a readonly property reached this way and bound by a by-ref target is written to a box nobody reads (php raises
"Cannot indirectly modify readonly property"). Case `tests/native/cases/dyn_ref_prop_erased` (typed / untyped /
readonly receivers, a by-ref target that appends, one that stores an int into `string`). The LLVM backend does not
write back through a dynamic by-ref call into a typed property or any property of an erased receiver (filed #837,
`tests/aot/repro/wrong/dyn_ref_typed_prop_write`; its by-ref dynamic path is per-closure masks, a separate design).

### #806 / #615: a `callable` parameter keeps the caller's value

The `callable` slot is `KIND_CLOSURE`; a literal string / array argument is converted at the call site into a
synthesized closure (`LowerFns::coerceCallableArg`, the shim that makes `array_map($a, 'strlen')` a direct call and
lets Monomorphize specialize the callee per closure). The value is then a Closure: `is_string($c)` false, `$c instanceof
Closure` true. Making every `callable` a cell would be an ABI change of every boundary and lose the per-closure
specialization (`viaC` below). Instead the decision is per parameter: a free function's `callable` parameter whose body
looks at the value itself — anything but calling it, passing it on to a call, assigning it, or comparing it with null /
`??` (an `is_string` / `is_array` / `gettype` / `get_debug_type` / `var_dump` / `===` / `instanceof` / `$c[0]` /
echo use) — is lowered `mixed` (`LowerFromAst::observedCallableParam`; `paramTypeHint` answers `mixed` for it, so the
call sites stop converting too, on both backends). Bodies are materialized only for functions declaring a `callable`
parameter. Methods keep the slot (a parameter's representation must agree across overrides: the per-hierarchy decision
is the next step); a non-callable value into such a parameter is not a TypeError at entry (it fails at the call).

Measured (20 M calls through a `callable` vs a `mixed` param, closure / string / array callables; the `callable`
functions only call, so their lowering is unchanged): native closure 565 → 541 ms, string 171 → 159, array 193 → 183;
LLVM 197 → 175, 427 → 427, 1025 → 1026 (noise; same code). `bench/cases` dyn_dispatch native 0.2162 → 0.2164 s,
funcarr 0.0493 → 0.0486, closures 0.0138 → 0.0137 (best of 7, interleaved).

### #833: `new $c(name: v)` on LLVM

The front end now folds a dynamic `new` with named arguments into one unpacked keyed array (`new $c(...[1, 'b' => 7])`,
`LowerFns::foldSpreadNamed`, the call paths' existing fold), typed cell (any class is a candidate). LLVM's chain then
binds by each candidate constructor's parameter names through `emitSpreadFill` (php's "Unknown named parameter" for a
miss); a class with no constructor checks the keys too (`emitSpreadUnknownNameCheck` with no names: a positional surplus
is ignored, a string key raises). Native already bound a keyed pack by name (`151c57501`), so `NewDynObj::$argNames`
and its native-only path are deleted. `ReflectionClass::newInstanceArgs(['b' => 8])`: the constructor trampolines bind
positionally unless the module spread a named argument, so the prelude binds a non-list array by the constructor's
parameter names first (`ReflectionClass::bindNamedCtorArgs`: the int-keyed run, then each parameter by name or its
default up to the last one given, "Unknown named parameter" / "Argument #N not passed"). Unpacking by name inside the
trampolines was tried and dropped: a native spread into a constructor without a thunk for its signature
(`DateTimeImmutable`) is refused. Case `tests/aot/cases/new_dyn_named_args`. Native still
refuses named arguments collected by a constructor's variadic through `new $c(...)` (its runtime message, unchanged).

### fib's frame (§55): measured, not kept

The packed prologue LLVM-style (`stp x20, x19, [sp, #-32]!; stp x29, x30, [sp, #16]; add x29, sp, #16`, epilogue
`ldp; ldp post`) for frames of callee-saved pairs only: fib 0.1511 → 0.1515 s (LLVM 0.137). The frame is not fib's
gap; LLVM keeps `$n - 2` (computed by the `subs` that is the compare) live across the first call instead of `$n`, and
omits x29. Reverted; the remaining lever is that value choice (a `cmp x, #k` whose successor computes `x - k`).

### Tally

| | §57 (3 011 cases) | final (3 016) |
|---|---|---|
| pass | 2933 | **2939** |
| wrong | 18 | **18** |
| refused (incl. front-end / extern) | 58 | **57** |
| skip | 2 | 2 |

Five cases more (the three promoted repros, `new_dyn_named_args`, `callable_param_kept_value`), all pass; one refused
case passes on the way. The 18 wrong are §57's (TLS WebSocket 3, Ds / SplFixedArray cycles 4, backtraces 4, lazy
objects 2, `foreach_non_array`, `fcc_implementers_disagree`, `var_dump_closure_nested`, `enum_array_erased_slots`,
`leak_fresh_obj_arg_on_throw`).

### Gates

`bin/build` on the final tree: gen1 == gen2 == gen3 (`ba9a18e956269ecc`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 554 / 0 (scaling ok); `tests/aot/xfail.sh -k native`: no native repro left open (#808 was
the last), no XPASS; LLVM `tests/aot/run.sh -k` callable / named / new_dyn / reference / ref_ / refl / closure: 50 / 27 /
15 / 6 / 235 / 88 / 124, all pass. Filed #837 (LLVM). Note for parallel rounds: the shared `wd.sh` kills every
`manticore` process over 2.6 GB machine-wide, so a watchdog started for a job still queued on the lock kills the
lock holder's `bin/build` (four builds lost this round).

**Linux gate owed** for the shared files: `LowerFromAst.php` (named `new $c` fold, observed `callable` params),
`LowerFns.php` (the same at function lowering), `EmitLlvmObjects.php` (constructor-less key check), `Nodes.php` /
`NodeClone.php` (`NewDynObj::$argNames` removed), `prelude/reflection.php` (`newInstanceArgs` / `newInstance` by name).
## 59. Round 17: native fixed-width buffers, foreach over a scalar throws, SplFixedArray loops (2026-11-28, `spike/native-r17`)

Base: the epic at `6ba583509` (§57; round 18 runs in parallel and takes §58). Method as before: the native tally
(`tools/native_refusals.sh --run -v -P 4`, all of `tests/aot`, macOS arm64), each case against php / the LLVM backend.

### Native buffers (`NbufRuntime`)

`__mc_nbuf_*` had no native lowering: the stdlib twins (`src/Runtime/Stdlib/Buf.php`) kept every buffer's elements in a
static registry keyed by the handle, so the cycle collector saw them as held by a global, never as an edge of the
owning object (Ds\Vec / SplFixedArray cycles leaked; `ds_vec_cycle_leak`, `splfixed_cycle_leak`,
`splfixed_cell_ownership` wrong).

- `src/Compile/Native/NbufRuntime.php`: the primitives (`alloc free len resize get_i set_i get_f set_f get_c set_c clone
  kindof`) as LIR over `MemoryAbi`'s `BUF_*` block (one owner of the layout; EmitLlvm's `RuntimeLibrary::nbuf` follows
  the same rules): the handle is the block, a CELL slot owns its word, a shrink stores the length before dropping, free
  drops last to first. Narrow kinds are read / written as the 8-byte word at the element (no 16 / 32-bit LIR loads), so
  a block carries 8 bytes of slack past its data. F32 rounds to nearest-even in integer ops (`f2s`, `s2f`).
- The composite ops (`move insert remove fill find copy reduce same peek poke`) are the stdlib twins rewritten over
  the primitives (a new `__mc_nbuf_kindof`, LLVM: `@__mir_nbuf_kindof`, in `RuntimeLibrary::nbufSig`); Zend
  (`tools/ds_polyfill.php`, the `.prepend` difftest cases) runs them over the registry primitives as before.
- `LowerBuiltins::nbufCall` lowers each `__mc_nbuf_<op>` call (ints by php's coercion, a cell operand borrowed); the
  walk no longer reaches the twins; an SplFixedArray drop / clone calls the native free / clone (no raise path).
- `CycleRuntime::E_NBUF`: an edge row for the `__mcbuf` slot of SplFixedArray / Ds\Vec (`LowerCycles::ccClassRows`);
  the walk enters each cell of a CELL-kind block. Ds\Map / Set keep the HMap twins (`__McHMapT` objects in a static
  registry): `ds_map_cycle_leak` stays wrong (below).

### foreach over a non-iterable throws (user decision 2026-11-28)

php warns `foreach() argument must be of type array|object, <type> given` and skips; both backends now raise that text
as a TypeError (warnings-are-exceptions). Null still walks nothing (below).

- LLVM (`EmitLlvmControl::foreachSubjectCheckIr`): an erased subject (`mixed`, unknown) is classified before the walk:
  a boxed array / null / object passes, a raw word passes when 0 or a plausible pointer (an array, an object the dynamic
  arms take), anything else raises with `get_debug_type` of the carrier; in the dynamic (generator / Traversable /
  plain-object) dispatch the check sits on the non-object edge. A typed `string` / `int` / `float` / `bool` subject
  raises unconditionally. (A first cut read the subject back from `lastValue` after emitting the throw: the walk saw the
  throw's leftover and every erased foreach in the compiler walked nothing — `Too few arguments` out of RefPlan.)
- Native: `dynForeach` takes scalar-typed subjects to the cell walk (`cellArrayOr` raised already for a cell); the
  MirFixups rule that emptied a loop over a scalar-narrowed local keeps only null as the empty walk (a scalar now
  raises; the body is dropped either way).
- `tests/aot/cases/foreach_non_array.php` rewritten (try / catch per sub-case; string, int, bool, typed string / int,
  key => value) and `foreach_non_array_byref.php` (by reference); both in `tools/difftest.sh`'s known divergences.
  The by-ref case is refused natively (`foreach : cell`: by-ref foreach over a cell subject has no native lowering yet).

### SplFixedArray loops (the 3 refusals)

- `offsetGet into obj<Box>` (`splfixedarray_bound_class_elements`): a mixed `offsetGet` the front end typed by a
  generic claim (`SplFixedArray<Box>`) is the held cell's payload, class-checked, null allowed (`offsetCall`).
- `foreach variable $last : obj<Iterator>` (`splfixedarray_foreach_bound_class`): an Iterator's mixed `current()`
  bound to a claim-typed object / array variable is the cell's payload, as a generator's yield (`iterBind`).
- `by-ref foreach over an object` (`splfixedarray_foreach_byref_iterates`): php's Error `An iterator cannot be used
  with foreach by reference` (Exception for a generator-returning getIterator), the subject evaluated first, as
  EmitLlvm's `emitForeachByRefIteratorThrow`; ArrayObject / ArrayIterator / Ds stay refused (LLVM walks them).

### Tally

| | base `6ba583509` (3 011 cases) | final (3 012 cases) |
|---|---|---|
| pass | 2933 | **2940** |
| wrong | 18 | **14** |
| refused (incl. front-end / extern) | 58 | **56** |
| skip | 2 | 2 |

Newly passing: `ds_vec_cycle_leak`, `splfixed_cycle_leak`, `splfixed_cell_ownership`, `foreach_non_array` (the new
expectation), `splfixedarray_bound_class_elements`, `splfixedarray_foreach_bound_class`,
`splfixedarray_foreach_byref_iterates`. The new `foreach_non_array_byref` is refused natively. No case that passed
before fails now (the non-pass lists diffed by name).

### Open

- **Null foreach vs the decision**: php warns on `foreach (null as …)` too, but `native_foreach_null_interface_aggregate`
  (#801, promoted in §57) and `foreach_non_array`'s null sub-cases encode "null walks nothing" on both backends; left
  as is and reported for a decision.
- `ds_map_cycle_leak` (wrong): the Map / Set tables are `__McHMapT` objects held by `__McHMap::$t`; an edge needs
  either native `__mc_hmap_*` builtins over `HMAP_*` (hashing a cell key the way the twins do) or an edge row that
  attributes the registry's count to the owning slot.
- By-ref foreach over a cell subject (native refusal, `foreach_non_array_byref`).

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`0bcdd21ea0b3ef8a`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 554 / 0 (new `nat_nbuf_kinds`: every kind, F32 rounding, BIT words, the composite ops,
ByteBuffer, a Vec / SplFixedArray cycle; expected output from the LLVM backend), scaling ok; `tests/aot/xfail.sh -k
native`: 1 XFAIL (#808), no XPASS; the tally above. LLVM `tests/aot/run.sh -k` foreach / ds_ / splfixed / buf_ /
cycle / iterator / aggregate: 98 / 93 / 14 / 1 / 15 / 22 / 9, 0 failed. The `.prepend` Zend runs of the Ds cases
over the rewritten twins match their expected files (`ds_no_leak_loops` differs by its stderr line, as on the base).

**Linux gate owed** for the shared files: `src/Compile/Mir/Passes/EmitLlvmControl.php` (foreach subject check),
`src/Compile/Mir/RuntimeLibrary.php` (`kindof` in `nbufSig`), `src/Runtime/Stdlib/Buf.php` (composite twins over the
primitives), `tools/difftest.sh` (known divergences), `tests/aot/cases/foreach_non_array*.php` / expected.
## 60. Round 19: erased-element REF promotion, by-ref foreach over a cell, `$cell->__invoke` (2026-11-28, `spike/native-r19`)

Base: the epic at `2e499af51` (§58 / §59 merged; round 20 runs in parallel and takes §61). Method as before (macOS
arm64, `tools/native_refusals.sh --run -v -P 4` over all of `tests/aot`, each case against php and the LLVM backend).

### Elements of erased arrays by reference (refs-m6 decision 6)

The front end promotes an array to a cell channel when a reference is taken of an element, but missed arrays whose
element type is erased (`vec[unknown]`, `assoc[string, unknown]`) when the element went to a by-ref parameter: the
slot sink (`InferScans::refArgSlotSink`) only looked at scalar kinds, and a builtin's in-out array
(`array_unshift($this->a[$k], $v)`, which native routes to `__nat_array_unshift_ref`) was never seen at all.

- `InferScans::erasedElemRefRoot` (from `refCellArgAt`): an element handed to any by-ref parameter, or as argument 0 of
  a builtin `VecCopyOnAssign::mutatesArg0` names, whose access chain crosses an erased-element array, makes the root
  (local / property / static) cell-element through the existing sinks (`byRefCellElemLocals`, `widenPropElemToCell`,
  `widenStaticPropElem`). Closes `closure_cell_elem_unbox`, `byref_typed_param_vivified_null_no_typeerror`.
- Native `LowerRefs::refArg`: an element of a cell LOCAL (`w($decoded['a'])`, `$decoded = json_decode(…, true)`) and a
  nested element of a cell-element array (`w($config['form']['csrf'])`) promote the last level to a REF cell through
  `elemBox` (a typed param converts through a scratch). Closes `byref_erased_array_element`.

### By-ref foreach over a `mixed` subject

- Scoped (`ForeachRefScope`, the body never names the subject): `LowerArrays::cellScopedSubject`. Null walks nothing;
  an array is separated (`cowInline`), cellified (`StdRuntime::CELLIFY`) and stored back into the cell, `$v` addresses
  its cell words; a cell the frame does not own (a `mixed` parameter) is walked as a copy the loop owns when nothing
  else in the function names it (the writes are unobservable), else refused. `RefPlan` binds the value var as a cell.
- Bound per element (`$v = &$s[$k]`, the 0d rewrite): `foreachBindRef` crashed (SIGBUS in `a_compact`) on a cell
  holding a scalar — `bindRefSubject` masked the payload of any cell. The subject is now checked once before the walk.
- Both: a scalar raises php's warning text as the TypeError (user decision 2026-11-28), an object raises an Error
  (`foreachRefCellArray`; php walks its properties by reference). ponytail: object subjects raise; the LLVM backend
  crashes there (#838). Closes `foreach_non_array_byref`; case `tests/native/cases/foreach_byref_cell_subject`.

### Closure methods on erased receivers

- `InferCalls::inferMethodCall`: `->__invoke()` on a closure-typed receiver, and `__invoke` / `call` / `bindTo` on a
  cell receiver no class declares, are typed `cell` (the uniform closure ABI's tagged result) instead of `unknown`.
- Native `$cell->__invoke(…)`: a Closure (`instanceOfCell`) is the call itself; anything else goes through the cell
  method call (an invokable class's `__invoke`, php's "Call to undefined method A::__invoke()"), where it used to say
  "Object of type A is not callable". Closes `erased_closure_method_calls`.

### Tally

| | base `2e499af51` (3 017 cases) | final (3 017 cases) |
|---|---|---|
| pass | 2946 | **2951** |
| wrong | 14 | **14** |
| refused (incl. front-end / extern) | 55 | **50** |
| skip | 2 | 2 |

Newly passing: the five above. No case that passed before fails now (non-pass lists diffed by name).

### Open

- `missing_key_read_throws`: `unset($a['x']['y'])` on a `vec[unknown]` opens the levels through `elemBox` (refused on a
  raw channel); promoting would vivify `$a['x']`, php does not (count stays 0). Needs a non-vivifying nested unset.
- `$ref = &invoke` (`byref_closure_bound_scope`), `invoke result obj<TT> as cell` (`enum_virtual_return_mixed_with_scalar`),
  a `void` static call in a condition (`intl_char`), `method_call : obj<Generator>` (`typecheck_erased_receiver_hint`):
  not reached this round.
- Filed for LLVM: #838 (by-ref foreach over a `mixed` object SIGSEGV), #839 (a missing element of an int list into a
  typed by-ref param is vivified and written, no TypeError; native raises without vivifying).

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`504835e96e450fcc`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 556 / 0 (scaling ok); `tests/aot/xfail.sh -k native`: nothing open; the two new repros
XFAIL; the tally above. LLVM `tests/aot/run.sh -k` ref / closure / foreach / invoke / method / unshift / erased / json
/ splice / sort: 351 / 124 / 98 / 25 / 126 (+2 skipped) / 6 / 142 / 38 / 8 / 23, 0 failed.

**Linux gate owed** for the shared files: `src/Compile/Mir/Passes/InferScans.php` (erased-element promotion),
`src/Compile/Mir/Passes/InferCalls.php` (Closure method result types).
## 61. Round 20: native hash tables, #837 on LLVM, enum returns, by-ref before a spread (2026-11-28, `spike/native-r20`)

Base: the epic at `2e499af51` (gen2 == gen3; round 19 runs in parallel and takes §60). Method as before: the native
tally (`tools/native_refusals.sh --run -v -P 4`, all of `tests/aot`, macOS arm64), each case against php / LLVM.

### Native hash tables (`HmapRuntime`)

`__mc_hmap_*` had no native lowering: the stdlib twins (`src/Runtime/Stdlib/HMap.php`) kept each Ds\Map / Set table
as a `__McHMapT` object in a static registry, so the collector saw the keys and values as held by a global
(`ds_map_cycle_leak` wrong) — §59's open item.

- `src/Compile/Native/HmapRuntime.php`: all thirteen ops (`alloc free len epoch find key val put delat del next
  clear clone`) as LIR over `MemoryAbi`'s `HMAP_*` header, the rules of EmitLlvm's `RuntimeLibrary::hmap` (insertion
  order, a delete tombstones its entry and leaves a dead u32 slot — an empty one before an empty slot —, compaction
  past half tombstones, the index doubled past 3/4, free drains last to first and again while a destructor refills).
  The u32 index slots are read / written through the 8-byte word at the slot, so the index carries 8 bytes of slack
  (no 32-bit LIR loads, as `NbufRuntime`). An entry owns its key and value cells: put retains, delete / clear / free
  drop (the replaced value after the store), key / val hand out a +1.
- Keys: a REF is dereferenced; int (inline or BIGINT), string (`__nrt_hash_str`, the array runtime's FNV + fmix) and
  object (payload >> 4) through splitmix64's finalizer masked to 63 bits; anything else answers -2 (the prelude's
  TypeError). Equality: the word, else `__nrt_cell_same` — so `1` and `'1'` stay two keys as in the twins. The hash
  is never observable (iteration is insertion order), so it only has to agree within the binary.
- `LowerBuiltins::nbufCall` lowers `__mc_hmap_<op>` by `RuntimeLibrary::hmapSig` (ints by php's coercion, cells
  borrowed); the callee walk no longer reaches the twins, which stay for Zend (`.prepend` difftest cases unchanged).
- `CycleRuntime::E_HMAP`: an edge row for the `__mcbuf` slot of Ds\Map / Set (`LowerCycles::ccClassRows`); the walk
  enters each live entry's key and (map) value cell. Map / Set free their table in `__destruct`, as Vec does.
- `ds_map_cycle_leak`'s bound was LLVM-tuned (4 MB): native buffers roots by php's rule (a decrement to non-zero;
  arguments are borrowed, so `$h->m->set('self', $h)` adds none), so one automatic run collects ~3 300 iterations of
  five objects and three tables, ~5 MB. The bound is 8 MB now; the registry leak it guards against is ~130 MB (the
  base binary still prints `grows`). Case `tests/native/cases/nat_hmap_ops` (kinds of keys, replace, delete + re-add
  order, 2 000 inserts / 1 990 deletes, clone, clear, a bad key, a Set, destructor order, three Map / Set cycles;
  expected from LLVM).
- Seen on the way, not fixed: a native program making cycles in large batches creeps in RSS (~0.5 MB per million
  plain two-object cycles, Vec / Map alike; flat when collected every 100 iterations) — pool high-water, not a leak
  of the tables.

### #837: a dynamic by-ref call into a typed / erased-receiver property (LLVM)

`$f($o->call)` with `$f` a name: SpillFreshBases saw a call with no by-ref mask and spilled the property read into a
hidden local (`f($__fb_N = $o->p)`, the held-read co-owner), and every arm of the by-name dispatch handed that copy to
`app(mixed &$x)`. An erased callee now pins a property read at any argument position some module function (a
closure's captures skipped, a by-ref variadic from its own position on) takes by reference — the arm's static call
then binds the slot as a direct `app($o->call)` does. For an erased receiver bound to a cell parameter,
`emitRefValueSlot`'s scratch-and-write-back (the class-id property writer) now takes `KIND_CELL` too. Ceiling: a pinned
read handed to a by-value arm is a borrow again (the pre-spill behaviour: a callee overwriting that slot meanwhile
frees the value it holds). Promoted `tests/aot/cases/dyn_ref_typed_prop_write`.

### Wrong cases

- `enum_array_erased_slots`: `return [Suit::Spades]` from an `array` function returned the ordinals; `Lower::ret`
  converts an enum array into a cell-element return through `ArrayRuntime::ENUM_CELLS` (a borrow retained first).
- `fcc_implementers_disagree`: an FCC over an interface / erased receiver is a closure forwarding `$recv->h($x,
  ...$__fa)`; `invokeArr` put the arguments before the spread into the argument array by value. A variable at a
  position some thunk takes by reference now rides as its REF cell (`dynRefArg`: its box, or a temp box written back
  after the call), with `__nat_call_arr_ref`. Ceiling: no write-back on the exception edge (`invokeDyn` has one).
- Looked at, left: `var_dump_closure_nested` — native prints php's `object(Closure)#1 (3) {name, file, line}` and
  `Holder #2`; the expected file is LLVM's divergent rendering (would need a path `.sed` and the LLVM fix together).
  `leak_fresh_obj_arg_on_throw` — php keeps the argument alive in the caught exception's trace (`d` printed last);
  native traces carry no args. `dyn_name_call_error_site` — the by-name dispatcher's Error takes the user file but the
  prelude's line (`captureSite` in an internal body has no caller line). `debug_backtrace_object` (no frame objects
  natively), `debug_backtrace_limit_and_callee_temps` (a temp dropped at a different point), `fiber_backtrace_depth` (a resumed fiber's trace omits the resumer's frames), lazy ghosts 2 (native lazy
  needs the manifest's `lazy` list), TLS WebSocket 3.

### Tally

| | base `2e499af51` (3 017 cases) | final (3 018 cases) |
|---|---|---|
| pass | 2946 | **2950** |
| wrong | 14 | **11** |
| refused (incl. front-end / extern) | 55 | **55** |
| skip | 2 | 2 |

Newly passing: `ds_map_cycle_leak`, `enum_array_erased_slots`, `fcc_implementers_disagree`, and the promoted
`dyn_ref_typed_prop_write`. No case that passed before fails now (the non-pass lists diffed by name). `xfail.sh -k
dyn` found `new_dyn_named_args_positional` XPASS (fixed by §58's fold, never promoted): promoted, passes on both backends.

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`0779fca61833d3c2`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 556 / 0, scaling ok; `xfail.sh -k native`: nothing open; LLVM `tests/aot/run.sh -k` ds_ /
map / set / cycle / ref / dyn: 93 / 47 / 98 / 15 / 352 / 188, 0 failed; the `.prepend` Ds cases match under Zend over
the twins. **Linux gate owed** for the shared files: `src/Compile/Mir/Passes/SpillFreshBases.php`,
`src/Compile/Mir/Passes/EmitLlvmCalls.php` (#837), `tests/aot/cases/ds_map_cycle_leak.php` (bound).
## 62. Round 21: erased returns and receivers, nested unset on erased arrays, #839, #838's crash (2026-11-29, `spike/native-r21`)

Base: the epic at `c68cc74ac` (gen2 == gen3 `768d3f0317e1a6e6`; round 22 runs in parallel and takes §63). Method as
before (macOS arm64, `tools/native_refusals.sh --run -v -P 4` over all of `tests/aot`, each case against php and LLVM).

### Round 19's erased-receiver refusals

- `typecheck_erased_receiver_hint`: `self::events()->getMessages()` where `events(): Missing\Events` (an undeclared
  class) is typed `unknown`. `eraseUnknownParams` now makes the untyped return of a function that only throws a cell,
  so the call site dispatches by class (a first cut retyped every `unknown` return: a bare `array` return is `unknown`
  too, and `array_values`' call sites kept `vec[cell]` while its body returned a boxed cell — twelve native cases
  crashed; a value return the front end could not type keeps `unknown`, ponytail); an object returned from an `array` function (the front end's one-declarer
  hint) is boxed and checked like a cell return (`Lower::ret` → `cellReturnTyped`, php's TypeError).
- `enum_virtual_return_mixed_with_scalar`: a virtual call whose targets answer an enum and an int was taken for one
  result class (both `'i'`), so the cell site boxed the int as an enum ordinal. `methodRetSig` tells an enum from an
  int; differing targets go through `dispatchBoxed`, which boxes an enum ordinal as its case singleton (as
  `invokeResult` now does too). Its `switch ($o->la->type ?? null)` over a computed cell subject is evaluated once into
  a synthetic local and compared loosely (`switchLoose`, the owned cell dropped on each edge out of the compares).
- `intl_char`: `IntlChar::$m($cp) ? 1 : 0` desugars into a ternary over every method, `enumCharTypes(): void` among
  them; a void call tested in `cond` runs and is false. A ternary the front end left `unknown` is tested arm by arm.
- `byref_closure_bound_scope` (`$ref = &$f()`, `$ref = &Closure::bind(fn &() => …)()`): not done — a by-ref closure
  has no thunk (`makeThunk` refuses `retBox`), so a dynamic invoke cannot hand out its box; needs a by-ref closure ABI.

### Nested unset on an erased-element array (`missing_key_read_throws`)

`unset($a['x']['y'])` on a `vec[unknown]` probes the levels first (an absent / non-array level unsets nothing) and
then walks them with `elemBox(…, open)`, which refused a raw channel. An open walk stores no REF, so an erased-element
level (`erasedElems`) is walked like a cell one: `refElemAny` cellifies the buffer in place (its words are read by the
hint anyway) and answers the element slot. Two message fixes on the way: a canonical int-string key is named unquoted
(`Undefined array key 9` for `$a['9']`, `KEY_MSG_S`), and a string base read through a cell (`erased('abc', 9)`) misses
with `Uninitialized string offset 9` (`SOFF_MSG_C`).

### #839: a missing element into a typed by-ref parameter (both backends)

php vivifies the element as null, then refuses null for `int &$n` (TypeError); the array keeps the null key. A raw
int list cannot hold that null, so the front end (`InferScans::refArgSlotSink`) makes a local array cell-element when
its element goes to a same-typed scalar by-ref parameter of a user function (not `#[RefOut]`). LLVM's vivification
(`__mir_array_ref_slot` / `_str`) stored a raw 0 in a cell-hinted buffer — `float(0)` through an untyped by-ref
param too; it now stores `CELL_NULL` there (`vivifyNullIr`). Native already raised; with the cell channel it now
vivifies first. Promoted `tests/aot/cases/byref_typed_param_missing_elem_of_int_list` (+ the untyped-param case).
Ceiling: a property / static array's element keeps the raw channel (no null key after the TypeError).

### #838: by-ref foreach over a `mixed` object (LLVM)

The LLVM cell-subject arm walked the object as an array header (SIGSEGV), and the plain-object arm walked a copy of
the properties (writes lost). Both raise native's Error now. The repro moved to `tests/aot/repro/wrong` (XFAIL):
php walks the properties by reference and neither backend has a model for it; a typed object subject is a front-end
error (the subject is retyped as an array). The native `ponytail:` stays.

### The tail

- `object_offset_without_arrayaccess`: `$c[0]` on an object whose one possible class is not ArrayAccess: php's Error.
- `readonly_class_dynamic_prop_and_unset`: unset of a readonly property (initialized: always an Error; uninitialized:
  only from its class's scope) and a dynamic property of a readonly class (Error).
- `typecheck_dead_guard_arm`: unset of a spill temp (`__fb_N`) whose store sat in an arm the type guard removed.
- `enum_from_tryfrom`: an int / float read off a cell receiver (`$z->value` of `tryFrom`'s result) unboxed to the claim.
- `coalesce_isset_eval_once`: `f()[g()] ?? d` on an ArrayAccess object: receiver and key evaluated once into
  synthetic locals, then offsetExists / offsetGet.
- Looked at, left: `polymorphic_receiver_prop_inplace` (the front end types `$p->j` of a `K|H` local `unknown`),
  `static_prop_dynamic_class_store` / `array_callable_class_string_receiver` (an assignment arm in a borrowed
  conditional), `enum_instanceof_interfaces` (`$c::tryFrom()`'s fallback arm is `null` in an enum-typed ternary;
  php raises "Class not found" there — a front-end change of the dispatch fallback).

### Filed

#842 (both backends: a declared `: array` return narrowed to the returned Generator, no TypeError), #843 (LLVM:
`unset($a['q']['r'])` with a missing level on an erased array raises "Cannot unset offset in a non-array variable").

### Tally

| | base `c68cc74ac` (3 019 cases) | final (3 020 cases) |
|---|---|---|
| pass | 2956 | **2966** |
| wrong | 11 | **11** |
| refused (incl. front-end / extern) | 50 | **41** |
| skip | 2 | 2 |

Newly passing: `coalesce_isset_eval_once`, `enum_from_tryfrom`, `enum_virtual_return_mixed_with_scalar`, `intl_char`,
`missing_key_read_throws`, `object_offset_without_arrayaccess`, `readonly_class_dynamic_prop_and_unset`,
`typecheck_dead_guard_arm`, `typecheck_erased_receiver_hint`, and the promoted
`byref_typed_param_missing_elem_of_int_list`. No case that passed before fails now (non-pass lists diffed by name).

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`b48f18a046b42f21`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 558 / 0 (new `erased_returns_and_unset`), scaling ok; `tests/aot/xfail.sh -k native`:
nothing open; the tally above. LLVM `tests/aot/run.sh -k` byref / foreach / unset / switch / enum / readonly / offset /
coalesce / intl / ref_ / sort / json / vivif: 171 / 98 / 28 / 8 / 45 / 10 / 18 / 26 / 19 / 237 / 23 / 38 / 3, 0 failed;
`missing_key_read_throws` fails on LLVM (its `write-unset` line, #843 — the epic base binary fails it the same way);
`xfail.sh -k foreach` 5 XFAIL, `-k byref` 7 XFAIL, no XPASS.

**Linux gate owed** for the shared files: `src/Compile/Mir/Passes/InferScans.php` (#839 cell channel),
`src/Compile/Runtime/UnifiedArrayRuntime.php` (vivified null in a cell buffer), `src/Compile/Mir/Passes/EmitLlvmControl.php`
(#838 Error).

## 63. Round 22: native backtraces, lazy ghosts without the manifest, the TLS WebSocket union (2026-11-29, `spike/native-r22`)

Base: the epic at `c68cc74ac` (gen2 == gen3; another round runs in parallel and takes §62). Method as before: the
native tally (`tools/native_refusals.sh --run -v -P 4`), each case against php / LLVM.

### Backtraces: one frame record

The shadow stack (`ObjectRuntime::BT`, `LowerExceptions::useTrace`) stays the one source of frame data. An entry is
`1 << ObjectRuntime::$btShift` bytes: `{name, line}` (16), and `{name, line, object, object's method name}` (32) only when
the program calls `debug_backtrace` (`Debug::$btObjects`). Everything else that reads or moves entries (capture, the
fiber park buffers, the crash handler) goes by the shift, so the hot path of a program without `debug_backtrace` is
unchanged, and one with it pays two stores per method entry (none per call site).

- **Frame objects** (`debug_backtrace_object`): a method's entry writes its `$this` and its display name into the entry
  naming its frame (the caller's, index depth - 1), and overwrites that entry's name with the exact one (a virtual call
  site wrote its first target's). `__nrt_bt_objs` (`BT_OBJS`, the `BT_CAPTURE` walk) hands out each frame's object
  word while the name beside it is still the frame's name (literals are content-named, so a pointer compare); a later
  call from the same frame overwrites the name and so invalidates the stale object. `prelude/native/printers.php`
  `debug_backtrace` turns the words into objects (`__mc_obj_from_addr`) under `DEBUG_BACKTRACE_PROVIDE_OBJECT`; the
  builtin leaves the emptied vec alone when the program records none (`debug_print_backtrace` alone calls it).
- **A resumed fiber's trace** (`fiber_backtrace_depth`): frames keep their absolute ring addresses, so a fiber's segment
  cannot move to its resumer's depth. Instead each state area records its resumer (`FiberRuntime::RESUMER`, set by the
  load that resumes it: the area saved just before is the resumer unless it is the loaded one's own resumer, a suspend)
  and parks the entry below its base (`BASE_ENT`: the fiber's `{closure}` frame its entry hop named), and
  `nrt_bt_ctx` names the running area. The capture walks the running segment from the ring (from base - 1), then each
  resumer's from its park buffer, below the resumer's top entry (the switching call, which the base entry stands for).
  A fresh start reads exactly what the ring held before; a resume from a deeper frame now shows `later()` and its
  `Fiber->resume()`.
- **The dispatcher's line** (`dyn_name_call_error_site`), and every Throwable an internal body builds (prelude, stdlib:
  `array_combine`'s ValueError printed `:729`, `new ReflectionClass('Nope')` an empty file): such a Throwable records line
  0; a user frame's exceptional edge out of a call to an internal body (a direct call or an indirect one whose first
  target is internal, `__nat_call_dyn`) passes a cold stub that calls `__nrt_exc_site` with the call line and file, which
  fills a line-0 Throwable. The exit / destroy markers (class ids past every class) are skipped. Hot path unchanged.

Not done: `leak_fresh_obj_arg_on_throw` (#841): php's trace holds each frame's arguments, so `td(new D)`'s `D` dies
with the caught exception. Natively nothing records arguments; the cheap exact version is a cold transfer of the
throwing call's fresh argument temps into the Throwable on the exceptional edge, but it needs per-call argument marks
across every call path (and locals passed as arguments need the frame's plan). LLVM passes the case only because it
never releases that argument (the repro prints `d` at exit there, after `$e = null`). `debug_backtrace_limit_and_callee_temps`
is no backtrace bug: `$e = $this->h ?? $d` (a `?Closure` property, a local default) leaks the default natively (#840,
the coalesce into a borrowed cell local).

### Lazy ghosts without the manifest

`ClassTable::grantInitMaps` did no lazy tracking (§61 blamed the manifest's `lazy` list; the list only narrows the
candidates). Now, with `Debug::$lazyObjects`, every typed property of a candidate class (`Debug::$lazyPrefixes`, empty =
every user class) gets an init bit, and the class and its ancestors are `ClassTable::$lazyHolders`.
`LowerObjects::lazyInit` tests the bit before a read (`initCheck`), a write, isset / `??` (`slotIsset`) and a reference
(`refInit`), and calls `__mc_lazy_init` (a no-op for an ordinary object) on the cold path; writes / isset in internal code
(prelude, `__mir_` / `__mc_` but `__mc_pget_`) go raw, as EmitLlvm's store gate. `__mc_lazy_make` reaches `__mc_lazy_init`.
ponytail: an untyped slot has no bit, so its read on a ghost does not start the initializer.

### TLS WebSocket: a union over a bare `array` property

`WS\connect` builds `['ssl' => $o->sslContext + ['peer_name' => …]]`. Two bugs: the front end typed `vec[unknown] +
assoc` as the right side (no evidence from an erased left), so `false` read back as `int(0)`; and a typed
`array<string, mixed>` slot holds the buffer it was given (bool-hinted), which the native union copied word for word into
a cell buffer (`float(0)`). Either way `verify_peer === false` failed, verification stayed on, the self-signed handshake
failed. `InferNodes::arrayUnionType`: a property read with an UNKNOWN element is erased (cell elements; against a literal
shape a cell-keyed assoc). `LowerArrays`: every cell-element union goes through `cellUnion`, which CELLIFYs each
non-literal operand (boxes by the run-time hint). ponytail: a copy even of a cell-hinted buffer.

### Wrong left

- `var_dump_closure_nested`: needs #811 on LLVM, a closure ABI change (an object handle per closure creation,
  per-site name / file / line); not in this round.
- `leak_fresh_obj_arg_on_throw` (#841), `debug_backtrace_limit_and_callee_temps` (#840): above.

### Tally

| | base `c68cc74ac` (3 019 cases) | final (3 019 cases) |
|---|---|---|
| pass | 2956 | **2964** |
| wrong | 11 | **3** |
| refused (incl. front-end / extern) | 50 | 50 |
| skip | 2 | 2 |

Newly passing: `debug_backtrace_object`, `dyn_name_call_error_site`, `fiber_backtrace_depth`, `lazy_ghost`,
`lazy_build_untyped_prop_null`, `ws_tls`, `ws_tls_repeat`, `ws_tls_backpressure`. No case that passed before fails now
(the pass lists diffed by name). An intermediate build broke `core_debug_print_backtrace` and three trace cases (the
prelude-only `debug_backtrace` read call lines as objects): caught by the diff, fixed before the final tally.

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`8347003179f29dbe`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 557 / 0, scaling ok; `xfail.sh -k native`: #840 XFAIL, nothing XPASS; LLVM
`tests/aot/run.sh -k` backtrace / exception / fiber / lazy / ws_ / closure / var_dump / union: 12 / 14 / 14 / 5 / 30 /
124 / 16 / 44, 0 failed. Bench (warm, base vs final): fib 0.15 / 0.15 s, throw_catch 0.02 / 0.02, fiber_switch 0.06 /
0.06 — the hot path of a program without `debug_backtrace` is the same code. Filed #840, #841 (repros in
`tests/aot/repro/wrong/`). **Linux gate owed** for the shared file `src/Compile/Mir/Passes/InferNodes.php` (the union
type) and the prelude edit `prelude/native/printers.php` (native-only).

## 64. Round 23: erased Closure conditionals, frame args in the exception, foreach over null, #842, #843 (2026-11-29, `spike/native-r23`)

Base: the epic at `d583ea03e` (another round runs in parallel and takes §65). Method as before: the native tally
(`tools/native_refusals.sh --run -v -P 4`), each case against php / LLVM.

### #840: an erased `Closure` conditional is the plan's borrow

`$e = $this->h ?? $d` with `?Closure $h` and an array `$d`: the front end typed the `??` `Closure` (it joins to the
callable), so the ownership plan made it a borrow (`condFlavor` of a closure is ''), the local `$e` `own_local_b`, no
drop. `Lower::eraseCallables` then retyped the node a cell, and every native question re-asked with the cell type
answered the opposite: `condOwnedTemp` said owned (no site hold), `storeCell` retained into the "owned" local
(`ownLocals` holds `own_local_b` names too) — one +1 nobody released, so the default (an array holding the argument)
lived to exit. Fix at the erasure: `eraseCallables` records every conditional whose type it turns into a cell
(`LowerClosures::$borrowedConds`), handed to the native `Ownership` (`Ownership::$borrowedConds`, empty on the LLVM
path), whose `condOwnedTemp` answers borrowed for them; `cellCoalesce` / `cellTernary` / `matchExpr` build such a
conditional owned and hold it at the site to the frame's exit (`holdFrameResult`), and `storeCell` adds no retain.
A ternary / match with a fresh arm used to be refused on the borrowed path: built owned + held instead (the socket and
`closure_bindto_erased` cases an intermediate build refused).

### #841: the exception holds the frames it left

php's trace frames keep their arguments, so a fresh object argument of a call that throws dies with the exception, not
when the caller's exceptional edge drops it. Native: `LowerExceptions::holdFrameArgs` — in a user function's exit pad
(the exception leaving the function, `nh === 0`), each by-value object / array / mixed parameter's current value is
retained into the Throwable's `traceArgs` (`prelude/exceptions.php`, on Exception and Error at one offset; hidden from
`(array)`, `get_object_vars`, `var_dump` and reflection like `traceNames`). The exit / generator destroy marker is
skipped by its class id. Cold code only: the hot path of every call is unchanged (bench below), the cost is a few ops
per exit pad of a function with such parameters. ponytail: the catching frame and those above it hold nothing, nor do
internal (prelude / stdlib) frames.

LLVM: not fixed. Its propagate block `mc.prop` runs no cleanup and a `try` landing does not drop a fresh argument
temp of the call that threw, so the argument leaks (and dies in the shutdown sweep, which is why
`leak_fresh_obj_arg_on_throw` passes there). Holding the args is only half the fix there; the other half is per-call
cleanup on the exceptional edge of a `try` body. `exception_trace_keeps_call_args` stays XFAIL (LLVM).

### foreach over null throws (user decision 2026-11-29)

php warns `foreach() argument must be of type array|object, null given` and skips the loop; both backends now throw it
as a TypeError, as R17 made them for scalars. Every site turns an existing null branch into the raise, so a subject
statically array / object pays nothing new: LLVM `foreachSubjectCheckIr` (a boxed null no longer passes), a statically
null subject, a null `?IteratorAggregate` (`emitForeachObject`) and a null `?Map` / Ds subject (`EmitLlvmHmap`);
native `cellArrayOr` for cell subjects (by value and by reference, `cellScopedSubject`, `foreachRefCellCheck`), the
cell object switch, `foreachIter`'s null object, and a statically null subject (`MirFixups` no longer swaps it for
`[]`). Known difftest divergence: `foreach_non_array`, `foreach_non_array_byref`,
`native_foreach_null_interface_aggregate` are listed in `tools/difftest.sh`.

### #842, #843 (both backends / LLVM)

- #842: `NarrowReturns` narrowed a bare-`array`-hinted function returning an object to that object's class. It no
  longer narrows an object return of a `returnArrayHinted` function, and `TypeCheck` turns `return <object>` there into
  php's TypeError (`f(): Return value must be of type array, Generator returned`, the operand evaluated first).
- #843: a quiet (non-raising) cell element read of a missing key answered the 0 word, which unset's level guard read
  as a scalar ("Cannot unset offset in a non-array variable"). A quiet read with a cell result now looks the key up and
  answers null on a miss, in the erased index bodies (`__mir_eidx_*c`) and the concrete-base read, after the hint
  decode. Also fixes LLVM `missing_key_read_throws`; `@$mixed[$k]` reads NULL now (#810's int-array half stays open).

### Not reached

- `var_dump_closure_nested` (#811, LLVM closure ABI): not attempted.

### Tally

| | base `d583ea03e` (3 020 cases) | final (3 023 cases) |
|---|---|---|
| pass | 2974 | **2980** |
| wrong | 3 | **1** |
| refused (incl. front-end / extern) | 41 | 40 |
| skip | 2 | 2 |

Newly passing: `debug_backtrace_limit_and_callee_temps`, `leak_fresh_obj_arg_on_throw`, `try_escape_depth_generator`
(front-end before), and the three promoted repros. No case that passed before fails now (the lists diffed by name; an
intermediate build refused 9 socket / closure cases through the borrowed-ternary path, fixed before the final tally).
Wrong left: `var_dump_closure_nested` (#811).

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`78ca8892b6f2381e`, sha256 of `bin/manticore`);
`tests/native/run.sh -P 4` 559 / 0, scaling ok; `xfail.sh -k native`: nothing open; the full `xfail.sh`: 2 XPASS
already XPASS on the base (`null_to_internal_string_param_typeerror`, `undefined_array_key_read_throws`, from #812).
LLVM `tests/aot/run.sh -k` erased / elem / key / nested / json / unset / coalesce / exception / trace / foreach /
generator / return_ / throw / var_dump / reflection / array / ds_ / missing: all pass. Bench (native, best of 5, base vs
final): fib 0.17 / 0.17 s, throw_catch 0.02 / 0.02; a throw through frames with object / array arguments 0.01 / 0.03
(600 k throws: the cold append into `traceArgs`, ~35 ns a frame). **Linux gate owed** for the shared files:
`src/Compile/Mir/Ownership.php`, `src/Compile/Mir/Passes/{NarrowReturns,TypeCheck,EmitLlvmArrays,EmitLlvmControl,
EmitLlvmHmap,EmitLlvmBuiltins,EmitLlvmRuntime}.php`, `prelude/exceptions.php`.
## 65. Round 24: a by-ref closure ABI, dynamic-call fallbacks, borrowed conditional arms, ArrayAccess nested writes (2026-11-29, `spike/native-r24`)

Base: the epic at `d583ea03e` (rounds 1-22; round 23 runs in parallel and takes §64). Method as before (macOS arm64,
`tools/native_refusals.sh --run -v -P 4` over all of `tests/aot`).

### The by-ref closure ABI (`byref_closure_bound_scope`)

A by-ref closure had no thunk (`makeThunk` refused `retBox`), so `$r = &$f()` through a dynamic call could not get
the slot back. `MemoryAbi::THUNK_REF_ARGC` (`1 << 41`) is the one new piece of layout: an argc flag beside the spread
bit (bit 40) that every thunk already masks off at entry. A call site that binds by reference (`LowerRefs::refBind`
of an `Invoke_`) sets it; the thunk of a by-ref function whose box holds a cell (`Program::$cellRet`, a slot's box)
then answers a REF cell over the box (+1 on the box, `boxPayload(…, CELL_TAG_REF)`) instead of the value; every other
thunk answers its value and the site boxes it fresh (`RefRuntime::NEW`), which is php's copy for a non-reference.
Value context through the thunk is the old `return box(call)` with the by-ref result dereferenced (`refResult`), so
`makeThunk` no longer refuses by-ref functions; a known closure literal is called directly and its box bound. The
bound alias is a cell on native (`InferNodes::inferRefBind` keeps `cell` there; LLVM keeps `unknown`). Two pieces
the case needed beside it: `fn &() => $this->p` inside a rebound closure hands out the slot of the bound object's
class by class id (`erasedPropRef`, every class's `$p` marked a typed-ref slot), and a typed read of such a slot whose
buffer a cell alias re-hinted to cells is a converted copy (`trefRead`). `__nat_call_dyn`'s `__call` path masks the
flag bits before it counts arguments.

### Dynamic `$c::m()` with no matching class

The front end's chain over classes ended in `null`; php raises. It now ends in `throw new Error("Class \"$c\" not found")` (`LowerFromAst::lowerDynStaticCall`;
ponytail: a class that exists but lacks the method gets the same text, php says "Call to undefined method" — telling them
apart needs the class registry, which roots reflection in every program with a dynamic call). That also fixed
`enum_instanceof_interfaces` (a null arm has no enum-typed form) and surfaced two bugs on the way: a ternary of two
enum arrays took the then-arm's element type (`$c ? E::cases() : F::cases()` read F's ordinals as E's cases; now cell
elements, each arm converted by `ENUM_CELLS`), and LLVM's runtime `class_exists` called `strcasecmp` without declaring
it. Natively a runtime class name / `new $c` loads its registry helpers on the next front-end round (`externs`), which
also fixed `get_class_vars_missing` and `new_static_prop_subscript`.

### Borrowed conditionals

- `$obj::$p = v` over classes is a conditional of stores whose value nobody reads: any borrowed conditional used as a
  statement is lowered arm by arm (`static_prop_dynamic_class_store`).
- A borrowed cell conditional with an owned arm (an arm the front end could not type) boxes every arm owned and the
  site holds the +1. The arm here was `$cb->m()` on a class string (the object arm of an array-callable dispatch): a
  method call on a scalar always raises, so the front end types it `cell` and the join stops erasing to `unknown`
  (`array_callable_class_string_receiver`).

### Polymorphic receivers (`polymorphic_receiver_prop_inplace`)

`unionPropType` read a bare `array` property as `unknown` (the one-class path already made it `vec[unknown]`). Native:
`MirFixups` retypes the receiver of `$p->j` on a `K|H` local to the class that declares `$j` for every concrete class
(one offset, no `__get` / hook), so by-ref arguments and element writes address the slot directly.

### ArrayAccess nested writes and probes

`$map[$k][$j] = v` on a WeakMap / ArrayObject / ArrayIterator (pure receiver and key, EmitLlvm's
`isIndirectModifiable`): the element is fetched for writing (`__mcGetW`, WeakMap's `offsetGet`) into a synthetic owned
cell local, written, and stored back through `offsetSet`. Nested probes over a typed ArrayAccess object go through
`cellOffsetProbe` (offsetExists, offsetGet); a nested unset over ArrayObject / ArrayIterator checks offsetExists first
(php's handler is quiet there). `weakmap_nested_element_write(_append)`, `arrayobject_nested_write_quiet`, `intl_rb`.

### The tail

- `(object)$scalar`: a stdClass with `scalar` (`object_cast_ownership_paths`).
- A scalar at an array parameter (a call the front end proved cannot succeed) is boxed, so the boundary raises php's
  TypeError when it runs (`typecheck_provable_mismatch_throws`).
- `$erased + ['k' => [...]]`: a literal shape beside an erased side is a cell-keyed assoc of cells, not the shape
  (`lsb_synth_ctor_forwards`).

### Left

`branch_join_rekind_local`, `openssl_cms_read`, `ref_cell_globals_view` (isset / builtins over a re-kinded or erased
local), `dynprop_element_write_and_ref`, `ref_to_dynamic_property_array_writes_lost`, `fresh_base_write_no_leak`
(`$this->$name` references and fresh-base property writes), `erased_record_element`, `w4_globals_view_array` (element
write through a borrowed cell / `$GLOBALS` static), `byref_array_param_dynamic_invoke`, `openssl_throws_more` (by-ref
element of a borrowed by-value param), `refl_param_default_scopes` (a trait alias's default is not const-folded:
`Param::$default` is readonly), `cond_prop_arm_overwritten` (arena in a foreach without a reset), the reified-claim
pair, mysqli's cell producer, `#[Struct]`, `manticore_unbox_int`, `try_escape_depth_generator` (link error), Ds
`getIterator`, `get_class` on a call result, a float ArrayAccess key, `pdo_sqlite_bind`, the TypeDef foreach drop.
- `int_arg_float_param_paths` (on the way): a float conditional's raising arm (the dispatch chain's Error) is lowered
  as a raise, not refused.

### Tally

| | base `d583ea03e` (3 020 cases) | final |
|---|---|---|
| pass | 2974 | **2988** |
| wrong | 3 | **3** |
| refused (incl. front-end / extern) | 41 | **27** |
| skip | 2 | 2 |

Newly passing: `array_callable_class_string_receiver`, `arrayobject_nested_write_quiet`, `byref_closure_bound_scope`,
`enum_instanceof_interfaces`, `get_class_vars_missing`, `intl_rb`, `lsb_synth_ctor_forwards`, `new_static_prop_subscript`,
`object_cast_ownership_paths`, `polymorphic_receiver_prop_inplace`, `static_prop_dynamic_class_store`,
`typecheck_provable_mismatch_throws`, `weakmap_nested_element_write`, `weakmap_nested_element_write_append`. Non-pass
lists diffed by name: no case that passed fails.

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`dfc907ceff3305db`); `tests/native/run.sh -P 4` 558 / 0,
scaling ok; `tests/aot/xfail.sh -k native`: 1 XFAIL (#840), no XPASS. LLVM `tests/aot/run.sh -k` union / enum /
dyn_static / class_exists / polymorphic / array_callable / byref_closure / static_prop / typecheck / lsb / ternary /
method_call / call_user_func / arrayobject / weakmap / object_cast / array_union: 44 / 45 / 6 / 4 / 3 / 3 / 3 / 31 / 3 /
6 / 15 / 11 / 2 / 5 / 4 / 9 / 11, 0 failed. **Linux gate owed** for the shared files `src/Compile/MemoryAbi.php` (a
constant), `src/Compile/Mir/Passes/{InferTypes,InferNodes,InferCalls,LowerFromAst,EmitLlvmBuiltins}.php`.

## 66. Round 25: writes and references through a borrowed base (2026-11-29, `spike/native-r25`)

Base: the epic at `6a878160b` (rounds 1-24). Round 26 runs in parallel on the other tail. Scope: the eleven refusals
round 24 grouped as "the borrowed-foreach / borrowed-param ownership gap".

### The model

php: a by-value param, a foreach value and a captured variable are copies on write. Writing one (an element store, an
unset, handing it whole or an element of it to a by-ref parameter) separates it, and a reference taken through it
addresses the separated copy, never the owner's buffer. Natively a write needs the base to be **owned by the frame**:
`ownLocals` (OwnershipFlow's `own_local`), `ownsBuffer` (a param `VecCopyOnAssign::paramCopiedOnEntry` copies), or a
slot the write goes back into (a property / static / box). Every refusal of the group was one of three failures to
establish that, not a missing runtime path:

1. **The front end did not see the write.** `VecCopyOnAssign::refTaken` knew free functions' and static calls' by-ref
   masks, not an instance method's (`$this->add($box[0])`), so the param was not copied on entry and stayed borrowed.
   `VivifyRefArgs` now publishes `VecCopyOnAssign::$methodRefMasks` (method name → by-ref argument positions, OR'd
   over every declarer: php makes an override's by-ref-ness match, `$this` dropped). Both backends.
2. **The plan did not manage the name, because only the native backend erases it to a cell.** OwnershipFlow keys a
   name by its front-end type; an `unknown` one is unmanaged (`Scalar`). Natively an erased element / untyped param *is*
   a cell (`MirFixups::cellForeachValues`), so on native a by-value foreach over `vec[unknown]` co-owns its value as a
   `vec[cell]` loop does (`InsertMemoryOps::foreachValueSlotType`); the element write then separates the frame's own
   copy (`CellRuntime::SEP` on an owned cell). An untyped param (an arrow fn's capture) handed whole to a by-ref
   `array` param (`fn() => openssl_seal(…, $ek, …)`) is natively that array (the callee's box class), so the plan keys
   it as an erased array, borrowed: the existing "a borrowed by-ref argument takes its reference before its statement"
   retain applies, and the frame releases what the callee left (`OwnershipFlow::wholeToArrRef`).
3. **The node's type disagreed with the slot's representation.** The base *is* writable, but typed as something the
   write path does not take: `$GLOBALS['list']` (cell) over a module cell `global $list` binds as `vec[int]`; a typed
   property made a cell slot by a reference (`Program::$tref`) read as its declared array; an erased alias of the array
   properties (`$r = &$this->$name`) typed `unknown`; a cell global read in a scope that never stores it typed `int`.
   Each is retyped to the representation the slot has (`LowerArrays::cellSlotView`, the `globalBinding` view,
   `InferNodes::inferRefAddr` → `vec[unknown]` natively, `MirFixups::refCellGlobals` receivers → cell).

No layout changes: every slot keeps the representation MemoryAbi already gives it.

### The fixes

- **By-ref instance-method args** (`byref_array_param_dynamic_invoke`): `VecCopyOnAssign::$methodRefMasks` (above).
- **Erased foreach values** (`erased_record_element`): co-owned cells natively, the write separates.
- **Cell-slot views** (`w4_globals_view_array`, `dynprop_element_write_and_ref`): `$GLOBALS['x'][] = v` over a typed
  `global` binding writes the binding's typed static; an element write / unset through a typed property kept as a cell
  (`Program::$tref`) takes the cell-slot path (`LowerArrays::cellSlotView`); an arm of `$this->$p[$k] = v` over an int /
  float property raises php's `Cannot use a scalar value as an array`.
- **Erased dyn-prop aliases** (`ref_to_dynamic_property_array_writes_lost`, `dynprop_element_write_and_ref`'s `two`):
  `$r = &$this->$name` over array properties is `vec[unknown]` natively (`InferNodes::inferRefAddr`), so `isset($r[$k])`
  and nested writes take the array paths.
- **Cell globals read in a scope that never stores them** (`ref_cell_globals_view`): a receiver read of a
  `refCellGlobals` name typed scalar / unknown is the cell (`MirFixups::refCellGlobals`).
- **Null-observable arrays** (`openssl_cms_read`): an array local / global some `unset($x)` and some `isset($x)` name
  whole is a cell (`Lower::nullObserved`, `MirFixups::refCellGlobals`), and MirFixups no longer rewrites its null store
  to `[]`; a typed-element `#[RefOut]` array argument converts through a fresh empty scratch the write-back recognises
  untouched, so the slot keeps its null when the callee writes nothing.
- **Untyped by-ref captures** (`openssl_throws_more`): `OwnershipFlow::wholeToArrRef` (above).
- **Nested string-offset isset** (`branch_join_rekind_local`): `isset($s[$k][$j])` probes the inner offset with php's
  inner-fetch key rules (`__mir_str_offset_coalesce_key`: `"1x"` raises, `"x"` is absent) and the byte it reads at `$j`
  (`LowerArrays::nestedStrOffsetSet`); every probe read of a string offset uses the same coalesce key (`??` and `empty`
  over `$s["1x"][0]` raise as php warns).
- **Float-cast ref keys** (`refstored_element_unaddressable_key`): `$a[(int)$f]` (MirFixups::castKey) is a pure key.
- **By-ref foreach over a computed object** (front end, both backends): `foreach (mk()->arr as &$v)` re-evaluated
  `mk()` per element in the body's `$v = &mk()->arr[$k]`; the object is now spilled to `__fe_rb_N` once
  (`LowerStmts::foreachBindRef`). `$r = &mo()->arr` over an erased receiver binds the slot's box by class.

### Left

`fresh_base_write_no_leak` compiles and runs, but its `reference` row leaks: an element write through a reference to a
typed array property (a `T_SLOT` box) leaks a buffer per call. Filed #844 (repro `tests/aot/repro/leak/native_tref_slot_ref_write.php`).

### Tally and gates

| | base `6a878160b` (3 025 cases) | final |
|---|---|---|
| pass | 2996 | **3006** |
| wrong | 1 | **2** (`fresh_base_write_no_leak`, was refused: #844) |
| refused | 26 | **15** |
| skip | 2 | 2 |

Non-pass lists diffed by name: no case that passed fails. `bin/build` three times on `09d7a486a`: gen1 == gen2 == gen3
(`abdb0d0f11787860`); `tests/native/run.sh -P 4` 559 / 0, scaling ok; `tests/aot/xfail.sh -k native`: 1 XFAIL (#844),
no XPASS. LLVM `tests/aot/run.sh -k` byref / ref_ / foreach / global / dynprop / unset / isset / offset / fresh /
erased / openssl / branch_join / refstored / rekind: 171 / 237 / 98 / 41 / 3 / 29 / 20 / 18 / 21 / 143 / 13 / 2 / 1 / 5,
0 failed. **Linux gate owed** for the shared files `src/Compile/Mir/{VecCopyOnAssign,Passes/VivifyRefArgs,
Passes/InsertMemoryOps,Passes/InferNodes,Passes/OwnershipFlow,Passes/LowerStmts,Passes/LowerFromAst}.php`.
Tried and reverted: writing through a `cellBound` reference as a cell (#844) broke the dynamic-property aliases, whose
`T_SLOT` box does not hold the cell word; rekinding a typed-then-`mixed &` reference to a cell (`pdo_sqlite_bind`) crashed.
## 67. Round 26: the refusal tail — tagged-word intrinsics, `#[Struct]`, claim routing, param defaults, null receivers (2026-11-29, `spike/native-r26`)

Base: the epic at `6a878160b` (rounds 1-24; round 25 runs in parallel and takes §66). Method as before: the native
tally (`tools/native_refusals.sh --run -v -P 4`), each case against php / LLVM. Scope: 15 of the refusal tail.

### Shared front end

- **`$expr::member` evaluates its receiver once** (`dyn_method_name_on_call_result`). The class-name normaliser
  `is_object($r) ? get_class($r) : $r` re-lowered a non-variable receiver three times (`$this->cls()::fromString()`
  called `cls()` three times). `LowerFromAst::dynClassName` assigns it to a hidden local in the condition; the three
  dynamic-static sites (access, store, call) share it.
- **Parameter defaults are const-folded where they are lowered** (`refl_param_default_scopes`). `ConstFold` folds bodies
  only, so a default stayed `1 + 2 * 3`; a trait alias's copy (`twice as thrice`) reached a native call site padding
  omitted arguments, which takes constants only. `Param::$default` is readonly, so the fold happens at construction
  (`ConstFold::foldOne`, the constant-initializer entry) in `LowerFromAst` / `LowerFns` / `LowerClasses`.
- **Erased thunks keep the origin's param hints** (`ds_reified_claim_routes`): `LowerReify::erasedThunkFor` /
  `claimMisfitFor` built params without `arrayHinted` and friends, so a bare `array &$out` stayed `unknown` there while
  the origin's became an array of cells natively (`LowerClosures` reads the hint). `sameHints` copies them.
- `manticore_tag` / `manticore_unbox_int` return int, `manticore_box_int` a cell (`InferCalls`).
- `#[Struct]` is a plain class when the backend is native (`LowerClasses`): Zend, the oracle, ignores the attribute,
  native has no headerless values. ponytail: a struct pays a header and a count natively; headerless values when a
  benchmark asks (`class_struct`, `struct_compare`).

### Native

- **Reified claim routing of built calls** (`reified_arrayaccess_claim_routes`): `$b[$k] = v` / `$b(v)` build their
  `offsetSet` / `__invoke` here, past `ResolveOverloads`; `LowerObjects::claimRoute` asks the same
  `ResolveOverloads::claimRoute` LLVM's `emitMethodCallInnerBody` asks and calls the origin's erased method on a misfit.
  The walk roots `FunctionDef::$claimOrigin` of every reached spec method.
- **Null receivers of a class with no instance**: a method call whose receiver class is never made raised nothing
  (a `trap`, the closed world's dead call) — php raises "Call to a member function m() on null" for the `?Map` null.
  The dead-call path null-guards first; a fused Ds callback (`__mc_fuse_ds*`) checks its receiver as
  `EmitLlvmCalls::emitCall` does; a protocol call (`getIterator` of an aggregate foreach) skips a class whose method the walk
  never reached and that is never made, as a multi-class receiver already did, so the loop's null check is all that runs
  (`ds_null_receiver_method_call`).
- **The stdlib demand walk roots user-spelled classes** (`class_exists_false_for_unnamed_builtin_class`): the registry
  roots (`ReflData::roots`) read `ReflData::$lits`, which `MirFixups::run` fills — after the rounds. The collect walk
  missed DateTime's constructor trampoline, so `__mc_dt_str_zone` stayed an extern. `MirFixups::userLits` fills them first.
- A float key of a cell base is boxed (`MirFixups`): an ArrayAccess object takes the float, an array casts the cell key; a
  null key is boxed only in the array arm of a read / isset / unset (`LowerCellObjects::arrArmKey`): a null index of a
  write or a reference chain is the append `[]` (`&$a['k'][]`) (`arrayaccess_offset_not_canonicalised`).
- `get_class` of a string / array raises php's TypeError (the string arm of the class-name join above).
- A cell foreach resets the arena by its body's verdict (`canResetPerIteration`): one body behind one save, not LLVM's
  classified arms that `canResetForeach` refuses for an erased base. A base `MirFixups` re-kinded to a cell after
  `ApplyMemoryMode` kept the arena stamps that verdict allowed (`cond_prop_arm_overwritten`).
- Flow ops skip a scalar local (`typedef_array_foreach_yields_plain_scalar`: the plan's cell, the loop's plain u16).
- The raw tagged-word intrinsics lower inline (`tagged_box_int`).
- `CellVerify` names the source op and line of a non-cell `mov`.
- **Reified erased thunks** (`ds_reified_claim_routes`): the walk roots `Spec__m$erased` beside every reached claim-checking
  spec method, so a call through the erased origin (`Map $m` holding a `Map<string, int>`) takes the thunk — the spec's raw
  entry coerced `5` to `"5"` and found the key php does not. A thunk of a method that reads func_get_args() is marked
  `usesFuncArgs` (`MirFixups::erasedFuncArgs`) so its callers push the written count, and it pushes nothing itself
  (`faPush`): the method it calls answers `func_num_args()` the caller's, not the thunk's padded list.
- **A cell property store arm that yields no cell word** (`mysqli_surface`, `mysqli_fq_reflection`): `$o->$k = v` on a
  cell walks every class's slots (`dynPropStore`); a cell slot's store that answers a raw 0 (a raising arm) went into the
  cell join as is (`CellVerify`: "defined by `mov`"). `boxTyped` returns a cell-kind value unchanged, so the arm now checks
  the word is a cell and joins null otherwise. ponytail: the expression value of such an arm reads as null.

### Left

`pdo_sqlite_bind` (a foreach value later bound by reference into a `mixed &$var`: round 25's by-ref machinery);
`var_dump_closure_nested` (#811, the LLVM closure ABI: not started this round); the rest of the tail as §65 lists it
(round 25 owns the borrowed-ownership group).

### Tally

| | base `6a878160b` (3 025 cases) | final |
|---|---|---|
| pass | 2996 | **3010** |
| wrong | 1 | **1** (`var_dump_closure_nested`, #811) |
| refused (incl. front-end / extern) | 26 | **12** |
| skip | 2 | 2 |

Newly passing (14): `arrayaccess_offset_not_canonicalised`, `class_exists_false_for_unnamed_builtin_class`,
`class_struct`, `struct_compare`, `cond_prop_arm_overwritten`, `ds_null_receiver_method_call`, `ds_reified_claim_routes`,
`reified_arrayaccess_claim_routes`, `dyn_method_name_on_call_result`, `mysqli_fq_reflection`, `mysqli_surface`,
`refl_param_default_scopes`, `tagged_box_int`, `typedef_array_foreach_yields_plain_scalar`. Non-pass lists diffed by
name: no case that passed fails.

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`3ca5940495c88667`); `tests/native/run.sh -P 4` 559 / 0,
scaling ok; `tests/aot/xfail.sh -k native`: no repro matches. LLVM `tests/aot/run.sh -k` reified / claim / tagged /
dyn_static / static_call / refl_param / struct / arrayaccess / get_class / dyn_method / default / ds_: 9 / 6 / 3 / 6 / 18 /
4 / 29 / 14 / 10 / 28 / 54 / 93, 0 failed. **Linux gate owed** for the shared files
`src/Compile/Mir/Passes/{InferCalls,LowerFromAst,LowerClasses,LowerFns,LowerReify}.php`.

## 68. Round 27: reflection compile cost — family roots, the name-first dynamic store (2026-11-30, `spike/native-r27`)

Base: the epic at `4f9a9ecaf` (rounds 1-26). Goal: a program that switches the reflection registry on (`new $c`,
`Reflection*`, `class_exists($s)`, FETCH_CLASS …) compiled every member of every rooted class as code; the mysqli cases
took 85-100 s natively, near the tally's 120 s timeout.

### Measured first (base, `--no-cache`, `MANTICORE_STATS=1 NBE_TIME=1 NBE_PROFILE`)

| | wall | front end (to `rounds`) | lowered | optimized | peak RSS |
|---|---|---|---|---|---|
| `mysqli_surface` (8 lines) | 99.9 s | 5.4 s, 2 stdlib rounds | 1 524 fns, 668 314 ops | 57 410 ops | 603 MB |
| `mysqli_fq_reflection` (4 lines) | 85.5 s | 5.3 s, 2 rounds | 1 479 fns, 660 529 ops | 56 425 ops | 609 MB |
| `bench/cases/dyn_dispatch` (`new $c`) | 2.6 s | 1.7 s, 1 round | 277 fns, 43 179 ops | 17 166 ops | 143 MB |

The front end is not the cost; inlining + optimization is (91 of 100 s). By `NBE_PROFILE`, one function is 80 % of it:
`__closure_…` of `__mc_mysqli_hydrate` (prelude/mysqli.php — `$this->$k = $row[$i]` in a closure rebound to the fetched
object) lowered to **290 972 ops** and took 81 s of inline + opt alone; `PDOStatement::makeObject` 93 181 ops (3.7 s),
`PDOStatement::buildRow` 39 608. Two causes, stacked:

1. **Roots.** `new ReflectionClass('mysqli_result')->implementsInterface(…)` reached a `__mc_refl_*` builtin, and
   `ReflData::roots` rooted every record function of every rooted class: method trampolines (each calls its method, so
   the whole mysqli / PDO wire implementation), constructor trampolines, parameter defaults, attribute / constant /
   file / doc factories. The program needs the interface list only.
2. **Generated code per (class × property) per site.** `$o->$name = v` on a cell receiver (`dynPropStore`) was a class
   switch over every class that can be an instance (`cellArmClass`: every `new` reached, every Throwable, every enum),
   each arm a name switch over that class's properties, each hit the typed store with its coercions. In a mysqli program
   that is ~60 throwables × ~8 inherited slots of identical layout, each written out again per class.

The rodata half of the Go design (A) was already in place: `ReflData` writes the records (`MemoryAbi::RMETA_*`: names,
flags, member / parameter / attribute tables, slot type hints) as pointer data with relocations, no lowering cost. What
cost was the code the records point at, and the code the dynamic-property path wrote per class.

### Design

**Family roots** (`ReflData::FAMILY`, `ReflData::roots($m, $family)`, `Lower::walk`). A record's function fields fall
into families, each read by exactly one builtin: `__mc_refl_ctor` (constructor trampolines), `__mc_refl_row_tramp`
(method / function trampolines), `__mc_refl_param_deffn` (parameter defaults), `__mc_refl_attr_args` / `_new`
(attribute factories), `__mc_refl_consts_fn` / `_ifaces_fn` / `_file_fn` / `_doc_fn`, `__mc_refl_prop_getter` /
`_setter` (accessors; already gated so before). The walk roots a family when it reaches its reader, so the records are
emitted as before (`$reflUsed`) but a field whose reader the program never reaches stays 0 — and is never read. This is
the Go linker's rule at family granularity: a method body is kept when a normal call reaches it, or when the program can
invoke reflectively at all. `ReflectionMethod` / `ReflectionFunction` (prelude/reflection.php, shared) read the
trampoline in `invoke` / `invokeArgs`, not in the constructor, so `getMethods()` / `getParameters()` / `getDocComment()`
no longer root every method body; only a reachable `invoke` does.

**The name-first dynamic store** (`LowerBags::dynPropStore`, `storeSig`). `$o->$name = v` is lowered as
`dynReadByName` already lowers `$o->$name`: the name against each literal the receiver's classes declare, then per name
one arm per group of classes that store it alike — same slot offset, slot type, declared hint, nullability, declaring
class, init-map bit (`storeSig`); a readonly, hooked, typed-reference or lazy slot, an inaccessible one and an enum keep
their class. An inherited slot is one arm for its whole hierarchy. A name a class lacks goes to the miss switch, grouped
by `__set` / bag / "Cannot create" vs "Creation of … is deprecated" (the class name comes from the class id at run time).
Behaviour is unchanged: each arm is the same `cellStoreArm` the class switch ran.

**Not done, and why.** (B) one generic descriptor-driven trampoline per shape replacing the per-method / per-property
functions: after the two changes above no measured case is dominated by trampolines or accessors (they are rooted only
where invoke / getValue is reachable); a generic get/set would have to re-implement the typed store (coercion modes,
TypeError texts, readonly / init bits, hooks, typed references) in LIR, which the per-member function gets from normal
lowering. ponytail: per-member trampolines stay; a descriptor-driven invoke when an application's invoke-reachable
class set shows up in a profile. (C) per-name roots for a constant `ReflectionMethod('C', 'm')`: the tramp family is
all-or-nothing; the corpus's invoke cases are small programs. (D) prebuilt prelude descriptors: the records are data
built per program in milliseconds; nothing to cache.

**The optimizer's share** (`NBE_TIME` phase times, base, `mysqli_surface`): of 66.1 s `opt`, **`o.licm` was 64.3 s** — on
the 347 000-op closure. `Licm` scanned every back edge's span for its entries before its own SPAN guard: a function whose
cold blocks (laid out at the end) jump back into a long body has thousands of back edges over spans of ~90 000 blocks,
each walked whole. The span-holding-a-call test is O(1) (prefix call counts) and now runs first; the output is the same
(that loop was skipped right after the scan). Every other pass is linear here (`o.local` 0.45 s, `o.gcse` 0.39 s, `regalloc`
1.5 s).

### After

| | wall | lowered | `opt` / `o.licm` | peak RSS |
|---|---|---|---|---|
| `mysqli_surface`, base | 99.9 s | 1 524 fns, 668 314 ops | 66.1 / 64.3 s | 603 MB |
| `mysqli_surface`, families + name-first store | **2.8 s** | **65 fns, 12 774 ops** | 0.1 s | 166 MB |
| `mysqli_fq_reflection`, base → new | 85.5 → **3.3 s** | 1 479 → 71 fns, 660 529 → 13 483 ops | | 609 → 164 MB |
| probe: `mysqli_result` + an `invoke` reachable, base | 78.0 s | 1 487 fns, 661 610 ops | 66.1 / 64.3 s | 609 MB |
| same, name-first store | 26.4 s | 1 485 fns, 467 741 ops | 16.6 / 15.3 s | 420 MB |
| same, + Licm | **11.2 s** | 1 485 fns, 467 741 ops | 1.4 / 0.2 s | 414 MB |

(a) Of the base's 668 314 lowered ops, 655 540 came from the reflection roots: everything but the 12 774 the program
needs once only the `ifaces` family is rooted. Within them, the hydrate closure fell 291 624 → 163 058 ops with the
name-first store (a program that does invoke still reaches it), `PDOStatement::makeObject` 93 345 → 47 257,
`buildRow` 39 678 → 20 500. (b) The superlinear pass was `Licm` (64.3 s → 0.2 s on the probe's equivalent).

PDO programs that reach `$o->$k = v` for real (no reflection roots involved), base → new: `pdo_sqlite_fetch_obj` 163 479
→ 107 433 ops, 3.90 → 2.99 s; `pdo_sqlite_bound_modes` 189 933 → 115 595 ops, 4.44 → 3.36 s; `new_dynamic_name_sorted_table`
178 879 → 103 403 ops, 4.12 → 3.25 s.

**Runtime.** Every bench program without a run-time class name compiles to the same text as the base (`otool -t`
identical, 56 of 57). `bench/cases/dyn_dispatch` (`new $c`, `$o->$p = v`) changes code: compile 2.6 → 2.2 s (277 → 263 fns,
43 179 → 41 606 ops); run (best of 5) 0.21 → 0.19 s, `prop-write mono` 5 → 2 ms (the name test first, one arm for the
inherited slot), no row slower.

### Tally

| | base `4f9a9ecaf` (3 025 cases) | final |
|---|---|---|
| pass | 3020 | **3020** |
| wrong | 2 | 2 (`fresh_base_write_no_leak`, `var_dump_closure_nested`: wrong on the base compiler too) |
| refused | 1 | 1 (`pdo_sqlite_bind`) |
| skip | 2 | 2 |

Non-pass lists diffed by name: equal. (An intermediate tally, run beside round 28's, had three more wrong —
`call_user_func_array_literal_named`, `call_user_func_array_positional_after_named`, `closure_cell_float_arith`; each
passed on a rerun, on both compilers.)

### Gates

`bin/build` three times on the final tree: gen1 == gen2 == gen3 (`5de0429d94dbdfd4`); `tests/native/run.sh -P 4` 559 / 0,
scaling ok; `tests/aot/xfail.sh -k native`: 1 XFAIL (#844), no XPASS. LLVM `tests/aot/run.sh -k` reflection / refl /
class_exists / new_ / dyn / pdo / mysqli / attribute: 71 / 88 / 4 / 30 / 189 / 30 / 6 / 10, 0 failed. **Linux gate owed**
for the shared file `prelude/reflection.php` (ReflectionMethod / ReflectionFunction read the trampoline at invoke).
## 69. Round 28: references that agree with their box, #844, the #811 design (2026-11-30, `spike/native-r28`)

Base: the epic at `4f9a9ecaf` (rounds 1-26). Round 27 (the reflection registry) runs in parallel. Scope: the last three
non-pass cases of the tally, `pdo_sqlite_bind`, `fresh_base_write_no_leak`, `var_dump_closure_nested`.

### The fixes (all native-only: `src/Compile/Native/`)

- **A typed local made a cell reference later** (`pdo_sqlite_bind`). `foreach ([...] as $n)` then `$n = 'b';
  $s->bindParam(1, $n)`: the front end types `$n` a cell (the `mixed &$var` reference, held by the statement's `holds`),
  but the loop binding comes first — MirFixups rewrites it into `$n = __nfe : string` — so `Lower::scan` saw a string
  store, then a cell store, and refused. Round 25 rekinded the local to a cell and crashed: the box's **binding**
  (`RefPlan::$binding`) stayed `string`, so `refStore` released the old word with the string flavor (`__nrt_str_release`
  of a null cell). The reference must agree with its box: the store now widens the name through `widensToCell`
  (`localKind` cell, binding cell, `cellBound`), the alias pass's existing rule, and the loop's typed element is boxed in.
- **#844, an element write through a cell reference** (`fresh_base_write_no_leak`, repro promoted as
  `native_tref_slot_ref_write`). `$r = &$o->arr; $r[] = $v` over a typed property kept as a cell (`Program::$tref`):
  `separated` / `writeBack` put the separated or grown buffer back into the box with `refPut` raw. A raw pointer in a
  cell word reads as a float, so the box's release never freed the buffer (one per call). `refPutArr` tags it
  (`CELL_TAG_ARRAY`) when the name is a cell reference, as the non-reference cell local's write-back already did.
  Round 25 had routed the whole write through the cell path instead, which broke the dynamic-property aliases; this
  keeps the array path and fixes only the word it stores (the 383 `dynprop` / `ref_` / `tref` / `byref` / `closure`
  cases pass).
- **The hold of an erased `Closure` conditional** read `$erased` in `cellTernaryOwned`, a local of its caller (an
  extract-method left it behind; undefined → false, so the hold never ran). The caller holds after the call now.
### #811 on LLVM: the design (not implemented this round)

Native already prints php's view: a closure is an object there (a handle drawn at creation, `{closure:file:line}`,
file, line, `static` / `this` from `__nat_closure_view`). `var_dump_closure_nested` is "wrong" natively only because its
expected file was recorded from LLVM's `object(Closure)#1 (0) {}`. Fixing the expected file needs LLVM to agree:

- **Handle.** An env is `[MAGIC@-32, retain@-24, drop@-16, rc@-8][fn, caps…]`; the header is full and string-shaped
  (every release frees `p - 32`), so the handle cannot go in front. It goes *behind*: two trailing words after the
  slots the shape counts, `[fn, caps…][handle, meta]`. `__mir_obj_handle_alloc(p)` / `_free(p)` store at
  `p + OBJECT_HANDLE_OFFSET`, so they are called with `env + 8·slots − 16` — no runtime change. Producers: `emitClosure`
  (EmitLlvmCalls), the two rebinds (`emitClosureRebind`, `emitClosureRebindErased`: a new env, a new handle, the meta
  word copied), every other env maker (first-class callables, `fromCallable`) found by the magic test. The release
  (`__mir_closure_release`) frees the handle before the env; an env without our magic keeps its address as today.
- **Meta.** The second trailing word points at a static `{name, file, line}` record per literal (the name as
  `LowerExprs` already spells `__FUNCTION__` in the body). `var_dump` / `print_r` / `debug_zval_dump` of a closure
  (`EmitLlvmBuiltins` literal arm, `LowerPrelude::dumpObjectSrc`) read it; `spl_object_id` answers the handle.
- **Cost.** One handle pop / push per closure creation (a free-list op), 16 bytes per env. Every LLVM case that dumps
  `#N` after making a closure renumbers — to php's numbering, so the expected files recorded from php start passing and
  any recorded from Manticore must be re-recorded from php. That sweep needs the full LLVM suite (the user's gate),
  which is why the change waits for a round that owns it. `static` / `this` entries of a capturing closure stay a
  ceiling after it (LLVM keeps no capture names in the env; the reflection capture table has them).

### Promoted

`enum_two_types_ternary_cases` (#567: XPASS on this base, both backends) and `native_tref_slot_ref_write` (#844).

### Tally and gates

| | base `4f9a9ecaf` (3 025 cases) | final (3 027 cases) |
|---|---|---|
| pass | 3018 (`mysqli_surface` / `mysqli_fq_reflection` hit the 120 s compile timeout under load; they compile alone) | **3024** |
| wrong | 2 | **1** (`var_dump_closure_nested`: native prints php's view, the expected file is LLVM's; #811 above) |
| refused | 1 | **0** |
| skip | 2 | 2 |

Pass lists diffed by name: none lost; gained `pdo_sqlite_bind`, `fresh_base_write_no_leak`, the two promotions, the two
mysqli cases. `bin/build` three times on `2388b9a60`: gen1 == gen2 == gen3 (`09531362f50e06c1`); `tests/native/run.sh
-P 4` 559 / 0, scaling ok; `tests/aot/xfail.sh -j 2`: 84 XFAIL, 0 XPASS. No shared (non-native) source touched, so no
LLVM subset and no Linux gate is owed for this round.

## 70. Round 29: docblock claims the code contradicts, the dynamic store's value first, symfony-app (2026-11-30, `spike/native-r29`)

Base: `cb222d399` (round 27 merged onto round 28). Goal: `examples/symfony-app` built by the native backend and serving.
The epic compiler failed in the FRONT END on both backends, ~23 s in, with two TypeCheck KEY repr conflicts.

### The rule: a docblock refines, the producer decides

A docblock is a developer claim php never checks. It is trusted as exact while it REFINES what the compiler knows (an
element or key type over a bare `array` / `mixed`). When the compiler KNOWS the real value differs, the inferred truth
wins, the contradicted claim is dropped for that function / parameter, and the build prints a compile-time warning,
never an error:

    file.php:19: warning: Bag::setResources(): docblock does not match — @param $resources claims
        assoc[string, obj<Res>], actual vec[obj<Res>]; the claim is dropped

One formatter, `Module::docMismatch`. Two places apply it, each where the claim meets the final types:

- **A parameter, at TypeCheck.** The KEY repr check (f91b225e5) fires when an argument the compiler knows is packed
  (a vec with a concrete element: `array_values()`, a `T[]` return) reaches a param whose string key comes from its
  docblock alone (`Param::$docElemClaim`). That is php code that runs, so `TypeCheck::dropKeyClaim` keeps the element
  claim, moves the key to the cell channel (`assoc[cell, V]`, which reads either kind) and warns; `lower_module`
  re-infers and checks again (at most three rounds, each only ever moves a key to the cell channel). Two inferred reprs
  that disagree are still an error: the check keeps its purpose. Doing this at inference time instead (the mirror of
  `scanDocListKeyPromote`) fired on types that later settle — fourteen params of the compiler itself, typed packed
  in an early inference run and keyed by the end — so the decision is taken where the conflict is final. Symfony:
  `GraphvizDumper::cloneContainer` passes `getResources()` (`array_values`) to `setResources(@param
  array<string, ResourceInterface>)`.
- **A return.** `NarrowReturns` already let the body decide the key of a `@return string[]` (the claim says nothing
  about keys). Two holes: an arm whose ELEMENT is erased (a bare `array` property the class fills by string key,
  returned under `@return string[][]`) contributed no key, so the claimed vec stood over a hashed buffer and every
  caller's `foreach` read the string keys as ints (LLVM printed pointers, native zeros); and an erased value with no
  known key at all (a bare property set through a setter) was trusted as packed. Now an erased arm contributes its key,
  and an erased value (not a `[]` literal) with unknown keys puts the return on the cell key channel. A string-keyed
  `@return array<string, V>` whose body returns a packed array is narrowed to the body (as before) and now warns.
- **Array union.** `InferNodes::arrayUnionType` picked a keyed result by `isAssoc()`, which is string-only: a
  cell-keyed operand (the cell-keyed return above) unioned with an erased one fell to a packed vec. Keyed-ness is
  `key !== null` now, in `unionWithErased` too. Symfony: `ValidateEnvPlaceholdersPass::process`,
  `getEnvPlaceholders() + getUnusedEnvPlaceholders()` then `getPlaceholderValues($env, ..., getProvidedTypes())`
  against `@param array<string, list<string>>`.

Cases: `docblock_param_key_mismatch`, `docblock_return_key_mismatch`, `docblock_union_erased_key` (output on both
backends); `tests/cli` `docblock_mismatch` (the warning text).

### `$o->$name = v`: the value before the receiver check (native)

php evaluates the receiver, the name, then the value, and only then raises "Attempt to assign property "n" on null".
The native dynamic store (round 27's name-first form) evaluated the value inside each arm, after the non-object error,
and its message lacked the name. `hoistStoreValue` evaluates the value once before the tag test and hands the arms a
synthetic local (a fresh string / array / object / owned cell held as a temp and released after the store took its own
count; a local or constant stays as it is). A typed `?C` receiver no longer null-checks before the name and value; its
zero payload raises php's message after them. `$c->p = v` on a cell receiver (`cellPropStore`) had the same order and takes
the same hoist. Case: `tests/native/cases/dyn_prop_store_rhs_first` (native only: LLVM crashes on any property store
through a null receiver, filed #845 with `tests/aot/repro/crash/prop_assign_on_null_receiver`).

### `build --backend=native` ran LLVM

`BuildCommand` (a manifest build) always went through `build_compile_module`, i.e. EmitLlvm: `--backend=native` was
parsed and ignored, and symfony-app's "native" binary was an LLVM one. A manifest application now goes through
`CompileCommand::runNative` (made static, the extensions' link flags appended); a user library object cannot be linked
natively and is refused by name. As in the LLVM build, a function nothing defines is php's run-time "Call to undefined
function" (`Lower::$trapBuiltins`: a php builtin this compiler lacks too, `apcu_*`, `igbinary_*`, `pg_*`), listed as
`build: undefined-function traps (N)`. The build cache key carries the backend.

### symfony-app's native refusal tail (each with a case)

- `new \ReflectionMethod(...$callable)`: a prelude class's constructor gets a thunk when a `new` spreads into it
  (`LowerClosures::$spreadNew`; prelude `__` methods were never thunked). `spread_new_prelude_ctor`.
- A property hinted with an undeclared class (`?ClockInterface` of an uninstalled psr/clock) or with a hint no single
  kind carries (`string|array|object|null`) lowers to `unknown`: a cell slot (`eraseUnknownParams`).
  `prop_undeclared_class_hint`.
- `match (true) { … => $e->getController(), default => null }`: a callable arm beside a null arm was `unknown`
  (LLVM printed `int(0)` for the null); it stays callable, as a ternary pairs them (InferNodes). `match_callable_null_arm`.
- A cell stored into a static `array<class-string, array{get: \Closure, …}>` (a reflection setter): the store node's
  `declared` type kept its `Closure` element; `eraseCallables` erases it as it does `staticPropTypes`.
  `static_prop_shape_closure_cell_store`.
- `setController(callable $controller)` tests `is_array($controller)` and spreads it: the #806 rule (a callable param
  the body inspects is `mixed`) covered free functions only. A method's is decided per lowercase name and position over
  every class, so overrides agree (`indexObservedMethodCallables`); an element read of a callable (`$controller[0]` from
  `method_exists(...$controller)`) is a cell. `callable_method_param_observed`.
- A method call no class declares on an erased receiver (`$this->bus->dispatch()` of an uninstalled messenger) was
  typed `unknown`; it is a cell (InferCalls). `method_call_undeclared_receiver_class`.
- `@parse_str(implode('&', $q), $q)`: the out-arg redirect holds the call's value in a temp, typed `void`; a void value
  stored is null (InferNodes). `void_call_out_arg_temp`.
- `$this instanceof Coll ? $this : (… ? $this->parent : null)`: `joinArmLocals` skipped a same-KIND pair, so `obj<Coll>`
  (narrowed) joined `obj<Rt>` into a cell `$this`; a local only narrowed to another class is restored too.
  `ternary_instanceof_this_narrow_join`.
- `parent::__construct()` where no class in the chain declares it (a grandparent from an uninstalled package; php never
  declares such a class): php's Error instead of a refusal. `parent_ctor_missing_grandparent`.
- `$enumClass ??= $value::class` before the first store: the untyped read of a string local reads the string slot.
  `coalesce_assign_unset_string_local`.
- An erased (`vec[unknown]`) literal of several element kinds is a cell buffer. Seen in
  `EarlyExpirationDispatcher::__invoke`; no minimal program found that makes the front end leave such a literal, so no
  case: symfony-app is the witness.
- `isset(self::$roots)` of an array static (a lazy init guard): set unless the buffer is the null one. Ceiling: native's
  `[]` is that buffer too (#846's), so there reflection reports an array static as initialized before its first store.
  `isset_uninit_static_array`.
- `$a[$prefix . 'use']['$' . $k] = …`: a nested write's computed keys are evaluated once, outermost first, into synthetic
  locals before the write-back reads them again (`storeElement`). `nested_write_computed_key`.

### Where symfony-app stands

`build --backend=native` (178–260 s, 5.6 GB max RSS for the native backend) passes the front end and the refusals
above; it is refused next at `UriSigner::sign` (`load_local : unknown`), so there is no native binary yet and no route
was served natively. The LLVM build of the same compiler (168 s, 3.2 GB) links but dies at boot: an uncaught
`RuntimeException` from `ResolveInstanceofConditionalsPass::mergeConditionals`, `"4406309976" is set as an
"instanceof" conditional` — a string key read through the packed int reader. `Definition::$instanceof` is a bare
`array` filled through `setInstanceofConditionals(@param ChildDefinition[])`; when no call site proves string keys
(`scanDocListKeyPromote` needs positive evidence), the `T[]` claim keeps the packed channel. No earlier compiler of the
epic got past the front end on this app, so there is no older LLVM binary to compare with. The next step is the same
rule as §70's return side for parameters: a `T[]` parameter handed an argument whose keys are unknown (erased) takes
the tagged key channel too.

`examples/symfony-console`: earlier "native" checks built it with `build --backend=native`, which (see above) was LLVM.
A real native build is refused at the reflection trampoline of `ConsoleSectionOutput::__construct` (a by-ref
`array &$sections` parameter: a reference to an element of the trampoline's borrowed argument pack). The LLVM build of
this compiler stays byte-identical to php on `greet Ada`, `list`, no arguments, `greet`, `greet --help`, an unknown
command (`--help` differs only in the script name it prints).

Gates on `0ce865fd7` (docs after): `bin/build` three times, gen1 == gen2 == gen3 (`eb5decf60b906c5e`), no "docblock does
not match" in the compiler's own build; `tests/native/run.sh -P 4` 560 / 0, scaling ok; tally 3039 pass / 1 wrong
(`var_dump_closure_nested`) / 0 refused / 2 skip of 3042, diffed by name against the base (3024 / 1 / 0 / 2 of 3027):
none lost, the 15 new cases gained; `tests/aot/xfail.sh -k native` nothing open; LLVM `run.sh -k` subsets for the
shared files (docblock, union, match, callable, ternary, narrow, return, instanceof, void, method_call, coalesce,
static_prop, typecheck, parse_str and the new cases' names; overlapping): 365 / 0; `tests/cli` `docblock_mismatch_warns` matches
(the golden's other diffs, help / completions / builtin names, are older drift). Linux gate owed: shared front end
(`Module`, `TypeCheck`, `Main`, `NarrowReturns`, `InferNodes`, `InferCalls`, `InferTypes`, `LowerFromAst`) and CLI
(`BuildCommand`, `CompileCommand`).

## 71. Round 30: the param twin of the key rule, two symfony refusal tails, why the app build was serial (2026-12-01, `spike/native-r30`)

Base: `ed3d74adf` (round 29). Goals: the LLVM symfony-app booting, the native symfony-app / symfony-console refusal tails,
and the wall ≈ user of `build --backend=native` on symfony-app.

### The param twin (both backends)

The LLVM symfony-app died in `ResolveInstanceofConditionalsPass::mergeConditionals(array $instanceofConditionals)` with
`"4406309976" is set as an "instanceof" conditional`. The `T[]` docblock param was not the culprit: the call-site scan
(`InferScans::scanCallSiteArrayElems`) refined the bare `array` param to `vec[ChildDefinition]` in an early round, from
`getInstanceofConditionals()` whose `@return ChildDefinition[]` was still trusted as packed; the late `NarrowReturns`
then moved that getter to the cell key channel (round 29's rule), its callers re-inferred, but a param already refined
never changed its KEY shape again (the guard that keeps an early vec site from degrading a doc-typed
`array<string, …>`). Now a refined param whose sites hand it string or cell keys moves to the cell key channel (the
safe direction, it reads either kind), keeping its element. The erased-argument-into-`T[]` twin already held (a case
over `json_decode`, an erased property and a `mixed` return passes on both backends), so nothing was added for it.
Case `param_site_key_widen`. The LLVM symfony-app boots and answers `/`, `/nope` (404), `/?x=1` and `POST /` (405)
byte-identical to php's built-in server.

### Refusal tails (symfony-app, symfony-console)

Each with its case (aot when both backends agree, native otherwise; the LLVM differences filed):

- `#[RefOut]` bare-`array` by-ref param (`parse_str`): the caller's variable is seeded from `@param-out`, else
  `assoc[cell, cell]`, not an untyped null (`refout_bare_array_param`).
- a by-value array param whose element reaches a constructor's by-ref param is copied on entry
  (`VecCopyOnAssign::refTaken` knew calls and methods, not `new`; `ctor_byref_elem_of_param`).
- reflection trampoline: an argument element into a by-ref param the callee keeps binds a fresh box of its value
  (php's "passed by reference, value given"); object by-ref params too (`HttpKernel::handleRaw`)
  (`refl_ctor_kept_byref`). ponytail: a REF element is bound by value.
- `$this` into a dynamic call's by-ref target: a temporary (`dyn_call_this_byref`; LLVM aborts, #850).
- float operand of shift / bitwise / `%` / `intdiv()`: php's int (`bitop_float_operand`, `mod_intdiv_float_operand`).
- element store of null as a value; null into an erased-element array is a null cell; a property only ever handed
  null elements is a cell-element array (`store_elem_null_value`, `null_elem_bare_array_prop`, `prop_null_elem_set`).
- `clone` over classes with and without `__clone` dispatches by class id (`clone_iface_mixed_clone`; LLVM #852);
  an interface receiver's slot type is a refusal, not an internal error (#853).
- `unset($c->p[$k])` on a cell receiver switches on the class (`unset_prop_elem_ref_receiver`).
- an object into a typed `string` property or out of a `string` function: `__toString` (`scalarCast`; LLVM stored
  the pointer) (`string_prop_from_stringable`).
- a typed by-value param or by-value capture a reference-keeping dynamic target may bind is boxed at entry
  (`VivifyRefArgs` boxed only the retyping case; `dyn_call_kept_ref_typed_param`, `closure_capture_held_by_dyn_call`).
- a closure a static method makes reads its cell `$this` capture as the payload (`closure_static_scope_this_capture`;
  the bound-`$this` front-end gap is #854).
- a typed scalar static with no default is a cell slot whose null is "uninitialized" (`static_typed_uninit_isset`);
  an array static with no default under `??=` (`static_array_uninit_coalesce`).
- a ternary of a Closure value and another value is a cell (`ternary_closure_fcc`).
- a computed string switch subject beside a non-literal case is boxed and compared loosely
  (`switch_computed_string_var_case`); a scalar store into a cell local answers the value's class
  (`int_local_float_add_cell`; LLVM #857).
- a method some receiver classes only answer through `__call` goes through the cell switch
  (`method_union_call_fallback`; LLVM #856).
- a scalar local narrowed to an object (a dead `instanceof` branch) traps (`instanceof_string_local_dead_branch`).
- foreach over a fresh `Traversable`-typed subject takes the run-time walk, held by the loop (`foreach_fresh_traversable`).
- a typed local into a by-ref param of another class (a dispatch arm no run reaches) raises TypeError
  (`dyn_dispatch_byref_kind_mismatch`; LLVM #858); a method call on a class the program never declares is dead
  (`method_call_undeclared_class_receiver`, `allowUndefined` packages).

Still refused at the end of the round (the parallel lowering reports whichever worker refuses first, so a run names one
of them): symfony-app at `ResolveNamedArgumentsPass::processValue` (`foreach variable $j : obj<Iterator>`, not reproduced
in a small case yet) and `PDOStatement::makeObject` (`new MultipleIterator()`: a `self::A | self::B` default not folded
there; a small case folds it); symfony-console at `Application::doRunCommand` (`ArrayObject::rewind`: a foreach over an
IteratorAggregate whose `getIterator(): \Traversable` is walked with the Iterator protocol over every Traversable class)
and the Mbstring polyfill's `mb_trim_invalid_utf8` (`end()` of a cell). Routing the aggregate through the run-time walk
(`cellForeachObj`) was tried and dropped on a compiler crash that later proved to come from an intermediate build of
this round (#859, closed; its repro is the native case `foreach_traversable_arrayobject`): the next step is to retry it.

### Why the app build was serial

Measured with `MANTICORE_PHASE_TRACE=1` (new lines: `native reachable`, `native lowering: jobs=N (forked | in process)`,
`native __main lowered`), symfony-app to its refusal:

| | wall | user | peak footprint |
|---|---|---|---|
| warm (rounds hinted), before | 106 s | 104 s | 4.49 GB |
| warm, after | 66 s | 67 s | 1.17 GB |
| cold (2 stdlib rounds), before | 159 s | 156 s | 5.58 GB |
| cold, after | 123 s | 122 s | 2.01 GB |

- The front end is one process by design: 55 s for symfony-app. A COLD build (no rounds hint: a new input or a
  rebuilt compiler) runs it twice: round 0 meets 243–300 stdlib functions its static demand missed (reached through
  prelude bodies and name tables: bcmath, openssl, `mctwin_*`, `realpath_cache_*`…), and the whole front end runs again
  (+56 s, +0.9 GB). Following the demanded prelude files' mentions cut the misses to 243 but not the second round, so
  that change was dropped; the next step is the name-table demand.
- `build` never passed `-j`: the manifest path ran one job. An application now gets one job per core unless `-j`
  is given (`BuildCommand`; `compile` is unchanged).
- The rest of the wall was the refusal path itself: a lowering worker that refused a body made the parent lower all
  42 455 functions again in one process (~40 s of one core, all LIR parked in one heap: the 4.5–5.6 GB peak) only to
  report the same refusal. A worker now sends whether it refused (a RuntimeException) or broke; a refusal fails the
  build at once, an internal error still falls back to the in-process lowering for its trace.
- `Lower::pad` / `sitePad` swapped the function's whole block list out and back per landing pad (copy + per-element
  release): quadratic in a long function's pads, minutes under `NBE_REFUSE_ALL`. They pop their cold blocks off the tail.

A full-build (linking) measurement waits for the two remaining refusals.

### Gates

Fixpoint: three `bin/build` generations of `1472466cb` byte-identical (`ce3ba2ed27065418`). Native suite 570 / 0, scaling
ok. Tally (3 058 cases): **pass 3055, wrong 1 (var_dump_closure_nested, as before), refused 0, skip 2** (base 3039 / 1 /
0 / 2 on 3 042; +16 new cases pass, no case that passed fails). `xfail -k native`: #853 XFAIL. Targeted LLVM subsets
over the shared files all pass (param, key, docblock, assoc, callsite, refout, preg, ref, byref, ctor, new_, prop,
tostring, stringable, clone, unset, dyn, closure, static, ternary, openssl_cms). Linux gate owed: shared front end
(`InferScans`, `LowerFromAst`, `VecCopyOnAssign`, `TypeCheck`, `VivifyRefArgs`, `LowerClasses`, `InferNodes`) and CLI
(`BuildCommand`).

## 72. Round 31: symfony-console native, the symfony-app refusal tail, the name table out of round 0 (2026-12-01, `spike/native-r31`)

Base: `1e6a7bc46` (round 30). Goals: both symfony apps built natively and byte-identical to php; full-build timing native
vs LLVM; the cold build's second front-end round.

### symfony-console: links natively, every scenario byte-identical

`build --backend=native` of `examples/symfony-console` links (27 MB → 40 MB binary: the program grew by what the refusals
hid). `greet Ada`, `list`, no arguments, `greet`, `greet --help`, an unknown command and `--help` print what
`php -d xdebug.mode=off -d auto_prepend_file=vendor/autoload.php src/app.php` prints, exit codes included (`--help`
differs only in the script name it shows). The refusals and run-time faults on the way, each fixed at its root with a case:

- **foreach over an aggregate whose `getIterator()` is typed `\Traversable`** (HelperSet): the Iterator protocol was
  dispatched over every Traversable class (`ArrayObject::rewind`). php calls `getIterator()` again while it answers
  another aggregate; `__nat_iter_of` (prelude/native/iterators.php) does that at run time and the loop drives the
  Iterator it returns. `cellForeachObj` keys an aggregate `aggx` when its `getIterator()` is not typed an Iterator, so
  only those classes take the unwrap; the helper is reached only by a live such `getIterator()` (a first version reached
  it from every foreach over a cell and pulled ArrayIterator into hello-world programs: 74 KB → 180 KB).
  `foreach_aggregate_traversable_iter` (native; LLVM #860).
- **`end($m[1])` of a cell element** (Mbstring polyfill): the cursor family takes an element base through `separated()`;
  the write-back into a `vec[cell]` the runtime filled with raw words (`preg_match_all`'s out array is ARR-hinted)
  cellifies the parent first — a boxed word stamped CELL over raw siblings made `$m[0]` read as a float.
  `cursor_cell_element` (native; LLVM #861).
- `return $this->cache[$k] = null;` out of a `?T` method: a null-typed expression with effects is evaluated, then null
  in the slot's class (`return_store_elem_null`).
- **Classes nothing declares** (uninstalled symfony/process, security, expression-language): a method call on such an
  object is typed cell (InferCalls); natively returns, parameters, properties and `new` of such a class are cells
  before the last inference (the object never exists: `new` is php's Error); a declared return hint the front end could
  not type is a cell (`FunctionDef::$returnHint`, appended). `method_call_undeclared_return_class`,
  `undeclared_class_object_flow`.
- a docblock-typed object local stored a cell (`/** @var AsCommand|null */ $a = $cell?->newInstance()`) is a cell
  local, as the plan owns it (`docblock_obj_local_cell_value`).
- **`$this->helperSet ??= …` over an uninitialized typed property** raised "must not be accessed before
  initialization": an object slot is read by its zero word (`quietInit`), a cell slot (`?int $n;`) by the init bit, a
  typed array property `?? [default]` takes the isset path (`coalesce_uninit_typed_prop`).
- **`self::$table ??= require …`** (wcswidth): a cell `??` over an array static with no default is unset while its
  buffer is null, and a typed static store whose value is used as a cell boxes the slot word (the assignment's value
  was the raw buffer read as a float) (`static_array_coalesce_cell_value`; LLVM #862).

### symfony-app: the refusal tail

Each with its case (aot when both backends agree, native otherwise, the LLVM difference filed):

- `new $cls()` of a class whose constructor default is a constant expression (`MultipleIterator::A | B`, an array
  literal of constants): evaluated at the call (`argVals`, `withDefaults` share `pureConstExpr`)
  (`new_dyn_ctor_default_bitop`, `cell_recv_static_method_array_defaults`; LLVM #863).
- `$uri[$i] ?? null` over a string offset with a cell key local (`Request::create`): the typed offset probe takes a null
  right; a cell result probes the offset in `probeElem` (`string_offset_coalesce_cell_key`).
- `static $cache;` (no initialiser) filled only by element stores was typed `int`: typed by those stores
  (InferScans) (`static_local_no_init_elem_cache`).
- `fn ($n) => parent::get($n)` in a class without a parent, rebound with `bindTo($bag, $bag::class)`: typed cell; natively
  the bound object's parent body by class id, an arm whose parent takes another argument kind raises TypeError
  (`closure_rebound_parent_call`; LLVM #864). ponytail: the scope is taken to be the class of the bound `$this`.
- `[$post, $files] = @request_parse_body()` under `--allow-undefined-traps`: a call to a function nothing defines is a
  cell before the last inference (`undefined_fn_destructure`).
- `unset($this->getService)` of a property only generated code creates: php's no-op (`unset_undeclared_never_stored_prop`).
- a `match` over fourteen exception subclasses: a join of more object classes than a static union carries (six) types
  as their nearest common base or interface, else a cell, not `unknown` (InferTypes) (`match_many_object_classes`).
- a late-static `new static(…)` copy for a subclass whose constructor takes other parameters: an argument php never
  coerces (a string at an object parameter) raises the boundary TypeError (`new_static_lsb_ctor_mismatch`).
- a `null|array` cell subject's Iterator arm binds its mixed key into an int / string loop variable by php's coercion
  (`foreach_cell_subject_typed_key_iterator_arm`).
- a cell-receiver call whose candidates all return void is typed null; a null / void value concatenates as '' and
  returns as the null string or php's TypeError (`cell_recv_void_method_value`, `return_void_call_value`); tested or
  negated it is false (`void_call_in_condition`).
- a comparison operand that throws (`$class::getLoader() === $l` with no declarer) raises (`dyn_static_call_no_declarer_cmp`).
- `sprintf(...$parts)`: the arguments packed, the format the pack's first element (`__nat_sprintf_pack`)
  (`sprintf_spread_format`; LLVM #865).
- invoking a union of closures is a cell; a reference whose box holds a typed word goes to a by-ref dynamic target as a
  temp cell box, written back; such a reference read as a cell boxes by its class (`invoke_closure_union_byref_elsewhere`).
- `($parent ?? $this->parent ?? $this)->getPath()`: a borrowed object `??` over a local, its fresh default held by the
  site (`coalesce_obj_param_chain`).
- `set_exception_handler('is_int')` (ErrorHandler's probe): a builtin's name goes on the PHP handler stack and the call
  answers the previous handler; the stack popped with `unset`, so the next push landed past a hole and `restore` read
  an undefined key (`set_exception_handler_builtin_name_probe`; LLVM #866).
- a string / float argument into a `bool` parameter coerces by truthiness (`string_into_bool_param`; LLVM #867).
- `isset($t[1])` of a cell local takes the cell probe; a cell local where an array goes unboxes it
  (`ternary_cell_local_array_arm`).

`NBE_REJECT_TRACE=1` now prints the source `file:line` the refusal met: with the parallel lowering each worker that
refuses prints its own, so one build names several refusals (`NBE_REFUSE_ALL` lowers everything in one process: past 8 GB
on this app, not usable).

Still refused at the end of the round (from the per-worker traces): `ErrorHandler::handleError` (`[$lightTrace[0]]`, a
cell element into a typed array literal), `Configuration` (`in_array($v, $ciphers, true)` with `$ciphers` assigned inside
the condition), `DeepClone::finalizeDeferred` (a by-ref argument of `resolveWithMask`). No native symfony-app binary yet,
so no route was served natively.

### Round 0 for name tables (the cold build's second front-end round)

A cold build (no rounds hint) of symfony-app ran the front end twice: round 0 missed 300 stdlib functions. Where they came
from (a temporary trace of `namedInternals`' externs): 283 were the literals of `__mc_defined_functions`, the generated
body of `get_defined_functions()` that lists every function this build knows. The walk took it as user code, so every
name in it fed the dynamic-call thunk table (CallableFlow's "any string" fallback) and each needed its stdlib body. It is
data: the walk no longer reads its literals (ponytail: a program that calls a name read out of that table gets no
thunk). Three more were demand gaps: an `#[Overload('array_fill')]` stdlib variant (`array_fill__int`, chosen by
ResolveOverloads) is now indexed under its base name too (rebuilt from the unit text on thaw: the index cache stores no
alias), `sscanf` with output variables demands `__mc_scanf_vals` / `__mc_scanf_ret`, `PHP_SAPI` demands `php_sapi_name`.
Case `round0_demand_sapi_sscanf_overload` (the base compiler fails it under `NBE_ROUNDS=1` naming all four).

| cold build | round-0 misses | rounds | wall | user | peak footprint |
|---|---|---|---|---|---|
| symfony-console, before | 3 | 2 | 25.7 s | 56.1 s | 0.92 GB |
| symfony-console, after | 0 | 1 | 18.2–19.2 s | 48.2–51.7 s | 0.73 GB |
| symfony-app (to its refusal), before | 300 | 2 | 147.6 s | 200.1 s | 2.78 GB |
| symfony-app (to its refusal), after | 17 | 2 | 150.3–154.4 s | 195.9–199.2 s | 2.68–2.74 GB |

symfony-app keeps a second round over 17 misses (the openssl x509 prelude's `__mc_ossl_*`, the Ds float buffers'
`__mc_nbuf_*_f`, `connection_status`): prelude bodies reached through the thunk table, whose dependencies round 0 does not
follow from a name it only learns in the walk. The front end still runs twice, so the app's cold time did not move; the
next step is to demand a prelude unit's dependencies for every name the thunk table can take (the `l:` keys of array
literals in files without a dynamic call: CallableFlow's fallback answers every array string of the program, round 0
only those of files that call a computed value).

### Full-build timing (same compiler, macOS arm64, 8 jobs)

`build manticore.json`, cold = first build after the compiler was rebuilt (no rounds hint, no part cache), warm = the
next one. symfony-app native stops at its refusal (after the front end and the walk; its lowering workers refuse).

| | wall | user | peak footprint | phases (native) |
|---|---|---|---|---|
| symfony-console native, cold | 19.2 s | 51.7 s | 0.73 GB | front end 8.2 s (1 round), reachable 9.2 s (8 425 fns), lowered + linked by 19.2 s |
| symfony-console native, warm | 12.9 s | 16.6 s | 0.73 GB | front end 8.2 s, part cache serves the lowering |
| symfony-console LLVM, cold | 29.6 s | 95.5 s | 0.79 GB | |
| symfony-console LLVM, warm | 10.1 s | 9.9 s | 0.79 GB | |
| symfony-app native, cold (to refusal) | 154.4 s | 195.9 s | 2.68 GB | front end 104.7 s (2 rounds), reachable 112.4 s (40 550 fns) |
| symfony-app native, warm (to refusal) | 103.1 s | 157.5 s | 2.03 GB | front end 54.7 s (1 round, hinted) |
| symfony-app LLVM, cold | 177.9 s | 689.7 s | 3.04 GB | |
| symfony-app LLVM, warm | 72.3 s | 75.1 s | 3.04 GB | |

Native beats LLVM on a cold console build (0.65× wall, 0.54× user, 0.93× peak); warm, LLVM is ahead (10.1 s vs
12.9 s wall: native re-runs its 8 s front end and the walk). The app comparison waits for
a native link.

### Gates

On `4e6bd4b5d` (docs after): `bin/build` three times, gen1 == gen2 == gen3 (`e9a131d4f5964002`). Native suite 584 / 0,
scaling ok. Tally (3 074 cases): **pass 3071, wrong 1 (`var_dump_closure_nested`, as before), refused 0, skip 2**
(base 3055 / 1 / 0 / 2 on 3 058): no case that passed fails, the 16 new aot cases pass. `xfail -k native`: #853 XFAIL.
symfony-console native rebuilt on that commit: the seven scenarios as above. LLVM `run.sh -k` subsets over the shared
files (static, closure, parent, method, match, ternary, union, invoke, coalesce, undeclared, void, concat, sprintf,
foreach, prop_, return, interface, exception_handler and the new cases' names): all pass. Linux gate owed: shared front end
(`InferCalls`, `InferTypes`, `InferScans`, `LowerFns`, `LowerFromAst`, `FunctionDef`).

## 73. Round 32: the symfony-app refusal tail (unfinished), round 0 complete, native trace files and names (2026-12-01, `spike/native-r32`)

Base: `283cd626f` (round 31). Goals: symfony-app linked natively and byte-identical to php; the cold build in one front-end
round; native exception traces; the warm symfony-console build. **Stopped on request before symfony-app linked**: no
native route was served, goal 4 (warm build phase split) was not started, and the end gates (fixpoint, native suite run at
the end, tally, `xfail -k native`) were not run. A mid-round full native suite (590 cases) passed after the round-0 fix below.

### Native traces (goal 3)

Shadow-stack entries held {name, line} only, so every frame printed the exception's own file. An entry is now {name, line,
file} (32 bytes; 64 with `debug_backtrace` frame objects: this at 24, its name at 32), `__nrt_bt_capture` fills `traceFiles`,
and an internal (prelude) caller is `"\0"`: no file, `[internal function]` in `getTraceAsString`. Frame names are php's: a
specialisation (`array_map$mono$…`) is its base's, a closure `C::{closure:C::m():7}`. A trait method's file is the trait's
(front end, `LowerClasses`; it also fixed the compiler's own refusal traces). Case `trace_frame_names_files`.

### Round 0 complete (goal 2)

The 17 round-0 misses of symfony-app came from two gaps: array-element strings counted only in files that call a computed
value (PdoCaster's `'CONNECTION_STATUS'` names `connection_status`), and functions of a loaded prelude file reached by name
(`ReflectionFunction::invoke` → `openssl_cms_sign` → `__mc_ossl_*`; unserialize-by-name → `Ds\FloatTypedArray` →
`__mc_nbuf_*_f`). Round 0 now takes array strings of every file, and when the program's own roots hold a by-name construct
(a dynamic call, `new $c`, function reflection, `unserialize`) every unit of a loaded prelude file (`u:` work items). A first
version decided that from transitive roots: prelude/native bodies name the dynamic-call family themselves, so every program
pulled `debug_backtrace` and turned the shadow stack on (four crash cases printed an extra section); fixed before commit.
`NBE_EXTERN_TRACE=1` prints the caller chain of each missing function. Case `round0_prelude_file_siblings`.

| symfony-app cold (to its refusal) | round-0 misses | rounds | wall | user | peak footprint |
|---|---|---|---|---|---|
| base | 17 | 2 | 154 s | 196 s | 2.68 GB |
| after | 0 | 1 | 113–121 s | 191–230 s | 2.38 GB |

### symfony-app refusal tail (goal 1, unfinished)

Each fixed at its root with a case (aot when both backends agree):

- arrow fn assigning a name the outer scope never had (Configuration ciphers): a by-value capture of an undefined name seeds
  null, not unknown (`$this` stays unknown) — `arrow_fn_undefined_capture_assigned_in_cond`;
- `array &$refs` forwarded to an untyped `&$refs` (DeepClone) rides a cell — `byref_array_param_forwarded_to_untyped_ref`;
- an enum-array param handed a scalar on a cell receiver's arm raises TypeError — `cell_recv_enum_array_param_scalar_arg`;
- a bare-array static storing / taking a REF of an element gets cell elements — `static_array_ref_elem_alias`;
- foreach key / value variables a callee keeps by reference (PdoAdapter `bindParam`) bind into their cell box, in the typed,
  dynamic and cell-subject loops — `foreach_binds_kept_ref_vars`, `pdo_bindparam_foreach_key_ref`, `pdo_bindparam_dyn_foreach_kept_key`;
- computed level keys of a reference (`&$refs[-$rid]`, `f($b[$x . 'trace'])`, `&self::$c[$this->r]`) evaluated once —
  `ref_elem_computed_key_dyn_prop`, `byref_elem_arg_concat_key`;
- `clone` of a non-object raises php 8.5's TypeError — `clone_non_object_value` (LLVM #869);
- an element write through `$this` of a rebound closure, or of a closure whose class lacks the property (dead bind site) —
  `closure_rebound_this_prop_elem_store`, `closure_dead_bind_this_prop_elem`;
- a catch of a class nothing declares never matches — `catch_undeclared_class_never_matches` (LLVM #870);
- a by-ref capture of a local bound to a property — `closure_byref_capture_prop_ref`;
- an element write to a stdClass dynamic property — `stdclass_dyn_prop_elem_append`;
- `parent::m()` / methods of a class whose parent chain reaches an undeclared class (KernelBrowser, Translator) —
  `parent_call_undeclared_grandparent`, `method_of_class_with_undeclared_parent`;
- a throw arm / void value boxed as a value — `coalesce_assign_throw_arm`;
- an erased array literal holding a cell (variadic pack) — `cell_recv_variadic_pack_cell_arg`;
- an object narrowed after the coercion pass into a string param — `narrowed_obj_into_inherited_string_param` (LLVM #872);
- `$v = $r = &f()` and `null !== $e = &self::$c[$k]` (a binding used as a value) — `chained_assign_ref_bind_value`,
  `ref_bind_value_static_elem_prop_key`;
- an untyped `: array` recursive return — `recursive_bare_array_return`;
- a ternary of a typed record and a cell-element union — `ternary_record_and_cell_union_arms`;
- `substr` of a number — `substr_numeric_subject`;
- a property read of an object of an undeclared class (dead after `instanceof`) — `prop_read_undeclared_class_narrowed`.

Still refused at the stop: `FFICaster::castFFIPointer` (a borrowed `match` whose fresh array arms differ in shape from the
result; a site-held version crashed and was dropped). An uncommitted, unbuilt edit treats a function with a required
parameter hinted with an undeclared class (`CType $type` without ext/ffi) as dead, which would remove it.

Filed: #869 #870 #871 (a recursive append of nested vecs typed three ways: LLVM segfaults, native raises) #872.
Shared files touched (Linux gate owed): `VivifyRefArgs`, `InferScans`, `InferTypes`, `InferNodes`, `InferCalls`,

### NBE_REFUSE_ALL under parallel lowering (resume, 2026-12-02)

`NBE_REFUSE_ALL` used to turn the forked lowering off: symfony-app lowered ~42k bodies in one process (13.7 GB, killed).
Now each worker notes the refusals of its chunks (`Lower::refused`), keeps lowering, and appends them to its `D` delta; the
parent unions them, `refusalReport` sorts by function name, so `-j 1` and `-j N` print the same report. A worker that
still dies fails the build once, naming the chunk, its wait status and (with `NBE_WORKER_TRACE=1`, which prints
`worker lowers [chunk N] (peak MB) name` per body) the last body it began. `tools/native_refuse_all_check.sh` proves
refusals of three chunks arrive in one run and that `-j 1` == `-j 4`. Also: `Lower::expr` refuses past 400 levels (a worker
overflowed its stack on symfony-app's include resolver, now a flat `if` chain in `__mc_native_incl_resolve`), and a
borrowed array element is a pure key for by-reference element writes.

**Blocker found (symfony-app histogram NOT produced):** with `NBE_REFUSE_ALL=1` a worker is SIGKILLed by the 8 GB watchdog
on chunk 114. Peak per body, from `NBE_WORKER_TRACE`: `DeepClone::deepclone_to_array` +1.6 GB, `DeepClone::reconstruct`
+4.3 GB (the same file alone: +0.6 / +1.6 GB). `reconstruct` is 367 PHP lines and lowers 4348 statements (1494 blocks,
778 `if`, 443 `store_element`), the peak rising ~0.2 MB per statement, steadily: the cost is per-statement retention in
`Lower` (not a spike at one construct) and scales with the function's size and the types known in the app. This is
lowering memory, not refusal: it applies to a normal symfony-app build too. Next step: measure what a statement retains
(LIR ops per statement, per-block state arrays), then cap it; only then can the refusal histogram be taken.
`LowerClasses`, `LowerFromAst`, `prelude/exceptions.php`.

## 74. Round 33: where the lowering memory goes (2026-12-02, `spike/native-r33`)

Base `7620b54c0` (round 32). Question: what does `Lower` retain per statement (§73: a symfony-app worker at 8.4 GB on
`DeepClone`)? **Nothing is retained: the LIR itself is that big.** A Zend run (`tools/native_dev.php`, which frees what
php frees) peaks as high as the native-built compiler, so it is not a refcount leak in the compiled compiler. A probe in
`Lower::stmt` showed `reconstruct` at 500k blocks / 1.5M ops (~100 blocks per statement, 11.8k frame-leaving pads);
`NBE_WORKER_TRACE=1` now also prints, per body, `worker lowered <name>: N blocks, M ops; <top op kinds>` and the file.

Two code explosions, one fixed:

- **Fixed: a frame-leaving exception pad per call site** (`LowerExceptions::pad`). The pad of a site that holds temps
  (and of every site whose drop set differs — each statement's set is "the live locals the statement does not name",
  plus its own `__fb_N` spill temps, which are distinct ops per statement) repeated the release code of every live
  local, so code grew with sites × locals. Now the pad keeps its own part (take the exception, release its temps, leave
  loops, finally chains, the `__fb_` temps — php frees live temporaries first) and branches to one shared tail per drop
  set of user locals (`padTail`: args hold, drops, `refExit`, `leaveArena`, `setexc`, `ret`), through one frame-wide
  exception vreg. `DeepClone` alone, `-j 1`: 772 MB -> 472 MB footprint, 10.0 -> 8.2 s; Zend loop on the same file
  3.6 GB -> 1.5 GB, 74 -> 44 s; symfony-app worker for `reconstruct`: +4.3 GB -> +0.47 GB (it still has 3.4M blocks there: its own dynamic stores, below).
  A synthetic shape (one function, 20 live locals, a may-throw call with a held temp per statement) went from 1041
  tails to 42 (Zend probe). No scaling-guard case: at sizes the guard can afford the footprint ratio did not separate the
  old and new compiler (2.7-3.4 against 2.5-2.8 under load), a flaky guard being worse than none; a size guard needs the
  `worker lowered` trace under `-j 2` on a body of K statements.
- **Open, the bigger one: a dynamic-name property store/read is O(names x classes) per site** (`LowerBags::dynPropStore`,
  `dynReadByName`): every property display name any class of the program declares gets a compare and an arm per class
  group. One statement `function ($objects, $i, $name, $v) { $objects[$i]->$name = $v; }` lowers to 1535 blocks in a
  tiny program and to millions in symfony-app (`DeepClone`'s hydrator closures `__closure_610` / `__closure_608`:
  11.8M blocks, 39M ops, +4.8 GB each; they are what still kills chunk 114). The read has an inline cache for speed but
  not for size. The fix is out-of-line: one helper per (receiver base, value signature) that looks `(class id, name)`
  up in a per-class property table and stores by slot offset and kind, instead of an arm per name at each site.

Also: `worker lowers` lines carry the body's file.

## 75. Round 34: dynamic-name property stores outlined (2026-12-02, `spike/native-r34`)

Base `b39867d85` (round 33). Question: can a function with many `$o->$name = $v;` statements lower to a size that does not
scale with sites x (class, property) pairs of the program (§74's open item)?

Measured first (`NBE_DYN_TRACE`-style probe, since removed): symfony-app has 1 176 candidate classes, 1 795 distinct
property names, 6 743 (class, property) pairs and 6 057 distinct store arms; one `dynPropStore` site is ~65k blocks
(`createService`: 5 sites, 314k blocks). A body with fifty of them is millions of blocks.

Fix (`LowerBags::outlineDynStores`, run at the end of `Lower::reachable`, before the lowering objects exist): each
statement-position `StoreDynProp_` of a user function is cut out into one helper per (receiver type, name type, value
type, result type) shape *of that function*, `F__ndynK($o, $n, $v)`, whose body is the original node over its
parameters (so every arm, coercion and error is the existing lowering, unchanged); the site (`dynPropStore`, keyed by the
node's `spl_object_id` in `Lower::$dynOut`) becomes a void call. A reference binding `$o->$n = &$a[$i]` over a local array
passes the array by reference and the index (a by-ref param cannot be a `ref_cell` source: `refCellExpr` refuses it).
What the helper keeps of `F`:

- scope: a method's helper `C__m__ndynK` has `fnClass() === C` by its name; `$bound` / `$rebound` / `$unscoped` flags are
  copied by name (they are read by function name, set during the walk, before the helpers exist);
- trace: a hop (`LowerExceptions::traceEntry` `btPass`; no `btNames` entry), no `traceArgs` hold;
- location: an internal body for the caller's pad (`internalSyms`), so an Error it raises reads the statement's file and
  line, not the helper's;
- not outlined (inline as before): a store whose value php reads, a `Box_` value, a receiver that is not a local /
  property / element read, a rebound `$this`, a reference binding over anything but `$local[$i]`, prelude / stdlib bodies.

Numbers. Synthetic (`tests/native/dyn_size.sh`: 12 classes, one function with 6 statements, `NBE_PAR_MIN=0 -j 2`
`NBE_WORKER_TRACE=1`): `fill` 7 516 blocks -> 100 (its helper is ~1.3k, once). symfony-app `NBE_REFUSE_ALL=1`: the
hydrator closures `__closure_610` / `__closure_608` 11.8M / 8.0M blocks -> 3.9M / 4.0M (their stores became two helpers of
134k blocks each).

**Not enough for symfony-app.** `DeepClone::reconstruct` (3.4M blocks), `CacheDataCollector::calculateStatistics` (1.6M),
`deepclone_to_array` (1.4M) and `RegisterControllerArgumentLocatorsPass::process` (1.2M) hold no dynamic store at all
(their MIR has none): the same O(classes) shape is elsewhere. Candidates by the MIR of `reconstruct` (12 cell-receiver
`method_call`, 28 `static_call`, 36 `new` + `throw`, 4 `ref_cell`, 6 `try`, 36 `unset`): the cell-receiver method-call
switch (`cellObjSwitch` per class with the method), `invokeDyn`, and exception pads; `__closure_610` still has 3.9M blocks with
its stores outlined (`set_error_handler($silence, ...)` and a `finally` around it). The worker still dies on chunk 114
(SIGKILL at ~8 GB under `wd8.sh`). `time -l` of the whole build, before / after: 137 s, max RSS 9.2 GB, footprint 3.4 GB / 148 s, 6.1 GB, 5.2 GB (the workers live longer; the helpers are lowered in the same chunk).
The refusal histogram was not reached. Next: the same measure (blocks per MIR node kind of `reconstruct`) before more
outlining; the dynamic *read* (`dynReadByName`, quiet `??` / `isset` contexts: the parent matches on the `DynProp_` node, so
a call cannot replace it) is not outlined.

## 76. Round 35: symfony-app lowers fully under `NBE_REFUSE_ALL` (2026-12-02, `spike/native-r35`)

Base `a454b3128` (round 34). Question: what makes `DeepClone::reconstruct` (3.4M blocks) and its neighbours so large, and can
symfony-app lower to the end (then link, then the refusal histogram)?

Measure first. `NBE_ATTR=1` (with `NBE_WORKER_TRACE=1`, `-j` workers) prints under every `worker lowered` line of a body
of 5 000+ blocks: `kind K = N` (blocks the lowering of node kind K created, exclusive of its children; `stmt:` prefix for
statements, call kinds keyed by callee / method) and `site K @line <- parent = N (xM)` (the same per source line and parent
kind, M = how often the site was lowered). The probe is in `Lower::expr` / `Lower::stmt` (`attrEnter` / `attrLeave`).
A second, throw-away probe (blocks created per lowering routine, by wrapping `checkExc`, `pad`, `releaseIterOwned`, ...)
found what the node kinds hid. For `reconstruct` (3.4M blocks, 9.1M ops):

| contributor | blocks | cause |
|---|---|---|
| `releaseIterOwned` -> `releaseMagic` | 541k (4 returns x 135k) + the function's own exit | one `magicHeld` slot per hold *per arm*; every exit drops all of them |
| `checkExc` (the `cont` block of a call) | 1.09M | one per may-throw call: follows the arm count below |
| `cidSwitch` (arms) | ~0.8M | 5 225 cell-receiver switches x 29 groups (classes with the same arm) each; `process`: 1 537 x 71 |
| `mergeExc` | 150k | per drop inside a pad |
| `padTail` | 210 tails, 4 245 drops | NOT the cause (§74's guess) |

`__closure_610` (3.9M): `StoreDynProp_` x 25 at 110k blocks each: the reference store `$objects[$i]->$name = &$refs[-$rid]`
sat inside `try { } finally { }`, and `outlineDynStores` (§75) walked `Block::$stmts` only; a `TryCatch_` keeps its body,
catches and finally as plain `Node[]` lists.

Fixed (all in `src/Compile/Native/`, none outside):

- `LowerCellObjects::heldSlot` (`holdCellResult`, `LowerObjects::magicGet`, the `offsetGet` hold): the arms of one
  `cidSwitch` are alternatives, so the n-th hold of every arm shares one `magicHeld` slot (a stack of per-switch pools,
  `armSeq` / `armSlots`; a frame hold and a statement hold never share). A slot per arm was a `cellDrop` (two blocks) at
  every function exit and a `const` at every statement end. `holdFrameResult` takes the slot `holdCellResult` returns
  (it used to read the last appended one). Output is unchanged: one arm runs.
- `LowerBags::outlineDynStores` also walks a `try`'s body, its catches and its finally.

Numbers (symfony-app, `NBE_REFUSE_ALL=1`, `bin/manticore.fast`, 8 GB watchdog, serial heavy lock):

| body | before | after |
|---|---|---|
| `__closure_610` | 3 905 358 | < 200 000 |
| `DeepClone::reconstruct` | 3 405 284 | 1 461 713 |
| `CacheDataCollector::calculateStatistics` | 1 596 228 | 805 617 |
| `deepclone_to_array` | 1 380 913 | 635 191 |
| `RegisterControllerArgumentLocatorsPass::process` | 1 192 968 | 915 093 |
| whole run: wall / max RSS / peak footprint | 157 s / 6.3 GB / 5.0 GB | 112 s / 2.8 GB / 3.9 GB |

Both runs finish lowering on a quiet machine (the round-34 death at chunk 114 was an 8 GB kill under load); the point is the
headroom. Size guard `tests/native/arm_size.sh` (also in a full `run.sh`): 24 `ArrayAccess` classes, `probe` with 8
`$o['k']` reads = 540 blocks before, 444 after (limit 500); `pstore` (reference store inside try / finally) 1 001 -> 20.

**What is left** (a design decision, not done): the remaining giants are the per-class arms themselves: a cell-receiver
property read / `offsetGet` / method call is one arm per distinct slot layout or implementation (29-71 groups per site, 5 blocks
and a `chkexc` + pad each), x 750 sites per body. Options: (a) one out-of-line helper per (receiver base, name) that looks
`(class id)` up in a per-class property table and loads by offset and kind, the arms only for magic / hooks / visibility
(~5k-15k fewer blocks per site, needs a per-class table in data and a slot-kind switch in a helper); (b) the same for
method calls through an indirect call on a per-class method table; (c) `NBE_REFUSE_ALL`-style cap. A compare chain over a
big group was replaced by the `nrt_isa_` table lookup as an experiment: 784k -> 774k blocks, not kept.

**Refusal histogram** (symfony-app, 10 functions refused; every key but the first has one function):
`unset of property : obj<Exception>::$message` x 3 (closures 620 / 621 / 690: `unset($object->$name)` of an untyped declared
property; the untyped slot has no "uninitialized" state, so it needs a representation first), then `store_local @argFor`,
`reference to an element of obj<ContainerBuilder> @elemBox`, `read of $message @exprOf`, `ternary @exprOf`,
`nullcoalesce @coalesce`, `add : vec[cell] @arrayUnion`, `array_access : unknown @separated`. None fixed this round (the
largest has a representation gap). A real (non-`REFUSE_ALL`) build stops at the first refusal, so symfony-app is still not
linked, no routes compared.


## 77. Round 36: symfony-app links; boot reaches `DeepCloner` (2026-12-02, `spike/native-r36`)

All 10 `NBE_REFUSE_ALL` refusals fixed at the root, and the real build now links (~250 s, 6.3 GB RSS). Fixes (each has a
`tests/native/cases` case that fails without it):

| Refusal / failure | Root cause | Fix |
|---|---|---|
| `unset of property : obj<Exception>::$message` x 3 | `unset($o->$name)` arms of classes whose declared slot has no init bit (untyped, prelude, readonly) | `LowerObjects::propUnset`: readonly without bit -> `Cannot unset readonly property`; plain 8-byte slot -> null-guard, store the empty word, release the old value |
| `store_local @argFor` | an unknown-typed `ArrayAccess` / non-simple arg into an `a` / typed parameter | `argFor`: evaluate once, cell view, `unboxPtr` TypeError |
| `reference to element @elemBox` | object / scalar level of a dynamic-name element store | `elemBox`: php's `Cannot use object of type X as array` / `Cannot use a scalar value as an array` |
| `read of $message @exprOf`, `ternary @exprOf` | unknown-typed `ArrayAccess` / ternary read | `boxNode` cell views (`cellTernary`) |
| `nullcoalesce @coalesce` | `$o ??=` on an object local, untyped object local | `LowerArrays::coalesce` |
| `add : vec[cell] @arrayUnion` | non-array operand of `+` | TypeError `Unsupported operand types` |
| `array_access : unknown @separated` | element write through an unknown-typed level | `storeElement` / `arrayGet` / `probeElem` / `cellBaseWrite` cell views |

Failures found after it linked (all fixed):

- `Program::code`: `undefined label` ICE in `DeepClone::prepare`. Cause: dead code after a `goto` was emitted INTO the
  terminated block, so a branch in it became a mid-block terminator whose targets `CfgClean::prune` drops (successors() reads
  the last op only). `Lower::emit` now moves an op emitted into a terminated block to a fresh unreachable block. The encode
  diagnostics (`danglingTargets`, `danglingInsts`) stay: they name the block, source line and mid-block terminator.
- `EhVerify`: the two `nrt_bag_set` calls that null the slot in `bagStoreElement` / `bagDynStoreElement` had no `chkexc`.
- `$this->r[$k] ??= v` / `isset($this->r[$k])` on an uninitialized typed array property raised "must not be accessed before
  initialization"; php reads it as not set (`quietInit` in `coalesceObj`, `cellCoalesce`, `issetExpr`).
- `parent::m(...$args)` called the instance method as static ("Non-static method ... cannot be called statically"): a spread
  `StaticCall_` whose `args[0]` is `$this` is now `[$this, 'P::m']` through the thunk; `__nat_thunk_of` resolves `Class::m`
  in an array callable's method name. Ceiling: it runs P's own thunk, so `static::class` inside reads P (the direct call runs
  the lsb copy).
- `$o->{'get'.$k}()` of a class that is also named by a `::class` literal had no thunk (`allMethods` skipped `$static`
  classes): instantiated classes are exempt now.
- `(string)$x` of a `?string` holding the null string returned the null string, which a string-argument check reads as
  null (`str_contains((string)$name, ...)`): the cast maps it to `''`.
- `return $o->p[] = $x` of a cell returned the local's vreg, which the drops cleared (returned 0, read back as
  float 0.0): `cellReturn` copies the word first.
- `Isel`: stack-parameter loads of a huge frame (offset out of `ldr` range) use `spMem`.
- By-ref `[$x] = ...` into a reference now stores `refSource` for a non-cell typed slot; `hoistStoreValue` does not hoist a
  `RefCell_` with a local source; `strSet` with a non-int key on a string raises php's TypeError.

**State**: `symfony-app` links, boots through `FrameworkExtension::load`, then SIGSEGVs in `DeepClone::prepare`
(DeepClone.php:994, `$valuesAreStatic = $valueIsStatic && $valuesAreStatic;`): the by-ref parameter's box address, a spilled
word at `[sp, #0xe38]` of a ~70 KB frame, reads 0. A standalone repro (goto + by-ref pass of the loop-local) does not
reproduce it; open. No route compared yet.

Debug aids added: `NBE_*` unchanged; the link-stage ICE message lists missing block ids, the source line of the branch and
any mid-block terminator. `lldb` + `--keep-ir` gives file:line for a native frame of the app; the crash trace is
`MANTICORE_BACKTRACE`'s.

## 78. Round 37: symfony-app boots and serves; routes byte-identical to php (2026-12-03, `spike/native-r37`)

Root cause of the `DeepClone::prepare` SIGSEGV (r36's open item): **a loop body that is lowered more than once shares its
`goto` labels**. A `foreach` over an erased (cell) subject lowers its body once per walk (an iterator copy and an array
copy, `LowerBuiltins::foreachCell`), and `Lower::$labels` maps a label name to ONE block per function, so
`goto handle_value` in the array copy jumped into the iterator copy's tail (which calls `$it->next()` through a spilled
iterator slot that the array path never wrote: 0). That is why a goto + by-ref repro in a big frame never reproduced it;
a 40-line cut of `prepare` (`tests/native/cases/goto_foreach_dual_body.php`) does, with any frame size. Fix:
`Lower::loopBody` (every foreach lowering: `foreachArray`, `foreachCell`, `foreachIter`, `foreachBindRef`) scopes the
labels the body defines to its copy and restores the outer ones afterwards (a goto to a label outside the loop still
resolves to the function's block).

Other root causes found booting (each has a `tests/native/cases` case; the first two refusals did not exist in r36's
vendor tree, they came with the fresh `composer install`):

| Failure | Root cause | Fix |
|---|---|---|
| `unsupported nullcoalesce : assoc[string,bool]` (`self::D[$h] ?? parent::m($h)` in a borrowed position) | `coalesceObj` refused a fresh default under a borrowed result | the fresh arm goes through `ternArm(..., borrowed: true)`: the site holds its +1 (`coalesce_fresh_default_borrowed`, regression guard: the old compiler passes it too; the vendor shape needs the whole app to hit) |
| `unsupported nullcoalesce : string` (`$key ?? throw ...` in a function that also returns a string) | the string `??` path required a string/null right arm | a `Throw_` right arm is allowed (`coalesce_str_throw_default`) |
| `reference to an element of ... vec[unknown]` (`array_pop($this->bare[$k])`) | `elemBox` refused an erased-element array for the LAST level | allowed; the buffer is cellified in place before the element is boxed (`LowerRefs::cellifyBuffer`, shared with `refElemRaw`) (`ref_elem_erased_prop`) |
| `unsupported property type stdClass::$hostVars` (`array_unshift($std->list, ..)`) | by-ref array arg of a dynamic (bag) property asked for the declared slot type | converted through a scratch like a cell slot (`refArg`, `propSlotAddr(.., 'c')`) (`ref_arg_dynamic_prop_array`) |
| `Value of type int is not callable` (`$a ?? self::$make ??= self::make(...)`, `private static \Closure $make;`) | a typed `\Closure` static with no default starts as the raw word 0; once erased to a cell (`eraseCallables`) that is int 0, so `isset` was true and the first store never happened | `eraseCallables` rewrites such a slot's default to the unset null (`static_closure_uninit_typed`) |
| `Class "Closure" not found` (DI factory `['Closure', 'fromCallable']`) | a run-time static callable names a class that has no class-table row | `__nat_closure_static` (prelude): resolves it to `__mc_closure_from`'s thunk; the thunk table takes that helper when the program spells `fromCallable` (`closure_fromcallable_dynamic`) |

Self-host note: a helper method `bagProp(string $c, string $prop)` written for the dynamic-property test crashed the
LLVM-built compiler (SIGSEGV at `Lower__bagProp + 496`, a release of a non-pointer 5); the same expression inlined in
`refArg` works. Not minimised (the inline form is the committed one).

**Result**: `symfony-app` builds natively (~137 s with `NBE_REFUSE_ALL`, link ~250 s, 6.6 GB peak), boots, and
`Kernel::handle` answers. Route diff against php 8.6 (`Kernel::handle(Request::create(..))`, body byte for byte, status and
`content-type` / `allow` headers):

| Route | Status | Body |
|---|---|---|
| `GET /` | 200 | identical |
| `GET /nope` | 404 | identical |
| `GET /?x=1` | 200 | identical |
| `POST /` | 405 (`allow: GET`) | identical |

**wrk** (`wrk -t2 -c16 -d15s`, built-in server, 1 worker, one request at a time through the kernel under the app's mutex,
macOS arm64, native backend; RSS of the server process before / after the whole run: 89.8 MB / 89.8 MB):

| Route | req/s | latency avg | p99 |
|---|---|---|---|
| `/` | 4 844 | 3.36 ms | 8.89 ms |
| `/nope` (404 error page + exception log line per request) | 141 | 112.5 ms | 126.5 ms |

`php -d xdebug.mode=off -S` with a router that boots the kernel (php -S re-runs the router, so the kernel boots per
request: the php model, not a persistent worker): `/` 61 req/s (avg 259 ms, p99 279 ms, RSS 45 MB), `/nope` 58 req/s
(avg 272 ms, p99 358 ms). Not a like-for-like comparison (persistent kernel vs boot per request). No LLVM-built binary
existed, none was built. `/nope` at 141 req/s is the open perf item: the error page renders through Twig-less
`ErrorRenderer` + logger formatting + `getTraceAsString`; not profiled.

Open: uncaught `InvalidConfigurationException` SIGSEGVs in `__nrt_uncaught` instead of printing (did not block; not
minimised). #877 filed: the compiler overflows its stack on a 5 000-term left-deep `+` chain (both backends; repro
`tests/aot/repro/crash/deep_left_assoc_add_chain.php`).

Gates: native suite 614 / 0 (`-P 4`, includes the scaling guard); 3x `bin/build` sha256 identical; tally (3 100 cases)
pass 3097, wrong 1 (`var_dump_closure_nested`, known), skip 2, refused 0 — unchanged from r36.
Shared (non-Native) files touched: `prelude/native/callables.php` (`__nat_closure_static`, native-only prelude).

## 79. Round 38: where symfony-app's run time and compile time go (2026-12-03, `spike/native-r38`)

Base `5badf6a00` (round 37), bin/manticore built from it (`bin/build`, 230 s). Measured first, then fixed what was bounded.
symfony-app = `examples/symfony-app` + a fresh `composer install` (Symfony 8.1.13, 1 198 files, 7.5 MB of source), native
backend, macOS arm64, 10 cores, 32 GB, one heavy job at a time.

### Part A: the `/nope` request (141 req/s) was `get_declared_classes()`

`sample` of the worker (not the supervisor: with `WORKERS=1` the pid you launch only waits) under `wrk -t2 -c16` on `/nope`:
the main thread's 4 644 samples; 3 739 (80 %) are under `Symfony\Component\VarDumper\Caster\LinkStub::getComposerRoot` ->
`get_declared_classes` -> `__mc_declared`, whose own frames are `__nrt_cell_cmp` / `memcmp` / `__nrt_str_num`. The path:
`ErrorListener::onKernelException` -> `ErrorController` -> `HtmlErrorRenderer::render` -> `FlattenException` ->
`VarCloner` -> `ExceptionCaster::filterExceptionArray` -> one `LinkStub` per trace frame.

Two causes, one fixed:

1. `__mc_declared` (prelude/reflection.php) sorted the 1 243 class names with an **insertion sort over erased string
   compares**: ~400 000 `__nrt_cell_cmp` per call (numeric-string probe on every compare), 4.6 ms a call.
   Fixed: a bottom-up merge sort over `strcmp` (n log n, 1.5 ms), and the answer **memoized per `(mask, want)`**: the
   class table is built once from static rmeta (LLVM: `__mc_refl_index()`, native: `ReflData::TAB`) and never changes, so
   every call after the first is an array copy-on-write return (0 ms). Same bytes on both backends (md5 of the list equal
   before / after on native; LLVM unchanged). Case `get_declared_classes_memo` (an edited copy leaves the next call alone).
2. **Not fixed, known ceiling (#846):** `LinkStub` guards its lazy init with `private static array $vendorRoots;` +
   `if (!isset(self::$vendorRoots)) { self::$vendorRoots = []; ... }`. Native's `[]` is the null buffer, so an initialized
   EMPTY array static reads unset and the init runs on every call (php and the LLVM backend run it once). 8 lines repro:
   `class B { private static array $v; static function g() { if (!isset(self::$v)) { self::$v = []; echo "init\n"; } } }
   B::g(); B::g();` prints `init` once under php / LLVM, twice natively (`LowerArrays::issetExpr`, the `ponytail` comment
   there). With the memo the redundant init costs a hash probe, not 4.6 ms.

| `wrk -t2 -c16` | before | after |
|---|---|---|
| `/nope` req/s (avg latency) | 137 (116.5 ms) | 1 294 (12.4 ms) |
| `/` req/s (avg latency) | 4 844 (3.36 ms) | 4 887 (3.48 ms) |

`/nope` body, status and headers (but `date`) byte-identical before / after. Top frames of `/nope` after the fix are flat:
`getattrlist` / `stat` (realpath of trace files), `memmem`, `nrt_oview` / `nrt_clone` (array copies), `CompiledUrlMatcher::doMatch`,
`HtmlErrorRenderer::include`, `VarCloner::doClone` — none above 3 % of the busy samples. Top frames of `/` (3.5 ms):
`memmem` (695 of ~1 900 non-idle samples: a `str_contains` / `strpos` family call on the request path, not traced further),
`__mc_span`, `strrpos`, `writev`, string retain / release, `Container::make`, `strtr`, `strcspn`.
Boot of the binary (before the first request): ~10 s (one `Kernel::boot()`; php's per-request boot is 260 ms, but once).

### Part B: what determines compile time

`MANTICORE_PHASE_TRACE=1 NBE_TIME=1` (cold = empty function cache AND empty stdlib index; `-j 8`, the default; wall from `time -l`):

| Phase | wall s | notes |
|---|---|---|
| input + lex/parse + prelude | 3.5 | 1 198 files, 7 241 fns |
| LowerFromAst (incl. reachability 1.2) | 5.1 | 38 767 fns, 1 243 classes |
| InferTypes #1 / narrow rounds / #3 / mono / native | 7.1 / 3.4 / 2.7 / 1.2 / 3.2 | 4 inference runs = 17 s |
| TypeCheck / **NarrowReturns (full)** | 3.5 / **10.5** | the second re-inference after TypeCheck |
| memory passes (escape, SpillFresh, OwnershipFlow, ...) | 6.0 | |
| **front end subtotal** | **47.0** | single process, 1.1 GB |
| native stdlib round + native reachable | 6.4 + 9.3 | 43 624 functions |
| **lowering (8 forked workers)** | **54.5** | CPU 118 s; 63.4 M ops, 23.2 M blocks, 852 MB parked (park 67 s CPU = 57 %) |
| MIR release | 2.6 | |
| **link start, serial**: EhVerify leaves 7.0, tolerate + strip 3.9, `Inline` call graph + chunk keys 18.3 | **29.2** | 17.4 s of it is walking every parked op |
| **inline loop (8 workers)** | **131** | CPU 614 s: opt 325, regalloc 237, isel 56, inline 54, cache write 92 (1.84 GB), unpark 40 (some overlap) |
| layout, encode, emit, link | 8 | |
| **total** | **290.5** | user 1 066 s, peak RSS 7.3 GB, footprint 7.5 GB; binary 771 MB |

`opt` by pass (CPU s): licm 72, local 57, gcse 44, dce 42, retarget 41, cfg 39, sink 13, slotpromote 9, thread 4.
hello world: 0.20 s wall, 82 MB (0.91 s with a cold stdlib index).

Warm rebuild (every function a cache hit, 2 124 / 2 124 chunks): **153 s**, 6.9 GB: the cache only removes the inline loop.
Front end (62 s), lowering (53 s) and link start (31 s) rerun in full. One changed prelude function (`__mc_declared`, 562 functions
miss through the Merkle callee state, 241 of 2 124 chunks): 284 s.

`-j` scaling (cold, same inputs):

| `-j` | wall s | lowering s | inline loop s | peak RSS |
|---|---|---|---|---|
| 4 | 363 | 52.5 | 205 | 7.48 GB |
| 8 | 290 | 54.5 | 131 | 7.31 GB |

Lowering does not scale at all: **one chunk, `DeepClone.php` (99 bodies, chunk 117) takes 45 s of the 53 s**; every other chunk
is done by t+19 s. Its bodies: `reconstruct` 12.5 s, `deepclone_to_array` 5.6 s, closures 2.3 s each. Chunks are one source file
(split by name hash past a function-count cap), scheduled dynamically largest-count first, so a file of few huge bodies is the
serial tail. The inline loop's 4 -> 8 gain is 1.57x; its CPU is concentrated (top 10 functions 29 %, top 100 59 %, top 500
83 %), the biggest `reconstruct` alone 46.8 s (17 s inline + opt, 30 s selection).

Size distribution of the lowered bodies (43 623; NBE_WORKER_TRACE):

| blocks per body | bodies | blocks |
|---|---|---|
| < 100 | 37 679 | 0.9 M (3.9 %) |
| 100 - 1 k | 4 512 | 1.2 M (5.3 %) |
| 1 k - 10 k | 1 155 | 3.6 M (15.6 %) |
| 10 k - 100 k | 233 | 5.8 M (25.1 %) |
| 100 k - 1 M | 42 | 9.0 M (38.9 %) |
| >= 1 M | 2 | 2.6 M (11.1 %) |

480 bodies (1.1 %) hold 18.9 M of the 23.2 M blocks (81 %); the top 1 000 bodies 88 %. Unit costs: lowering 5.1 µs CPU per block,
backend (inline + opt + regalloc + isel) 23 µs per block (8.4 µs per op), parked LIR 37 bytes per block. Cost is therefore a
function of the BLOCKS in the giants, not of the body count (37 679 small bodies cost 3.9 % of the blocks).

`NBE_ATTR` on the 480 big bodies (14.8 M of their blocks attributed): `StoreDynProp_` 2.65 M, `ArrayAccess_` 2.63 M (cell
`offsetGet` / `offsetExists` arms), `stmt:Foreach_` 1.79 M (cell foreach is lowered twice), `PropertyAccess_` 1.56 M (cell
receiver), `stmt:Unset_` 1.14 M, `StoreElement` 0.93 M, `NullCoalesce_` 0.86 M, `Isset_` 0.48 M: every one is a per-class
arm switch (R35: 29 - 71 groups per site, ~5 blocks + a `chkexc` and a pad per arm, ~750 sites per body). Classes (1 243) and names
(1 795) matter only through the arm count per site: the blocks are `sites x groups`, the groups = distinct slot layouts.

### Ranked levers (estimates; none of 1 and 3 implemented here)

1. **Per-class arms -> table-driven helpers (R35 options a / b).** The arms are ~80 % of the 23.2 M blocks. At -80 % of the
   attributed arms: blocks 23.2 M -> ~13 M; lowering CPU 118 -> ~70 s; backend CPU 614 -> ~350 s (the giants are 70 - 80 %
   of it), inline loop 131 -> ~75 s; serial link start -10 s; peak 7.3 -> ~4.5 GB. Cold 290 -> ~195 s, warm 153 -> ~110 s.
   Biggest, and a design change (per-class tables in data + a slot-kind switch in a helper). Not started, as asked.
2. **Lowering critical path.** 33 s of the 54 s is one chunk running alone. Split a chunk by an estimated body cost (the AST
   node count of each function, content only, so `-j`-independent) instead of only by function count; the unit is then at
   worst `reconstruct` (12.5 s), the stage ~20 s. Saves ~33 s cold AND warm (11 % / 22 %). Bounded (`Program::lowerChunks`), but
   chunk names are object-chunk cache keys and the layout order follows chunk membership, so the output bytes change (the
   semantics and the `-j` determinism do not): not byte-identical to before, hence not done in a measuring round.
3. **Serial link start (29 s) into the workers.** The `Inline` constructor re-walks every parked op to get callee sets,
   reference counts and max-arg counts (~15 s), `EhVerify::leaves` another 7 s, `tolerate + strip` 4 s, chunk-key hashing 3 s.
   The lowering workers hold each body decoded when they park it: ship its callee set / ref counts with the skeleton and
   `EhVerify` leaf bits per chunk (pure moves of a computation, output unchanged). ~-20 s cold and warm.

Smaller: the warm path could skip lowering for a chunk whose MIR hash hits (needs a lowered-LIR cache keyed by function MIR, the
bigger "incremental" design: warm 153 -> ~70 s); the second `NarrowReturns` (10.5 s) and 4 inference runs (17 s) are the
front-end floor already tracked (front-end-inference-cost); the 1.84 GB cache write is ~11 s of wall cold only.

Not measured: `-j 1` and `-j 2` (each ~10+ min on this machine; the j4 -> j8 pair above already shows the two fixed serial tails:
front end 62 s + lowering tail + link start 29 s + emit 8 s = ~155 s of the 290 s do not shrink with `-j`).

Gates: native suite 615 / 0 (`-P 4`, scaling + arm_size guards ok); 3x `bin/build` sha256 identical (e897da61e681fc8e). Shared (non-Native) file touched: `prelude/reflection.php`.

## 80. Round 39: class tables for cell-receiver member access (design round, 2026-12-03, `spike/native-r39`)

Design + measured prototype only; no lowering change merged. Full text: [class-tables.md](class-tables.md). Summary: the per-class
arm switches of §74-§76 are mostly one arm per CLASS where the code is the same per (visibility / implementing method / layout):
re-keying ArrayAccess arms by method, store / isset / unset arms by layout signature, `vis` by visibility (class name from the
class id) and `bag` by offset removed **22.7 % of symfony-app's blocks (21.87 M -> 16.90 M), user CPU 991 -> 744 s, peak RSS
6.95 -> 6.20 GB, wall 260 -> 200 s** (load 22-29: wall +/- 10 %), with no table and no new runtime data. Other findings: 13
identical 134 k-block dynamic-store helpers (one per function), `__call` arms are 70 % of method-call groups, cell `foreach`
lowers the body once per iteration kind. Recommended: 1 re-key, 2 share dynamic helpers, 3 shared out-of-line switches,
4 one-body foreach + magic thunk rows, 5 tables.

## 81. Round 40: cell arm switches keyed by what the arm does (class-tables phase 1, 2026-12-03, `spike/native-r40`)

Phase 1 of [class-tables.md](class-tables.md): the group keys of the cell-receiver class switches (`cidSwitch`) now say what the
arm lowers to, not which class it is for. No table, no runtime data, no flag.

| attribute | in the key? | where | test |
|---|---|---|---|
| ArrayAccess method (offsetGet / Set / Exists / Unset) | the implementing fn, when every concrete class at or below the class agrees on it; else the class (the arm's `protoCall` dispatches over the subtree and names class ids) | `aaKey` | `cell_arm_arrayaccess_shared` |
| visibility denial | one arm per visibility (`vis:private` / `vis:protected`); the Error names the object's class from its class id (`visErr`, same text as `CNAME`) | `propKeyOf`, `visErr` | `cell_arm_visibility` |
| a parent's private property seen from a child (php: the name is undeclared) | treated as undeclared for every scope: magic / bag / none (was: "Cannot access private property") | `propKeyOf` | `cell_arm_visibility` |
| `__get` / `__set` / `__isset` / `__unset` | the implementing fn (unchanged); an inaccessible DECLARED name now reaches `__isset` / `__unset` (the typed path ignored them) | `cellPropIsset`, `cellPropUnset` | `cell_arm_visibility` |
| dynamic bag | no class: bag words are found from the class id at run time (`nrt_bagslot`); the old read key held the class only because `bagRead` named the STATIC class in "Undefined property" (now `bagRead($n, $cid)`). NOT keyed by offset: the offset is never baked | `readSig`, `bagRead` | `cell_arm_slot_sigs` (BG) |
| store: slot offset, init map offset + bit, slot type, declared hint, `?`, display name | in the key (`storeSig`, the R34 signature the dynamic store already used with the same `cellStoreArm`) | `storeSig` | `cell_arm_slot_sigs` (TI, TI2, TIo, TS, TN, TF, TA, TU, TUS, Fin, Nul) |
| store: declaring class | only for a typed slot (its TypeError names it); untyped classes share | `storeSig` | `cell_arm_slot_sigs` (U, U2, U3) |
| readonly (own, chain, class), property hooks, typed reference, lazy holder, enum | the class (kept apart: the arm reads the declaring scope, the hook fn, the reference's source set) | `storeSig`, `probeSig` | `cell_arm_slot_sigs` (RO, ROU, ROC, HK, TR, En) |
| isset: offset, init map offset + bit, slot kind | in the key | `probeSig` | `cell_arm_slot_sigs` |
| unset: the same + slot width + own readonly flag (+ declaring class when readonly) | in the key | `probeSig` | `cell_arm_slot_sigs` |
| `?? ` / isset over a typed slot that may be uninitialized (never assigned or unset) | arm tests the init bit, null when clear (was: "must not be accessed before initialization") | `cellReadArm` | `cell_arm_slot_sigs` |
| static vs instance | not applicable (static props never go through the class switch) | | |
| promoted ctor props | ordinary slots | | RO |

Found on the way, not fixed (issues): #878 a wrong-typed store into `?T` through an erased receiver skips the check; #879 the
type check wins over readonly (php: "Cannot modify readonly property"); #880 hooked / virtual / union / readonly-unset texts and
behaviour. Those classes take only valid values in `cell_arm_slot_sigs`.

**Measured** (symfony-app, cold object cache, `-j 8`, `--backend=native`, both compilers built `--fast` so their speed is equal; blocks and
ops are exact, times are load-noisy): lowered blocks 21 871 536 -> **18 416 231 (-15.8 %)**, ops 81.59 M -> 68.26 M (-16.3 %),
wall 262.0 -> 235.8 s (-10 %), user CPU 1 037.6 -> 878.2 s (-15 %), peak RSS 6.24 -> 5.66 GB (-9 %). The R39 prototype reached -22.7 %: the
gap is what this change keeps apart for correctness (readonly, hooked, typed-reference slots and ArrayAccess subtrees that disagree on the method keep
their class; the prototype merged readonly slots and keyed bag reads by a class-free offset that named the wrong class in
an Error). The guard `tests/native/arm_size.sh` (24 ArrayAccess classes sharing one implementation + 30 classes with identical
members): 3 551 -> 2 052 blocks (limit 2 800).
Route diff against php (`Kernel::handle`): `/`, `/nope`, `/?x=1`, `POST /` status, content-type, allow and body md5 identical. wrk
(`-t2 -c16 -d10s`): `/` 4 969 req/s, `/nope` 1 396 (R38: 4 887 / 1 294).

## 82. Round 41: dynamic-name store / unset helpers shared program-wide (2026-12-03, `spike/native-r41`)

Phase 2 of `class-tables.md`. Before: `LowerBags::outlineDynStores` cut `$o->$n = $v;` out into one helper per
(function, shape), named `F__ndynK`; symfony-app had 17 of them, 13 of 133 972 blocks each (`DeepClone`'s hydrator
closures), 1.83 M blocks together. `unset($o->$n)` was not outlined: its arms sat inline in each site (~0.9 M blocks).

**Change** (`src/Compile/Native/LowerBags.php`, one hook in `LowerArrays::unsetStmt`): store AND statement-position
single-target `unset($o->$n)` sites become calls of a helper named by a hash of everything its code depends on, emitted once:

- statement kind (store / unset / store by reference + index), receiver / name / value / result / index `Type::toString()`
  (the old per-function key);
- the owner's SCOPE (`dynScope`): the lowering reads a function's scope off its NAME (`fnClass()`: the longest class `C`
  with `C__` a prefix; `__closure_` for a closure) and the bind flags off name-keyed sets (`$bound` / `$rebound` /
  `$unscoped`). So the helper's own name keeps the class prefix (`C__ndyn_<hash>`, a plain function's `__ndyn_<hash>`,
  a closure's `__closure_ndyn_<hash>`) and the key carries the class and the three flags. Two methods of one class, two
  functions, or two closures with equal flags and shape share a body; class A's and class B's methods, a bound and an
  unbound closure never do (private / protected / readonly visibility is scope-dependent);
- owners the lowering reads specially by name (`__mc_*` / `__nat_*` / `__mir_*`, `C____clone`, a `__` name that is not a
  class prefix, a `__closure_` with a non-numeric tail) keep helpers of their own, keyed by the owner's name.

There is no strictness / coercion mode in the native lowering (no `strict_types` read), the class set is global (every
helper sees the same one: adding a class changes all arms, as before), `$hd->file` / `line` are never read (a helper is an
internal body, an Error names the site). The name is a pure function of the key, so every parallel chunk and every `-j`
agree, and the object / part cache sees the same text; the one `FunctionDef` is lowered by whichever chunk owns it, as any
other function.

**Measured** (symfony-app, v8.1.10 vendor copy, cold object cache, `-j 8`, both compilers built normally from the same tree
apart from this change; blocks / ops exact, times noisy at load 13-14):

| | base (R40) | R41 |
|---|---|---|
| dyn helpers | 17 (13 x 133 971 blocks) | 8 (3 x 133 971 + unset 56 837 + 4 small), 0.55 M blocks |
| lowered blocks | 18 416 231 | **16 167 205 (-12.2 %)** |
| ops | 68.26 M | 60.20 M (-11.8 %) |
| wall / user CPU | 229.7 s / 840 s (227.6 s / 840 s) | 206.2 s / 762 s (199.6 s / 756 s) |
| peak RSS | 5.29 GB (5.70) | 5.04 GB (5.28) |
| `DeepClone.php` lowering chunk (chunk 116) | 38.3 s, lowering phase ends at 104.5 s | **23.8 s**, ends at 89.2 s |

(second figures: the timestamped re-run.) All 13 closure helpers were one key; the 3 left differ in the value type. Routes
`/`, `/nope`, `/?x=1`, `POST /` (status, content-type, allow, body md5) identical to php (`Kernel::handle`); wrk
`-t2 -c16 -d10s` `/` 5 091 req/s, `/nope` 1 287 (R40: 4 969 / 1 396; run-time code is unchanged, noise).

**Guards.** `tests/native/dyn_share_size.sh`: 12 functions + 12 methods of one class, each with a store and an unset of one
shape, call 4 helpers (old compiler: 24; limit 4), wired into `tests/native/run.sh`. `tests/native/cases/dyn_prop_shared_scope.php`:
stores and unsets of one shape from class A's, class B's and a subclass's methods, a plain function, and an unbound vs a
bound closure, on private / protected / public properties, byte-identical to php. Negative check: with the scope dropped
from the key the case fails ("Cannot access private property B::$p" becomes `ok`); restored.

**Not shared (cost of correctness).** Methods of different classes never share (their scope differs); sharing them
would need a proof that no class in the arm set has a non-public member the two scopes see differently (`isA(scope, decl)`).
Not measured here: it is only worth it when many classes carry the same shape.

**Found, not fixed.** A closure bound with `Closure::bind($f, null, A::class)` does not check visibility at all
(`memberDenied`: "a closure a bind site may hand a scope at run time: not checked", by design since R-closures), so
`$bound($objectOfB, 'privateOfB')` succeeds where php throws. Same on the base compiler, not caused by this round.

## 83. Round 42: shared out-of-line cell switches (class-tables phase 3, 2026-12-03, `spike/native-r42`)

**Problem.** After R40 / R41 a site on a cell receiver (ArrayAccess read, isset, `??`, store, unset, `count()`) still carried its own switch with one arm group per class signature: ~380 blocks per site at 50 groups, so symfony's container reads grew with the class set.

**Change** (`src/Compile/Native/LowerCellShare.php`, `CellHelperSpec.php`, hooks in `LowerBags::outlineDynStores`, `Lower::reachable`, `LowerCellObjects`, `LowerBuiltins::cellCount`, `LowerExceptions`):
- `cellShareScan` runs inside the R41 walk and records the demand; `cellShareBuild` appends one `FunctionDef` per spec, named `__cellaa_<kind>_<md5>` (ArrayAccess: g read, x exists, o set, n unset), `__cellmc_c_*` (count), `__cellp_<i|u>_*` (property isset / unset). The key is (kind, property, quiet, offset type, scope); a non-public property name keys on the scope, a public one does not. No counters in names (shared-generics rule), so every chunk and `-j` agree.
- A helper body is the ordinary lowering of a cell-receiver op with `inCellHelper` set, so `cellObjFork` emits the class switch once. It returns an owned cell; the site calls `cellShareCall` (`LoadLocal(bindCellRecv(c))` plus the offset as written, `IntConst::asWritten`) and holds the result like any owned read.
- Exceptions: helpers have `btNames` entries (not `dynHelpers`), `captureSite` captures at depth `btD-1` inside them, so the Error carries the SITE's file / line and the user's `offsetGet` frame shows the right caller.
- A helper whose protocol no class has (no ArrayAccess / Countable) is lowered empty: no site can call it.

**Measured.** Micro (12 functions per kind, 24 classes): ArrayAccess read / isset / `??` -68 / -68 / -73 %, store -52 %, unset -64 %, `count` -49 % blocks; a site costs ~30 blocks. Symfony-app, cold object cache, `-j 8`, `NBE_WORKER_TRACE` totals, baseline = the same compiler with the helpers switched off:

| | before (R41) | R42 |
|---|---|---|
| lowered blocks | 16 167 205 | **12 273 391 (-24.1 %)** |
| lowered ops | 60 196 918 | 46 482 492 (-22.8 %) |
| wall | 209.3 s | 168.1 s |
| user + sys CPU | 815 s | 583 s |
| max RSS / peak footprint | 4.90 / 5.68 GB | 4.24 / 4.66 GB |
| wrk `/` / `/nope` (`-t2 -c16 -d10s`) | 4 935 / 1 382 | 5 109 / 1 382 |

Routes byte-identical to php. Warm rebuild after adding an unrelated class: 32.6 % of the object-cache parts miss (was 34 %): no effect worth claiming, the class-set dependence left is outside these ops. Helpers: 28 helpers, 5 518 blocks in total.

**Dropped: the property read helper.** It returns an owned cell, which the site holds in a frame slot; a fiber abandoned while suspended unwinds `finally` blocks but never drops those slots (`leak_fiber`: 13 MB leak), while the inline read of a string property is a borrow. Isset / unset helpers return int / void and have no such slot. Revisit with a frame-slot drop on fiber unwind.

**Guards.** `tests/native/cell_share_size.sh` (functions 5 256 blocks at 24 classes, 5 472 at 96; 11 helpers; limits 7 000 / 20 / x1.2), cases `cell_share_aa` / `_set` / `_prop`. Negative check run once: the helper key without the offset type fails `cell_share_aa` and `cell_share_set`, without the scope fails `cell_share_prop`; both restored.

## 84. Round 43: shared method-call and foreach helpers (class-tables phases 4 and 2-of-4, 2026-12-03, `spike/native-r43`)

**Problem.** After R42 a method call on a cell receiver (`$o->m(...)`) still carried one switch arm per class signature at every site, and a cell `foreach` lowered its iterator-protocol calls (rewind / valid / current / key / next) and its body per arm. Micro, 12 functions x 5 call kinds: 13 824 blocks at 24 classes, 50 688 at 96 (grows with the class set); cell foreach 10 668 / 27 216.

**Change** (`LowerCellShare.php`, `CellHelperSpec.php`, `LowerCellObjects::cellMethodCall` / `cellForeachObj`, `LowerObjects::foreachIter` / `iterBind`, `Routes`, `LowerExceptions::btPass`, `prelude/native/iterators.php`):
- Phase A. One helper per (method, argument types, result type, scope when some class declares the name non-public, `srcArgc`): `__cellmm_m_<md5>`; the site evaluates its arguments once, calls it with the receiver cell and the arguments, and the helper holds the ordinary `cellObjSwitch`. An argument expression that computes (not a constant / local) first calls a `k` lookup helper (`__cellmm_k_*`) so a missing method or a visibility error is raised before the arguments run, as in php. Not shared: by-ref, variadic, spread, static, rebound `$this`, helpers themselves, prelude / stdlib bodies. The helper is a trace hop (`btPass`), so the Error and the user frame carry the site's file / line.
- Phase C. `foreachCell` asks `__nat_trav_iter($c)` (prelude: `$c instanceof Traversable ? __nat_iter_of($c) : null`); a non-null iterator runs ONE `foreachIter` body whose five protocol calls go through shared `m` helpers (`cellIterCall`); null falls back to the existing array / plain-object walk. `valid()` is asked as a cell and tested by php truth (a `__call`-answered string works). `__nat_iter_of` / `__nat_trav_iter` are trace hops.
- The array / plain-object walk is untouched, so an erased array loop pays one `instanceof` more per loop, not per iteration.

**Measured.** Micro: method calls 13 824 -> 1 152 blocks at 24 classes and 50 688 -> 1 152 at 96 (-92 %, independent of the class set; 6 helpers, 738 blocks); cell foreach 10 668 / 27 216 -> 2 724 at both (-74 %). Symfony-app, cold object cache, `-j 8`, `NBE_WORKER_TRACE` totals, base compiler = R42 build, same session, one build with A and C together:

| | R42 | R43 |
|---|---|---|
| lowered blocks | 12 273 391 | **7 635 949 (-37.8 %)** |
| lowered ops | 46 482 492 | 29 219 083 (-37.1 %) |
| wall | 162.1 s | 125.2 s |
| user + sys CPU | 554 + 31 s | 359 + 24 s |
| max RSS / peak footprint | 4.72 / 5.19 GB | 3.94 / 3.57 GB |
| wrk `/` / `/nope` (`-t2 -c16 -d10s`) | 5 207 / 1 451 | 5 185 / 1 493 (same) |

Routes `/`, `/nope`, `/?x=1`, POST `/` byte-identical to php (the `Kernel::handle` oracle md5s). Warm rebuild after adding one unrelated class (cache of a cold build of the same compiler): 35.4 % of the object-cache parts miss (14 894 of 42 140) vs 35.1 % on the base (14 520 of 41 431); chunk cache 847 / 2 108. No effect either way: what a new class changes is outside these ops (the class-id numbering of every switch).

**Dropped: phase B, the property read helper.** After A and C the remaining `PropertyAccess_` arm blocks are 133 k of 7.64 M (1.7 %) and `DynProp_` 53 k: even free of the fiber-unwind leak (a `heldHooks` patch dropping `magicHeld` slots on exception pads) the gain is below the 5 % bar for the risk, so it was not applied.

**Guards.** `tests/native/cell_share_meth_size.sh` (limit 1 500 blocks, <= 20 helpers, x1.2 vs 96 classes), `cell_share_foreach_size.sh` (3 300, x1.2); cases `cell_share_meth`, `cell_share_foreach` (26 classes each behind erased receivers; traces, `__call`, visibility, break / continue / return / finally / goto, nested, list), leak case `leak_cell_method`. Negative checks run: the helper key without the argument types fails `cell_share_meth` (`df(1)` vs `df(1,2)`), `current` swapped with `key` fails `cell_share_foreach`, the scope dropped from the key fails `cell_share_meth` (private `hid`).

**Found, not fixed (repro + issue; #888, #889 added by the final tally):** #882 `__call` vs an inaccessible method through an erased receiver, #883 variadic pack passed to `__call` nested, #884 hooked `isset`, #885 `??` skips the `__isset` order, #886 generator `yield $o['b'] ?? 'g'` leaks the dtor result, #887 `foreach ($f() as ...)` over a callable's result refused ("unsupported foreach : cell"). Also: a frame class name may be the first virtual target (`ArrayObject->getIterator`) with many `getIterator` impls when `btShift != 6`.

## 85. Round 44: dynamic-name reference stores and prelude stores share helpers (2026-12-04, `spike/native-r44`)

Base `ac800475b` (R43 head). R43's attribution (`NBE_ATTR=1 NBE_WORKER_TRACE=1`, `-j 8`) put 1.48 M of 7.64 M blocks (19 %) in `StoreDynProp_`; this round found out why each of those bodies was still inline and fixed the three causes in `src/Compile/Native/LowerBags.php` (`outlineDynStores`, `dynOutEligible`, `dynScope`, `dynPropStore`). No shared (non-Native) file changed.

**Why (measured, per site).** One inline store site is ~102-110 k blocks at symfony-app's class set. Sites left inline: DeepClone's hydrators `foreach ($p as $name => &$value) { $o->$name = &$value; }` (5 closures + `finalizeDeferred`; the value is a REF cell of a LOCAL, the outliner accepted only a REF cell of an array element), `PDOStatement::makeObject` (2 sites) and `buildRow` (1) (`isPrelude` owners were skipped), `__mc_unser_set` and the prelude closure `__mc_mysqli_hydrate` (a compiler-synthesized name; a rebound `$this` receiver). Besides, the ref-element store existed twice (int index vs cell index): two helpers of 134 k.

**Change.**
- Reference store of a local: eligible when the local is a cell; the helper takes it as a by-reference parameter with `refKept` (RefPlan then boxes it for every caller and `refCellExpr` finds a box) and re-creates `$o->$n = &$v` inside. Shape key `reflocal:<ref type>`.
- Prelude owners: no longer skipped (stdlib-owned bodies still are). `dynScope` appends `:p` to the key for a prelude owner, and the helper is marked `isPrelude` (it keeps seeing every member, as php's internal code does; a user-code helper of the same shape is another body). A compiler-synthesized prelude owner (scope '': `__mc_*`) is skipped: a helper is bigger than its one inline site and its name carries semantics (`__mc_unser_set` skips hooks). The class prefix stays in the helper name (`PDOStatement__ndyn_<hash>`) so `fnClass()` reads what it read.
- Ref-element index: an int or string key is passed as a cell (`dynIndexType`): one body for `&$a[$i]`, `&$a[$s]`, `&$a[$mixed]`.
- Not done: a rebound `$this` receiver stays inline (a helper would not know the bind's scope; for prelude code it would, but there is no peer to share with).

**Measured** (symfony-app, v8.1.10 vendor copy, cold object cache, `-j 8`, `NBE_WORKER_TRACE=1`; both runs this session, load 13-40 so times are +/- 10 %):

| | R43 head | R44 |
|---|---|---|
| lowered blocks | 7 635 936 | **6 641 245 (-13.0 %)** |
| lowered ops | 29.22 M | 25.92 M (-11.3 %) |
| wall | 128.8 s | 116.1 s |
| user + sys CPU | 364 + 26 s | 322 + 24 s |
| max RSS / peak footprint | 3.35 / 3.17 GB | 2.96 / 3.16 GB |

Bodies: `PDOStatement::makeObject` 275 k -> 4.6 k and `buildRow` 136 k -> 0.4 k (they call `PDOStatement__ndyn_*`, one 122 k helper for the 3 sites), the five hydrator closures 141 k each -> 0.7 k plus one 128 k reflocal helper, the two ref-element helpers -> one. Largest bodies now: three closure helpers ~134 k (store, ref-element, ...), prelude closure 132 k, `__mc_unser_set` 122 k, the PDO helper 122 k. Routes `/`, `/nope`, `/?x=1`, `POST /` (status, content-type, allow, body md5) identical to php `Kernel::handle`. wrk numbers are in the gate list of the round.

**Guards.** `tests/native/dyn_share_size.sh` now also has 12 ref-local and 24 ref-element functions (int / string index): limit 6 helpers (the R43 compiler makes 12 ref-local and 24 ref-element sites into inline switches or per-index-type bodies); `tests/native/dyn_prelude_size.sh` (PDO `FETCH_CLASS` over 12 classes: <= 3 `PDOStatement__ndyn_` helpers, `makeObject` <= 1000 blocks, was 4 121 at 24 classes for 12 sites of the same program). Cases: `dyn_ref_local_store` (aliasing from functions, methods, a foreach by reference, a bound closure; typed-slot TypeError), `dyn_ref_elem_index_types` (int / string / mixed / float / bool keys, vivified key), `pdo_fetch_dyn_store_prelude` (FETCH_CLASS, FETCH_PROPS_LATE, fetchObject, FETCH_OBJ).

**Found, not fixed.** #890: `fetchAll(PDO::FETCH_CLASS, $c)` with the class name in a variable (`R0::class` through a loop) native "Class not found" (literal works; LLVM works). #891 (repro `tests/aot/repro/wrong/dyn_name_ref_rebind_declared_prop.php`): `$o->$n = &$a[$k]` twice on a DECLARED property prints an address (LLVM) or crashes (native); the new cases bind each dynamic name once for that reason.

**Gates** (tree `9f1e1ac94`, docs after): `bin/build` three times, gen1 == gen2 == gen3 (`67e576287b809ba7`, sha256 of `bin/manticore`); native suite 629 / 0 (`-P 4`, scaling + arm_size + dyn / cell-share guards ok); tally (3 109 cases) 3 102 pass, 3 wrong (`var_dump_closure_nested`, `dyn_prop_parent_subclass_declared`, `dyn_prop_union_isset_magic`: the known #888, #889 and the closure var_dump), 2 skip (`magic_get_unresolved_method`, `parent_missing_method`), 2 refused (`dyn_prop_isset_untyped_falsy`, `dyn_prop_parent_recv_once`): the R43 list, unchanged. wrk `-t2 -c16 -d10s` `/` 4 460, `/nope` 1 004 at load 14 (another session's gate running; R43 5 332 / 1 463 was a quiet machine; the served code is unchanged, the ref stores only run in hydrators): not a regression signal either way.

## 86. Round 45: a lazy holder's store arm is keyed by its slot (2026-12-04, `spike/native-r45`)

Base `9bafa5d8c` (R44 head). Goal: cut the ~1.1 M blocks of `StoreDynProp_` helpers left by R44. One measured fact decided it. A temporary `NBE_DYN_STAT` probe (not kept) counted, per helper, the class groups of `dynPropStore` by why `storeSig` keeps them apart, and the blocks each group lowered to. At symfony-app's class set a big helper (names 1 795, (class, name) pairs 6 743) was 122 k blocks: **4 430 of its 6 057 arms (64-70 k blocks) were `slot:` groups with exactly ONE class each**. Cause: `storeSig` returned the class-keyed `propKeyOf` string for every class in `ClassTable::$lazyHolders`, and a program that makes lazy ghosts (`newLazyGhost` mentioned: symfony's DI / var-exporter do) makes EVERY user class a holder. The reason was never the arm: the only lazy-dependent code of a store is `lazyInit` (`Lower::lazyInit`: holder? tracked bit? bit's word and offset), a function of facts the merged sig already holds (offset, init-map offset, bit) plus whether the slot is tracked.

**Change** (`LowerBags::storeSig`, 4 lines). A lazy holder no longer returns the class-keyed key; its merged `slot:...` sig gets the suffix `:lz0` / `:lz1` (`initChecked`). Subclasses that inherit a slot (same offset, bit, type, declaring class) share one arm again, as they do without lazy ghosts. The same sig keys the cell property store arms (`cellPropStore`), so every erased-receiver store benefits, not only dynamic names. `probeSig` (isset / unset) keeps its class key for a holder: not measured, its arms are not in the big bodies.

**Measured** (symfony-app, v8.1.10 vendor copy, cold object cache, `-j 8`, `NBE_WORKER_TRACE=1`; both compilers built from the same tree, same session, load 8-25 so times are +/- 10 %):

| | R44 head | R45 |
|---|---|---|
| lowered blocks | 6 641 245 | **6 165 901 (-7.2 %)** |
| lowered ops | 25.92 M | 24.07 M (-7.1 %) |
| wall | 128.0 s | 122.0 s |
| user + sys CPU | 319 + 24 s | 298 + 23 s |
| max RSS / peak footprint | 2.71 / 2.86 GB | 2.64 / 2.71 GB |

Dynamic-store bodies (`__ndyn`, `__mc_unser_set`): 1 072 k -> 694 k blocks. The six big ones 122-134 k -> 66-73 k each (`__closure_ndyn_c0da...` 134.0 -> 73.5 k, `PDOStatement__ndyn_47d4...` 121.9 -> 66.1 k, `__mc_unser_set` 122.3 -> 66.5 k). The `__mc_unser_set_named_b*` bodies (prelude `serialize.php`, 27 of them) 243 -> 189 k. Routes `/`, `/nope`, `/?x=1`, `POST /`: status, content-type, allow and body md5 identical to php `Kernel::handle`.

**Where the rest of a 66 k helper sits, and why this is the last cut** (`NBE_DYN_STAT` of the final tree): 3 432 arm groups (plain + lazy slot 2 958, typed-reference 276, readonly 143, hooked 55) ~ 35 k blocks, ~8-10 blocks each; the name chain (two chains over 1 795 names: pointer test, then length + first byte + `str_eq`) ~ 13 k; the class-id equality chain (2 blocks per class, 6 743 classes) ~ 13 k. The group count now equals the number of distinct DECLARED slots (a typed slot's arm names its declaring class in the TypeError text, so two declarations never merge). A table-driven store (runtime `(name, cid) -> offset, init bit, kind`) would merge groups that differ only in offset, but a typed arm still needs the declaring class's name and the hint text for its Error, so the table needs a name word per row and a generic typed-coercion routine over a runtime type tag: ~500 lines in the riskiest place (php's typed-property rules), for at most another ~25 k blocks per helper (~ -2.5 % of the program). Not done. Two smaller options measured on paper only: the ref-element helper of `c:b` scope (73 k) could be a wrapper around the ref-local helper (-1.2 %); a shared out-of-line cold "Cannot assign X to property" raiser per arm (-1 %).

Helper keys of the program (`DYNKEY` probe): scope x shape, all distinct code. `c:b` (bound closures): ref-element, plain, ref-local, unset; `m:DeepClone` plain + ref-local; `m:ContainerBuilder`, `m:PDOStatement:p`, `m:Container`, `m:Yaml\Parser`: one plain each. The identical block counts of two `c:b` helpers are two shapes (ref-element vs plain), not a duplicate key.

**Guards.** `tests/native/dyn_lazy_size.sh` (60 subclasses of one lazy holder, `ReflectionClass::newLazyGhost`, dynamic stores: helper 11 964 blocks on the R44 compiler, 3 811 now, limit 6 000); case `dyn_prop_lazy_store` (ghosts of three classes, initializer runs on the store, inherited and own slots, TypeError texts; `// @nbe-rounds`: the one-round static stdlib demand of `run.sh` misses what a lazy ghost reaches (`preg_match_all`, `str_getcsv`, `opendir` ...), so the case compiles with two rounds).

**Gates** (tree `1452eeff7` + the run.sh wiring commit): `bin/build --native` three times, gen1 == gen2 == gen3 (`644b04b8e53eb2ff`, sha256 of `bin/manticore`; the pass-1 compiler was the Nov-30 epic binary, the R44 binary was not retained: `../manticore-nbe/bin/manticore` is stale); native suite 630 / 0 (`-P 4`, all size guards ok); tally (3 109 cases): 3 102 pass, 3 wrong (`var_dump_closure_nested`, `dyn_prop_parent_subclass_declared`, `dyn_prop_union_isset_magic`), 2 skip (`magic_get_unresolved_method`, `parent_missing_method`), 2 refused (`dyn_prop_isset_untyped_falsy`, `dyn_prop_parent_recv_once`): the R44 list, unchanged.

**Part 2: run-time profile (gaps.md Round 45).** `sample` of symfony-app's worker under `wrk` put 19.6 % of `/` in `memmem`: `__nat_method_exists_dyn` scanned one string of every class's methods per call (`ServicesResetter` asks per service per request). `prelude/native/reflection.php`: the answer is a function of (class, method) over a program-constant table, so it is memoized (capped at 4 096 pairs); `method_exists($o, '')` no longer matches the `||` of a class without methods. A/B at equal load: `/` 4 681 -> 6 625 req/s (+41 %), `/nope` +3 %; routes identical to php; case `method_exists_dyn_memo`. The ranked plan (strtr byte map 12-18 %, realpath cache 9 % of `/nope`, cell-argument string reads 5 %, `nrt_cname` / `nrt_clone` 2-3 % each) is in gaps.md. #892: `method_exists($closure, '__construct')` is false on both backends.

## 87. Round 46: strtr table, realpath cache, name search, borrowed string reads, class tree (2026-12-04, `spike/native-r46`)

- **strtr** (`StringsExtra::strtr__bytes`, shared stdlib): one 256-byte translation table (identity, one store per mapped byte; last duplicate wins, shorter of from / to) cached for the LAST (from, to) pair, one pass, copy on the first change (`$out = $string; $out[$i] = ...`). Case `strtr_bytes_map` (binary bytes, duplicates, length mismatch, empty, alternating maps, vs php).
- **realpath cache** (`Fs::__mc_realpath_cache`, shared stdlib): php semantics: hits for 120 s, failures never cached, dropped by `clearstatcache(true)`, `unlink`, `rename`, `rmdir` (php does the same); at most 4 096 paths, dropped whole when full. A hit after an external symlink change is stale, as in php. Cases `realpath_cache` (vs php, incl. staleness), `realpath_cache_bounded`.
- **`nrt_cname`** (`LowerCells::cnameFunction`): sorted `{cid, name}` rows + `ObjectRuntime::FIND` instead of a compare chain. Class ids are name hashes: a direct table is impossible (the first attempt tried it: compile blow-up, gaps.md Round 46).
- **Borrowed string reads**: for pure string builtins (`Lower::BORROW_STR_FNS`: strpos family, str_starts_with / ends_with / contains, strcmp family, strlen, substr, strcspn / strspn) whose arguments are all literals or locals, a string cell passed to the builtin's string parameter is read by its payload, no retain and no release (the held word is the immortal empty string). Any other cell tag takes the old coercion path. Literals / locals only: a later argument that ran code could free the borrowed string. Case `cell_str_borrow_builtin`.
- **clone / `(array)` view**: the class-id compare chain of `nrt_clone` and `nrt_oview` is a balanced compare tree (`LowerObjects::classTree`).

## 88. Round 48: constant-list `in_array` before typing, strtr byte loop (2026-12-04, `spike/native-r48`)

Fresh profile of symfony-app `/` (1 worker, `sample` 10 s under `wrk -t2 -c16`, main thread 7 509 samples): `ServerBag::getHeaders` 10.7 % inclusive (one strict `in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)` per `$_SERVER` entry: literal array built, `__nat_in_array` -> `array_search$mono$p1_vec_cell` -> `__nrt_cell_same` per element, array dtor), `strtr__bytes` 11.2 % inclusive (3.6 % `__nrt_cell_same`, 1.5 % `cell_arg_str`: the per-byte `$string[$i]` / `$r !== $c` string compares), `Kernel::boot` 19 % (ServicesResetter over the in-memory ContainerBuilder: app work, php does the same), `Request::initialize` 13.8 %.

- **`in_array` over a literal list** (`InlineClosures::lowerArrayQuery`, SHARED pass, both backends). The existing chain rewrite (`constListQuery`, `$n === 'a' || ...`, no array) only fired for a *concrete* haystack type and a string needle. At that point of the pipeline a literal list of strings is still `vec[cell]` (104 + 49 of the 289 `in_array` sites of symfony-app: `needle=string hay=vec[cell] concrete=0`), so the call fell through to the generic helper. Now: a literal list of int / string constants is rewritten BEFORE the concreteness test (it reads the literal's elements, not its type); when the haystack is not concrete yet the needle is taken as a cell (`$early`): its early `string` type can be null once inference settles (the first version declared the param `string` and the app died with `__mc_fuse_inarraylit_56(): Argument #1 ($__mc_n) must be of type string, null given`). A cell / unknown / union needle against a string list is a cell `===` against each literal. Case `in_array_literal` (string / int / mixed / null / float needles, loose and strict, a property-array foreach key, `getenv()` keys).
- **strtr** (`StringsExtra::strtr__bytes`, SHARED stdlib): the loop reads `\ord($string[$i])` and compares ints, `$out[$i] = $t[$c]` on a change; the one-byte-string temporaries and string compares are gone. Micro (12-byte key, 26-byte map, 1 M calls): 331 -> 90 ns. Tried and dropped: a SWAR `strtolower` shortcut for the A-Z / a-z pair (100 ns: the 26-byte literal compares cost what the loop saved); the floor of a three-string stdlib call here is ~70 ns, so a further cut needs a codegen builtin.
- **Dropped (no gain):** a borrowed read of a string cell at stdlib call sites (`str_starts_with`, ... : the same `BORROW_STR_FNS` set as the builtins, in `argVals`). A/B 9 633 -> 9 475 (noise); the callee's own prologue boxes the `string` parameter into a cell and calls `cell_arg_str` anyway (`php_str_starts_with` shows it in its own frame, 2 % of `/`), so the call site was not the cost. Open: why `str_starts_with`'s string parameters are cells in the whole-program build (its MIR in isolation is all `string`).

## 89. Round 49: stdlib->stdlib calls without null guard, FastServicesResetter, in-place string rc (2026-12-05, `spike/native-r49`)

Base = epic head `1c6e5e986`. symfony-app native, 1 worker, `wrk -t2 -c16 -d8s`, back-to-back, load 5-8.

- **Stdlib bodies take no null guard on calls to other stdlib functions** (`TypeCheck::nullArgsToInternal`, SHARED pass `src/Compile/Mir/Passes/TypeCheck.php`: a function owned by the stdlib (`LowerFromAst::$internalFns`, also `Class__method` bodies) is php's C calling C). A `string` param passed to `strlen`/`str_starts_with`/`strpos`/`strcmp` no longer boxes to a cell. User code calling stdlib with a nullable arg keeps the TypeError / deprecation path (test `stdlib_internal_string_params` vs php). Cumulative `/` 10 800 -> ~12 000 (+11 %).
- **FastServicesResetter** (`examples/symfony-app/src`, no vendor change). Stock `ServicesResetter` walks every `kernel.reset` id per request, building the kernel container lookup (`Container::make`, `Kernel::boot`) just to learn a service is uninitialized. The compiled container only gains instances, so initialized ids move from `$pending` to `$active`; per request only pending ids get an `initialized()` test, `$active` get the stock `resetOne` (lazy-object checks, `?method` optional methods, first throwable rethrown after all). Services built by a later request are picked up by the next reset. Difference from stock: reset order is first-seen order, not definition order. Test `resetter_pending_active`. `/` 12 000 -> 13 400 (+12 %).
- **In-place string rc in `CellRuntime::rc`** (non-check builds): a live heap string (`rc > 0` retain, `rc > 1` release; immortal -1, null, last release take the helper). +0.7 % (13 300-13 540 -> 13 600-13 750, ranges disjoint); kept, low risk. Gen1 of the bin/build chain differs from gen2 == gen3 only because the seed compiler lacks this rewrite.
- **Dropped: reference-box free list** (cf6eb287f, reverted). A/B with FSR in both: 13 368/13 567/13 605 vs 13 300/13 502/13 541 (-0.5 %, noise). Fresh `/` profile: libc malloc/free ~4.1 % of worker samples in total, ref boxes ~0.4 % (`__nrt_ref_free_c` 11 of 2 803); the ceiling is below noise and a per-process free list adds fork/fiber leak risk.
- **Dropped: native `strtr` fast path.** `strtr__bytes` is 2.3 % self (64/2 803 samples); a codegen builtin could save at most ~1.5 % for a new emitter plus a bootstrap pair. Test `strtr_bytes_map` stays (literal byte maps vs php).
- **Dropped: array dtor walk skip, retain/release pair removal in `Request::initialize` / `Sapi::contextSwitch` / `__closure_856`:** no general low-risk lowering found in this round.

Result `/` 11 040 -> 13 640 (+23.6 %), `/nope` 2 830 -> 3 070 (+8.5 %). Routes byte-identical to php `Kernel::handle`. Cold `-j 8` symfony-app: 114.9 s, 2.98 GB RSS (R48: 117.5 s, 2.95 GB).

## 90. Round 50: compile wall of symfony-app, two quadratics (2026-12-05, `spike/native-r50`)

Detail of gaps.md Round 50. New instrumentation (no behaviour): `MANTICORE_PHASE_TRACE=1` lines `native extern walk`, `native fixups`, `native reach walk`, `native inline built`, `native chunk hits done`; `NBE_TIME=1` prints a Gantt summary per forked loop (`native lowering gantt (workers busy=ms): ...`, `native inline loop gantt ...`: ms spent with k workers busy, the tail is the low-k time); `NBE_CHUNK_TRACE=1` (with `NBE_TIME=1`) prints each lowering chunk's wall in the parent.

- **`callableRound` row dedupe** (`LowerClosures`): `in_array($row, self::$methTab, true)` -> `isset(self::$methTabSeen[$c . "\0" . $m . "\0" . $th])`. Both `walk()` calls (the stdlib extern round and `reachable`) paid O(rows^2) array compares: 8 s + 7.7 s of one core -> 3 s + 3.9 s.
- **`Inline::chunkState` / the callee-set text**: `ksort($seen, SORT_STRING)` -> `ksort($seen)` (keys are callee symbols, never numeric strings, so the default byte order is the same; it takes the native `__mc_sort_assoc` path, not `uksort` + closure + per-byte `strcmp`): chunk keys 2.8 -> 1.3 s cold.
- Profiling recipe: `sample <pid> N -file f` at the moment a `stats:` line appears (`/usr/bin/grep` the log from the driver script); the `Sort by top of stack` table names the loop.
- Not changed, with numbers (gaps.md): lowering chunk split (workers 8 busy for 3.7 of 4.6 s), inline loop schedule (8 busy 24.8 of 25.2 s), EH leaves in the workers, MirFixups fusion.