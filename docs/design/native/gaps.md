# Native backend: gap-closure plan

Status: plan (document only), 2026-11-17, `spike/native-backend` @ be793f2c. Sources: `backend.md`, `objects.md`,
`exceptions.md`, `cells.md`, `references.md` (as-built sections, ceilings, lead decisions) and the `reject(` /
`refuse(` sites in `src/Compile/Native/` (about 120). The inliner is a separate track: `inliner.md`.

Goal: the native backend replaces LLVM. The whole `tests/aot` corpus, then the self-host (`src/`), compile and
run through it. No LLVM pairing, ever. The runtime is LIR helpers or PHP (prelude / stdlib) compiled by this
backend; the only things linked are libc and the system libraries a program names. A construct the backend does
not cover is refused with the node named, never miscompiled, never falling back (`CompileCommand::runNative`).

Columns. **Now** = current behaviour (refuse = compile error naming the node; trap = runtime `brk`; wrong = silent
deviation). **Shared-MIR** = does the work touch files LLVM also reads (`Nodes.php`, `Ownership.php`,
`OwnershipFlow`, passes, `MemoryAbi`)? Rule: any such change must keep `dump-llvm-mir` / LLVM IR byte-identical (the
85-case IR diff used for `native-cell-prep`), or ship with a plan that says which LLVM output changes and why (a
bug fix gated on the AOT corpus). `none` = only `src/Compile/Native/**`, `prelude/`, runner. Sizes: S < 200 lines,
M 200-600, L > 600 (PHP lines in the backend plus tests).

## 0. What exists (one paragraph)

arm64 Mach-O only, whole program in one module, reachable-function walk from `__main`. Types int / bool / float /
string / array (vec, assoc, sparse; scalar, string, nested, cell elements) / object (final and inheriting classes,
CHA + compare chain + shape table dispatch, destructors) / cell (NaN-boxed; numeric, string, bool, null, array,
object atoms). Exceptions: `x28` pending register, try / catch / finally, raises with php messages. References:
steps 0-6 (by-ref params, module cells, `=&` over concrete kinds, element by-ref args, scoped foreach). Optimizer:
LocalOpt, Gcse, Licm, Sink, RangeScan, Dce. 81 `tests/native` cases green. Link = `cc obj -o out` (libc only).

## 1. Language and runtime surface (largest blocker for the corpus)

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| Stdlib / prelude linkage | `Lower::reachable` throws on `isExtern` / `ffiSymbol` functions; `lib/manticore_stdlib.o` is LLVM-built and must never be linked; builtin list is ~12 names (`strlen strtoupper str_repeat abs sqrt floor ceil count in_array array_key_exists implode array_sum memory_get_peak_usage intdiv`, `is_*`, `get_class`); every other call: `reject('builtin <name>')` | The front end must hand native the stdlib PHP BODIES, not the `.o.sig` externs: add a source-level stdlib mode (parse `src/Runtime/Stdlib/*.php` as part of the module for `--backend=native`, demand-pruned by the reachable walk, so unused functions cost nothing). Then native compiles `var_dump`, `print_r`, `round`, `sprintf`, `str_*`, `array_*`, `json_*` itself. Needs a policy for functions that are codegen builtins on LLVM (they have a PHP body by the BOOTSTRAP RULE, so the body is what native takes) | all language items below the stdlib uses (cells, refs, closures, static, generics, exceptions) | L (driver M, then a long tail per ext) | none if the body is loaded in `lower_module` for native only; touching the shared stdlib resolution path must leave LLVM output identical |
| Stdlib needs libc FFI | `#[Library]` / `ffiSymbol` refused | Native ELF/Mach-O undefined-symbol relocs already exist for libc; map `ffiSymbol` to an extern call with AAPCS64 (no varargs apart from printf-like, which need the Darwin variadic stack rule) | stdlib linkage | M | none |
| Builtin tail | `reject('builtin ' . $name)` | Rule: PHP body first (stdlib) and a native builtin only where it pays; hot set (`substr strpos str_contains ord chr min max round number_format sprintf`) as LIR helpers after the generic path works | stdlib linkage | M per batch | none |
| printf / sprintf / number formatting | none; float to string exists (own ftoa, `backend.md`) | PHP body of `sprintf` through the stdlib route; `printf` family needs a variadic-safe by-value pack (arrays), no libc `printf` | stdlib linkage, arrays of cells | M | none |
| Closures | `isGenerator` refused; `Closure_` / `Invoke_` unsupported node; by-ref capture refused | Closures as objects (objects step 8): env struct, `calli` through a function-pointer slot, `static fn`, `$this` binding, `Closure::fromCallable`, first-class callable syntax, by-value capture with retain | objects slices 1-4 (done), cells | L | none; `InlineClosures` already runs in shared MIR (must stay) |
| Callable strings / arrays, `call_user_func`, `array_map` family | refuse (no callable value) | Callable cell atom + `__nrt_call_dyn` trampoline (arity-checked), `array_map` etc. via stdlib bodies | closures, cells | M | none |
| Generators | **done (M8b, `generators.md`)**; was: whole function refused | No MIR lowering: generators are lowered inside EmitLlvm (`EmitLlvmGenerator`, `GeneratorContext`); native needs its own frame-in-heap state machine + resume op; `yield from`, `->send`, `->throw`, `finally` in a generator (exceptions step 9) | closures, objects, exceptions step 9 | L | none if native lowers it itself; a shared MIR state-machine pass would change LLVM IR |
| Fibers / async engine | **fibers done (M8a part 1, `fibers.md`)**; **async engine compiles and runs (M8a part 2, `async.md`)** | Stack switch (arm64 context swap in LIR asm helper), `x28` zeroing per fiber (exceptions §9), scheduler, `src/Runtime/Async` compiled by native, epoll/kqueue FFI | generators or independent, FFI, ELF | L | none |
| Static locals, `static` props, class constants | static props: constant defaults only, plain word, cell-typed refused; static locals with cell type refused | Static-prop init function for non-constant defaults, cell static props (own gap in section 2), static prop refs (section 3) | cells, refs step 4 | M | none |
| Objects: remaining | clone, enums, `__toString`, `__get/__set/__call/__invoke`, hooks, readonly guards, union / `array` / cell / mixed props, uninitialized typed-prop read (reads 0), dynamic props / bag, `#[Struct]`, arrays of objects, `$o?->`, `match` producing objects, `static::` in generic bodies, `extends Exception` user classes (check against as-built), reflection: all refused | Objects slices 7-8 (clone, `__clone`, enums as erased singletons, magic methods through `calli`), property-slot kind `c` (cell props done in C4; union props follow), `ArrayObject`-style bag later, uninit-prop `Error`, readonly `Error` | cells (done), exceptions (done) | L | `ReflectAnalysis` gate untouched; none otherwise |
| Interfaces: Countable / ArrayAccess / IteratorAggregate / Stringable, `foreach` over objects | refuse (foreach over non-array) | Iterator protocol lowering (CHA call of `current/next/valid/key`), `Traversable` generator path | generators, objects slice 7 | M | none |
| Namespaces, includes, `require`, autoload | front end resolves at compile time | verify only (front end is shared); runtime `include` of unknown files stays unsupported as on LLVM | - | S | none |
| Heredoc / string interpolation / `match` / `switch` / `list()` / spread / named args / nullsafe / `goto` | partially in front end MIR; `Match_` over objects refused, `Switch_` over string unknown | Audit sweep: run each node kind through the refusal list; add the missing lowerings. Output is a table of node kinds with a case each | - | M | none |
| String functions on offsets | `$s[0]`, string offsets, `$s[-1]` unsupported | `strat` LIR helper, write form `$s[i] = 'x'` (COW) | - | S | none |

## 2. Cells (cells.md: C1-C4 done; M1 done on spike/native-m1, see "M1 cell closure: as built": every row below except the `Box_` sinks and the cell-into-typed-slot table is closed or has its ceiling listed there)

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| C5 `int\|float` return narrowing, overflow | `typedResult` reads a fresh cell back with `(float)` / `(int)`, then drops it; an `int` function returning a float cell is accepted wrong on LLVM, native follows php for what it lowers | A float-returning helper variant; overflow-to-float for `+ - *` result typed `int\|float`; narrowing at return with php's TypeError | C1 (done) | S | none (reads `Type::$numericAtoms` only) |
| C6 inline float fast path, float boxing | Float boxing is the call `__nrt_box_f`; no inline float arm (`__nrt_arith_n` call); the `int\|float` accumulator bench is 35% behind -O2 | Inline float box (NaN-box check: a double that is not a canonical NaN IS its own cell word, so box = `fmov`; BIGINT/tag arms only for the NaN patterns), inline two-float and int/float arith, `fcmp` compare arm | C1 | M | none |
| C7 `++` / `--` on cells | refused | Inline INT arm with overflow check + helper for float / string-increment (`"a"++ = "b"`, `"Az"`, `"zz"`) / null (`null++ = 1`, `null-- = null`) | C1 | S | none |
| `?:` on cells | refused | Truthiness of the cell + select, owned result arms (retain by `Ownership` predicate) | C2 | S | none |
| `??` on a cell element, `??` on cell | refused | `isset`-style probe on a cell-typed base returning cell or default; typed element read of a missing key without the warn | cell-typed array base | S | none |
| Cell static props / static locals | refused | Static slot of kind `c` in `__DATA,__data` (drop at shutdown not needed); ref-box variant joins refs step 8 | objects slice 2 (done) | S | none |
| Cell-typed array base read / write (erased arrays) | refused | `ArrayAccess_` / `StoreElement` where the base is a cell: runtime tag test for array atom, string offset, ArrayAccess object (calls offsetGet), null autovivify on write, scalar `Error`s | C4, objects `__call`-like dispatch | M | none |
| `array + array` union | traps | `__nrt_array_union` over the unified layout (vec/assoc, keep left) | arrays | S | none |
| `array == / === / <=>` between distinct arrays | traps | Element-wise compare helper (count first, key order for `===`, uncomparable for `<`) incl. cell elements | arrays, C2 | M | none |
| Object ordering, object vs string compare, `==` of distinct objects | traps | Same-class property-wise compare helper, `uncomparable` rule, object `==` string via `__toString` | objects slice 7 | M | none |
| `__toString` dispatch for object cells | refuses any program with a class that has `__toString` that stringifies a cell | `nrt_cell_str` obj arm: `calli` the descriptor's `__toString` slot, result string co-owned, exceptions propagate | objects slice 7 | S | none |
| BIGINT in arena literals | Boxes inside an arena-allocated literal leak (arena arrays never freed) | Either mint BIGINT boxes as immortal in arena mode or free-list them with the arena reset; test `leak_cell_bigint` in arena loop | arena | S | none |
| "called in F on line N" for method boundary TypeErrors | Method calls lack the suffix (line not threaded through `callMethod`) | Thread the call-site line (const) through `callMethod`; free function path already has it | exceptions step 8 (line numbers) | S | none |
| Remaining `Box_` sites | M7 (cells.md "M7 sink boxes: as built"): numeric `+ - *` operands, return, cell property / static store, element / literal entry, ternary / match arms are `Box_` with a planned `retain`. Still emitter boxes: call arg into a cell param, local box-back, by-ref boxes, generator / closure-ABI returns, static locals, read-only helper operands | Per sink class: add `Box_` to MIR, plan ownership (`Ownership::boxMints`), keep LLVM IR byte-identical. Each class closes a silent-leak/double-free risk on the native side and removes duplicated rules | none (this is a shared change) | M per 2-3 classes; L total | YES: `Nodes.php`, `MaterializeBoxes`, EmitLlvm lowering of the new node. IR diff gate per class (cells.md prep table) |
| `numericCell` atom consumers | atoms computed; native uses `__nrt_arith_n` only | Use atoms to skip null/bool arms in `++`, compare, truthiness | C5-C7 | S | none |
| Cell params with float values into `int` etc. | coercion implemented per #721-#722; out-of-range / NaN / null refused | Complete table (null into non-nullable = TypeError; `1e30` into int = TypeError) | C2 | S | none |
| LLVM-path bugs seen | `/ %` with non-numeric cells, `-"abc"`, etc. wrong on LLVM | Not native work; repro + issues (`bug tracking` rule), so the corpus oracle is php, not LLVM | - | S | none |

