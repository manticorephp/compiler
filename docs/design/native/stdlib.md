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
  raw) and checks the claim at entry, where php raises a param TypeError (`__mir_claim_check`; native
  `ArrayRuntime::CLAIM` from `Lower::claimChecks`); an unfloored param fed a cell array gets the typed copy, which raises
  at the copy (LLVM `trampCellArrayArg` / decellify; native checks the claim before `ArrayRuntime::TYPED`, which would
  otherwise coerce `'two'` to 0). A call that passes no cells pays nothing; a floored param pays one O(n) read-only walk
  per call (O(1) when the buffer is already hinted the claimed kind). The message is php's: `C::m(): Argument #1 ($xs)
  must be of type int, string given`. Monomorphize no longer clones around a claim. Ceilings: an untagged word with clear
  top 16 bits is accepted as a raw word (a CELL-stamped buffer may hold raw pointers: see the `array_unshift` repro
  below), so a `0.0` or denormal in a cell buffer passes an int claim; an object element is judged by tag, not class
  (`object given`); natively a runtime-built method name and a nested typed param (`array<int, int[]>`) fed cells at a
  direct site stay refusals. Found on the way: `array_unshift` on a by-ref `array &$sib` param the callee reassigned to
  an object list stores a raw pointer into the cell buffer (var_dump shows a float; the compiler's own
  `InferScans::refCallSite` has this shape): #776, repro `byref_param_assign_then_unshift_object`. Tests:
  `byref_array_param_dyn_trampoline`, `tramp_typed_array_args_conform`, `docblock_elem_claim_typeerror`, native
  `nat_docblock_elem_claim`. With both, the trigger tree self-builds to a byte-identical second generation in
  normal time (174 s; the plain tree 169-222 s on the same machine). The workaround shapes (the ob drain in
  `__nat_shutdown`, writers returning offsets, EhVerify ints) stay: they are no worse code.
- **Claim cost, and the abandoned no-floor attempt** (2026-11-20, `spike/native-sbug`). The entry check costs the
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
  reduced further than #776; the floor stays until such producers are fixed.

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
- **The `unknown` parity floor: studied, not landed.** EmitLlvm lowers `unknown` as a raw i64 word whose meaning each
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