## 3. References (references.md: steps 0-6 done)

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| Step 7: REF cells (`a_ref_box*`, `cell(REF, box)` atom), `cell_drop` / copy-unwrap arms, `__nrt_ref_shared` | refused ("reference box of", "ref_cell of") | REF atom in cells (nibble 9 reserved), box holding a cell, deref on read (`cell_unref`), store-through on write, copy unwrap on `$b = $a` of a ref'd element | C1 + C4 (done), step 0d (done, be793f2c) | L | none planned (0d already landed: Fixes #720, #72) |
| `$y = &$x` where `$x` is a cell (alias between plain locals typed `cell` by `LocalSlots::aliasBoxNames`) | refused (`ref_rel_c`) | Box that can hold a cell; rebind op | step 7 | M | none |
| Element references `&$a[$k]`, `RefAddr_` / `RefCell_` on elements | refused | Promote the element slot to a REF cell in place (copy-on-write interplay: a ref'd element survives array copy shared) | step 7 | M | none (0d done) |
| Property references `&$o->p`, by-ref arg of a property | refused | Slot address for transient; stored / bound -> REF cell in the property slot, clone shares | step 7, objects | M | none |
| Kept by-ref params (`return $p`, `$refKept`), by-ref method returns | refused | `Param::$refKept` fact (step 0, landed), box retained past the call | step 0 (done) | M | done in step 0 (IR byte-identical); Monomorphize clones must copy `refKept` |
| `&...$xs`, ref spread | refused | Array of REF cells at call; per-element box | step 7, closures | M | none |
| By-ref closure captures `use (&$x)` | refused ("by-ref closure capture (closures, step 9)") | Env slot holds box pointer | closures, step 7 | M | none |
| Non-scoped by-ref foreach (bound per element, key by ref, over borrowed) | refused ("by-ref foreach over borrowed", "by-ref foreach subject") | Per-element REF promotion; copy unwrap at loop end | step 7 | M | none |
| By-ref args to methods / constructors | refused ("by-ref argument to") | Same S/A rules through `callMethod`; virtual dispatch arms must agree on by-ref-ness (already checked for signature equality) | step 3-6 (done), objects | S-M | none |
| Static props on the box layout | plain 8-byte word | Move onto `RefRuntime` box layout (`MemoryAbi::REF_RC_STATIC`) so `&A::$x` and `global` agree | objects slice 2, step 4 | S | `LowerObjects::globalSym` only |
| `VecCopyOnAssign` does not count a by-ref foreach as a mutation | refused for by-value array params | Count it as a mutation (copy on entry) | - | S | YES: changes LLVM IR for those programs (correct output change). Needs a plan + AOT corpus gate |
| `unset` of a module cell in main scope, array + its element by ref in one call, `$a[] = &$x` | refused | Per-form lowering after step 7 | step 7 | S each | none |
| Lazy box allocation | boxes allocated eagerly for every local named by `&` | Allocate on first `&` (frame slot first, promote), needed so hot loops with a rare by-ref path stay unboxed | steps 5-7 | M | none (RefPlan) |
| Step 10: `box_drop` in exceptional pads (`ref_exc`) | per exceptions step 4 | Test cases `ref_exc` pass today for concrete kinds; extend to REF cells | step 7 | S | none |

## 4. Exceptions (exceptions.md: steps 1-8 done; rows below closed by step 8 except where its ceilings say)

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| Object release that may throw (destructor) | `__nrt_obj_release` judged nothrow (its `calli` has no target list); a throwing `__destruct` leaves `x28` set unchecked | Target-list for the drop-fn `calli` (all dtors CHA), mark may-throw only when a dtor can throw; bracket the release: save pending, run, `chkexc`, merge (php: exception thrown from dtor replaces / chains) | objects slice 6 (done) | M | none |
| Line / file / trace on exception objects | defaults (0 / ""), `getLine()` etc. wrong, uncaught message lacks the php "in F:L" and stack trace | Const line at each `Throw_` / raise helper call (MIR nodes carry lines? verify, else a shared-MIR add), file table, trace array built lazily from a shadow-frame stack or omitted with a documented difference (the Zend oracle prints traces: difftest compares stdout, uncaught goes to stderr, so a coarse trace may do) | objects, strings | M | possibly: line on `Throw_` / `New_` nodes if not already present (check `Node::$line`) |
| `set_exception_handler`, `set_error_handler`, `restore_*` | unsupported | Handler slot in data; `__nrt_uncaught` calls it; error handler is moot (no warnings by project rule) | closures (callable) | S | none |
| `NBE_EH_ASSERT` names the callee | bare `brk` | Emit `brk` with a per-site immediate + a table callee name, or call `__nrt_eh_assert(name)` that prints and traps (matches LLVM `EH ASSERT: exception set after nothrow call to @f`) | - | S | none |
| `previous` chaining, `getPrevious`, `getTraceAsString`, `__toString` of throwable | verify against as-built (step 8 item) | `__nrt_exc_chain` | line/trace | S | none |
| throw-in-finally while pending | rejected | Chain rule (php replaces and chains the pending as previous) | step 6 | S | none |
| Finally chaining ("`__mc_finally_chain` not compiled") | `reject` | Compile the prelude function natively (needs stdlib/prelude linkage for prelude PHP) | prelude route | S | none |
| Generators / fibers / FFI trampolines | n/a | exceptions step 9, per feature | those | per feature | none |
| `exit()` / `die`, shutdown functions, `register_shutdown_function` | verify | Run shutdown handlers + dtor sweep in php order | closures | S | none |

## 5. Arrays and strings (backend.md ceilings)

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| Missing key read | returns 0 (php: warn -> by project rule an exception? decision needed; LLVM returns the same default) | Follow whatever LLVM does for parity, then adopt the project "throw where Zend warns" decision as one change in both | decision | S | LLVM too |
| `unset` of string / array element leaks the removed value | leak (LLVM parity) | Drop on unset; element read is a borrow, so unset must know it owns the slot | - | S | none |
| Immortal literal tables, `[]` singleton | literals rebuilt per evaluation | `__DATA,__const` literal arrays with immortal rc; shared empty singleton (native-only NULL encoding is decided: keep) | ObjectWriter (exists) | M | none |
| Internal pointer (`current next reset end key each`), `array_walk` by ref | unsupported | PHP bodies via stdlib + per-array position word (MemoryAbi has one?) verify | stdlib route | S | none |
| Object / closure elements, arrays of objects | refused | Element kind `o` with retain / release flavor `obj` in the array dtor walk and copy walk | objects, ArrayRuntime hint nibble | M | none |
| Nested writes with computed keys, `f()[0]`, `??` / `isset` on a fresh array temp | refused | Evaluate the key once into a vreg, write path re-walks with the saved key; fresh temps materialize then drop | arrays | S | none |
| Local with one value class per function (foreach `$v` reused for int and float arrays) | refused | MIR already splits locals by type? If not, SSA-like rename in `LowerArrays` for foreach vars | - | S | none |
| Loose `in_array` over strings, `implode` of non-string | not lowered | stdlib bodies | stdlib route | S | none |
| `array_*` / `str_*` / `sort` family | absent | Stdlib route. `sort` / `usort` need a stable merge in PHP (as stdlib has), closures for `usort` | stdlib route, closures | L | none |
| Sparse / hash performance, string keys | exists (assoc, sparse) | Measure on corpus; tune later | - | S | none |
| Memory modes | hybrid (arena) only; `MemoryMode::RC` leaks on both backends | Keep hybrid; file the RC leak as an issue + repro (open problem in backend.md) | - | S | none |
| Arena allocation in a loop without a reset ("arena allocation in a loop / foreach without a reset" rejects) | refuse | Fall back to rc kind for that node (the plan from `ArenaContext`), or lift the restriction by freeing at scope exit | arena | M | possibly (ApplyMemoryMode verdict): avoid; handle native-side |

## 6. Performance (not correctness, but part of "replacement")

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| Object allocation | **done (M11)**: size-class pool in LIR, inline alloc / release fast paths, `NBE_POOL_POISON=1`; vector / list rows ahead of -O2 (objects.md M11). Instance template measured not worth it; strings / arrays stay on malloc / realloc | Pool allocator in LIR (MemoryAbi size classes), instance template memcpy, inline rc retain / release fast path (`ldr; add; str`; slow path call), `cell_retain` inline tag test | objects (done) | M | none (MemoryAbi pool constants only read; no layout change) |
| Inliner | `inliner.md` (other agent) | one track; unlocks `LocalOpt` across calls, removes the `fib` call-bound gap | - | M-L | none expected (works on LIR or on shared MIR copy; decided in `inliner.md`) |
| Tail-call-to-loop, `csel` if-conversion, divisibility trick, loop alignment, value ranges, reassociation | not done (backend.md ceilings) | Per measured need | inliner | M each | none |
| Float params in `d0-d7` pay `fmov`; no float hints | open | Hints in `RangeScan` | - | S | none |
| ftoa slow path (tens of microseconds for tiny / huge floats) | open | Ryu-printf table | - | M | none |

## 7. Targets and build system

| gap | now | needed | depends on | size | shared-MIR |
|---|---|---|---|---|---|
| ELF arm64 + Linux | Mach-O only; `peak` uses Darwin `ru_maxrss`; syscall / errno / libc symbol names differ (`__errno_location`, `stdout`) | `ElfWriter` (relocatable `.o`: sections, symtab, `R_AARCH64_CALL26`, `ADR_PREL_PG_HI21` / `ADD_ABS_LO12_NC`, `ABS64` for data), cc link on Linux, `getrusage` unit fix, Linux libc names behind one table; Linux is the target that must be green (AGENTS.md principle 3) | none; Isel text fixtures | L | none |
| x86_64 | **done (M14, `amd64.md`)**: X64 Isel / Encoder / AsmText, SysV, r15, Mach-O + ELF relocs through `Target`; tests/native 136/136 on Rosetta and Linux amd64 (glibc PIE / static-pie, musl) | Second Isel + Encoder + AsmText + calling convention (SysV), `RangeScan` register sets; LIR is already target-neutral except the `x28` pending register (map to a callee-saved GPR, `r15`) | ELF | L (largest single item) | none |
| Compile cache / `-j` | Single module, no object cache, single thread; native is already ~3x faster to compile than -O2 | Split by function group (stable partition by reachable-closure hash), per-part `.o`, cache key = part hash + compiler version, `-j` fork per part (same scheme as shared generics, `docs/design/shared-generics.md`), linker coalesces `linkonce`-style duplicates (needs weak symbols in the writer) | stdlib linkage (parts), writers | M-L | `ShareSplit` is shared; reuse only, no change |
| Debug info / backtraces / `-g` | **done (M16, `debuginfo.md`)**: PHP symbol names, DWARF 5 line tables + `.debug_info` (subprograms, inlined ranges with `-g`), `.eh_frame` / compact unwind, crash backtrace, `NBE_CHECK`, frames of any size | variables / types in DWARF | exceptions line/trace, inliner | — | none |
| Self-host through native | the compiler's own `src/` uses everything above plus `Manticore\Ds`, FFI attributes, `preg_*` (PCRE2 linked) | Final integration: build the pinned-release compiler's output through native; fixpoint gen2 == gen3 binary-identical | all | L (integration) | none; BOOTSTRAP rules unchanged |
| `tests/native` runner on Linux, difftest for native | macOS-only runner | Make `tests/native/run.sh` target-aware; add `--backend=native` to `tests/aot/run.sh` (env switch) | ELF | S | none |

## 8. Ordered roadmap

Tracks: A language (cells / refs / exceptions finish), B stdlib route, C objects / closures / generators, D targets,
E performance, I inliner (`inliner.md`). Milestones list what must be green at the end; the user runs the gates.
"||" = may run in parallel (disjoint files).

- **M1 Cell closure (A).** C5, C6, C7, `?:`, `??` on cells, cell static props, array union and array compare,
  object ordering / compare, `__toString` for cells, BIGINT arena fix, "called in" suffix. Files: `LowerCells`,
  `CellRuntime`, `ArrayRuntime`. No shared MIR. || with M2, M3, I.
- **M2 Stdlib from source (B).** Front-end mode loading stdlib PHP bodies into the native module; first targets
  `var_dump`, `print_r`, `round`, `number_format`, `sprintf`, `str_*`, `array_*`; `reject('builtin ...')` becomes
  the rare path. Files: `lower_module` for native + `Lower` builtin list, driver. This is the single biggest
  corpus unlock; start with a spike on `var_dump` to learn what it needs. || with M1, M3.
- **M3 Exceptions step 8 (A).** Dtor-throw bracket, line / file, trace, `set_exception_handler`, `EH_ASSERT` naming,
  finally chain via prelude. Files: `LowerExceptions`, `Runtime`, `ObjectRuntime`. || with M1, M2 (line threading is
  also what M1's "called in" needs: do it first inside M3, M1 takes it after).
- **M4 Objects remainder (C).** Clone, enums, magic methods, `__invoke`, hooks, readonly, uninit props, union props,
  arrays of objects, iterator protocol. Needs M1 (object compare) and M3 (readonly / uninit errors). `LowerObjects`.
  **Status (2026-11-18, `spike/native-m4`): done** — printers with `(array)` views, recursion markers and php handles;
  clone / `__clone`; enums as ordinals + case singletons, `match`, `switch`; magic methods; readonly / uninit errors;
  hooks; arrays of objects; Iterator / IteratorAggregate / Countable / ArrayAccess; null-receiver Errors. As built and
  ceilings: objects.md "As built, M4". Open: cell receivers (property / method on a `mixed`), clone-with, `__debugInfo`
  in print_r, typed enum arrays boxed into cells (a one-level array: done, objects.md "IO residue round 2").
- **M5 Closures and callables (C).** Closure objects, by-value capture, callable atoms, `array_map` family through
  M2's stdlib, first-class callables. Unlocks most stdlib and the compiler's own `src/`. After M2, M4.
  **Status (2026-11-18, `spike/native-m5`): done** — closures as pooled objects (class `Closure`, captures in words,
  drop fn), direct calls of known closures, thunks + `__nat_call_dyn` for every other callable (cells, function names,
  `'C::m'`, `[$o, 'm']`, `[C::class, 'm']`, `__invoke`), `is_callable`, the callback stdlib, closure exception
  handlers, member access / ArrayAccess / foreach on cell receivers, the four M4 leftovers. As built and ceilings:
  `closures.md`. **M5b (2026-11-18, `spike/native-m5b`): done** — stack-passed arguments (any arity), argv thunks,
  spread / named arguments to callables, `preg_*` (PCRE2 over FFI, libraries linked), `exit()` /
  `register_shutdown_function`, `Closure::bind` / `bindTo` / `call`, variadic thunks, computed method names,
  typed-array boundaries, `iterator_to_array`, php 8.4 closure printing and names (by-ref captures and by-ref thunks: M6.9). Open:
  rebinding to another `$this` class, generators (M8).
- **M4b Object refusals (C)** — `spike/native-objx`, 2026-11-19: **done** (bind to another class: second round below). Dynamic
  properties on the LLVM bag layout (stdClass, `#[AllowDynamicProperties]`, granted classes via the shared
  `DynPropBags`, `(object)` casts, `$o->$name`, views / json / printers / foreach / clone), reflection over the LLVM
  `RMETA_*` records (demand-gated, static registry, boxing wrappers for typed factories), `class_exists` & co.,
  Countable / ArrayAccess objects in cells, HashContext (worked once the uninit arms of `.sig`-only classes stopped
  being walked). As built and ceilings: objects.md "As built: dynamic properties, reflection, cell ArrayAccess".
  **Second round (2026-11-19, `spike/native-obj2`)**: json_decode is php's scanner (the stdlib parser both backends
  share for the non-inline path), `new $cls` over the registry's constructor trampolines, bind / bindTo / call to an
  unrelated class (rebound closures dispatch `$this` members on the run-time class: done natively over the cell
  arms instead of the shared retyping pass), `function_exists` / `instanceof` / `is_a` of run-time names, scope-filtered
  `foreach` over objects, `$o->$name` with `__get` / `__set`, closure reflection. As built and ceilings: objects.md
  "As built: second object round" (object sample 150 → 185 pass).
  **Third round (2026-11-20, `spike/native-obj3`)**: `?string` null in object views, integer property names as
  strings to `foreach` / `var_export` (#770, both backends), a cell null into `?C` parameters / returns / properties,
  dispatch over trailing optional parameters (the SPL `hasChildren`), the func_get_args channel (LLVM layout; plus a
  shared fix: a variadic parameter is the tail of `func_get_args()`), hooked properties in get_object_vars / foreach /
  json (`nrt_hview`; shared: the stdlib json body encodes public properties only), `get_defined_functions()` with the
  source-compiled stdlib as internal. As built and ceilings: objects.md "As built: third object round" (object sample 185 → 193 pass, wrong 12 → 9).
  **Fourth round (2026-11-20, `spike/native-obj4`)**: json_encode of backed / pure enums and the date classes natively
  (enum cells are UnitEnum / BackedEnum to `instanceof`; shared: DateTimeZone / DateInterval json, stdlib recursion error),
  get_object_vars inside a class without run-time `is_a` (front end passes the related classes, both backends), func_get_args
  surplus through dispatch / cell receivers / counting trampolines (shared: spread trampolines, fixes #713), per-target
  omitted defaults in dispatch, untyped no-return trampolines, #772 (both backends). As built and ceilings: objects.md
  "As built: fourth object round" (object sample 193 → 201 pass, wrong 11 → 8).
  **Fifth round (2026-11-20, `spike/native-obj5`)**: reflection doc tables natively (plain unserialize), `__call` through
  callables, trace frames through dynamic-call / generator / fiber hops, sibling-scope get_object_vars, per-arm func-args
  surplus, thunks evaluating non-constant defaults, json_encode UTF-8 validation; IO residue 164 → 175 of 183
  (objects.md "As built: fifth object round", async.md §8).
- **M6 References finish (A).** Step 7, 8, 9, lazy boxes,
  by-ref method args, static props on box layout, `VecCopyOnAssign` fix. After M1 (C4 cells) and M5 (closure
  capture). The only milestone with LLVM-output impact: plan in `references-m6-plan.md` (2026-11-18).
  **Status (2026-11-18, `spike/native-m6`): M6.1–M6.5 done** (by-ref method / ctor / static args and by-ref method
  returns, static props on the box layout, `refKept` on clones (LLVM IR identical), `VecCopyOnAssign` counts references
  (LLVM IR: 109 predicted cases), boxes of cells); reference-named tally 34 → 42 pass. **M6.10 done (2026-11-19, `spike/native-m6b`)**: cell → typed by-ref argument conversion, widened by-value params; tally 44 → 58 pass. **M6.6, M6.7, M6.8 done (2026-11-19, `spike/native-m66`)**: REF cells (element / property references, `[&$x]`, deref on read, store-through, copy unwrap), bound-per-element by-ref foreach, kept by-ref params, property by-ref args and references to untyped properties; the enum-singleton over-release fixed first (NBE_CHECK suite green). **M6.9 done (2026-11-19, `spike/native-m69`)**: `use (&$x)` (locals, globals, statics, by-ref params; outliving the frame; bind), thunks of by-ref signatures (REF cell arguments bind, a value raises php's warning as an Error), spreads into by-ref params, `&...$xs`, by-ref args through cell receivers; reference-named tally 93 → 112 pass, closure-named 72 → 91. **M6 finish (2026-11-19, `spike/native-m6r`)**: typed-property references with php's TypeError (type sources per box), by-ref generators, element writes / by-ref foreach / element references over property, static, cell and pack subjects, `in_array` / `max` / `min` over cell arrays, front-end typing of omitted by-ref defaults, closure by-ref array params and cell-slot aliases; M6.11 measured and dropped; reference-named tally 112 → 176 pass (merged with the async branch; 147 before it); wrong 1 → 3 (the two new are spread cases wrong on the async branch alone). **M6 residue (2026-11-19, `spike/native-m6z`)**: nested element writes through cell levels, element refs of array properties (front end promotes them, both backends), property-of-property by-ref args, by-ref returns of property / element slots, reference-keeping spreads, var_dump `&`, run-time by-ref binding of dynamic calls (decision-4 refusal removed), typed refs of bare `array` props / globals / increment overflow / lossy float→int (plan §12). **M6 last residue (2026-11-19, `spike/native-m6y`)**: union / enum typed-property references, `unset($c['a']['b'])` through cell levels, dynamic by-ref args of box-less by-ref params / foreach variables, a fractional float into a typed int property / return throws (shared), Monomorphize clone dimensions kept by the call-site scan (shared), `#[TypeDef]` values (plan §13). **§13 still-open closed (2026-11-19, `spike/native-m6x`)**: kept dynamic by-ref targets alias the variable, exception-edge write-back, php's int-sink coercion with php's messages (shared), false / true / iterable / DNF typed-ref arms, retype through by-ref closures (shared ref-cell holds; plan §14). **§14 still-open closed (2026-11-20, `spike/native-m6y` round 4)**: foreach variables and string-named callees retyped through dynamic by-ref targets (shared ref-cell holds, loop variables rebound), sound exception-edge write-back (retype TypeError chained over the pending exception), LLVM cell float into an int sink (#721, #743), nested unset with computed keys and ArrayAccess levels (plan §15). **§15 still-open closed (2026-11-20, `spike/native-m6z` round 5)**: box-less by-ref params and raw elements retyped through dynamic by-ref targets (shared: storing params / cell-channel elements, no TypeError left), array callables of instance methods (shared slot union; native discarded-conditional lowering), nested unset: overloaded-element notice thrown, scalar / string levels with php's messages, typed object levels (native), LLVM level guards and offsetGet chains (#771; plan §16). **§16 tail + residue (2026-11-20, `spike/native-res`)**: LLVM nested unset tests the integer lead of a run-time key into a string level and routes computed keys through the level guards; native `??` over array elements; the shared front end types a recursion inside an expression / mutual recursion from the other returns and keeps a ternary-guarded name its pre-arm type; native `abs` of a cell and by a runtime-built name, `__call` / `__callStatic` behind callable arrays, `@$s[$i]` (plan §17, stdlib.md §12). **`unknown` residue (2026-11-20, `spike/native-unk`)**: unknown by-value params / by-ref bare `array` params / untyped properties typed natively before the last inference (returns, joins, call nodes agree); shared: erased `array_pop`, static `[]` element join, Monomorphize re-specializes stale closure keys; `unknown` refusals 156 → 38, compiled 2158 → 2247 (stdlib.md §13). **#776 (2026-11-21, `spike/native-776`)**: a by-ref array param reassigned in the callee is typed by the cell buffer its store builds (shared front end; native cellifies at that store), so later mutators stop writing raw words into cell buffers; the docblock claim check is strict for CELL-stamped buffers on both backends (`0.0` / denormal gap closed; stdlib.md §11). **Null-array round (2026-11-21, `spike/native-nul`)**: null in array slots kept as cells (null-array locals, array-of-array pops, `?array` properties with the hint checked), inaccessible property stores raise / go through `__set` / `__get`, dynamic by-ref sends box a borrowed by-value param, enum defaults in parameter-default factories; shared: no by-ref widening into a Monomorphize clone (stdlib.md §15). Open: string-offset-cast warning; native null in a static `?array` / a `?? null` into an array local (refused); `method_call : unknown` on erased receivers; by-ref out arrays (`#[RefOut]` bare `array`), REF-cell args through borrowed trampoline arrays (stdlib.md §13 residue).
- **M7 Remaining `Box_` sites (shared MIR).** One PR per 2-3 sink classes, IR byte-identical per class. Can start any
  time after M1; do it before M6 if M6's boxes need planned ownership. Files: `Nodes.php`, `MaterializeBoxes`,
  `OwnershipFlow`, EmitLlvm. Not parallel with M6 (same ownership code).
  **Status (2026-11-18, `spike/native-m7`): 7 sink classes done** (return, property, static property, element,
  literal entry, ternary arm, match arm), LLVM IR byte-identical over all 2896 `tests/aot` cases per commit. Open:
  call args into cell params, local box-back, by-ref boxes (M6), generator / closure-ABI returns, static locals;
  the LLVM sinks still decide their retain with emitter-only inputs (cells.md "M7 sink boxes: as built").
- **M8 Generators, fibers, async (C)** — split 2026-11-18 into two parallel tracks (different files):
  - **M8a Fibers + async.** Stack switch as a machine-code helper (arm64 / x86_64: callee-saved + sp, zero the
    pending-exception register per fiber, exceptions §9), mmap'd stacks with a guard page (M16 probes), unwind and
    crash trace across fiber stacks; `prelude/fiber.php` compiled as-is. Async = compile `prelude/async.php` +
    `io_poll.php` natively (scheduler over Fiber, kqueue / epoll via FFI) and close refusals; no new machinery.
    After M6.
    **Status (2026-11-19, `spike/native-m8a`): part 1 (fibers) done** — `nrt_fiber_jump` / `nrt_fiber_start` as
    machine code for both architectures and object formats (x28 / r15 zeroed per switch, CFI with an undefined return
    address at the stack base), mmap'd stacks with a 16 KB guard (pooled, 1 MiB / `MANTICORE_FIBER_STACK`), per-fiber
    arena and shadow-stack state; `\Fiber` / FiberError per php 8.5 in prelude/native/fiber.php (messages, exceptions
    both ways, destruction of a suspended fiber unwinding finally bodies past every catch, nested fibers, generators
    either side, crash trace to the stack base). As built and ceilings: `fibers.md`.
    **Part 2 (async), 2026-11-19, `spike/native-async`:** prelude/async.php, io_poll.php (kqueue on Darwin, epoll on
    Linux), pcntl and the stdlib stream / socket / offload code compile natively; builtins getenv / putenv / environ,
    errno per OS, libc stdio handles in program order, clock, argv, pow, intval base, is_a; FFI variadics, cell
    arguments, weak bindings per target; the blocking-offload pthread worker as LIR; SIGPIPE ignored at start;
    braced-namespace prelude demand; OS constants of a cross compile; cell receivers / mixed-kind locals.
    Refusal tallies and residue: `async.md` §8.
  - **M8b Generators.** Heap frame + resume-function state machine in LIR (the LLVM path's design, `EmitLlvmGenerator`
    / `GeneratorContext`), only values live across `yield` kept in frame words. `send` / `throw` / `getReturn`,
    keys, `yield from` (array, generator, Traversable), try / finally across yield, destruction of an unfinished
    generator, generator methods / closures. By-ref generators: M6 finish (`generators.md`). Chosen over
    generators-on-fibers: one stack per generator is too costly for corpus code that creates thousands.
    **Status (2026-11-18, `spike/native-m8b`): done** — generators as pooled objects of class `Generator` (one
    descriptor per generator function), a creator plus a resume function per generator, values live across a yield in
    frame words chosen by LIR liveness; php's protocol and Errors in prelude/native/generators.php; send / throw /
    getReturn / rewind, keys, `yield from` (arrays, generators, Traversable), try / catch / finally across yield,
    destruction running finally bodies, methods / static / closures / arrow fns, foreach, iterator_to_array, cells.
    As built and ceilings: `generators.md`. By-reference generators, parameters and foreach: built in M6 finish (`generators.md`).
- **M9 Corpus pass #1 (milestone gate): `tests/aot` -k subsets by area pass natively** (strings, arrays, objects,
  cells, exceptions; no generators / async yet). Add `--backend=native` to the AOT runner now; refusals are the
  worklist (sorted by frequency, `reject` message as the key). After M1-M5.
- **M10 ELF arm64 (D).** Writer + Linux libc table; independent of M1-M9 for code (new files), so it may start
  at once (`||` with everything): it only needs a stable LIR. The Linux gate is the one that counts for `src/Runtime`.
  Finish before M9's gate is called green on Linux.
- **M11 Performance (E).** Pool allocator, inline rc, instance template; inliner results; float hints. `||` after M4.
  **Status (2026-11-18):** pool allocator, inline obj / arr release, poison mode done (objects.md and inliner.md
  "M11"); bench sources in `tests/native/bench/`. Open: float hints (§6), string / array pooling if a row needs it.
- **M12 Compile cache / `-j` (D).** After M2 (stdlib parts exist). Writer must support weak symbols.
  **Status (2026-11-18, `spike/native-m12`): done** — as built: `cache.md`. **M12b (2026-11-19, `spike/native-m12b`): one front-end round** for every `tests/native` case, cold (routing registry `Compile\Native\Routes`, `NBE_ROUNDS=1` assertion, `cache.md` §9). Measured first: the front end dominates and
  ran once per stdlib demand round (2–3×); the backend is 15–35 % of a compile, its larger half stdlib / prelude bodies and
  runtime helpers; `frame_large` spent 18.7 s in Licm (fixed, 0.86 s). Built: a per-function cache of the optimized LIR
  (what callers inline; a stub for bodies no site can inline) and the machine code, keyed by the function's LIR, its
  callees' keys (Merkle) and every knob, with the program-wide inline budget replayed by range; a per-input stdlib
  rounds hint (one front-end round on a warm compile); `-j N` selects
  the misses in forked workers. Output byte-identical with the cache off / cold / warm and for any `-j` (all native
  cases, ELF arm64 + x86_64 and Mach-O objects). No object parts, so no weak symbols needed (one object per program;
  `cache.md` §2). `--no-cache` / `NBE_CACHE=0`; entries never cross compiler identities. Numbers and ceilings: `cache.md`
  §7–8. Next: a statically complete stdlib round 0 (edited programs still pay the rounds).
- **M13 Full corpus: all `tests/aot` + generators / async + difftest vs php natively on Linux arm64 (M8, M10).**
- **M14 amd64 (D).** **Done 2026-11-18** (`amd64.md`). Second Isel / Encoder; starts after M10 (reuses the ELF writer, only relocs differ) and is
  mostly independent of M9+ (LIR is neutral). Can run in parallel with M11-M13 by a different agent.
- **M15 Self-host through native.** The compiler's `src/` compiles with the native backend, gen2 == gen3 binary
  fixpoint, install smoke. Everything above. Never touches the LLVM path; the bootstrap pin stays the LLVM release
  until native is a published release (two-step rule applies to any new syntax only).
  **Started 2026-11-21** (`spike/native-m15`, `stdlib.md` §21): `NBE_REFUSE_ALL=1` (`debugging.md`) tallies every
  refusal of `bin/manticore compile --backend=native --no-analyze src` in one run (front end ~76 s, 2 GB RSS). Refused
  functions 1078 → see §21 for the last count; the compiler binary does not link yet (long tail of small clusters,
  listed there). Round 2 (`stdlib.md` §23): 143 → 33.
- **M16 Debug info and tooling (D).** Neither backend emits debug info today (the LLVM path has no `-g` either), so
  `lldb` / `gdb` show no source lines, `perf` / Instruments cannot walk stacks, and a crash prints nothing useful.
  Deliverables, each with a test:
  1. **Symbols.** Function symbols carry readable PHP names (`Class::method`, `{closure}` ids) in the symtab;
     `--strip` drops them. Test: `nm` lists them.
  2. **Line tables.** `LirOp` carries `Node::$line` (and file) through Lower → Optimize → Inline → Isel → `Inst`;
     both writers emit DWARF 5 `.debug_line` (ELF) / `__DWARF,__debug_line` (Mach-O) plus a minimal `.debug_info`
     (compile unit, one `DW_TAG_subprogram` per function, `DW_TAG_inlined_subroutine` ranges from the inliner so
     inlined frames still show). Test: an lldb batch script (`b file.php:N`, `bt`) prints PHP file:line on macOS,
     gdb the same in the Linux VM; `dwarfdump --verify` (macOS) / `readelf --debug-dump` (Linux) clean.
  3. **Unwind tables.** `.eh_frame` CIE/FDE on ELF and `__LD,__compact_unwind` on Mach-O (the frame is the standard
     fp prologue: `UNWIND_ARM64_MODE_FRAME`, RBP frame on x86_64). Exceptions never unwind (error-return model); the
     tables exist only for profilers, debuggers and the system crash reporter. Test: `perf record -g` (Linux) and
     `sample`/Instruments (macOS) show the PHP call chain; `lldb bt` through every frame.
  4. **Crash backtrace.** SIGSEGV / SIGBUS / SIGILL (trap) handler prints a symbolized native backtrace (fp walk +
     embedded line table, or the shadow stack when the program has one) to stderr, then re-raises; on by default,
     `MANTICORE_BACKTRACE=0` turns it off. Test: a deliberate trap case with a `.err` sidecar.
  5. **`-g` policy.** Line tables + unwind always on (separate sections, no runtime cost, strippable); `-g` adds the
     full `.debug_info`; macOS runs `dsymutil` after the link when `-g`. Measure binary size and compile time.
  6. **Debug build modes in one place.** A `NBE_CHECK=1` runtime-assert mode (rc underflow, double free, use of a
     freed object via a header magic, out-of-bounds element index) analogous to the LLVM path's `MANTICORE_ASAN`;
     and `docs/design/native/debugging.md` listing every knob: `NBE_EH_ASSERT`, `NBE_POOL_POISON`, `NBE_CHECK`,
     `NBE_OFF=<pass>`, `NBE_TIME`, `NBE_INLINE_TRACE`, `--emit-asm`, `--keep-ir`, `tools/native_dev.php`.
  Order: after M9 (so the corpus can exercise it), `||` with M12-M14; x86_64 CFI after M14. Must land BEFORE M15: the payoff of self-hosting through native is a fast `bin/build` loop and a clang-free profile of the front end, and profiling the native-built compiler needs these symbols and unwind tables. Touches the writers,
  Isel / `Inst` (line field), Inline (inlined ranges) and Runtime (signal handler); no shared MIR.
  **Status (2026-11-18, `spike/native-m16`): done** — all six items plus large frames (slice 0: any frame size, probed
  page by page). x86_64 now keeps rbp frames (the decision and its cost: `debuginfo.md` §4, §7); the arm64 callee-saved
  registers moved to compact-unwind pairs below x29. Verified by `tools/native_debuginfo_test.php [--linux]` (nm, lldb
  through the debug map and the dSYM, gdb, `dwarfdump --verify`, `readelf`), `perf record -g` (fp and dwarf) and `sample`
  showing the PHP chain, and the `crash_*` / `check_*` / `frame_*` cases. As built, formats, ceilings: `debuginfo.md`.

- **M17 Own linker (D, optional).** Not for speed: parallelism belongs to M12 (parts compiled by `-j`), the system
  linkers are already parallel (ld-prime, lld, mold) and native binaries are ~90 KB. The reasons are toolchain
  independence and cross-compiling: build a runnable Linux binary from macOS without a Linux `cc`, and run on hosts
  with no `cc` / `ld` installed (Go's model). Scope, in order: (1) Linux ELF static (`-static`, libc as a `.a` from a
  sysroot shipped or fetched once); (2) Linux ELF dynamic against glibc / musl (PLT / GOT, `.dynamic`, interp);
  (3) macOS last, if ever: libSystem dyld info, `LC_DYLD_CHAINED_FIXUPS`, mandatory ad-hoc code signature on arm64.
  Measure link time on the corpus at M9 first; revisit after M15 only if the link shows up in the profile or
  cross-compiling is needed.
- **Docs: hand-writing guide: done.** `lir.md` (every LIR op: semantics, operands, terminators, how
  EhVerify / Inline / RangeScan see it), `runtime-helpers.md` (writing helpers with `LirBuilder`: fast / slow split,
  `chkexc` / `setexc`, rc rules, `callInt32`, variadics), `abi.md` (registers, frame, pending-exception register,
  calling conventions per target, object / cell / string layout via MemoryAbi), `encoding.md` (`Inst` → bytes, the
  encoding tables, Mach-O / ELF relocations, adding an instruction, `--asm` + encoder-test cross-checks), and `debugging.md` (every `NBE_*` knob, flag and tool; M16 item 6): all five written, indexed from `backend.md`. `NBE_CHECK` (M16 item 6): implemented (`debuginfo.md` §8).
Parallel tracks, summarised: {M1, M2, M3, M10, I} start together (different files: cells / driver+stdlib /
exceptions / ELF writer / optimizer). {M4, M11, M12, M14} follow in parallel after their one dependency; M16 (debug info) after M9, || with M12-M14. M6 and M7
serialize (shared ownership code). The inliner track I touches `Optimize` / LIR, never `Lower*`, and merges
independently; its only coupling is M5 (closures inline) and M11 (measure).

## 9. Risks and rules

- Shared-MIR changes are only M6 (`VecCopyOnAssign`, `refKept` on Monomorphize clones) and M7 (`Box_`) (MIR nodes already carry `Node::$line`, so M3 needs no MIR change).
  Each ships alone with an IR diff or an explicit LLVM-output plan.
- A stdlib function compiled natively inherits every language gap; always compile the PHP body first and measure how
  often it refuses before adding a builtin.
- Corpus oracle is php, not LLVM: LLVM-path bugs found on the way are filed (repro + issue), never copied.
- Counts of refusals are the roadmap driver: keep a `tests/native/refusals.sh` that compiles `tests/aot/cases/*.php`
  natively and tallies `reject` messages (frequency table), so milestones are re-ordered by measured blockage, not
  by this document's guess.

## Release plan (proposed 2026-11-18, not yet decided)

LLVM can be deleted only once the pinned `BOOTSTRAP_VERSION` compiles `src/` through native itself (M15);
otherwise `bin/build` from a clean clone has no backend for the tree. Hence three releases:

1. **v0.19 — native opt-in.** Epic merged to main as one PR; LLVM stays the default, `--backend=native` selects
   ours. Gate: Linux gate + difftest (shared MIR changes M7/M6 and the LLVM fixes #752/#753/#754/#586 are the risk).
   After M5b, M7, M9. Then raise `BOOTSTRAP_VERSION` to v0.19 and fold back the v0.18 workarounds (`RangeScan`
   POOL literals).
2. **v0.20 — native default.** Needs M13 (full `tests/aot` + difftest natively on Linux arm64/amd64, M8 included)
   and M15 (self-host through native, gen2 == gen3). `--backend=llvm` kept one release as the escape hatch (two
   backends in the compiler, one per binary). Raise the pin to v0.20; re-establish the fixpoint there.
3. **v0.21 — LLVM removed.** Delete `EmitLlvm*`, the IR runtime in `src/Compile/Runtime`, clang-built `lib/*.o`,
   clang from CI / Docker / Homebrew / Alpine. No pin raise needed. System `cc`/`ld` stays for linking until M17.

## Lifetime round residue (2026-11-20, `spike/native-life`; detail: `stdlib.md` §16)

- Closed: SplFixedArray buffer freed with the object (3 destructor-timing cases), `new $c(...$named)`, `$o->$m()`
  visibility / `__call`, `SplFileInfo::getPathInfo` (registry demand).
- Cycle collector: built (cycles.md); still ceilings: `cc_cycle_typed_array_buffer_leaks`, `ds_vec_cycle_leak`, `splfixed_cycle_leak` build
  real cycles and need `gc_collect_cycles()` to reclaim them; natively it reclaims nothing. Not a plain leak.
- Closed in residue round 2 (below): named arguments through `new $c(...$assoc)`. Was: the constructor trampolines bind positionally (needs parameter names
  and defaults in the registry). `__nat_new_dyn` throws a clear Error instead of misbinding. `newdyn_spread_arm_helpers`.

## Residue round 2 (2026-11-21, `spike/native-res2`; detail: `stdlib.md` §17)

- Closed: named arguments through `new $c(...$assoc)` (bound by the registry's parameter tables); `range()` past the maximum array size; php's
  `call_user_func_array` positional-after-named message for a runtime array, a literal's elements evaluated first;
  `method_call : unknown` on cell receivers and on receivers with no implementation; functions whose every return
  calls a no-value function; `(string)` of a Throwable; by-ref out arrays initialised `[]` (typed by the parameter);
  reflection trampolines binding a REF element of their borrowed args; `array_sum` over any element class; foreach
  over an interface that only extends Traversable; the int enum `->value` box leak through a cell; `$o->{expr}()`
  demand of `__nat_dyn_vis`.
- Ceilings kept: `fiber_backtrace_depth` (frame-relative trace entries), `debug_backtrace` `object` / `args` entries
  (the native trace records no receiver), a nested enum array into a cell, Traversable foreach over a fresh subject,
  named extras into a variadic constructor through `new $c(...)`, a Throwable stringified only through a cell.
- Exposed (compile, raise wrongly): `dyn_method_spread_forward` (by-ref spread of a by-value array through a
  dynamic method call), `reflection_method_property_to_string` (ReflectionProperty string form). Sessions next
  refuse `add : cell`. Tally: pass 2148 → 2184, refusals naming `unknown` 52 → 34.

## Wrong-output round (2026-11-21, `spike/native-wrong`; detail: `stdlib.md` §18)

- Closed: probe reads of missing keys at any level, `??` over shape fields in cell buffers, string zero sign and array
  casts, run-time print_r / var_export `$return`, print_r `__debugInfo`, resource debug types, Deprecated / NoDiscard
  diagnostics, offsetSet and cell-store assignment values, by-ref object lists written back, typed inner lists,
  array-list spreads, enum ids and compares, compare cycles and uninitialized props, date `(array)` state,
  FilesystemIterator registry, class-string `is_a`, libm hyperbolics, ICU symbol suffix, return of a cast local,
  exit in shutdown after a fatal, null-initialised globals, no-param static dispatch, LocalOpt `vs` fold.
- Refused instead of wrong: dynamic by-ref call with an element of a borrowed by-value param; f32 FFI results.
- Ceilings: cycle collector (#669), missing-key throw (#718) and null-into-builtin TypeError (§10) by project rule,
  error-handler getters / backtrace objects / leaf frames.
- Open, filed: #779-#789. Tally: pass 2192 → 2244, wrong 118 → 75, front-end 12 → 1.

## Extern / stdlib demand round (2026-11-21, `spike/native-ext`; detail: `stdlib.md` §19)

- Closed: by-ref-return stdlib functions in the demand (Ds Map / Set / Vec compile: HMap twins over table objects),
  `fn_to_ptr` C callbacks (trampolines saving C's x28 / r15, deferred exceptions polled after FFI calls), php's
  internal array pointer (`current` … `end`, compaction renumbers it), `property_exists` / `get_object_vars` /
  `get_parent_class` / `get_class_methods` over the reflection registry, ArrayAccess numeric-string offsets as written.
- Ceilings: runtime `require` of data files (`__mc_require_value`); `get_object_vars` / `get_class_methods` inside a
  class scope or closure (refused); C callbacks with float / string / array parameters (refused, as on LLVM).
- Open, filed: #790-#794. Tally: pass 2199 → 2261, refused 607 → 539, family 128 → 9.

## Cell-read / typed-op round (2026-11-21, `spike/native-cellr`; detail: `stdlib.md` §20)

- Closed: string / array / object references read as cells; byte-wise string bitops; known type tests in conditionals
  (`$cls::X` over a string); string truthiness, isset, offsets and arithmetic; `instanceof` of a scalar; TypeCheck guard
  arms (Block) and cell arrays into `T[]` slots; void `?->` statements; `throw` and `clone` of a cell; `??` over a
  never-null scalar, a proved-null left, a typed property, a cell into a typed result, a string offset and a spilled
  object temp; per-arm dispatch arguments (literals, arithmetic); a cell into an int local; `Ffi\Ptr` array elements;
  a cell local's array write-back (tag lost); `array_shift` / `array_pop` of a cell local / property; `isset($o->$n)`;
  `=== null` on an int read; SplFixedArray clone (shared buffer); `isset($a[$k]->p)` of a missing element; readonly-class
  dynamic property message; `stdClass::isInternal`; internal `new $cls` registry rooting.
- Ceilings kept: `array_shift($cellElem)`; `isset($a[$k]->arr[...])` behind a missing element; isset on a nullable typed
  dynamic receiver; `isset($i)` of an int local (unset reads 0); `$x = $a[$k] ?? null` into an array local (§15).
- Exposed, filed: #795-#800. Tally (merged tree): pass 2199 → 2439, refused 607 → 388, wrong 120 → 112.

## Wrong-output round 2 (2026-11-21, `spike/native-wrong2`; detail: `stdlib.md` §22)

- Closed: array truthiness of an emptied buffer, in-place `array_shift` of packed lists, typed call results over cell
  buffers (`range`), unshift into a widened buffer, enum arrays widened to cells, delayed key fetch under `??` / isset,
  probed property chains over missing elements, per-statement offsetGet / `__get` temporaries, get hooks through a cell,
  callback literals of prelude code (sessions), `class_alias`, strict `is_subclass_of`, enum methods in the registry,
  literal-named prelude methods, `method_exists` of a class name in a mixed, PHP-signature wrappers for builtins called
  by name, `#[Uncomparable]` / `#[CompareNone]`, redeclared property slots, the shutdown sweep's handler loop, EPIPE on
  stdout, the pool NOP, null object foreach, nbuf twin order and handle 0, `(array)` of a date in a cell.
- Ceilings kept: the cycle collector (#669); nullable arrays (`?array` returns, `error_get_last()`, null arms: §15's
  representation); by-ref parameters through FCC / spreads of interface methods (`fcc_implementers_disagree`,
  `spread_byref_array_writeback`, #781); warnings-as-exceptions by project rule; backtrace frames and exception
  argument lifetimes; object handle numbering details.
- Open, filed: #801. Tally: pass 2454 → 2503, wrong 97 → 61 (14 repros moved into the suite).

## Self-compile round 2 (2026-11-22, `spike/native-m15b`; detail: `stdlib.md` §23)

- Closed: dynamic-call thunks (private methods named only from their class, FFI bindings, by-ref typed arrays, the
  program's own stdlib copies as internal, `__` data names), front-end ref holds (arity, prelude callers, Closure-typed
  callees), borrowed conditionals and fresh temps held by the site, element stores / typed array reads over
  subclass-only properties, `break N` over owned subjects, the `??` shapes of the compiler, `?array` parameters,
  ReflectionMethod::invoke of a constructor without dispatch; a silent-wrong null-start array local passed to a method.
- Open (33 refusals left in the self-compile, `stdlib.md` §23): tuple-shape destructuring, closure capture types,
  erased foreach variables, parse_str's pinned-base element refs, the prelude printers, singletons. Filed #804.

## Refusal round 3 (2026-11-22, `spike/native-ref3`; detail: `stdlib.md` §24)

- Closed: spreads into sprintf / min / max / array_unshift and constructors; run-time `method_exists`; `static::` in
  instance bodies; break N past array loops; mixed bitwise ops; `??` over ArrayAccess / receiver chains / borrowed
  objects; `?:` over strings and arrays; mixed array unions; fresh-object property reads; Closure-typed calls; string
  keys after a spread; constructor-less `new` with arguments; `#[TypeDef]` narrow slots (a word each natively);
  `implode($array)`; count modes and Countable; min / max through the stdlib's php bodies (two-operand, variadic and
  array forms); comparisons of different kinds; float array keys; goto; loose switch over any local / literal subject;
  too-few-arguments ArgumentCountError and omitted variadic packs; typed property unset; `==` with a null `?C` (was a
  SIGSEGV); array_unshift of a cell lvalue; Closure-typed returns of untyped functions (shared); undefined-function
  traps; case-insensitive function names; run-time is_a flags and class-name subjects; scalar coercions into strlen /
  strtoupper / str_repeat; captured class names of `new $cls`; in-order binding of unpacked named arguments.
- Ceilings kept: front-end `unknown` / mis-kinded locals (32, per-case typing gaps); pinned-base element references
  (step 7); by-ref arguments through erased receivers; `__mc_require_value`; variadic constructors through a thunk;
  `#[Struct]`; untyped / readonly property unset.
- Filed: #805, #806, #807. Tally: refused 394 → 187 (pass 2718, wrong 56).

## Wrong-output round 3 (2026-11-22, `spike/native-wrong3`; detail: `stdlib.md` §25)

- Closed: list-default property elements widened by foreign stores (shared), string params written by offset (#805,
  shared), spread values into by-ref params (argc spread bit), typed property slots after erased by-ref calls, nested
  cell lists into typed slots / params, `#[CompareKey]` and enum comparisons, silenced / inner-isset reads, `is_null` of
  objects, `new $cls` roots from caller literals (PDO FETCH_OBJ), main-scope object unset, references through untyped
  receivers (shared), `nrt_tostr` link failures (the FE case), private shadow slot classes, `get_exception_handler`,
  arena chunk reuse, discarded invoke / popped closure results, typed returns from cell returns, rekinded foreach
  bindings, json partial output (shared stdlib), enum / Closure built-ins in `method_exists`,
  builtin trace frames, `?array` returns kept cells.
- Ceilings kept: expected files vs project rule (#809), backtrace frame objects / hop lines, statement-end temporaries,
  exception argument lifetimes, shapes (#783, #784), the cycle collector (#669), lazy ghosts, #806, #807, by-ref through
  spreads / FCC (#781), TLS loopback.
- Filed: #809. Tally: wrong 56 → 30 (pass 2747), front-end 1 → 0, refused 187 unchanged.

## Self-compile round 3 (2026-11-23, `spike/native-m15c`; detail: `stdlib.md` §26)

- Closed: the last self-compile refusals (0 left), arm64 branch relaxation past 1 MB, the `manticore_cli_argc/argv`
  bindings, foreach over a fresh cell subject; the native-built compiler links and runs `--version`.
- Memory: max RSS 17.3 → 10.7 GB (parked bodies as text with shared skeleton ops; an LLVM leak of cellified copies on
  erased-receiver reads, shared; `LirBlock::$ops` kept typed).
- Open: the native-built compiler miscompiles `InferTypes::candPrefixIndex` (`$idx[$k][] =` on a missing key throws) and
  SIGSEGVs in `Analyze\Index::liveFirst`; the optimizer loop's remaining ~80 M small live blocks; front-end typing gaps
  that erase `T[]` slots (cell-keyed prelude array results, `$a[0]->p ?? []`).

## Self-compile round 4 (2026-11-23, `spike/native-m16`; detail: `stdlib.md` §27)

- Closed: nested writes / isset through a cell base in a program with an `ArrayAccess` class (strict read of the
  level), a null element converted into an object buffer (TypeError), a typed-element static by reference into an
  erased array param (cells left behind).
- The native-built compiler (`mc_native`) compiles hello-world and runs it; samples of `tests/aot/cases` built by it
  pass (detail and the further fixes in `stdlib.md` §27: `Invoke_::$srcArgc` declared, binary-safe
  `str_starts_with` / `str_ends_with`, `instanceof` never folded from the static type, a borrowed typed array returned
  through a cell-element return keeps its count, a cell-element array into a typed static converted, null-or-array
  locals passed to constructors, cell-element locals by reference into typed params).
- Front-end typing inaccuracies native exposed and now tolerates: a loop-carried object local typed from its entry value
  at the loop head; a specialization (`f$mono$…`) bound to argument types a later program-wide erasure changes.
- Open: an `array{…}|null` element type stays a raw array (native `[]` is its null; withdrawn front-end fix exposed an
  LLVM-path miscompile two generations on); `generics_reified_misfit_arg` built by `mc_native`; `mc_native` building the
  compiler is DONE: it builds `src/` via LLVM and the result emits byte-identical IR on the sampled cases.

## Backend memory round (2026-11-23, `spike/native-mem2`; detail: `stdlib.md` §28)

- Peak footprint 24.1 → 5.1–5.6 GB, max RSS 9.3 → 4.4–6.3 GB, wall 1447 → ~910 s.
- Closed: the self-compile's 23 GB footprint was a leak, not a working set — `foreach` over an erased receiver's
  typed-array read (`$op->srcs`) never released the fresh copy (LLVM, shared; `SpillFreshBases`), and `LirBlock::$ops`
  was erased again by reflection-trampoline call sites flooring the `LirBlock::concat` / `slice` parameters to cells.
  Also: shared skeleton blocks, per-function MIR release, functions encoded as selected, compact relocations / marks,
  streamed object writers, `Lower::walk` no longer merges callee lists through the erased `array_merge`.
- Open: the erased `array_merge` (more than `Monomorphize::SPEC_CAP` argument shapes) releases its argument literal's
  elements buffer-only — one leaked reference per merged element per call, documented in `EmitLlvmArrays` as the safe
  direction until its double-free is named; any method's array parameter takes a cell floor from its reflection
  trampoline, so a typed list handed through one is a cell list in the callee (and erases a slot it is stored into).

## Compact data round (2026-11-23, `spike/native-mem3`; detail: `stdlib.md` §29, design: `compact-ir.md`)

- Peak footprint 5.1–5.6 → 3.2–3.9 GB, max RSS 4.4–6.3 → 3.1–4.6 GB, wall ~910 → 851–930 s (target ≤ 3 GB not reached).
- Closed: machine instructions as parallel lists (`InstList`, ~186 → ~32 B each), live ranges in flat lists, the parked
  skeleton as one int list per function (`Skel`, released after the `Inline` constructor), parked text deflated
  (787 → 214 MB), relocation symbols interned, the LIR / machine-code codec streamed.
- Open: the LIR op layer (`LirOp` 220–308 B with its `srcs`; a 1.1 M-op body is ~300 MB at unpark) — plan in
  `compact-ir.md` §6, after the lowering rework merges; the pool keeps every size class's high-water (memory-abi.md §7a),
  so a giant function's transient objects stay committed; the front end's ~1.3 GB lives through the backend.

## Corpus round m17 (2026-11-24, `spike/native-m17`; detail: `stdlib.md` §31)

- The extra wrong of the last epic tally (`ds_push_pop`) was a real O(n²): the PHP twin of `__mc_nbuf_*` sliced the whole
  block on every pop (shared stdlib fix), not a flake.
- Closed wrong answers: a `[]` local read with two element classes (`dom_basic`), callable shims and `instanceof
  Closure` (#806), a null-or-array cell local's element read (a SIGSEGV), method_exists / get_class_methods of closures
  and backed enums, enum arrays into erased parameters / properties / statics, unserialize through set hooks,
  `__debugInfo` mangled keys, `?string` params of Monomorphize clones (shared).
- Closed refusals: surplus arguments, variadics without a known callee, interface / undeclared property reads (quiet
  under `??` / isset, nullsafe and spilled forms included), by-ref erased-receiver and dynamic properties, include /
  require values (a per-program `__mc_incl_resolve`), isset of scalar / array / static / global locals (unset breaks a
  binding), `&$a['k'][]`, narrowed reads of cell references, scalar-bound globals stored from cells, `$o->$n` isset /
  unset / `??`, postfix steps of cell references, `break N` past IteratorAggregate loops, nested enum arrays into cells,
  cell|unknown joins (statics, erased closure stores, unknown-returning functions), enum immutability, `new` of an
  interface / enum.
- Shared: `class_implements` / `is_a` of an enum name list `UnitEnum` / `BackedEnum` on both backends.
- Filed: #816 (an undefined variable into a typed by-ref param raises no TypeError, both backends).
- Tally (all `tests/aot`, 2971 cases, macOS arm64, `--run`): base `004b494d6` pass 2759, wrong 34, refused 176; final
  **pass 2814, wrong 28, refused 127**, skip 2, front-end 0. No case that passed fails now; one that was refused
  compiles and is wrong (`enum_array_erased_slots`: an enum literal returned through an erased `array` return reads
  as its ordinal). Largest
  refusal classes left: front-end typing gaps read by `load_local` (22) and `local` (5), by-ref arguments of another
  value class (6), pinned-base / live by-ref foreach references (step 7, 7), `property_access` of erased shapes (5).

## Native self-host round (2026-11-25, `spike/native-selfhost`; detail: `stdlib.md` §39)

- The loop closes: native-built native-built compiler == its own output (gen2 == gen3, sections identical).
- Closed: `generics_reified_misfit_arg` (a borrowed conditional's fresh arm freed at the statement's end); cell reads
  of typed elements (probe and plain read), stale tombstone counts after cellify / typed conversion, typed lists
  converted at by-ref, cell-row, cell-receiver-store and foreach boundaries, a null cell into a `?array` static, a
  polymorphic property stored into a cell local.
- Open: the `array{…}|null` element row (§27) — 16 tests/aot compile failures under the native-built compiler; its
  speed (~9× on the self-compile); #824 (LLVM path: a null `?array` compares `!== []` as equal).

## Native-built compiler round (2026-11-26, `spike/native-mc1`; detail: `stdlib.md` §47)

- `tests/aot` under `mc1`: 2 991 pass / 0 fail (was 16 failures at 1 877 of 2 907 run).
- Closed: the `array{…}|null` element row (§27 / §39), #824 (null `?array` vs `[]`, and a library's `static array = []` as the null word), #825 (`strcspn` null length), #823 (`int ** int` overflow at a run-time exponent).
- `mc1` output == LLVM-built output but `LC_UUID` / signature; `bin/build --native` end to end, gen1 == gen2 == gen3 byte-identical.
- Open: Linux gate + difftest (shared LLVM emitter changes listed in §47); `$x ** <const>` still typed int and wraps.

## Refusal round 10 (2026-11-27, `spike/native-refusals`; detail: `stdlib.md` §51)

- Tally (all `tests/aot`, 2983 cases, macOS arm64, `--run`): base `4d51e2f30` pass 2826, wrong 28, refused 127; final
  **pass 2867, wrong 29, refused 85**. No case that passed fails now; `closure_container_no_leak` went from refused to
  wrong (#835, a closure-array alias freed by its source's unset, now visible).
- Closed: the reference group (by-ref foreach over element / static subjects, aliases across value classes, REF cells
  of globals, typed elements of references, cell properties / statics into typed by-ref params, typed locals into cell
  by-ref params, two elements of one array by reference, references to uninitialized typed properties), unset through
  scalar levels, cell-element nested writes, goto through finally, differing-signature dispatch, clone-with,
  `Ffi\Ptr` methods, dead type-guard arms of monomorphized clones.
- Wrong: all 29 native-only (LLVM passes each); `var_dump_closure_nested` is php-exact natively (#811 is the LLVM
  side). Open: TLS WebSocket (3), Ds / SplFixedArray cycles (4), shapes (6), temp lifetime (3), fibers' backtrace
  depth, by-ref spread through a dynamic call, lazy objects, #835.
- Refused, open: 85, the long tail listed in `stdlib.md` §51 (front-end typing gaps read by a local, 22; erased /
  dynamic receivers; `#[Struct]`; FFI `f32`; SplFixedArray by-ref foreach; unknown-element REF cells).

## Refusal round 13 (2026-11-27, `spike/native-ref13`; detail: `stdlib.md` §54)

- Tally (all `tests/aot`, macOS arm64, `--run`): base `873a842a4` pass 2874, wrong 29, refused 85 (2 990 cases); final
  **pass 2891, wrong 25, refused 74** (2 992 cases, two new). No case that passed fails now.
- Closed: #835 (a closure-array alias co-owns its buffer: the plan's answer taken before the closure erasure), shapes
  checked at the boundary (field reads guard their claim, shape parameters keep the argument's buffer), string offsets
  of any key type through the prelude's key rules, FFI `f32` results, `(object)` / `(array)` casts of objects, cells
  and scalars, `Enum::from` of an erased argument, `??=` on a null static, never-stored null statics, enum
  conditionals with a null arm, `isset($GLOBALS[$k])`, cell reads off fresh array temps, narrowed `mixed` properties.
- Open: wrong 25 (TLS WebSocket 3, Ds / SplFixedArray cycles 4, temp lifetime 3, backtrace 3, lazy objects 2, shapes
  inside containers 2, singles), refused 74 (front-end typing gaps ~18, erased receivers, `#[Struct]`, SplFixedArray,
  unknown-element REF cells, mysqli) — `stdlib.md` §54.

## Refusal round 15 (2026-11-27, `spike/native-ref15`; detail: `stdlib.md` §56)

- Tally (all `tests/aot`, macOS arm64, `--run`, 2 993 cases): base `ec2bc9de7` pass 2892, wrong 25, refused 74; final
  **pass 2912, wrong 22, refused 57**. No case that passed fails now.
- Closed: front-end typing gaps at the root (static cells of a function named `g` read as globals, nested-store keys
  making a local string-keyed, one int → float return temp per site, a scalar `??=` before any store as a cell — the
  Linux gate is owed for these shared files), shapes inside container params, consumed temps freed at once (EmitLlvm's
  `consumedSpillDrop` ported), nullable array returns / `?string` locals, cell locals read under other types, closure
  captures of unassigned names, internal int params from floats / cells, `Ptr|false|null` into `cstr_to_str`.
- Open: wrong 22 (TLS WebSocket 3, Ds / SplFixedArray cycles 4 — native has no `__mc_nbuf_*` / `__mc_hmap_*` builtins,
  the PHP twins' static registry hides the edges —, backtrace 4, lazy objects 2, superset expectations 3, singles),
  refused 57 (erased receivers, `#[Struct]`, SplFixedArray, ArrayAccess nested writes, unknown-element REF cells,
  mysqli) — `stdlib.md` §56.

## Round 16 (2026-11-28, `spike/native-r16`; detail: `stdlib.md` §57)

- Main merge (#812 #819 #822): an LLVM param-entry copy adopted nested lists by the repr walk while the drop released
  them as `arrstr`, which corrupted the LLVM-built compiler's heap (every native compile aborted); fixed in
  `EmitLlvmModule::paramEntryCopyIr`. Native fallout: `$missThrows` is the one quiet-read flag, `__str_byte_at`
  bounds-checked and raising, parameter box-backs kept.
- Repros closed: #781 #783 #784 #786 #787 #788 #801 #804 #807 (WeakMap death hook) #832 #834 #836; open #808.
- Tally (3 011 cases): **pass 2933, wrong 18, refused 58** (R15: 2912 / 22 / 57 on 2 993). No case that passed fails.

## Round 17 (2026-11-28, `spike/native-r17`; detail: `stdlib.md` §59)

- Native fixed-width buffers (`NbufRuntime`): `__mc_nbuf_*` primitives as LIR over `MemoryAbi`'s `BUF_*` block, the
  composite ops as stdlib twins over them, an `E_NBUF` cycle edge for SplFixedArray / Ds\Vec — the Vec / SplFixedArray
  cycle and ownership wrongs closed. Ds\Map / Set still on the HMap twins' registry (`ds_map_cycle_leak` open).
- foreach over a non-iterable throws php's warning text as a TypeError on both backends (user decision 2026-11-28;
  LLVM `foreachSubjectCheckIr`, native scalar subjects through the cell walk); null still walks nothing (#801 conflict
  reported); by-ref foreach over a cell subject is a native refusal.
- SplFixedArray: generic-claim `offsetGet` / `current()` results unboxed, by-ref foreach raises php's Error.
- Tally (3 012 cases): **pass 2940, wrong 14, refused 56** (R16 base: 2933 / 18 / 58 on 3 011). No case that passed fails.
## Round 18 (2026-11-28, `spike/native-r18`; detail: `stdlib.md` §58)

- #808: a property of an erased receiver handed to a dynamic call that may take it by reference — every class's typed
  slot of that name is kept as a cell (`trefMarkErased`) and a switch on the class hands its box (`erasedPropRef`).
  LLVM's dynamic by-ref path does not write back into typed / erased-receiver properties: filed #837.
- #806 / #615: a free function's `callable` parameter whose body inspects the value (not only calls / passes it) is
  lowered `mixed`, so the caller's string / array / object reaches it unchanged (both backends); call-only parameters
  keep the closure slot and its specialization (no bench change). Methods: per-hierarchy decision still open.
- #833: `new $c(b: 7)` folds into one keyed spread; LLVM binds by each constructor's names and rejects unknown ones;
  `newInstanceArgs` with string keys binds by name in the prelude. `NewDynObj::$argNames` deleted.
- fib's packed prologue measured (0.1511 → 0.1515 s) and dropped; the gap is LLVM keeping `$n - 2` across the call.
- Tally (3 016 cases): **pass 2939, wrong 18, refused 57** (R16: 2933 / 18 / 58 on 3 011). No case that passed fails.

## Round 50 (2026-12-05, `spike/native-r50`, on epic head `1c9527b9e`; detail: `stdlib.md` §90) — compile wall: two quadratics in the serial part; the parallel loops are saturated

Step 0, cold `-j 8` symfony-app (R49 head, load 5-8): 121 s wall, 291 s user, 2.78 GB. Serial: front end 0-50.4 s; **extern walk 50.4-58.2 s (8 s) + fixups 2.5 s + reachable walk 60.7-68.4 s (7.7 s)**; lowering (parallel) 5.6 s; class functions 2 s; link start + EH leaves + tolerate/strip 4.3 s; `new Inline` 3.8 s; chunk keys 2.8 s; inline loop 25 s (parallel); tail (selected, backend, emit, link) 3.5 s. Gantt of the two forked loops (`NBE_TIME=1`, new summary line): **lowering workers busy: 8 = 3 661 ms, 7 = 835 ms, <= 6 = 100 ms; inline loop: 8 busy 24 788 of 25 200 ms.** There is no serial tail left in either (the DeepClone chunk of R38 is gone: R39-R45 shrank it); lever 2 (cost-based chunk split) has nothing to gain and was NOT built (it would also change chunk objects and cache keys).

Found by sampling the serial part (`sample`, top of stack): 94 % of both walks was `LowerClosures::callableRound`'s `in_array($row, self::$methTab, true)` (a deep compare of a 3-string row against a table that grows with every class x method a literal names; `__nrt_a_cmp` + `__nrt_cell_same` = 65 % of all samples), and 60 % of the chunk-key pass was `ksort($seen, SORT_STRING)` in `Inline::chunkState` (the flagged sort is `uksort` + closure + the stdlib `strcmp`, a per-byte `substr` loop). Fixed: the table is deduplicated by a `class\0method\0thunk` key set; callee names sort with the default flag (all keys are non-numeric symbols, same byte order).

Cold `-j 8` symfony-app, base = R49 head compiler built in the same session, load 11-15 (other sessions; 3 of the 4 pairs): precision -> reachable 19.5 s -> 9.3 s, chunk keys 2.8 -> 1.3 s; wall **130.3 -> 117.5 s (-10 %)** (122.2 -> 116.9 in the first pair), user 303.6 -> 292.0 s. Warm (all hits): 97.0 -> 84.1 s, user 124.5 -> 113.5 s. RSS unchanged (2.8-3.0 GB). The symfony-app binary is **byte-identical** (sha256 25252d83...) between the base and the new compiler; `-j 1` and `-j 8` outputs of three tests are identical (same output path; a different `-o` name changes the binary).

Dropped with numbers: lever 3 (callee sets / EH leaves in the workers): `EhVerify::leaves` 2.3 s + tolerate/strip 1.5 s + `Inline` constructor 3.8 s = 7.6 s serial in total, diffuse (Skel::view / ops / hotBlocksOf, no hot spot), a worklist `leaves` would save ~1.3 s: not worth the fixpoint risk. Serial MirFixups 2.5 s: eight whole-program walks (paramStrings, refCellGlobals, unknownElemLocals, pruneTypeConds ...), fusing them is the only gain. Noted lead (shared front end, not done): `NarrowReturns (full)` runs InferTypes rounds 5, 6, 7 (3.1 s each) after rounds that narrowed 0 because each full run still moves 3 / 1 / 0 functions (`MANTICORE_NARROW_MOVED=1`: `__McPdoMyStmt__columnValue` `store_local string -> cell`, `__McMysqliRs__typed`, `TextDescriptor__formatMethods`): ~6 s of 50 s; and stdlib `strcmp` / `__mc_str_cmp_bytes` allocate a substring per byte (every flagged `sort` / `ksort` / `usort(strcmp)` on native pays it).

New critical path (cold, unloaded estimate ~105 s): front end 50 s, native pre-lowering 9 s (two walks + fixups), lowering 6 s, link start .. keys 12 s, inline loop 25 s (CPU bound: opt 66 s, regalloc 27 s, cache write 17 s CPU), tail 3.5 s.

Shared (non-Native) files touched: none. Tests: native suite 639 / 0 (scaling guard ok), bin/build --native gen1 == gen2 == gen3 (sha256 b9bb12e6...), tally 3114 cases: 3107 pass, 3 wrong (var_dump_closure_nested, dyn_prop_parent_subclass_declared, dyn_prop_union_isset_magic), 2 skip (magic_get_unresolved_method, parent_missing_method), 2 refused (dyn_prop_isset_untyped_falsy, dyn_prop_parent_recv_once) = baseline.
## Round 49 (2026-12-05, `spike/native-r49`, on epic head `1c6e5e986`; detail: `stdlib.md` §89) — run-time: stdlib-internal calls unguarded, FastServicesResetter

symfony-app native, 1 worker, `wrk -t2 -c16 -d8s`, back-to-back (load 5-8): `/` base 11 036, 11 039, 11 149 -> final 13 584, 13 643, 13 658 (**+23.6 %**); `/nope` 2 820, 2 830, 2 840 -> 3 062, 3 067, 3 082 (+8.5 %). Routes byte-identical to php (`d3d2bcff...`, `02d890be...`, `aefc8130...`). Gates: bin/build --native gen2 == gen3 (gen1 differs: seed lacks the new rc rewrite), `tests/native/run.sh -P 4` 639/0, tally 3107 pass / 3 wrong (var_dump_closure_nested, dyn_prop_parent_subclass_declared, dyn_prop_union_isset_magic) / 2 skip (magic_get_unresolved_method, parent_missing_method) / 2 refused = baseline. Compile cold `-j 8`: 114.9 s, 2.98 GB.

Dropped with numbers: ref-box free list (-0.5 %, libc malloc/free ~4 % in total, ref boxes ~0.4 %), native strtr (2.3 % self, ceiling ~1.5 %), array dtor walk skip. Shared non-Native file touched: `src/Compile/Mir/Passes/TypeCheck.php` (Linux gate + difftest owed via CI). Fresh top self (worker, of 2 803): recvfrom 5.1, writev 4.6, cell_drop 4.0, a_dtor 3.9, str_release 3.2, a_find_int 2.8, strtr__bytes 2.3, a_find_str 2.2, cell_retain 2.1, `__closure_856` 2.1. Next: retain/release pairs around cell_drop/cell_retain (6 %), array dtor walk (3.9 %), index_find int/str (5 %).

## Round 48 (2026-12-04, `spike/native-r48`, on R47 head `d85ca1335`; detail: `stdlib.md` §88) — run-time: constant-list `in_array`, strtr

symfony-app native, 1 worker, `wrk -t2 -c16 -d8s`, same-load back-to-back pairs (load 5-7, other sessions; base = the R47 head built in the same session):

| build | `/` req/s | `/nope` req/s |
|---|---|---|
| base (3 / 2 runs) | 8 887, 9 184, 9 216 (mean 9 095) | 2 552, 2 708 (2 630) |
| final | 10 482, 10 484, 10 530 (mean 10 499) | 2 793, 2 793 |

`/` **+15.4 %**, `/nope` +6 %. Steps (cumulative, `/`): strtr ord loop + cell `===` chain for `in_array` over a concrete list: 9 110 -> 9 900 (+8.7 %); `in_array` literal list fused before typing: 9 237 -> 10 500 (+14 %). Routes `/`, `/nope`, `/?x=1`, `POST /` byte-identical to php `Kernel::handle` (md5 `d3d2bcff...`, `02d890be...`, `aefc8130...`).

Fixed (see §88): the strict `in_array` over a literal string list was never rewritten to a `===` chain in a real app (the haystack is still `vec[cell]` in `InlineClosures`; 153 of 289 call sites); `strtr__bytes` compared one-byte strings per byte (331 -> 90 ns). Dropped with numbers: a borrowed string read at stdlib call sites (noise, the callee boxes its parameters anyway).

Gates (final source): `bin/build --native` x3: gen2 = gen3 = `cc1942fe0a68f463` (gen1 `14e0bb8991fe1bf3` was built by the previous round's compiler, which lacks the new rewrite); `tests/native/run.sh -P 4` **636 / 0**; tally 3 114 cases: 3 107 pass, 3 wrong (`var_dump_closure_nested`, `dyn_prop_parent_subclass_declared`, `dyn_prop_union_isset_magic`), 2 skip (`magic_get_unresolved_method`, `parent_missing_method`), 2 refused (`dyn_prop_isset_untyped_falsy`, `dyn_prop_parent_recv_once`): unchanged. Compile cost (symfony-app cold `-j 8`): 117.5 s, max RSS 2.95 GB (footprint 2.54 GB) vs R46 127.6 s / 2.69 GB (blocks not re-counted: the change removes calls, adds none).

**SHARED files touched (Linux gate owed, CI runs it):** `src/Compile/Mir/Passes/InlineClosures.php` (both backends' front end), `src/Runtime/Stdlib/StringsExtra.php` (strtr, compiled into the LLVM `lib/*.o`).

New top of `/` (self, main thread, 7 534 samples): `writev` 6.2 %, `__recvfrom` 3.2 % (inherent), `__nrt_str_release` 3.1 %, `__nrt_cell_drop` 2.9 %, `__nrt_a_find_str` 2.7 %, `php_strtr__bytes` 2.5 %, `__nrt_a_dtor` 2.4 %, `Container::make` 2.2 %, `__nrt_str_retain` 1.8 %, `__nrt_a_find_int` 1.7 %.

Remaining plan (expected gain on `/`):
1. `str_starts_with` / `strpos` / `strcmp` family prologue: the whole-program body boxes its string parameters into cells and calls `cell_arg_str` (2 % self + 1.5 % `cell_arg_str` / `cell_str`): find why the parameter local is a cell (isolated MIR is all string), then borrow at the call site (the dropped item becomes useful). ~3 %.
2. A codegen builtin `strtr(string, const, const)` (A-Z / a-z map -> the SWAR case flip; any other literal pair -> a table built at compile time): 40 calls a request, 2.5 % self + the call floor ~70 ns -> ~1 %. ~2 %.
3. `Kernel::boot` reset: `ServicesResetter` walks a generator over `ContainerBuilder::doGet` per request (18 % inclusive, app work shared with php); the in-memory container could cache the resettable list (an app / compat change, not the compiler). Up to 8 %.
4. Release / retain pairs and array dtors (`str_release` 3.1 %, `cell_drop` 2.9 %, `a_dtor` 2.4 %): `Request::initialize`, `contextSwitch` (`Sapi::contextSwitch` drops two arrays per request), `__closure_856` (the event-dispatch closure). Per-site elision needs ownership work; ~3-4 %.
5. `nrt_clone` is now < 1 %; `/nope` is syscalls (`kevent` idle 8.7 %, two log `write`s 5 %) + FlattenException / VarCloner (inherent php work).

## Round 47 (2026-12-04, `spike/native-r47`, on R46 head `e650b16e7`) — multi-worker serving: recycling, bounded drain, `Server::CORES`

Changes (prelude, so both backends): `Http\Server::maxRequests(N)` / `maxRss(bytes)` / `drainTimeout(s)` and `Server::CORES` (= `Process\cores()`: online CPUs by `sysconf`, divided by the SMT width on Linux; new `Runtime\Libc\sys_sysconf`); a worker that hit its limit stops accepting, answers what is on its connections with `Connection: close`, exits 75; `Process\Supervisor` restarts a 75 at once (no crash backoff), and after SIGTERM/SIGINT SIGKILLs a child still alive past the drain bound (a worker also arms `SIGALRM` for the same bound). symfony-app: one worker per core, `maxRequests(100000)` (`WORKERS` / `MAX_REQUESTS` env). Tests: `process_cores`, `supervise_recycle`, `supervise_drain_bound`, `http_workers_recycle`, `http_workers_recycle_rss`.

Review of the three commits: no bug found (recycle exit 75 vs crash split, replacement start, drain kill, SIGCHLD-less 50 ms reap poll, fork before the reactor all read right; `sys_sysconf` resolves in the real build: `_SC_NPROCESSORS_ONLN` = 58 on Darwin, 84 on Linux; the IDE flag is the Libc stub being generated).

Gates on the final source: build chain `bin/build --native` x3, gen1 = gen2 = gen3 = `d629ba34f596f5f9` (sha256 prefix); `tests/native/run.sh -P 4` **635 / 0**; the five worker cases pass natively (`tools/native_refusals.sh --run`, 8 / 8 with the other supervise cases) and under LLVM (`tests/aot/run.sh -k`, 8 / 8). No full tally, no LLVM suite, no difftest, no Linux gate (owed: shared `prelude/pcntl.php`, `prelude/http.php`, `src/Runtime/Libc.php`).

Benches (symfony-app, `wrk -t2`, 10 s per cell, macOS arm64 10 cores = 8P + 2E, load 8-23 from other sessions, +-15 %; full table in `docs/http.md`): `/` c16 req/s by workers 1 / 2 / 4 / 6 / 8 / 10 = 8 011 / 15 608 / 26 287 / 38 476 / 35 964 / 41 093 (a second pass 6 / 8 / 10: 37 901 / 45 502 / 40 195); `/nope` c16 2 010 / 4 090 / 7 718 / 10 197 / 11 161 / 11 001. R46 single worker (`/` ~8 600, `/nope` ~2 050) reproduced. Knee = 6-8 workers (linear to 4: 3.3x; plateau ~5x past 6; p99 `/` c64 9 ms at 8, 31 ms at 10). Private footprint: 2-4 MB per fresh worker, 90-235 MB after ~40 000 requests (~2.5 KB / request leaked), sum 230 MB / 770 MB / 1.1 GB / 1.25 GB for 1 / 4 / 8 / 10 workers. Distribution: keep-alive pins a connection to the worker that won the accept; at c16 the busiest worker served up to 2.2x the quietest, none starved (min 23 000 of 435 000 at 10 workers c64). Recycling (4 workers, c16, `maxRequests(2000)`): 108 replacements in 10 s, 0 non-2xx, 0 socket errors, 4 workers at the end, no zombie / orphan; 21 500 req/s vs 31 200 without (20 000: 23 400): the closed loop keeps its connection imbalance after a reshuffle. SIGTERM under load: supervisor gone in 0.12 s, all answered requests 2xx.

Oracle (WORKERS=4, 8 rounds each): `/`, `/?x=1` 200 `application/json` md5 `d3d2bcff…`, `/nope` 404 `text/html` `02d890be…`, POST `/` 405 `text/html` `aefc8130…` = php `Kernel::handle` byte for byte (a POST with no Content-Length is a 411 from the server before the kernel, as for any HTTP/1.1 server here).

Skipped: rolling restart on SIGHUP (the recycle path is the building block: a supervisor signal could mark every worker retiring one at a time); cgroup CPU quota in `cores()`; a per-worker accept balancer (SO_REUSEPORT on Linux would spread connections kernel-side).

## Round 46 (2026-12-04, `spike/native-r46`; detail: `stdlib.md` §87) — run-time wins on symfony-app from the R45 profile

Five items of the R45 plan, symfony-app native, 1 worker, `wrk -t2 -c16 -d10s`, A/B built from the same tree (base = R45 head `d81258e8c`), same-load back-to-back runs (machine load 17-38 all session, other sessions + docker: only the pairs mean anything):

| build | `/` req/s | `/nope` req/s |
|---|---|---|
| base (3 runs) | 6 994, 5 132, 6 960 (mean 6 362) | 1 350, 1 542, 1 673 (1 522) |
| + strtr table + realpath cache (earlier pairs) | 8 025, 8 149 (base 7 006, 7 047) | 1 932, 1 870 (base 1 629, 1 655) |
| + cname search + borrowed string reads (s5, 3 runs) | 8 309, 8 195, 8 487 (8 330) | 1 796, 1 848, 1 850 (1 832) |
| + clone / oview class tree (s6, 3 runs) | 8 032, 9 171, 8 607 (8 603) | 1 929, 2 215, 2 012 (2 052) |

Total `/` +35 %, `/nope` +35 %. Per item: (1) strtr + (2) realpath cache together `/` +15 %, `/nope` +16 % (strtr micro: 790 ns -> 100 ns a call). (3) borrowed reads + (4) name search: `/` ~ +3 % (inside the noise at this load), `/nope` +6 %. (5) class tree: `/` +3 %, `/nope` +12 % (noisy). Routes `/`, `/nope`, `/?x=1`, `POST /` byte-identical to php `Kernel::handle` for every build. Compile cost unchanged: cold `-j 8` 127.9 s / 2.54 GB (base) vs 127.6 s / 2.69 GB (s6).

Compiler blow-up found and fixed on the way (the user-reported 17 GB RSS): my first `nrt_cname` was a table INDEXED by class id. Class ids are `ClassDef::stableId` name hashes (up to 2^31), so the table had ~10^9 rows built with a quadratic `.=` of `pack`: the compiler grew to 4-17 GB and never finished (any program that reaches `get_class`). Not a leak of a produced binary. The shipped version is a sorted `{cid, name}` table through `ObjectRuntime::FIND` (binary search). Guard for the other new cache: `realpath_cache_bounded` (50 000 distinct paths, peak memory flat).

Remaining top of `/` (self, main thread, s5): `nrt_clone` 4.7 % (before the class tree), `__nrt_cell_same` + `array_search` 6.5 % (`in_array` over a constant list in `ServerBag::getHeaders`: not done, no safe cheap lowering found), `strtr__bytes` 4 % (was ~12 %), `__nrt_str_release` / `retain` 6 %, `__nrt_a_dtor` 3.5 %, `cell_arg_str` / `cell_str` 3.5 % (now only from non-builtin stdlib callees such as `str_starts_with`).

Shared (non-Native) files touched: `src/Runtime/Stdlib/StringsExtra.php` (strtr), `Fs.php`, `Io.php`, `FsRest.php` (comment) — **Linux gate owed** (the stdlib is compiled into the LLVM `lib/*.o`).

## Round 45 (2026-12-04, `spike/native-r45`; detail: `stdlib.md` §86, `class-tables.md` phase F) — lazy-holder store arms, then a run-time profile

**Part 1 (compile size).** The last big dynamic-store cost was not a per-class switch: 4 430 of a helper's 6 057 arms were lazy-ghost holders, kept one-per-class by `storeSig`. Keyed by slot (+ `:lz<tracked>`) they merge: symfony-app cold `-j 8` blocks 6 641 245 -> **6 165 901 (-7.2 %)**, ops 25.92 M -> 24.07 M, user + sys CPU 343 -> 321 s, max RSS 2.71 -> 2.64 GB (R44 baseline rebuilt from the R44 tree in the same session; load 8-25). The six big helpers 122-134 k -> 66-73 k blocks. What is left is one arm per declared slot (3 432 groups) + the name chain + the class-id chain; a table-driven store needs the declaring class name per row (typed Error text): ~500 lines for -2.5 % of the program, not worth it (`stdlib.md` §86). Gates: gen1 == gen2 == gen3 (`644b04b8e53eb2ff`), native 630 / 0 (+ 1 case below), tally 3 109: 3 102 pass, 3 wrong (`var_dump_closure_nested`, `dyn_prop_parent_subclass_declared`, `dyn_prop_union_isset_magic`), 2 skip (`magic_get_unresolved_method`, `parent_missing_method`), 2 refused (`dyn_prop_isset_untyped_falsy`, `dyn_prop_parent_recv_once`): unchanged. Routes `/`, `/nope`, `/?x=1`, `POST /` identical to php `Kernel::handle`.

**Part 2 (run time), symfony-app native, 1 worker, `wrk -t2 -c16 -d10s`.** Machine: 10 cores, 76 % idle CPU but `vm.loadavg` 5-15 all session (a `coreaudiod` at 97 % of one core, a docker VM, other sessions): never the "quiet, load < 2" of R43, so only A/B pairs run back to back are comparable.

| | `/` req/s | `/nope` req/s |
|---|---|---|
| R43 (quiet machine) | 5 332 | 1 463 |
| R45 before the fix below (4 runs, load 5-13) | 5 652, 5 243, 4 131, 4 670 | 1 410, 1 425, 1 366, 1 398 |
| R45 with the `method_exists` memo (3 runs, same pairs) | 6 997, 6 701, 6 178 | 1 562, 1 503, 1 393 |
| php 8.6 `Kernel::handle` loop (JIT, no HTTP, no syscalls) | 23 064 | 7 931 |

A/B on the same load: `/` **+41 %** (mean 4 681 -> 6 625), `/nope` +3 %. Profile = `sample <worker pid> 10` under wrk (the server is a supervisor + one worker; the worker's main thread runs every fiber; 4 helper threads sit in `read`), parsed by a call-tree script (self time, inclusive time, callers of a leaf). Sampling halves the throughput, so the shares are of samples, not of wall.

Top of `/` (before the fix; 6 246 main-thread samples), by cause:

| share | cause | native gap or inherent |
|---|---|---|
| **19.6 % self `memmem`**, 21 % inclusive | `__nat_method_exists_dyn` = `strpos` over ONE string of every class's method list (`LowerObjects::methodExistsDyn`), per call; `ServicesResetter::resetInstance` asks per service per request (Kernel::boot 29 % inclusive) | native gap. **Fixed here** (prelude memo, ~15 lines): `/` +41 % |
| 12 % self, **18.6 % inclusive** after the fix | `strtr($key, UPPER, lower)` of `HeaderBag` (`all` / `set` / `has` / `get`, ~40 calls a request): `strtr__bytes` (`StringsExtra.php`) calls `strcspn` per hit (each rebuilds the 256-bit mask from the 26-byte map: `__mc_span`), `strrpos` per hit, a `substr` + concat per replaced byte | native gap (stdlib body, shared file). Fix: one pass with a 256-entry map built once per call, or a codegen builtin (the project prefers builtins). Expected `/` +10-14 % |
| 15 % | alloc / free / refcount: `__nrt_str_release` / `retain`, `__nrt_a_dtor`, `__nrt_cell_drop`, `_xzm_*`; the biggest callers are the strtr loop above and `Request::initialize` / `ServerBag::getHeaders` | partly inherent (php refcounts too), partly the cell-argument boxing below |
| 10 % | cell dispatch / lookup: `__nrt_cell_arg_str` -> `__nrt_cell_str` -> `str_retain` on every call of `strrpos` / `str_starts_with` / `strcmp` with an erased (cell) argument; `array_search$mono$p1_vec_cell` -> `__nrt_cell_same` (`in_array` in `ServerBag::getHeaders`: a linear scan of a constant list per `$_SERVER` entry) | native gap: the stdlib string functions take `string`, so a cell argument is unboxed + retained + released per call; a borrowed read for the hot ones -> ~4 %; `in_array` over a constant string list as a compile-time switch -> ~2 % |
| 6.4 % | `nrt_cname` 3 % (a class-name string made per `get_class` / `iter_of` / `method_exists`), `nrt_clone` 3.4 % (`clone $originalContext` in `UrlMatcher::matchRequest`, one per request: ~8 us for 12 properties), `nrt_oview` | native gap: `nrt_cname` should return the interned static name (no allocation) -> ~2.5 %; a per-class straight-line clone instead of the descriptor walk -> ~2 % |
| 7 % | `writev` + `recvfrom` + `kevent` | inherent (one response, one request) |
| rest | the application (event dispatch, routing, `Request` / `Response` construction), spread thin: no function above 1 % | inherent php work; the end-to-end gap to the php kernel loop (3.5x, HTTP on top) is this tail plus the 1.5 % costs above |

`/nope` (error page, 883 req/s sampled): 27.7 % syscalls (`__getattrlist` 9 % = `realpath` of `HtmlErrorRenderer::include` and `LinkStub::__construct` per trace frame; `kevent` 10 % idle wait; two log `write`s 4 %), 8.5 % the `memmem` above (Kernel::boot reset), 8 % `nrt_cname` / `nrt_clone` / `nrt_oview` (VarCloner `Caster::castObject` builds the `(array)` view of every object: 3.6 % self), `FlattenException` + VarCloner 20 % inclusive (inherent php work).

Prioritized plan (expected gain on the route it names):
1. DONE: `method_exists` run-time name memo. `/` +41 %.
2. `strtr` byte map in one pass (stdlib or builtin): `/` +10-14 %. A shared stdlib file: needs the user's say-so for a non-Native change, otherwise a native-only override in `prelude/native/`.
3. `realpath` cache with php's 120 s TTL (php's `realpath_cache`): `/nope` +9 %, and every `include` / `require_once` path check of a real app.
4. Cell-argument string reads without retain / release in the hot string functions (`strrpos`, `str_starts_with`, `strcmp`, `strcspn`) + constant-list `in_array`: `/` +5-6 %.
5. `nrt_cname` returns an interned static string: `/` +2.5 %, `/nope` +2 %.
6. Straight-line per-class `clone` and `(array)` view: `/` +2 %, `/nope` +3 %.
7. Not worth doing: `writev` / `recvfrom` (inherent).

Found: `method_exists($o, '')` was true for a class without methods (the table's `||` matched): fixed with the memo, case `method_exists_dyn_memo`. #892: `method_exists($closure, '__construct' | '__invoke' | 'bind')` is false on both backends (php: true; repro `tests/aot/repro/wrong/method_exists_closure_construct.php`). Shared (non-Native) files touched in the round: none (`prelude/native/reflection.php`, `tests/native/*`, `docs/design/native/*`; `tests/aot/repro/wrong/` gets the #892 repro).

## Round 44 (2026-12-04, `spike/native-r44`; detail: `stdlib.md` §85, `class-tables.md` phase E) — dynamic-name reference stores and prelude stores share helpers

Symfony-app cold `-j 8`, same session, base = R43 head `ac800475b`: blocks 7 635 936 -> 6 641 245 (-13.0 %), ops 29.22 M -> 25.92 M (-11.3 %), wall 128.8 -> 116.1 s, user + sys CPU 390 -> 346 s, max RSS 3.35 -> 2.96 GB; routes `/`, `/nope`, `/?x=1`, `POST /` byte-identical to php (`Kernel::handle`). Why `StoreDynProp_` stayed 19 %: (1) `$o->$n = &$local` (the five DeepClone hydrator closures, ~102 k blocks each inline) was never outlined; (2) prelude owners were skipped (`PDOStatement::makeObject` / `buildRow`, 3 sites, 308 k); (3) an int and a cell index of `$o->$n = &$a[$i]` were two helpers of 134 k. The "line-0 closures" of the R43 note were three of the hydrators (their source line is the store's, the others are rebound-`$this` prelude code). Left (StoreDynProp_ ~1.1 M): 6 helper bodies of ~120-134 k (one per distinct shape: store, ref-elem, ref-local, the prelude's, the bound closures' scope vs a class scope) and two single-site inline bodies (`__mc_unser_set`, the prelude closure of `__mc_mysqli_hydrate` with a rebound `$this`). Found: #890 (PDO `FETCH_CLASS` with a class held in a variable: native "Class not found"), #891 (a declared property rebound by name to an element reference prints an address / crashes).

## Round 43 (2026-12-03, `spike/native-r43`; detail: `stdlib.md` §84, `class-tables.md` phases 3-4) — shared method-call and foreach helpers

Symfony-app cold `-j 8`: blocks 12.27 M -> 7.64 M (-37.8 %), ops -37.1 %, wall 162 -> 125 s, RSS 4.72 -> 3.94 GB; routes byte-identical, wrk unchanged. Method calls on a cell receiver: one `__cellmm_m_*` helper per (method, arg types, result, scope); cell `foreach`: one body over `Iterator`. Property-read helper (phase B) dropped: 1.7 % of blocks left. Largest remaining body kind is `StoreDynProp_` (1.48 M blocks, 19 %: line-0 synthetic closures and `PDOStatement::makeObject`), not per-class arms. Open: #882-#887, #888, #889 (native-only dynamic-name reads from main #876). Re-measured after rebasing on the epic head: blocks 7 635 936 (ops 29.22 M), wall 130 s, RSS 3.47 GB, wrk 5 332 / 1 463, routes byte-identical. Found in the final tally and fixed: isset over a nested static array level threw on a missing outer key once any ArrayAccess class was linked (case `isset_nested_static_arrayaccess`). Tally: 3102 pass, 3 wrong (`var_dump_closure_nested`, #888, #889), 2 skip, 2 refused.

## Round 42 (2026-12-03, `spike/native-r42`; detail: `stdlib.md` §83, `class-tables.md` phase 3) — shared out-of-line cell switches

- Phase 3 of the class-tables plan: a site on a cell (erased) receiver for ArrayAccess read (`offsetGet`), isset / `??` (`offsetExists`, then `offsetGet`), store / append (`offsetSet`), unset (`offsetUnset`), `count()` and property isset / unset calls ONE helper per (op kind, quiet, offset type, scope) of the whole program. The helper (`__cellaa_*`, `__cellmc_*`, `__cellp_*`; `LowerCellShare.php`) holds the class switch and answers an OWNED cell; the site holds it (`holdCellResult`). A site no longer grows with the class set.
- Property READ kept inline: the owned result of a helper is a frame-held slot a fiber abandoned while suspended never drops (`leak_fiber` leaked 13 MB); the inline string read is a borrow. Everything else passed the gate.
- Symfony-app cold `-j 8`: blocks 16 167 205 -> **12 273 391 (-24.1 %)**, ops 60.20 M -> 46.48 M, wall 209 -> 168 s, CPU 816 -> 583 s, RSS 4.90 -> 4.24 GB (same compiler, `NBE_CELL_SHARE`-off baseline). Routes identical to php; wrk `/` 5 109 (R41 5 091), `/nope` 1 382 (1 287).
- Warm-rebuild effect: NONE measurable. Adding an unrelated class re-misses 32.6 % of the object-cache parts with the helpers (16 969 / 52 000) vs 34 % without (17 501 / 51 972): the remaining class-set dependence is elsewhere (method calls, foreach, remaining property read arms).
- Guards: `tests/native/cell_share_size.sh` (12 functions x 8 op kinds: 5 256 blocks at 24 classes, 5 472 at 96; 11 helpers), cases `cell_share_aa` / `cell_share_set` / `cell_share_prop` (24 classes, many scopes, exception line + trace frames). Negative check: dropping the offset type from the helper key breaks `cell_share_aa` / `cell_share_set` (compile), dropping the scope from the key breaks `cell_share_prop` (private access answered); restored.
- Found, not fixed (also on the base): `isset($mixed->obj->a)` threw "Undefined property" natively (fixed in this round); a generator `yield $o['b'] ?? 'g'` over ArrayAccess leaks the dtor result; `??` over a magic class skips the `__isset` order; hooked `isset` answers false.
- Tally (3 100 cases): pass 3 096, wrong 2, skip 2, refused 0 (the two wrong not triaged against the base; the output was cut by `tail`).
- Filed #881 (`Closure::bind` scope does not check visibility).

## Round 41 (2026-12-03, `spike/native-r41`; detail: `stdlib.md` §82, `class-tables.md` phase 2) — dynamic store / unset helpers shared program-wide

- Phase 2 of the class-tables plan shipped: `$o->$n = $v;` and `unset($o->$n);` statements call one helper per (scope, shape) of the whole program, named by a hash of the full key (statement kind, receiver / name / value / result / index types, owner class scope, closure and bind / rebound / unscoped flags); owners the lowering reads by name keep their own. symfony-app blocks 18.42 M -> 16.17 M (-12.2 %), ops -11.8 %, user CPU 840 -> 762 s, wall 229.7 -> 206.2 s, RSS 5.29 -> 5.04 GB; the `DeepClone.php` lowering chunk 38.3 -> 23.8 s. 17 helpers -> 8; the 13 duplicates of 133 971 blocks were one key.
- Guards: `tests/native/dyn_share_size.sh` (24 -> 4 helpers), `dyn_prop_shared_scope` (scope-different same-shape methods / closures vs php; fails if the key drops the scope).
- Found: a statically bound closure (`Closure::bind($f, null, A::class)`) does not check visibility (known ponytail in `memberDenied`); not fixed.
- Routes identical to php; wrk `/` 5 091, `/nope` 1 287.

## Round 40 (2026-12-03, `spike/native-r40`; detail: `stdlib.md` §81, `class-tables.md` phase 1) — cell arms keyed by what they do

- Phase 1 of the class-tables plan shipped: ArrayAccess arms by implementing method (subtree-safe), store / isset / unset slot arms by layout signature, `vis` one arm per visibility with the class from the class id, bag arms class-free. symfony-app blocks 21.87 M -> 18.42 M (-15.8 %), ops -16.3 %, RSS -9 %, user CPU -15 % (same-speed compilers). The prototype's -22.7 % merged readonly slots and a class-free bag key that printed the wrong class; both stay correct here.
- Fixed on the way: `??` / isset over an uninitialized typed property through an erased receiver threw; an inaccessible declared name never reached `__isset` / `__unset`; a parent's private property was "Cannot access" from a child (php: undeclared).
- Open (issues): #878 `?T` store skips the type check, #879 readonly vs type check order, #880 hooked / virtual / union / readonly-unset semantics through an erased receiver.
- Gates: native 618 / 0, 3x `bin/build` identical (d5e90c50ce58df53), tally 3 100 cases: 3 097 pass, 1 wrong (`var_dump_closure_nested`), 2 skip.

## Round 39 (2026-12-03, `spike/native-r39`; detail: `stdlib.md` §80, `class-tables.md`) — class tables: design round

- Design + throw-away prototype, nothing merged. Measured per site kind (symfony-app, 1 235 classes): property read 50 groups / site (median; p90 82), ArrayAccess family 30, method call 19 (p90 32), foreach 4 arms each holding the whole body, dynamic unset 1 176.
- Most arms are one arm per class for the same code: `vis` 51 % of property-read groups, `aa` per class, store / isset / unset slot arms keyed by class, `bag` by class. Re-keying them (flags `NBE_PROTO_*`, stashed): blocks 21.87 M -> 16.90 M (-22.7 %), user 991 -> 744 s, RSS 6.95 -> 6.20 GB, wall 260 -> 200 s (load 22-29). Not audited: the store / isset / unset key (readonly, typed ref, init bit).
- 13 identical 134 k-block dynamic-store helpers (one per function) = 1.74 M blocks; `__call` arms 70 % of method-call groups; distinct (name) arms vs per-site: property reads 2 029 vs 189 474.
- Plan: 1 re-key, 2 share dynamic helpers, 3 shared out-of-line switches (owned result, site holds), 4 one-body foreach + magic thunk rows, 5 tables. Questions for the user: `class-tables.md` §7.

## Round 38 (2026-12-03, `spike/native-r38`; detail: `stdlib.md` §79) — symfony-app: `/nope` 9.4x, compile time measured

- `/nope` (404 error page, 137 req/s, 116 ms) was 80 % `get_declared_classes()`: `LinkStub::getComposerRoot` per trace frame -> `__mc_declared`, an insertion sort over 1 243 erased string compares (4.6 ms a call). Fixed in `prelude/reflection.php`: merge sort on `strcmp`, memoized per `(mask, want)` (the class table is static on both backends). **1 294 req/s, 12.4 ms** (9.4x), `/` unchanged (4 887 req/s), `/nope` bytes identical. Case `get_declared_classes_memo`.
- Still open under it: #846, an initialized EMPTY array static reads unset natively (`isset(self::$v)` after `self::$v = []`), so `LinkStub`'s lazy init re-runs per frame (the memo makes the rerun cheap).
- Compile time, cold `-j 8`: **290 s wall, 1 066 s CPU, 7.3 GB, 771 MB binary**. Front end 47 s + stdlib round / reachable 16 s (single process); lowering 54 s (CPU 118 s: ONE chunk, `DeepClone.php`, is 45 s of it); serial link start 29 s; inline loop 131 s (CPU 614 s); emit 8 s. Warm (all hits) 153 s. `-j 4` 363 s. Hello world 0.20 s.
- 480 bodies (1.1 %) hold 81 % of the 23.2 M blocks; the cost is the per-class arms (`StoreDynProp_`, cell `offsetGet`, cell foreach, cell property reads: 80 % of those blocks). Ranked levers: (1) table-driven arms (R35 a / b): cold ~-95 s, warm ~-45 s, -2.8 GB; (2) cost-based lowering chunk split: ~-33 s cold and warm (changes object layout, not semantics); (3) callee sets / EH leaves computed in the lowering workers: ~-20 s cold and warm. None implemented (1 is the design the round was told not to start; 2 changes output bytes; 3 is a larger move than a measuring round).
- Open: boot of the binary ~10 s; `memmem` is the top non-idle frame of `/` (not traced).
- Shared (non-Native) files touched: `prelude/reflection.php` (`__mc_declared`: merge sort + memo). Load on the machine during the measurements was 11 - 23 (other sessions): wall times are +/- 10 %.

## Round 37 (2026-12-03, `spike/native-r37`; detail: `stdlib.md` §78) — symfony-app boots, routes byte-identical to php

- Root cause of the `DeepClone::prepare` SIGSEGV: a loop body lowered once per walk (foreach over an erased subject) shared its `goto` labels between the iterator and array copies. `Lower::loopBody` scopes labels per copy.
- Six more root causes fixed on the way to the first request (fresh default under a borrowed `??`, `$s ?? throw`, by-ref element of an erased array property, by-ref array arg of a dynamic property, typed `\Closure` static starting as int 0, `['Closure','fromCallable']` as a run-time callable), each with a native case.
- Routes `/`, `/nope`, `/?x=1`, POST `/`: status, `content-type` / `allow` and body identical to php. wrk -t2 -c16 -d15s: `/` 4 844 req/s (p99 8.9 ms), `/nope` 141 req/s (p99 126 ms), RSS flat at 90 MB; php -S (kernel per request) 61 / 58 req/s.
- Native suite 614 / 0; 3x `bin/build` sha256 identical (3f154750b23fc86f); tally (3 100 cases): pass 3097, wrong 1 (`var_dump_closure_nested`, known), skip 2, refused 0.
- Open: `/nope` render path is slow (112 ms); uncaught exception SIGSEGV in `__nrt_uncaught`; #877 (compiler overflows on a 5 000-term `+` chain); a helper method `bagProp` crashed the LLVM-built compiler (not minimised).

## Round 36 (2026-12-02, `spike/native-r36`; detail: `stdlib.md` §77) — symfony-app links; boot reaches `DeepCloner`

- All 10 `NBE_REFUSE_ALL` refusals fixed (unset of untyped / readonly slots, `argFor`, `elemBox`, `exprOf` x2, `coalesce`, `arrayUnion`, `separated`), each with a native case.
- Real build links (~250 s, 6.3 GB). Fixed on the way: dead code after `goto` in a terminated block (mid-block terminator -> `undefined label` ICE), missing `chkexc` after `nrt_bag_set`, uninitialized typed array property under `??=` / `isset`, `parent::m(...$args)`, computed method names on a class named by `::class`, `(string)` of the null string, `return $o->p[] = $x` of a cell, huge-frame stack params.
- Open: SIGSEGV in `DeepClone::prepare` (DeepClone.php:994, by-ref param box address 0 in a ~70 KB frame; no standalone repro yet), so no route is compared. `parent::m(...$args)` runs P's own thunk (`static::class` reads P). A 5 000-term left-deep `+` chain crashes the compiler (not filed).
- Native suite 607 / 0; 3x `bin/build` sha256 identical; tally (3 100 cases): pass 3097, wrong 1 (`var_dump_closure_nested`, known: its expected file is LLVM's rendering), skip 2, refused 0.
## Round 35 (2026-12-02, `spike/native-r35`; detail: `stdlib.md` §76) — symfony-app lowers to the end; per-arm blow-up measured

- `NBE_ATTR=1` (+ `NBE_WORKER_TRACE=1`): blocks per node kind and per source line for every body of 5 000+ blocks. It showed that the lowering of `reconstruct` was not padTails (210) but (1) one held-result slot per *arm* of every cell-receiver switch, dropped at every exit (541k blocks in 4 returns), (2) per-arm calls and pads, (3) dynamic reference stores inside `try`/`finally` that §75's outliner never reached.
- Fixed: arms of one switch share their held slots (`LowerCellObjects::heldSlot`); `outlineDynStores` walks try bodies, catches and finally. `__closure_610` 3.9M -> <0.2M, `reconstruct` 3.4M -> 1.46M, `calculateStatistics` 1.6M -> 0.8M, whole `NBE_REFUSE_ALL` run 157 s / 6.3 GB / 5.0 GB footprint -> 112 s / 2.8 GB / 3.9 GB. Guard `tests/native/arm_size.sh`.
- Open (design): the per-class arms (29-71 groups per site x ~750 sites per body) -> table-driven property read / method dispatch helper (options in §76). Histogram head: `unset of property obj<Exception>::$message` x 3 (untyped slot has no uninitialized state), then 7 singletons. Not linked, no route diffs.

## Round 34 (2026-12-02, `spike/native-r34`; detail: `stdlib.md` §75) — dynamic stores outlined; symfony-app still dies in lowering

- A statement `$o->$name = $v;` (and `= &$a[$i]`) of a user function is a call of one shared helper per function and shape
  (`F__ndynK`, `LowerBags::outlineDynStores`): synthetic `fill` with six statements 7 516 -> 100 blocks; guard
  `tests/native/dyn_size.sh` (also at the end of a full `tests/native/run.sh`; fails on the old lowering). Case
  `dyn_prop_outline` (scope, visibility / readonly / type errors with php's lines, `__set`, bag, reference binding).
- symfony-app (`NBE_REFUSE_ALL=1`, 8 GB watchdog): `__closure_610` 11.8M -> 3.9M blocks, but chunk 114 still dies in
  `DeepClone::reconstruct` (3.4M blocks, no dynamic store in it), `calculateStatistics` 1.6M, `deepclone_to_array` 1.4M. The
  blow-up is not only the dynamic store: look at cell-receiver method-call switches, `invokeDyn` and exception pads next
  (blocks per MIR node kind of `reconstruct` first). No refusal histogram, no link, no routes.
- Open: dynamic *reads* (`dynReadByName`) keep the inline switch (quiet contexts match on the `DynProp_` node).

## Round 33 (2026-12-02, `spike/native-r33`; detail: `stdlib.md` §74) — memory of the lowering worker

Not a retention: the LIR was huge. Fixed: one exception pad per call site repeated every live local's drops (shared tail per drop set, `__fb_` temps in the pad; `reconstruct` +4.3 GB -> +0.47 GB, DeepClone alone 772 -> 472 MB). **Open (blocks symfony-app):** a dynamic-name property store/read (`$o->$name = $v`) lowers to O(names x classes) blocks per site (1535 blocks for one statement in a tiny program; 11.8M blocks for DeepClone's hydrator closure in symfony-app): make it one out-of-line helper per (base, value signature) over a per-class (name -> slot, kind) table. Symfony-app is not linked, the refusal histogram not taken. `NBE_WORKER_TRACE=1` prints per-body size and file.

## Round 32 (2026-12-01, `spike/native-r32`; detail: `stdlib.md` §73) — UNFINISHED (stopped on request)

- Resume 2026-12-02: `NBE_REFUSE_ALL` works with the parallel lowering (workers ship refusals; `tools/native_refuse_all_check.sh`). The symfony-app histogram is blocked by lowering memory: `DeepClone::reconstruct` alone +4.3 GB in a worker (stdlib.md §73). Still does not link.
- symfony-app does NOT link natively yet: ~25 refusal-tail fixes with cases; still refused at `FFICaster::castFFIPointer`
  (borrowed `match` of differently shaped fresh array arms). No native route served; goal 4 (warm build) not started.
- Native traces: entries carry the call site's file; php's frame names for closures / specialisations; `[internal function]`;
  a trait method's file is the trait's (front end).
- Round 0 complete for symfony-app (17 misses → 0, one front-end round; cold to refusal 154 s → 113–121 s, peak 2.68 → 2.38 GB).
- Filed #869 #870 #871 #872. End gates (fixpoint, native suite, tally, xfail) NOT run; a mid-round native suite passed 590/0
  before the last ~6 commits. Linux gate owed (shared front end: VivifyRefArgs, InferScans, InferTypes, InferNodes, InferCalls,
  LowerClasses, LowerFromAst; prelude/exceptions.php).

## Round 31 (2026-12-01, `spike/native-r31`; detail: `stdlib.md` §72)

- symfony-console links natively; `greet Ada`, `list`, no arguments, `greet`, `greet --help`, an unknown command and
  `--help` byte-identical to php (exit codes too; `--help` differs only in the script name).
- Native, at root with a case each: foreach over an aggregate whose `getIterator(): \Traversable` unwraps at run time
  (`__nat_iter_of`); `end()` / `next()` / … of a cell element; `??` / `??=` over uninitialized typed properties; `??`
  over an array static with no default; returns / params / properties / `new` of a class nothing declares are cells;
  unfolded constant-expression and array-literal defaults evaluated at the call; string offsets under `??` with cell
  keys; rebound-closure `parent::m()`; undefined-function traps typed cell; void call values (concat, return, tested);
  `sprintf(...$parts)`; `set_exception_handler` of a builtin name (and the handler stack's pop hole); string into a bool
  parameter; isset of a cell local's element; borrowed object `??` over a local.
- Front end (both backends): a method call on an object of an undeclared class is a cell; a cell-receiver call whose
  candidates are all void is null; `parent::` with no class is a cell; invoking a union of closures is a cell; a join of
  more than six object classes is their common base / interface / a cell; `static $x;` filled only by element stores is
  typed by them; `FunctionDef::$returnHint` (appended).
- Round 0: `#[Overload]` variants, sscanf's helpers and `PHP_SAPI` are demanded; get_defined_functions()' name table is
  data. symfony-app round-0 misses 300 → 17 (still 2 rounds), symfony-console 3 → 0 (1 round, cold 25.7 → 18.2 s).
- symfony-app still refused (handleError, Configuration ciphers closure, DeepClone); no native binary, no routes.
- Filed: #860 #861 #862 #863 #864 #865 #866 #867 (LLVM gaps the new cases expose).
- Tally (3 074 cases): **pass 3071, wrong 1, refused 0** (base 3055 / 1 / 0 on 3 058; +16 new cases pass). No case that
  passed fails. Fixpoint byte-identical; native suite 584 / 0. Linux gate owed (shared front end: InferCalls, InferTypes,
  InferScans, LowerFns, LowerFromAst, FunctionDef).

## Round 30 (2026-12-01, `spike/native-r30`; detail: `stdlib.md` §71)

- Front end (both backends): a call-site-refined `array` param whose sites later hand it string / cell keys moves to
  the cell key channel (a `T[]` getter re-keyed late by NarrowReturns); the LLVM symfony-app boots and answers its
  routes byte-identical to php. An object into a `string` property or out of a `string` function goes through
  `__toString`; a typed scalar static with no default is a cell (uninitialized = null); a closure / value ternary is
  a cell; a null-only element property is cell-elemented; a `#[RefOut]` bare-array out variable is a null cell; a typed
  param a reference-keeping dynamic target may bind is boxed at entry; `new` with a by-ref ctor param copies the
  by-value array param on entry.
- Native: ~25 symfony refusals fixed at root, each with a case (trampoline by-ref elements, `$this` by-ref in dynamic
  calls, float operands of bit / `%` / `intdiv`, clone over mixed `__clone`, cell-receiver unset, `__call` fallback in
  a union, computed string switch, fresh Traversable foreach, dead `instanceof` narrowing, undeclared-class receivers).
- Build: a lowering worker's refusal fails the build (no serial re-lowering of every function: symfony-app warm
  106 s / 4.5 GB → 66 s / 1.2 GB, cold 159 s / 5.6 GB → 123 s / 2.0 GB, to its refusal); `build` of an application uses
  one job per core unless `-j`; landing pads no longer copy the block list (quadratic). The cold build still runs the
  front end twice (243 stdlib functions reached through name tables / prelude bodies miss the static demand).
- Still refused: symfony-app `ResolveNamedArgumentsPass::processValue` (foreach key var typed `Iterator`) and
  `PDOStatement::makeObject` (an unfolded `A | B` default), symfony-console `mb_trim_invalid_utf8` (`end()` of a cell) and
  `Application::doRunCommand` (Iterator protocol over a `getIterator(): \Traversable`; the run-time walk
  is the next step). The parallel lowering names whichever refusal a worker meets first.
- Filed: #849 #850 #851 #852 #855 #856 #857 #858 (LLVM), #853 (native), #854 (front end, both); #859 filed and closed (an intermediate build).
- Tally (3 058 cases): **pass 3055, wrong 1, refused 0** (base 3039 / 1 / 0 on 3 042; +16 new cases pass). No case that
  passed fails. Fixpoint byte-identical; native suite 570 / 0. Linux gate owed (shared front end: InferScans, LowerFromAst,
  VecCopyOnAssign, TypeCheck, VivifyRefArgs, LowerClasses, InferNodes; CLI: BuildCommand).


## Round 29 (2026-11-30, `spike/native-r29`; detail: `stdlib.md` §70)

- Front end (both backends): a docblock claim the code contradicts is dropped with a compile-time warning
  ("docblock does not match", file:line, claimed vs actual), never an error — a param's string key claim at TypeCheck
  (re-infer, re-check), a `@return` key in NarrowReturns; an erased return arm decides the key a `T[]` claim does not;
  array union keeps a cell-keyed operand's key. symfony-app's two front-end errors are gone.
- `build --backend=native manifest.json` compiled applications with LLVM, silently: it now runs the native backend
  (undefined functions trap as in the LLVM build; backend in the build cache key).
- symfony-app refusal tail, each at root with a case: prelude `new C(...$xs)` ctor thunk; undeclared-class and
  multi-kind property hints are cell slots; `match` callable|null arm; a static store's declared type erased; method
  `callable` params the body inspects are `mixed` (per name + position over every class); element read of a callable
  is a cell; method call no class declares typed cell; void call temp is null; ternary join restores a narrowed `$this`;
  static call no class declares raises; `??` over an unstored string local; erased mixed-kind literal is a cell buffer;
  `isset()` of an array static; a nested write's computed keys evaluated once.
- `$o->$name = v` (and `$c->p = v` on a cell): the value is evaluated before the receiver check; message names the
  property.
- Filed: #845 (LLVM: property store on a null receiver crashes), #846 (typed array static from mixed), #847
  (ReflectionFunction of a named first-class callable), #848 (string callable through a method param becomes a Closure).
- symfony-app (native, via `build --backend=native`): front end passes, ~16 native refusals fixed; still refused at
  `UriSigner::sign` (`load_local : unknown`), so no native binary yet. The LLVM build of this compiler links but dies at
  boot (`ResolveInstanceofConditionalsPass`: an `instanceof` conditional's string key read as an int — a `T[]` claim
  over a string-keyed producer the call sites do not prove); no earlier compiler of the epic got past the front end.
- Tally (3 042 cases): **pass 3039, wrong 1, refused 0** (base 3024 / 1 / 0 on 3 027; +15 new cases pass). No case
  that passed fails. Linux gate owed (shared front end: Module, TypeCheck, Main, NarrowReturns, InferNodes, InferCalls,
  InferTypes, LowerFromAst; CLI: BuildCommand, CompileCommand).

## Round 28 (2026-11-30, `spike/native-r28`; detail: `stdlib.md` §69)

- Native only. A typed local the front end later makes a cell reference widens to a cell box with a cell binding
  (`pdo_sqlite_bind`; round 25's rekind left the binding `string`, so the store released a cell as a string). An element
  write through a cell reference stores the array back tagged (#844: the raw buffer read as a float and leaked). The
  hold of an erased `Closure` conditional read an undefined local.
- Promoted: #567 (XPASS), #844. #811: native already prints php's closure view; the LLVM closure-ABI design (handle +
  meta words behind the env's slots) is in §69, not implemented — it renumbers `#N` across the LLVM corpus.
- Tally (3 027 cases): **pass 3024, wrong 1, refused 0** (base 3018 / 2 / 1 on 3 025). No case that passed fails.
  No Linux gate owed (no shared file).
## Round 27 (2026-11-30, `spike/native-r27`; detail: `stdlib.md` §68)

- Reflection compile cost. `mysqli_surface` 99.9 → 2.8 s (1 524 → 65 fns, 668 314 → 12 774 ops, 603 → 166 MB),
  `mysqli_fq_reflection` 85.5 → 3.3 s. Causes: every record function of every rooted class rooted as soon as any
  `__mc_refl_*` builtin was reached; `$o->$name = v` written per (class × property); `Licm` quadratic on many back edges.
- Native: record function families (`ReflData::FAMILY`: ctor / tramp / pdef / attr / consts / ifaces / file / doc / props)
  rooted only when their field reader is reached; the dynamic property store name first, one arm per group of classes that
  store alike (`storeSig`); `Licm` skips a long span holding a call before scanning its entries (64 s → 0.2 s on one body).
- Shared: `ReflectionMethod` / `ReflectionFunction` read the trampoline in `invoke`, not the constructor (prelude/reflection.php).
- Not done: a generic descriptor-driven invoke / accessor (per-member trampolines stay, rooted only where invoke /
  getValue is reachable), per-name trampoline roots, prebuilt prelude descriptors.
- Tally (3 025 cases): **pass 3020, wrong 2, refused 1** (base equal). Linux gate owed (`prelude/reflection.php`).

## Round 26 (2026-11-30, `spike/native-r26`; detail: `stdlib.md` §67)

- Front end (both backends): a non-variable `$expr::member` receiver is evaluated once (it ran three times);
  parameter defaults are const-folded where they are lowered (`ConstFold::foldOne`; a trait alias's copy kept
  `1 + 2 * 3`); reified erased thunks keep the origin's param hints; `#[Struct]` is a plain class on native.
- Native: reified claim routing of the `offsetSet` / `__invoke` calls built from `$b[k] = v` / `$b(v)`; a null receiver
  of a class with no instance raises php's Error (dead method call, fused Ds callback, aggregate foreach); the stdlib
  demand walk roots user-spelled classes; float keys of a cell base boxed (null keys in read arms); `get_class` of a string raises; a cell
  foreach resets the arena by its body's verdict; flow ops skip scalar locals; tagged-word intrinsics inline; reified erased thunks rooted and pass the caller's func_num_args; a cell
  property store arm yielding no cell word joins null.
- Left: `pdo_sqlite_bind` (round 25), #811.
- Tally (3 025 cases): **pass 3010, wrong 1, refused 12** (base 2996 / 1 / 26). No case that passed fails. Linux gate owed
  (`InferCalls`, `LowerFromAst`, `LowerClasses`, `LowerFns`, `LowerReify`).

## Round 25 (2026-11-29, `spike/native-r25`; detail: `stdlib.md` §66)

- One model for writes / references through a borrowed base (a by-value param, a foreach value, a capture): the base
  must be frame-owned, or the node retyped to the slot's real representation. Every refusal of the group was a failure
  to see that, not a missing runtime path.
- Front end (both backends): an element handed to an instance method's by-ref param copies the by-value param on entry
  (`VecCopyOnAssign::$methodRefMasks`); a by-ref foreach over `mk()->arr` evaluates `mk()` once (it ran per element).
- Front end (native only): a foreach value over `vec[unknown]` co-owns its cell; an erased `$r = &$this->$name` alias is
  `vec[unknown]`; an untyped arg handed whole to a by-ref `array` param is a managed borrow (retained first).
- Native: `$GLOBALS['x'][…]` over a typed `global` binding, element writes / unsets through a typed property kept as a
  cell, php's Error for an int / float arm of `$this->$p[$k] = v`, cell globals read where never stored, array locals
  whose null is observed (unset + isset) as cells, typed `#[RefOut]` array args, nested string-offset isset with php's
  inner-fetch key, float-cast ref keys, `$r = &mo()->arr` over an erased receiver.
- Tally (3 025 cases): **pass 3006, wrong 2, refused 15** (base 2996 / 1 / 26). No case that passed fails. New wrong:
  `fresh_base_write_no_leak` (was refused) — its `reference` row leaks, #844.
## Round 24 (2026-11-29, `spike/native-r24`; detail: `stdlib.md` §65)

- By-ref closure ABI: `MemoryAbi::THUNK_REF_ARGC` (argc bit 41, masked with the spread bit by every thunk). A dynamic
  `$r = &$f()` sets it; a by-ref thunk whose box holds a cell answers a REF cell over the box, any other value is boxed
  fresh by the site. Thunks of by-ref functions exist now (value context dereferences); known closures bind directly.
- Front end: a dynamic `$c::m()` chain ends in php's `Class "X" not found` Error instead of null (ponytail: an existing
  class without the method gets the same text); a join of two enum arrays has cell elements; a method call on a scalar
  is typed `cell`; a bare `array` property of a `K|H` receiver is an array; `$erased + [literal shape]` is a
  cell-keyed assoc. LLVM: runtime `class_exists` declares `strcasecmp`.
- Native: discarded / owned-arm borrowed conditionals, a union receiver's shared slot addressed as its declarer's,
  WeakMap / ArrayObject nested writes (fetch for writing, store back) and quiet nested probes / unsets, `(object)$scalar`,
  a provably mismatched scalar at an array parameter raises at the boundary, registry helpers loaded for runtime class
  names and `new $c` reached late, a raising arm of a float conditional.
- Tally (3 020 cases): **pass 2988, wrong 3, refused 27** (base 2974 / 3 / 41). No case that passed fails.

## Round 22 (2026-11-29, `spike/native-r22`; detail: `stdlib.md` §63)

- Backtraces, one frame record: a shadow-stack entry grows to {name, line, object, method name} only when the program
  calls `debug_backtrace` (`ObjectRuntime::$btShift`); a method entry records its `$this` (frame objects). A resumed
  fiber's trace walks its resumers' parked segments (`FiberRuntime::RESUMER` / `BASE_ENT`, `nrt_bt_ctx`). A Throwable an
  internal body builds records line 0 and the user call site's cold exception edge fills file / line (`__nrt_exc_site`):
  the dispatcher's Error, `array_combine`'s ValueError, `new ReflectionClass('Nope')`.
- Lazy ghosts without the manifest: typed slots of candidate classes get init bits; a clear slot runs `__mc_lazy_init`
  on read, write, isset / `??`, reference (`LowerObjects::lazyInit`). ponytail: untyped slots have no bit.
- TLS WebSocket: `$o->sslContext + [...]` lost `verify_peer => false` (front end: an erased property operand is no longer
  "no evidence"; native: every cell-element union CELLIFYs its operands by run-time hint). Linux gate owed (`InferNodes.php`).
- Filed #840 (native: a coalesce default into a borrowed cell local leaks), #841 (exception trace does not hold call args,
  both backends; LLVM passes `leak_fresh_obj_arg_on_throw` only by leaking the argument).
- Open wrong 3: `leak_fresh_obj_arg_on_throw` (#841), `debug_backtrace_limit_and_callee_temps` (#840),
  `var_dump_closure_nested` (#811, LLVM closure ABI).
- Tally (3 019 cases): **pass 2964, wrong 3, refused 50** (base 2956 / 11 / 50). No case that passed fails.
## Round 23 (2026-11-29, `spike/native-r23`; detail: `stdlib.md` §64)

- #840: an erased `Closure` conditional (`$this->h ?? $d`) keeps the plan's borrow — `eraseCallables` records it
  (`Ownership::$borrowedConds`, native only), the site builds it owned and holds it to the frame's exit, no store retain.
- #841 (native): an exception leaving a user frame holds the frame's object / array / mixed arguments in the Throwable's
  hidden `traceArgs` (exit pads only; fib / throw_catch unchanged). LLVM open: no per-call cleanup on a `try` body's
  exceptional edge (the argument leaks to the shutdown sweep); repro stays XFAIL.
- foreach over null throws php's warning text as the TypeError on both backends (user decision; existing null branches
  turned into the raise). Difftest known divergence: `foreach_non_array{,_byref}`, `native_foreach_null_interface_aggregate`.
- #842 (both): a declared `: array` returning an object is php's TypeError at the return. #843 (LLVM): a quiet cell
  element read of a missing key answers null (erased and concrete bases), so unset of a missing level does nothing.
- Tally (3 023 cases): **pass 2980, wrong 1, refused 40** (base 2974 / 3 / 41 on 3 020). No case that passed fails.
  Linux gate owed (`Ownership.php`, `NarrowReturns.php`, `TypeCheck.php`, `EmitLlvmArrays.php`, `EmitLlvmControl.php`,
  `EmitLlvmHmap.php`, `EmitLlvmBuiltins.php`, `EmitLlvmRuntime.php`, `prelude/exceptions.php`).

## Round 20 (2026-11-28, `spike/native-r20`; detail: `stdlib.md` §61)

- Native hash tables (`HmapRuntime`): `__mc_hmap_*` as LIR over `MemoryAbi`'s `HMAP_*` header (EmitLlvm's rules, u32
  slots through the word plus slack), keys by kind and `===`, an `E_HMAP` cycle edge for Ds\Map / Set — the last Ds
  cycle wrong closed; the HMap twins stay for Zend. `ds_map_cycle_leak`'s bound now covers one php-rule collection batch.
- #837 (LLVM): an erased callee pins a property read at a position some function takes by reference, so the by-name
  dispatch arm binds the slot; an erased receiver's property into a cell by-ref parameter writes back. Promoted.
- Native: an enum array out of an erased `array` return converts to the case singletons; a by-ref variable before a
  dynamic spread (an FCC's forwarding closure) rides the argument array as its REF cell.
- Open wrong 11: TLS WebSocket 3, lazy ghosts 2 (manifest `lazy` list), backtraces 4 (frame objects, a resumed
  fiber's resumer frames, the dispatcher's Error line, a temp's drop point), `leak_fresh_obj_arg_on_throw` (trace
  args), `var_dump_closure_nested` (expected file is LLVM's divergent rendering; native matches php).
- Tally (3 018 cases): **pass 2950, wrong 11, refused 55** (base 2946 / 14 / 55 on 3 017). No case that passed fails.
## Round 19 (2026-11-28, `spike/native-r19`; detail: `stdlib.md` §60)

- Front end (refs-m6 decision 6): an element of an erased-element array (`vec[unknown]`, `assoc[string, unknown]`)
  handed to a by-ref param or a builtin's in-out arg promotes the root to a cell channel (`erasedElemRefRoot`); Closure
  methods on erased receivers are typed `cell`. Linux gate owed (`InferScans.php`, `InferCalls.php`).
- Native: by-ref foreach over a `mixed` subject (scoped: separated + cellified in place, or a loop-owned copy of a
  borrowed param; bound per element: the subject checked once — a scalar cell used to SIGBUS); element refs of cell
  locals and nested cell elements; `$cell->__invoke` dispatches non-closures as methods.
- Filed #838 (LLVM SIGSEGV, by-ref foreach over a mixed object), #839 (LLVM, missing int-list element into a typed
  by-ref param, no TypeError).
- Tally (3 017 cases): **pass 2951, wrong 14, refused 50** (base 2946 / 14 / 55). No case that passed fails.

## Round 21 (2026-11-29, `spike/native-r21`; detail: `stdlib.md` §62)

- Native: an untyped never-returning function's result is a cell (`->m()` dispatches by class); an object into an
  array return is php's TypeError; enum vs int targets of one virtual call box apart (`methodRetSig`); a computed cell
  `switch` subject; a void call tested; nested unset through an erased-element array without vivifying; canonical
  int-string keys and string offsets in the miss messages; non-ArrayAccess `$o[k]`, readonly unset / dynamic
  property Errors; `f()[g()] ?? d` on ArrayAccess evaluated once.
- Both backends: #839 fixed (a local array whose element goes to a same-typed scalar by-ref param is cell-element;
  LLVM vivifies `CELL_NULL` in a cell buffer — was `float(0)` through any untyped by-ref param). #838: the LLVM
  SIGSEGV is gone (Error as native); the repro stays XFAIL (`wrong`): no by-ref walk of object properties yet.
- Filed #842 (declared `: array` narrowed to a returned Generator, no TypeError), #843 (LLVM nested unset of a
  missing level on an erased array raises). Not reached: `$ref = &$closure()` (needs a by-ref closure ABI).
- Tally (3 020 cases): **pass 2966, wrong 11, refused 41** (base 2956 / 11 / 50). No case that passed fails. Linux
  gate owed (`InferScans.php`, `UnifiedArrayRuntime.php`, `EmitLlvmControl.php`).

## Build-speed roadmap (2026-11-23)

Self-compile after the memory rounds: 850–930 s wall, front end ~70 s, the rest of the backend on one core. Order:

1. **Parallel backend** — DONE in its first form (`spike/native-speed`, `stdlib.md` §30, [parallel.md](parallel.md)): `-j N` runs the inline loop (inline, optimize, select, encode) in forked workers scheduled over the call graph, with a per-caller inline budget so the output is byte-identical for any N; giant bodies get hull-only liveness and rematerialized constants. Self-compile 670 s (`-j 1`) → 214 s (`-j 9`), backend 598 → 143 s. Left: lowering (~57 s) and the link start (~18 s) stay serial; the front end (~70 s) is the next floor.
2. **Incremental rebuilds** (#814) — FIRST PART DONE (`spike/native-cache`, [module-cache.md](module-cache.md)): the function stays the cached unit (its key already is its lowered final MIR + its callees' keys, so inlining stays program-wide; module-only inlining measured up to +60 % on the benches); literals are named by content, so a one-literal edit misses 1 function instead of 45–177; cache entries hold encoded code pieces (`npc7`), so a warm self-compile places 41 k hits in 2 s instead of 121 s. Self-compile `-j 9`: warm 307 → 180 s, warm after a one-method edit 180 s (1 miss), byte-identical to cold. SECOND PART (chunk granularity) in row 4b: an unchanged chunk reuses its object, but still lowers. Left: lowering (~59 s) and the link start (~16 s) stay whole-program — caching a lowered module needs `Lower`'s program-wide tables (thunks, closure / enum use, raise demand, data order) made order-independent first, the same work as parallel lowering.
3. **Compact LirOp** (`compact-ir.md` §6) — DONE in a revised form (`spike/native-lirop`, `stdlib.md` §32): measured first, the per-op object was not the cost (building one ~120 ns; the passes spent 7–8 µs an op), hash maps keyed by vreg / block id, prelude helpers taking cells, copy-on-write of still-held lists and the text codec were. Shipped: a binary LIR codec (parking 19 → 12.8 s, no deflate, cache `npc8`), per-vreg / per-block state in lists across the passes, a lazy range scan, skeleton strip in place. Self-compile `-j 9` on the same input 210.7 → 182.0 s wall, 520 → 382 CPU s; passes 8.3 → 4.1 µs an op (bench); output byte-identical. The int-list arena stays a memory option (decode ~160 ns an op is `LirOp` construction), not a speed one. Left: serial lowering ~36 s outside parking, the link start ~16 s, `LocalOpt` / `Gcse` string CSE keys, `Ranges` (~1 µs an op), selection's string dispatch on op names.
3b. **Runtime hot-path fixes of PR #819** — DONE (`spike/native-rt-port`, `stdlib.md` §34): bucket-index in-place doubling ported (~3 % on a 1 M-key insert+isset loop); PURPLE/GREEN root skip and the no-libc `strtod` for non-numbers were already native.
4. **Parallel lowering** (also unlocks caching lowered modules, #814 part 2) — DONE (`spike/native-lower-par` audit + cheap fixes, `stdlib.md` §33; `spike/native-lower-par2` fork, `stdlib.md` §35, [parallel.md](parallel.md) §8). No lowered body depends on which body was lowered before it (content-named tables, program-wide sets settled in key order, per-function `spl_object_id` sets, cell return types set before the loop); `-j N` forks lowering workers after `__main` over content-derived chunks (source file; file-less bodies by class / namespace; past 256 functions split by name hash), scheduled dynamically; workers answer parked bodies + skeletons and, at the end, their additions to the program-wide sets, which the parent unions (a conflict throws). Self-compile `-j 9`: lowering 41.9 → 15.1 s, wall 151.4 → 122.9 s, CPU equal, peak footprint 4.73 → 4.55 GB; output byte-identical for any `-j`. Left serial: pre-loop (~6 s), post-loop functions, the link start (~9 s). Pipelining into the inline loop was not built (the loop needs whole-program answers first); 4b replaces it.
4b. **Object per chunk** (user decision 2026-11-24, after 4) — FIRST PART DONE (`spike/native-objchunk`, [object-chunks.md](object-chunks.md), `stdlib.md` §36): one object per lowering chunk plus a program object (data, generated functions, runtime helpers), private-extern symbols, every function selected in the workers (no liveness walk, no post-loop selection), objects written by forked writers; an on-disk chunk cache keyed by the chunk's functions' keys (lowered LIR + callee state, Merkle; cross-chunk inlining unchanged, bodies exported in the bundle) makes a hit chunk's functions final before the loop and links its cached object; chunk objects deterministic for any `-j` (5711 ELF objects of the native cases, arm64 and x86_64). Left: lowering skipped for an unchanged chunk (MIR key; lowering reads other bodies, e.g. closure captures) and the link start from per-chunk summaries (EhVerify leaves is not distributive; refs / hot / maxArgs are reverse facts) — object-chunks.md §2.1, §2.4. Original plan: each worker runs its chunk end to end (lower → inline → select → its own `.o` on disk), the parent only runs `cc` over all objects, as the LLVM path does with split parts. Gains: the serial parent work after the front end (lowering merge, link start, parking, transfer, object assembly) goes away; an unchanged chunk reuses its `.o` without lowering (#814 part 2 at chunk granularity); the parent stops holding the whole program's LIR. Needs: stable, content-derived chunk boundaries (module / namespace / file, many small chunks scheduled dynamically for balance); program-wide tables, runtime helpers and data in one program object; exported compact bodies of small functions for cross-chunk inlining (ThinLTO-import style, part of the chunk's cache key), since chunk-local inlining costs up to +60 % on the benches; lld on Linux for a parallel link.
5. **Prebuilt vendor** (#815): composer packages compiled once into `.o` + `.sig` libraries, so the front end skips `vendor/`. Needs trait and generic bodies across `.sig`.
6. **Front end** (~70 s, the floor after 3–4): per-pass profile DONE (`spike/native-fe`, `stdlib.md` §37). The native surplus over the LLVM path was not the stdlib from source (~470 functions, ~2 %) but the whole reflection API that `new $c` turned on: 19.7 k synthesized functions (method trampolines, property accessors, defaults, docs) through every pass and the backend. Fixed: a run-time class name synthesizes the class registry only (constructor trampolines, interface lists). Self-compile `-j 9`: wall 124.5 → 91.6 s, CPU 320 → 201 s, front end 70 → 61 s, parent peak 3.97 → 2.92 GB; front-end CPU now ~9 s over the LLVM path's (`InferTypes native` after `eraseUnknownParams` ~4.5 s, the `externCallees` rounds walk ~3.5 s, the stdlib index under `--no-cache`). Prebuilt native stdlib object: not worth it (~2 % of the front end; native inlines stdlib bodies). Next: the LLVM path's own cost — 12 full `InferTypes` runs, `NarrowReturns (full)` ~55 % — fewer or semi-naive re-runs, per-function inference with summaries, cache and parallel workers (#817, `front-end-modules.md` on `perf/fe-modules`).
7. **Self-host on native** (user decision 2026-11-24): after 3–4, `bin/build --native` (flag) once the natively built compiler reaches the fixpoint and passes all of tests/aot; native becomes the default after the Linux gate and difftest, LLVM stays behind a flag. From-pin bootstrap goes native only after a release that ships the backend and a `BOOTSTRAP_VERSION` raise (two-step rule). **Fixpoint REACHED** (`spike/native-selfhost`, `stdlib.md` §39, `94b83a823`): `mc1` = native(src) by the LLVM-built compiler, `mc2` = `mc1` native(src), `mc3` = `mc2` native(src); `mc2` and `mc3` have identical sections (only `LC_UUID` and the signature differ), `mc1` and `mc2` emit byte-identical objects for all 510 `tests/native` cases; `generics_reified_misfit_arg` passes. Ten native fixes on the way (cell reads of typed elements, a stale tombstone count, conversions at typed / erased boundaries, borrowed-conditional holds, a polymorphic property into a cell local). `bin/build --native` exists as a flag (pass 1 native). **Round 7** (`spike/native-mc1`, `stdlib.md` §47): the `array{…}|null` element row closed (a nullable shape is a cell natively), #824 / #825 / #823 fixed on the LLVM path; **all of `tests/aot` passes under `mc1`** (2 991 / 0 of 2 993, two skips as under `bin/manticore`); `mc1`'s self-compile equals the LLVM-built compiler's byte for byte except `LC_UUID` and the signature (49 B); `bin/build --native` runs the native backend end to end (no pass 2, no clang): gen1 == gen2 == gen3 byte for byte; `mc1` self-compiles at the LLVM-built compiler's speed (109 s / 221 s user vs 101 s / 228 s). Left before the default: the Linux gate (amd64 and arm64) and difftest for the LLVM emitter changes and `mc1`, then the `BOOTSTRAP_VERSION` two-step. Was left before this round: the `array{…}|null` element row (16 `tests/aot` failures under `mc1`, every dynamic call with a spread), the rest of tests/aot and the native tally under `mc1`, speed (~2× small programs; the self-compile was ~9× from per-call conversion of cell-held arrays at typed boundaries, now **1.6×** user CPU — 147 s / 325 s vs 93 s / 205 s: a read-only cell-element param takes the typed buffer, a by-ref local agrees with a concrete-element param, `spike/native-conv`, `stdlib.md` §42; the front end is the rest, 1.55×), #824 (LLVM path), the Linux gate and difftest.
7b. **Stdlib written once, in PHP** (#821, user decision 2026-11-25; after the current front-end rounds): `bench/cases` native vs LLVM is 2.1× geomean — compute cases at parity (0.6–1.1×), string / stdlib cases 3.5–21× (json_utf8 21×, explode 12×, strops 9×), because LLVM carries 191 hand-written `bi*` IR builtins native lacks. Plan: a small documented intrinsics set for stdlib / prelude (unchecked byte load/store, reserved-capacity strings, memchr/memcmp/memcpy, COW-free append, hash probes; each with a PHP fallback body), native optimizer passes that make that code fast (bounds-check elimination, LICM, loop refcount elision, string len/ptr in registers), then migrate builtin by builtin and delete each `bi*` emitter at parity. Pilots: explode, strops, json_utf8, crc32, in_array_int. Removes the ~70k-line emitter port from the LLVM removal path. **Round 1 DONE** (`spike/native-unsafe`, [unsafe-stdlib.md](unsafe-stdlib.md), inventory [unsafe-inventory.md](unsafe-inventory.md), `stdlib.md` §38): the unsafe surface `Runtime\Unsafe` (int addresses over the raw-memory builtins both backends and the pin already lower, libc memchr / memmem / memcpy, one new builtin `__unsafe_str_alloc`); `strpos` (was a `substr` per position), `substr_count`, `__mir_str_replace_one`, `__nat_explode` rewritten on it, a typed `str_replace__s3` overload, native small-string free lists. explode bench 14.7× → 1.57×, strops 19.4× → ~1.4×; no emitter deleted (LLVM on the PHP bodies is 1.3–1.7× slower: the stdlib `.o` boundary). Left (round 2): native array small-object pool (the whole explode residual), checked-arithmetic / bounds elimination in byte loops (a PHP SWAR strtoupper is 1.56× the LLVM builtin, the LIR helper 1.31×), `Ffi\Ptr`-typed surface, `MANTICORE_UNSAFE_CHECK`, the analyzer gate, then json / crc32 / in_array / implode / sort. **Round 2 DONE** (`spike/native-unsafe2`, `stdlib.md` §40): native array block pool (LLVM's size classes; 9-element-list micro 0.54 → 0.23 s, LLVM 0.18; explode micro 1.07×); byte loops: indexed `ldrb` / `strb` for a run-time offset, no overflow check on a bounded `while` step, `wrapping_*` as plain ops (were calls into limb twins); surface on `Ffi\Ptr`, `MANTICORE_UNSAFE_CHECK` via the `__unsafe_checked` builtin (native suite green under it), analyzer rule `unsafe.outside-runtime`, stubs without the surface; native strtoupper / strtolower on the PHP body (1.21–1.24× of the LLVM builtin, was 1.9× with the LIR helpers, now deleted); crc32 slicing-by-8 body (3.6× → 1.14×). Int overflow: both backends throw `ArithmeticError` as documented; `**` wraps on LLVM only (#823). Geomean 2.11× → 1.70× (57 cases). Left (round 3): json (5–12.6×: two-pass escaper, `ByteWriter` encoder), in_array_int / sort / implode_int (scalar LIR scans vs LLVM vectorized: optimizer), dyn_dispatch, bcmath, sprintf. **Round 3 DONE** (`spike/native-unsafe3`, `stdlib.md` §41): profiled first; json escape two-pass exact size on the surface (json_utf8 12.7× → 3.3×, escape_heavy 4.8× → 1.6×), encoder on one by-ref buffer + one Ryu run per float (json_objects 11× → 6.5×, records 7× → 4.5×), decoder byte reads on `load_u8` + strspn / strcspn span scan (decode* 5.5–7.6× → 2.4–3.3×), trim one-byte masks (bcmath 2.9–3.7× → 1.2–1.4×), native dynamic-dispatch lookups memoized (dyn_dispatch 5.8× → 2.6×), all-int `sort` on raw words (4.6× → 1.65×), unrolled native array walk (in_array_int 4.3× → 3.1×), implode / sprintf small fixes. Geomean 1.70× → 1.36×. No emitter deleted. Left (round 4): native string `===` through cells, property `.=` copies (quadratic), json walker cell traffic + PHP Ryu, NEON/`ldp` scans, string-keyed literal arrays from a template, sprintf per-site spec, `$o->$m()` direct resolve. **Round 4 DONE** (`spike/native-unsafe4`, `stdlib.md` §43): the prelude memo ownership bug fixed at the producer (a dynamic class / method name the native resolver keeps is heap, `new $c($arg)`'s arguments escape on both backends; `str_from` copies dropped); string `===` against a literal / a string cell by bytes (no `__nrt_cell_same`); `$o->s .=` in place (was quadratic; 4 M appends 0.19 s, LLVM 0.25); string-keyed literals entry by entry (assoc_small 2.2× → 1.37×, alloc_churn 2.5× → 1.19×); json short decimals without Ryu, class keys escaped once, recursion bookkeeping only past depth 32, object views in place (json_objects 6.6× → 4.9×, json 4.2× → 3.2×); `$o->$m()` by row (method-name mono 285 → 78 ms, LLVM 36); sprintf `%d` / `%s` without snprintf (2.4× → 1.85×). Geomean 1.37× → 1.29×. Left (round 5): NEON / `ccmp` in the encoder for the scans (in_array_int 2.8×), implode_int floats (2.4×), json decode (2.1–3.1×) and the generic json walker's cell traffic (records 3.7×), sprintf per-site spec, the regalloc spilling loop-carried values around calls. **Round 5 DONE** (`spike/native-codegen`, `stdlib.md` §45): sprintf / printf with a literal format parsed at compile time (1.83× → **0.80×**), in_array over an int list four words per test through a `cmp` + `ccmp` chain (LIR `eqany`; 2.87× → 1.54×), the allocator's spill choice by loop-weighted cost and caller-saved registers saved around calls (within noise on the benches), #826 (array_sum / array_product promote to float on overflow, both backends), #827 (an LLVM prologue copy of a cell-typed `?array` param; the compilers now agree). Geomean 1.24× → 1.22× (base re-measured the same day). Left (round 6), by expected gain: a native LIR json encoder (the ten json cases are ~80 % of the remaining log gap: records 3.7×, objects 4.8×), json decode (2.0–2.9×), value ranges on loop-carried ints to drop overflow checks (loop 1.34×), implode_int's floats (2.4×), dyn_dispatch's callable-array / static-name rows (1.67×). **Round 6 DONE** (`spike/native-json`, `stdlib.md` §46): json_encode / json_decode walked in LIR (`JsonRuntime`: tag / element-hint dispatch into one buffer, SWAR + one-pass UTF-8 escapes, short-decimal floats, object `(array)` views; a decoder with a bail to the PHP parser for every error) — json_records 3.77× → 0.97×, json_objects 4.77× → 1.60×, json 3.22× → 1.13×, json_utf8 2.91× → 0.96×, json_decode* 2.0–2.9× → 1.07–1.35×; value ranges on LIR drop provably safe overflow checks (loop 1.33× → 1.18×; tracked vregs limited to those reaching an `ovf`, compile-scaling guard green); short-decimal floats shared by echo / casts / json and `implode` of int / float arrays in place (implode_int 2.43× → 1.07×). Geomean 1.22× → **1.03×** (57 cases). Filed #828, #829. Left (round 7): dyn_dispatch (1.66×), in_array_int (1.55×, NEON), sort / generator_yield / explode (1.45–1.5×), json_objects' per-object view (1.6×), json_deep's per-level list alloc (1.47×), fibers (1.3×). **Round 8 DONE** (`spike/native-simd`, `stdlib.md` §48): vector scan ops in both encoders (arm64 NEON, x86_64 SSE2; LIR `veqw` / `vfindb` / `vcntb` / `vrepb` over never-allocated scratch vector registers) — in_array over a packed int list eight words per test (1.61× → 1.11×), the unsafe byte scans `find_byte` / new `count_byte` / `replace_byte` as vector loops (explode, a fused one-byte str_replace, 1.46× → **0.29×**; strops 1.06× → 0.75×); dynamic calls through a per-site four-way inline cache (`$o->$m()`, `[$o, 'm']`, `['C', 'm']`, string callables; the key strings held while cached) and a memoized constructor row for `new $c` (dyn_dispatch 1.67× → **0.63×**); sort() of an int list in place in LIR (1.61× → 0.93×); json_encode of plain user objects from their slots, no `(array)` view (1.63× → **0.63×**); array destruction by hint (json_deep 1.62× → 1.26×); a generator foreach without `Generator::current()` (1.56× → 1.49×). Geomean 1.009× → **0.919×** (57 cases, same-day base). Filed #830, #831. Left (round 9): 14 cases above 1.2× — json_decode* (1.32–1.35×), alloc_churn / spectralnorm (1.32–1.33×), fibers (1.28–1.29×), json_deep (1.26×), http_* / funcarr / htmlspecialchars / assoc / typed_coerce (1.21–1.26×), generator_yield (1.49×), dyn_dispatch's property reads by run-time name (3–5× per row) and `new $c` (2.3×); the self-compile wall (1.10×). **Round 9 DONE** (`spike/native-rt9`, `stdlib.md` §49): json_decode interns object keys (the LLVM path's `jd_key`), `find_str` / `ix_build` / the dtor read cached hashes, skip immortal keys, release nested arrays inline (json_decode* 1.30–1.33× → 1.01–1.04×, json_deep 1.23× → 1.09×); `Unsafe\find` scans for the first byte, `memmem` only past 8 false starts (http_* 1.23–1.26× → 1.02–1.05×); loop calls inlined by their size without raise paths (spectralnorm 1.26× → 0.95×); int cells inline in to-int, int parameters and `%` (fibers 1.26–1.29× → 0.98–1.00×, typed_coerce 1.21× → 0.91×); generator foreach without `valid()` / `next()` calls; borrowed array-element receivers; literal property names by address (prop-read mono 22 → 8 ms, LLVM 8); `substr` parts of a concat copied from their source (htmlspecialchars 1.21× → 1.08×); constant multiplies after ValueRange as shift + add (loop 1.19× → 0.97×); index buckets from the array block pool (alloc_churn 1.29× → 1.06×). Geomean 0.949× → **0.886×** (57 cases, same-day base). Filed #832, #834. Left: generator_yield (1.34–1.40×: one resume call per value), assoc (1.11–1.16×), crc32 (1.13×), dyn_dispatch's `new $c` (31 vs 15 ms) and prop-read poly (15 vs 5 ms). **Round 11 DONE** (`spike/native-rt11`, `stdlib.md` §52): crc32() / hash('crc32b') on the ARMv8 CRC32 instructions (native LIR op `crc32` + encoder; LLVM `llvm.aarch64.crc32*`), zlib on x86_64 (crc32 1.16× → **0.78×**); loop accumulators that turn int|float are typed int|float (were plain cells) and stay unboxed through a returned local; native int|float doubles stay in fvregs, a division under a float consumer runs in doubles behind one leaf range test, constant divisors strength-reduce (division micro `$s = 0` 0.34 → 0.28 s, LLVM 0.79 → 0.36; `$s = 0.0` 0.19 → 0.11, LLVM 0.08); string-key probes compare short keys in place; `new $c()` through a per-site constructor cache (new-cls 637 → 183 ms per 10 M). Geomean 0.883× → **0.870×** (57 cases, same-day base). Left: generator_yield (1.42×, not located), assoc (1.11×), native loop unrolling, the float-context shortcut on LLVM, prop-read poly. **Round 12 DONE** (`spike/native-rt12`, `stdlib.md` §53): generator_yield was the stack, not the code — callee-saved pairs saved and restored by x29 kept a value live across a call a full store-to-load forwarding latency on its chain (Apple cores forward through the same sp slot); now by sp (generator_yield 1.44× → **0.93×**, assoc 1.11× → **0.98×**); Licm hoists out of loops whose cold overflow arms come back into the span and loops holding raise paths (division micro 0.109 → 0.085 s = LLVM; unrolling not needed); `$o->$name` holds one cell per site and classes reading alike share an arm (prop-read poly 15 → 9 ms, LLVM 5). Geomean 0.873× → **0.863×** (57 cases, same-day base). Left: fib (1.12×: no edge refinement / half-bounded ranges in ValueRange), prop-read poly (1.8×: a name-first switch), the LLVM float-context shortcut. **Round 14 DONE** (`spike/native-rt14`, `stdlib.md` §55): ValueRange keeps half-bounded ranges and learns from branch edges (a `cbr` narrows both operands on each edge, an `ovf` its result on the no-overflow edge; widening bound by bound): fib's `$n - 1` / `$n - 2` carry no overflow check (fib 1.10× → 1.08×, the rest is the prologue); `$o->$name` name first — the literal's address, then the bytes, then one arm per class group per name, no class test where every class has the slot at one offset, a four-entry per-site (class id, name address) cache past six names; ownership drops of cell locals test the tag inline (were a call per `$s += $cell`). prop-read poly 15 → 6 ms (LLVM 5; a 20 M micro 134 → 58 ms, LLVM 58), mono 9 → 4 ms (LLVM 8). Geomean 0.875× → **0.862×** (57 cases, same-day base). Left: fib's frame (4-instruction prologue vs LLVM's 3, a compare not fused with `$n - 2`), the LLVM float-context shortcut.
7c. **Self-built compiler as the standing benchmark** (user decision 2026-11-25): the compiler built BY native, compiling with native, is the main metric of the epic (item 8 bar). (a) Every round records its self-compile wall / user CPU / peak RSS next to the LLVM-built compiler's, in its `stdlib.md` section. (b) After the cell/typed conversion round: a scaling guard in the native tests — compile a generated input of size N and 2N (functions, classes, call sites) and fail when time or memory grows clearly super-linearly (e.g. > 2.6× for 2× input), so an accidental O(n²) (like `EhVerify` converting the leaves map per call) is caught before it costs minutes. **Round `spike/native-mem` (`stdlib.md` §44):** (b) DONE — `tests/native/scaling.sh` (N/2, N, 2N; fails when the second doubling costs > 2.6× the first in CPU or peak RSS), run by a full host `tests/native/run.sh`. (a) `mc1` / LLVM-built, self-compile: peak footprint 3.76 → 2.12 GB (**0.72×**, was 1.27×; a nullable `array_pop` cell floored a recursive group of `array<string, int>` signatures in `Flow\Forward` to cells and every MIR node kept a converted state copy), user CPU **1.03×**, wall **1.10–1.13×** (was 1.21×; dense dispatch tables, string-key lookups). Left for wall: the parent's serial code is ~1.1–1.5× slower phase by phase (stdlib index, stdlib rounds, eh strip, inline graph), and `Walk::children` converts `Block::$stmts` (cell-element in the compiler's own types on both backends) per call. **Round `spike/native-codegen` (`stdlib.md` §45):** wall **1.09×** (102.6–105.0 s vs 94.3–95.5 s), user 1.01×, footprint 0.77×. #827 fixed (an LLVM prologue copy of a cell-typed `?array` param made the LLVM-built compiler skip a whole-module rescan): `mc1`'s output now has the same `__text` size as the LLVM-built compiler's (§44: 614 functions differed); `__TEXT,__const` still differs by 528 B in closure cycle-collector tables (the #824 shape). The allocator round (cost-based eviction, caller-saved registers saved around calls) did not move the serial phases measurably; the wall gap is still the parent's serial code. **Round `spike/native-rt9` (`stdlib.md` §49):** wall **1.11×**, user 1.01×, footprint **0.91×** (re-measured: the §48 0.92× is real, not host load). Bisected by compiling each older tree with this round's compiler: the ~0.25 GB step is in the compiler's own source at `8c0879ccc` (round 8, per-site inline caches for dynamic calls); cause not found yet (no growth on generated inputs, dynamic-call shapes leak-free under a destructor probe); next: a heap diff of the parent at peak. (b) The scaling guard now counts instructions retired and peak footprint on macOS (`-j 1`): 2.16–2.17 at any host load (CPU time had read 2.45–2.58), `SCALE_SELFTEST=1` (a fake quadratic compiler) 3.37, FAIL. **Round `spike/native-rt11` (`stdlib.md` §52):** the footprint step found and fixed — every dynamic-call site's inline-cache `calli` carried the names of all the program's thunks as its target list (round 8); now `resolver,*`. `mc1` footprint 2.41–2.48 → **2.22–2.23 GB** (**0.85×** of the LLVM-built compiler's), wall **1.04×**, user **1.00×**. **Round `spike/native-rt12` (`stdlib.md` §53):** wall **0.96–1.00×**, user **0.94–0.95×**, footprint **0.81–0.83×** (the callee-saved slots by sp).
8. **End state** (user decision 2026-11-24): native is the primary backend; LLVM becomes secondary. **Revised 2026-11-25 (user):** LLVM is removed ONLY if native is about equal to LLVM or better on all three: compile speed, compile memory, and runtime speed of the built programs vs LLVM `-O2` (working bar: each within ~10 % or better; the measured pair is the compiler built BY native compiling with native vs the compiler built by LLVM compiling with LLVM, on the self-compile end to end, plus the `bench/cases` geomean for runtime); if native does not clear that bar, LLVM stays as the second (optimizing) backend. Goals: fast builds (cold ~40–50 s self-compile, warm seconds), lower compile memory, one place to add a feature, PHP-specific optimizations (exception flag in a register, a light calling convention for runtime helpers, rc- and tag-aware register allocation, inline caches, later stack maps). Removal criteria: tests/aot refused 0 / wrong 0 on native; Linux arm64 + amd64 and macOS gates green; native self-host at the fixpoint as the default; runtime speed of native code within an agreed margin of LLVM `-O2` on the benches and the compiler itself (needs measurement and a native optimizer round: GVN, LICM, loop work, better allocation); debug info, FFI, fibers/async covered. A shared LIR feeding LLVM is not worth building under this goal; once native passes all of tests/aot, new features land native-first.
9. **Beyond parity** (user decision 2026-11-26, after 8): the aim is to beat LLVM, not only match it. Compile speed and memory: native already compiles `src` faster with the same host compiler (~92 s vs 106–159 s through LLVM: no textual IR, no clang, no LLVM pass pipeline); further headroom is the chunk cache, prebuilt vendor (#815) and incremental builds. Runtime on typical PHP code (strings, arrays, objects): wins from what LLVM cannot know — whole-program view across the stdlib boundary (LLVM cannot inline across the stdlib `.o`, PHP bodies run 1.3–1.7× slower there), ownership-aware refcount / COW elision, the exception flag in a register and a light calling convention for runtime helpers, closed-world devirtualization (`$o->m()` by hierarchy, `$o->$m()` by table row), escape analysis to stack / arena, array and string facts (bounds checks, precomputed hashes of constant keys), tag-aware register allocation. Pure numeric loops: hold within ~10 % of LLVM with a basic SSA set (GVN, LICM, SCCP), a proper linear-scan allocator and NEON / AVX in hot scans — LLVM's mature register allocation, scheduling and vectorization stay its strength there.


Target: cold backend 20–30 s at `-j 9`, warm rebuild seconds.

Shared-memory threads are not on this list: the runtime has non-atomic rc, a per-process arena and exception slot (`docs/async.md`), so parallelism here means processes.
