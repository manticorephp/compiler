# Native backend: exceptions

Status: **steps 1-8 implemented** (steps 1-2 on `spike/native-exc`, 3-7 on `spike/native-exc2`, 8 on `spike/native-m3`; see "As built" at the end); step 9 design (2026-11-17), for `src/Compile/Native` (see `backend.md`).
**Where this design and the code differ, the code wins** (hand-writing guide: `lir.md`, `runtime-helpers.md` §6, `abi.md` §1.3): there is no `raise` op (a raise is `call nrt_new_<id>`, `setexc`, a branch to a pad or `ret 0`); there is no `__nrt_exc` spill word and no FFI-callback trampoline; fibers (`fibers.md`) zero `x28` / `r15` in the switch and pass state through the `\Fiber` object; a `calli` with an empty target list counts as never leaving an exception (`EhVerify::callLeaves`), not as always may-throw.

Mirrors the LLVM path's error-return model (`error-return-exceptions.md`, PR #670) and
keeps the no-LLVM rule: every helper below is `Native\Runtime` LIR or PHP compiled by
this backend.

## 1. Model: error return, pending exception in a reserved register

| option | throw cost | happy-path cost | FFI callbacks / fibers / generators | verdict |
|---|---|---|---|---|
| table unwinding with our own unwind info (compact unwind / `.eh_frame` + LSDA + personality) | µs per frame (the LLVM path measured 5–8 µs/throw before #670) | 0 instructions | needs CFI for every frame we emit, a personality, LSDA writer; unwinding through C frames = UB without their tables | **no**: the thing #670 removed, plus a big emitter |
| setjmp/longjmp per try | ~50 ns | `setjmp` (saves ~20 regs) at every try entry; every frame with owned locals needs a registered cleanup record | longjmp over C frames skips their cleanup; owned-local drops need a shadow cleanup stack | **no**: leaks unless every owned local is registered, cost on every try |
| error return, slot in memory (LLVM path) | ~ns per frame | `adrp`+`ldr`+`cbnz` per may-throw call (adrp hoistable at the price of a register) | C never sees it; trampolines poll | good |
| **error return, slot in a reserved register `x28`** | ~ns per frame | **one `cbnz x28` per may-throw call**, 0 on every return path | same as above, trampolines save/restore `x28` | **chosen** |
| error return, flag in `x1` / NZCV | ~ns | `cbnz x1` in caller **plus** `mov x1,#0` (or a flag-setting op) before every `ret` of every may-throw function | collides with any future 2-word return (cell = tag+payload) | no |

**Decision.** Same semantics as the LLVM path: one pending-exception value per thread of
PHP code, tested after every call judged may-throw, a frame with a pending exception
leaves at once through its propagate path. Representation differs: the pending Throwable
lives in **`x28`** (named `xexc` below), reserved for the whole program — never allocated by
RangeScan, never saved/restored by Isel, never used as Isel scratch. `x28` is callee-saved
in AAPCS64 (Darwin and Linux), so libc returns it unchanged: a C call needs no check and
cannot clobber a pending exception.

- `xexc == 0`: nothing in flight. Nonzero: the Throwable's object pointer, owning +1
  (MemoryAbi object: descriptor at `OBJECT_DESCRIPTOR_OFFSET`, class id at descriptor
  `DESCRIPTOR_CLASS_ID_OFFSET`), exactly what `@__mc_exc` holds (`ExceptionRuntime.php:13`,
  as-built item 5).
- *(Design only, not built: no `__nrt_exc` word exists.)* A bss word `__nrt_exc` was to be the spill home at the boundaries: callback trampolines,
  fiber switch, atexit, the uncaught handler.
- `_main` (Isel `mainStub`) saves the C caller's `x28`, zeroes it, calls `__main`, tests it
  (uncaught → §3.7), restores it. Same for every C-callable trampoline.
- Cost vs memory slot: `x19–x28` → `x19–x27` for values live across calls (9 instead of 10).
  `spills.php` / `opt_string_spill` show the extra spills, if any.

Boundaries (same rulings as the LLVM path):
- **FFI callbacks** (when FFI arrives): trampoline `__nrt_cc.<fn>` = save C's `x28`, load
  `__nrt_exc` into `x28`; if nonzero, return 0 without running (as-built item 7: C keeps
  calling qsort comparators after a throw); else call; store `x28` into `__nrt_exc`, restore
  C's `x28`, return result (0 when pending). The PHP caller of the C function loads
  `__nrt_exc` into `x28` after the C call and checks: the exception is deferred, never
  unwound through C.
- **Fibers** (when they arrive): a switch happens only inside `resume`/`suspend`, both
  may-throw calls, so `xexc` is 0 at every switch (as-built item 2). The switch code saves
  callee-saved regs; it must **not** restore a stale `x28` — it zeroes it, then the resumed
  side's propagation (fiber entry returning with `x28` set → trampoline stores `__nrt_exc`,
  switches, resumer loads it) delivers the throw.
- **Generators** (when they arrive): the resume function is an ordinary frame; a throw
  propagates out of `resume` like any call; `$gen->throw($e)` = `x28 = e` then a branch to
  the resume point's landing. Try state that must survive a yield (pending flag/value of a
  finally, try-entry arena depth) lives in frame slots, the role of
  `TryCatch_::$genPendSlot` / `$genBtSlot` (`Nodes.php:919`); `Yield_::$ownLive` is the drop
  set for destroying a suspended frame.

## 2. Where nothrow knowledge comes from

One authority per kind of callee, all decided **in `Lower`, on MIR**, never re-derived from
LIR text:

| callee | source | 
|---|---|
| user / prelude function | `NothrowSummary::callMayThrow($callNode)` (`NothrowSummary.php:138`), built once by `Native\Program` via `NothrowSummary::fromModule($module)` over the same module `Lower` reads |
| PHP builtin lowered inline / to a runtime helper (`strlen`, `str_repeat`, …) | the builtin's own lowering: it emits `raise` for the cases that throw (§3.8); the call after it is nothrow by construction. `NothrowSummary::builtinNothrow` (`:603`) already agrees for the subset |
| `Native\Runtime` helper (`__nrt_*`) | **computed from its LIR**: `Runtime::mayThrow(sym)` = the helper contains a `raise`/`setexc`, or calls a helper that may (fixpoint over the reached helpers' call ops; they are already walked in `Runtime.php:87`). No hand list. Today: none throw; `str_release` becomes may-throw only when object releases can run a destructor (`NothrowSummary::releasesRaise()`, `:109`) |
| libc | never |
| indirect call (closures, dispatch) | the `calli`'s target list decides (`EhVerify::callLeaves`): every target in the program is joined; an empty list (unknown target) is treated as never leaving an exception. Lower must therefore give a `calli` its full target list |

Soundness net (cheap, because LIR is structured — unlike `EhLowerIr`'s text scan):
`Native\EhVerify`, run after Lower, before Optimize. Per function: `leaves(f)` = some path
from a `setexc`/`raise`, or from a may-throw call's exceptional edge, reaches a `ret`
without a `takeexc`. Fixpoint over the program's LIR call graph. **Every `call` not followed
by `chkexc` must target a symbol with `leaves = false`**, else a compile error naming caller,
callee and why — the static equivalent of `MANTICORE_EH_ASSERT` (AGENTS.md). A wrong
nothrow is a correctness bug (code runs after a throw), so this check is not optional.
`NBE_EH_ASSERT=1` (probe/debug) additionally emits `chkexc → trap` after every call judged
nothrow, for the cases EhVerify cannot see (C callbacks).

## 3. LIR shape

### 3.1 New ops

| op | form | meaning | Isel |
|---|---|---|---|
| `chkexc` | terminator, `t1` = landing, `t2` = continue | branch to `t1` iff `xexc ≠ 0` | `cbnz x28, L_t1` (+ `b L_t2` unless next) |
| `setexc` | `srcs [v]` | `xexc = v` (v owns +1) | `mov x28, v` |
| `takeexc` | `dst` | `dst = xexc; xexc = 0` | `mov d, x28; mov x28, xzr` |
| `raise` | *(never built)* | the design's op; the code lowers a raise as `call nrt_new_<id>(msg)`, `chkexc`, `setexc e`, `br pad` (`LowerExceptions::raise`) | none: Isel has no case for it |

`LirOp::isTerminator` and `LirBlock::successors` learn `chkexc` (`[t1, t2]`). `setexc`,
`takeexc`, `raise` are side-effecting (never in a `PURE` list). A throw is `setexc v; br L`;
there is no "throw" terminator: the landing is always explicit. `trap` stays for genuine
internal invariants only.

A function's **propagate exit** is a plain `ret` with no srcs (Isel already emits
`mov x0, xzr` for that; callers never read x0 when `xexc ≠ 0`). Its block runs the drops
first (§4).

### 3.2 Lower state

```
handlers: list of {kind: catch|finally, landing: LirBlock, loopDepth, finIndex}
finallys: list of {body: Node[], ownFinally, pendFlag vreg, pendVal vreg, loopDepth}
pendingTemps: list of {vreg, flavor}   // fresh string temps held while later operands run
exitPads: map key → LirBlock          // dedupe, key = drop-op ids + loops restored + target
```

`mayThrowCall(Node $call, int $dst)`: emit `call`; if may-throw (§2) emit
`chkexc landingFor(Call::$ownLive), cont` and `start(cont)`. `landingFor($live)`:
- innermost handler in this frame exists → a pad that releases `pendingTemps`, restores every
  resetting loop between the site and the handler (`loopDepth`), `br handler.landing`.
  **No local drops**: locals stay live into the handler (OwnershipFlow's `catchOwn`/
  `finOwn` model them).
- no handler → a pad that releases `pendingTemps`, restores crossed resetting loops, runs
  `$live`'s drops (`memoryOpNoZero`, the same code as `ownDrops` in `Lower.php:586`), then
  `leaveArena()`, then `ret`.

Pads are deduped by key and laid out after the function body (cold). The pad never reads the
call's `dst` (undefined on the exceptional edge).

### 3.3 try / catch block layout

```
B_try:      … body; every may-throw call: chkexc L_catch, k_i …
            br B_join                       (B_fin if there is a finally)
L_catch:    e = takeexc
            d = ld [e + 0]; cid = ld [d + 0]                 // descriptor, class id
            cbr eq cid, #id_1 → C_1 … (chain per accepted id) / bitset test → C_1 / N_1
C_1:        <catch var> = e  (CaughtValue_ lowers to e; StoreLocal per LowerStmts.php:101)
            … catch body (calls: chkexc → outer handler / propagate pad) …
            br B_join
N_1:        … next catch …
N_last:     setexc e; br landingFor(TryCatch_::$ownCatch)   // unmatched: re-raise outward
B_join:
```

Catch matching mirrors `emitTryCatch` (`EmitLlvmExceptions.php:1498`): accepted ids = class +
descendants (`descendantClassIds`, `:1715`); `Throwable` or an unknown class accepts all
(`catchAcceptsAll`, `:1686`). ≤ 8 ids: compare chain (`classIdInChain`, `:1661`); more: one
`ldrb` from a per-catch bitset in `__const` indexed by `cid` (ponytail: bitset size =
max class id / 8; a range test when ids are contiguous is the upgrade).

Nested try: the inner try's landing is the innermost handler for its body; its catch bodies
and its `N_last` re-raise route to the outer handler (handler stack popped before lowering the
catch bodies), exactly the "nested try already rewrote its own body" rule of
`ehInvokeRegion` (`:960`).

### 3.4 finally

Mirror the LLVM path (`emitTryCatch` `:1584`ff, `emitFinallysLeaving` `:1353`,
`emitPendingDiscard` `:1373`):

```
            pf = const 0; pv = const 0               // vregs (frame slots in a generator)
B_try / catches as above; their handler is L_finpad (catchless) or their exits go to B_fin
L_finpad:   x = takeexc; pv = x; pf = const 1; br B_fin     // after crossed-loop restores
B_fin:      … finally body (canonical copy) …
            cbr ne pf, #0 → R, B_end
R:          setexc pv; br landingFor(TryCatch_::$ownFinally)
B_end:
```

- `return` inside try/catch: value first (kept in a vreg), then `emitPendingDiscard` for every
  enclosing finally currently running with a pending exception (release `pv`, `pf = 0`), then
  the finally bodies it leaves inlined innermost first, then the return's `ownDrops` /
  `leaveArena` / `ret` — the order of `EmitLlvmModule::emitReturn` (`:2945`). A `return` inside
  a finally body overrides and discards the pending exception the same way.
- `break` / `continue`: inline the finallys between the jump and its target loop
  (`finallysLeftByLevel`, `EmitLlvmVisit.php:505`), then `br`. Requires Lower's `breakTo` stack
  to record the finally depth at each loop entry. (Native still rejects level ≠ 1; unchanged.)
- A throw inside the canonical finally while `pf = 1`: its landing is a **chain pad**
  (`ehChainRegion`, `:1410`): `n = takeexc; if pf: pf = 0, __nrt_exc_chain(n, pv)` (sets
  `n`'s innermost `previous` to `pv`, consuming it), `setexc n`, then onward. Needs objects
  (the `previous` property); before objects, a finally that throws while pending is rejected.
- An inlined finally copy (at a return/break) is lowered with the handler stack as it is
  **outside** the try being left: a throw from it does not re-enter that try's own landing.

### 3.5 Exception objects: the interface needed from the objects design

Minimal, all layout from MemoryAbi / `ClassDef` (one owner):

1. `ClassDef::$classId`, `propertyOffset('message')` (and `previous`, `line`, `file`), the
   class table for descendant sets — already in MIR.
2. Descriptor symbol per class (`{i64 class_id, ptr drop_fn, …}`, MemoryAbi
   `OBJECT_DESCRIPTOR_OFFSET`), emitted into `__const` by the objects lowering.
3. `obj_alloc(desc) → ptr` (header, rc = 1, handle), `obj_release(ptr)` (may run
   `__destruct` → may throw; feeds §2), `obj_retain`.
4. A `new C(args)` lowering that calls the prelude constructor compiled natively, and a
   method call `$e->getMessage()` — i.e. prelude `Exception`/`Error` (`prelude/exceptions.php`)
   compiled by this backend.

**Before objects** (step 3 below): `Native\Runtime` emits `__nrt_exc_new(desc, msg) → ptr`
writing the real MemoryAbi object header and the real property offsets of the prelude
`Exception` layout (message slot only; code 0, previous null, others zero). Only Throwable
classes get a descriptor. Lowered MIR: `throw new C(<string>)` / `new C(<string>)` for a
prelude Throwable, `$e->getMessage()` (load + retain), `CaughtValue_`, catch-var drop = a
release that frees the block and releases the message. Layout-compatible, so the real
`new` replaces the helper without touching catch dispatch.

### 3.6 Raise helpers (emitter-synthesised throws)

`raise C, msg, line` calls `__nrt_raise.<C>(msg)`: cold, one per class, builds the object
(`__nrt_exc_new` now, real `new` later) and `setexc`. The LLVM twin is `raiseHelper`
(`EmitLlvmExceptions.php:1155`, `emitRaise` `:1122`). The message literal is a normal string
literal; line goes into `line` once objects carry it.

### 3.7 Uncaught at top level

`__main`'s propagate exit is a plain `ret`; `mainStub` then does
`cbnz x28, L_unc` → `mov x0, x28; bl __nrt_uncaught` (never returns). `__nrt_uncaught(e)`
mirrors `emitUncaughtHandler` (`EmitLlvmModule.php:2510`):
flush stdout (`__nrt_flush`), name = per-class-id table of **Throwable classes only**
(default `Exception`), message = `[e + propertyOffset('message')]` or `""` if null, then
`dprintf(2, "PHP Fatal error:  Uncaught %s: %s\n", name, msg)` (format at
`EmitLlvmModule.php:638`) and `exit(255)`. Every frame above already ran its drops on the
way back, which is php's destructor-before-fatal order (`exc_ret_uncaught_after_dtors`).
`set_exception_handler` comes with closures: the handler gets `e` first; handled → `exit(0)`.

### 3.8 Throw sites that `brk` today

| site | today | becomes (message = LLVM path's) |
|---|---|---|
| `%` by 0 (`Lower` / `LocalOpt` keep `sdiv` + trap path) | `trap` | `raise DivisionByZeroError "Modulo by zero"` (`EmitLlvmExpr.php:2582`); `% -1` → 0 without trap |
| `intdiv` by 0 / `PHP_INT_MIN, -1` | `trap` | `DivisionByZeroError "Division by zero"` / `ArithmeticError "Division of PHP_INT_MIN by -1 is not an integer"` (`EmitLlvmBuiltins.php:4621`, `:4628`) |
| float `/` by 0.0 (`fdiv` imm 0) | `trap` | `DivisionByZeroError "Division by zero"` (`EmitLlvmExpr.php:2780`) |
| `str_repeat` negative count (`Runtime.php:636`) | `trap` in helper | the check moves to the call site (`raise ValueError "str_repeat(): Argument #2 ($times) must be greater than or equal to 0"`), helper stays nothrow |
| `abs(PHP_INT_MIN)` | `trap` | not an exception in php (answers float): stays rejected/trapped, separate issue |

Isel's shared trap label (`Isel.php:450`) stays for the arena mark-stack overflow and other
internal invariants. `MagicDiv` keeps the `c ∈ {0,-1,INT_MIN}` sdiv path; only the trap
block's content changes (`raise` + `br landingFor(...)` instead of `trap`). That means
`div`/`mod` with a runtime divisor now lower to `cbr eq b,#0 → raise-block` in `Lower`, not
inside Isel — the raise needs a landing, which only Lower knows.

## 4. Drops on exceptional exits

Sources, all written by OwnershipFlow (no re-derivation):

| exceptional point | drop set when it leaves the frame | when a handler of this frame takes it |
|---|---|---|
| may-throw call | `Call::$ownLive` (`OwnershipFlow.php:592`) | none |
| `throw $v` | `Throw_::$ownLive`; `ownMove` = the thrown local's +1 moves into `xexc` (no retain), else retain unless the value is a fresh temp (`emitThrow`, `EmitLlvmExceptions.php:1075`) | none |
| unmatched catch re-raise | `TryCatch_::$ownCatch` | none (outer try) |
| finally re-raise | `TryCatch_::$ownFinally` | none |
| `raise` (synthesised) | the enclosing call/statement's set: the statement's leaf drop set (`FunctionDef::ownStmt*`, as `ehStmtLive` `:505`) | none |

Rules that make it exact:
- **No double drop**: an exceptional edge leaves the normal path before any of its drops run,
  and the pad runs only the plan's set for that point. Locals are not zeroed after a pad drop
  (the frame is gone). In-frame handlers drop nothing — OwnershipFlow already accounts for
  the catch edge.
- **No leak of temps**: Lower pushes a fresh owned string temp on `pendingTemps` from the
  moment it holds it until it is consumed (concat, call arg handed over, release); every pad
  built in between releases the stack's contents (the role of the LLVM call-temp list,
  `ehTmpPush` `:169` / `__mc_tmpdrain`). Arena temps are not listed (the arena reclaims them).
- **Order**: temps, then crossed-loop arena restores, then local drops, then
  `leaveArena()`, then `ret` — the return path's order (`Lower::ret`, `:532`).
- **Drops that may throw** (object release with a throwing destructor, after objects): the
  pad brackets them: `x = takeexc; drops; setexc x` so destructors run with `xexc` clear
  (`ExceptionRuntime.php` "cleanup code runs with it clear"). A destructor's own throw
  during cleanup chains (`ehRaisingPad`, `:699`); until objects, `releasesRaise()` is false and
  the bracket is omitted.
- **Arena**: native pads call the frame's own `arena_leave` on the propagate path, so the
  mark stack stays balanced per frame and no `__mir_arena_unwind`-style landing reclaim
  (`arenaTryLandingIr`, `:1268`) is needed. A resetting loop crossed by an exceptional edge
  (site inside the loop, handler or frame exit outside) gets `arena_restore(cur, used)` on
  that edge — the same call the loop's exit block makes. Static: each pad knows the loops
  between site and target, so no armed flag.
- **Generators** (later): a suspended frame destroyed at a yield drops `Yield_::$ownLive`;
  pending finally state lives in frame slots (§1).

## 5. Optimizer impact

| pass | rule |
|---|---|
| `CfgClean` | `chkexc` is a 2-successor terminator: never thread through, never merge its continuation into its block (merge already requires a `br`-ending pred). A landing reachable only from deleted sites is pruned like any block |
| `LocalOpt` | treat `chkexc` like `cbr` for block boundaries; no folding (it reads machine state, not a vreg) |
| `Dce` | `chkexc`/`setexc`/`takeexc`/`raise` never removed; a `call`'s unused dst is fine |
| `Gcse` | sound unchanged: availability meets over all preds, the landing has the `chkexc` block as a pred; the call's dst is defined in the block but read only in the continuation |
| `Sink` / `Retarget` | block-local, so `t = call; chkexc; mov d, t` (the mov now in the continuation) is no longer fused. Extend Retarget across a `chkexc` edge iff the continuation has that single pred and **`d` is not live-in at the landing** (a landing dropping the old value of `d` must not see the call's garbage x0). Same condition for Sink |
| `Licm` | loops with `chkexc` contain calls, so already skipped; the landing is a loop exit, which the single-outside-pred test already handles |
| `Ranges` / `RangeScan` | liveness follows `successors()`: values read in a landing (owned locals, pending temps, try `pf`/`pv`) are live across the call and get `x19–x27`. `x28` removed from `CALLEE`; Isel scratch never x28 |
| leaf detection | unchanged: any `call` → frame. `setexc` in a leaf needs no frame |
| layout | pads and landings after the body (cold); `chkexc` falls through to its continuation, so the hot path is a not-taken `cbnz` |

Cost estimate: one `cbnz x28` (4 bytes, predicted not-taken, no load) per may-throw call;
zero on calls NothrowSummary clears (fib / leaf arithmetic: zero), zero per return. The LLVM
path pays `adrp`+`ldr`+`cbnz` plus a load-use dependency; its measured worst case was fib
+0–11 % with the check on. Code size: +4 B per checked call, pads cold.

## 6. Test plan

`tests/native/cases/<name>.php` + `expected/<name>.out` (php output, `php -d xdebug.mode=off`).
Runner change (in step 1): stdout compared alone (stderr to a file); optional
`expected/<name>.rc` (default 0); optional `expected/<name>.err` compared verbatim against the
binary's stderr (the LLVM binary's fatal line, not php's — php adds `in file:line` + trace).

| case | covers |
|---|---|
| `exc_div_zero_caught` | `%`/`intdiv`/`/` by zero raised and caught by class, message printed; `% -1` = 0 |
| `exc_throw_catch_basic` | `throw new Exception("m")` same frame, catch var, `getMessage()` |
| `exc_propagate_frames` | throw 5 frames down, caught at top; frames with no try; return values not read |
| `exc_catch_class_match` | subclass / sibling / multi-catch `A\|B` / `Throwable` / skip to next arm / unmatched re-raise to outer try |
| `exc_nested_try` | inner unmatched → outer; throw inside a catch body → outer |
| `exc_finally_paths` | finally on success, on throw (catchless), with catch, return in try (value evaluated before finally), return in finally overriding, break/continue through finally in loops |
| `exc_finally_pending_rethrow` | exception pending across finally, re-raised after it |
| `exc_uncaught` | stdout flushed first, `.rc` = 255, `.err` = `PHP Fatal error:  Uncaught RuntimeException: boom` |
| `exc_str_repeat_negative` | ValueError message |
| `exc_nothrow_calls` | calls into nothrow functions in a hot loop (asm check: no `cbnz x28` — via `--emit-asm --keep-ir` grep in the runner, or `tools/native_eh_test.php`) |
| `exc_loop_arena_unwind` | throw out of a resetting loop inside a try inside a loop, 200k iterations, flat |
| `leak_exc_owned_locals` | owned string locals in 3 unwound frames (mirror `tests/aot/cases/throw_frames_no_leak.php`): `memory_get_peak_usage` before/after 40k throws, prints `flat` |
| `leak_exc_pending_temps` | `strtoupper($x) . f($i)` where `f` throws: the left temp released (mirror `throw_from_call_leaks_temporary_argument`) |
| `leak_exc_catch_var` | catch var overwritten per iteration (mirror `catch_var_no_leak`) |
| `leak_exc_finally_return` | return-in-finally discarding a pending exception, flat |

Plus `php tools/native_lir_test.php` extended with hand-built LIR containing `chkexc` /
`setexc` / `takeexc` run through the interpreter before/after Optimize (it models `xexc` as a
machine variable), and `tools/native_gcse_test.php`'s random generator emitting `chkexc` edges.

Corpus once objects land (`bash tests/aot/run.sh`-style, `--backend=native`): `try_catch_basic`,
`try_no_throw`, `catch_*`, `multi_catch`, `finally_*`, `return_in_try_with_nested_finally_in_finally`,
`exception_chaining`, `exception_message`, `throw_path`, `throw_frames_no_leak`,
`unwind_rethrow_drops`, `arena_try_unwind_no_leak`, `catch_var_no_leak`,
`throw_from_call_leaks_temporary_argument`, `core_exception_classes`, `spl_exception_tree`;
later `exc_ret_uncaught_after_dtors`, `unwind_destruct_order`, `unwind_dtor_throws*`
(destructors), `generators_exceptions` / `generator_*finally*` (generators), `fiber_throw*`.

## 7. Implementation plan

| # | step | depends | size |
|---|---|---|---|
| 1 | Ops `chkexc`/`setexc`/`takeexc` in LirOp/LirBlock/Isel; `x28` out of `RangeScan::CALLEE`; `mainStub` saves/zeroes/tests/restores `x28`; `__nrt_uncaught` (generic name `Exception` until classes); runner `.rc` / `.err` / stdout-only; optimizer audit (CfgClean, LocalOpt case list, Retarget/Sink live-in rule); `native_lir_test` cases | — | ~250 lines |
| 2 | `NothrowSummary` wired into `Program`/`Lower`; `Runtime::mayThrow` fixpoint; `EhVerify`; `NBE_EH_ASSERT` | 1 | ~200 |
| 3 | Exception stub objects (§3.5 "before objects"): descriptors for prelude Throwables, `__nrt_exc_new`, `__nrt_raise.<C>`, class-name table for `__nrt_uncaught`, `new C(string)`, `getMessage()`, catch-var release. Then `raise` replaces every `trap` of §3.8 (uncaught only at this point): `exc_div_zero_*` uncaught variants, `exc_str_repeat_negative`, `exc_uncaught` | 1, 2 | ~300 |
| 4 | Frame propagation: `mayThrowCall`, propagate pads with `Call::$ownLive` / `Throw_` drops, `pendingTemps`, crossed-loop arena restores, `leaveArena`, pad dedupe; `throw $local` ownMove/retain | 2, 3 | ~250 |
| 5 | `try`/`catch`: handler stack, landing + class-id dispatch (chain / bitset), `CaughtValue_`, unmatched re-raise with `ownCatch`, nested try | 4 | ~250 |
| 6 | `finally`: pending vregs, canonical body, rethrow with `ownFinally`, return/break/continue inlining + pending discard; throw-in-finally-while-pending rejected | 5 | ~300 |
| 7 | Leak cases + perf check (instruction counts on `tests/native` before/after; `spills`, `opt_string_spill` for the x28 loss); doc update in `backend.md` | 4–6 | tests |
| 8 | With objects: real `new`/ctor, `previous` chaining (`__nrt_exc_chain`, chain pads), object-release-may-throw bracket, `set_exception_handler`, line/file/trace | objects design | ~300 |
| 9 | With generators / fibers / FFI: frame-slot try state, `$gen->throw`, fiber switch zeroing `x28`, C trampolines | those features | per feature |

Steps 1–7 land before objects; 3 is the only one that touches object layout, and it writes
the real MemoryAbi header so step 8 replaces a helper, not a layout.

## Open questions

1. `x28` reservation vs memory slot: reasoning says `x28` is cheaper (1 instr vs 3 + a load);
   confirm on the `spills` / `opt_string_spill` cases that losing one callee-saved register
   costs less than the load. Fallback is the LLVM path's memory slot with no other change
   (only Isel's `chkexc`/`setexc`/`takeexc` and the boundaries differ).
2. Uncaught stderr line: match the LLVM binary (`PHP Fatal error:  Uncaught C: m`) as designed,
   or php's full form (`… in file:line` + `Stack trace:` + `thrown in`)? Both backends would
   need to change together.
3. Stub exception objects (step 3) before the objects design exists: acceptable if they write
   the real MemoryAbi object header and prelude property offsets? The alternative is to wait
   for objects and keep `trap` until then.
4. `NothrowSummary` judges the whole module; native reaches a subset. Fine (a reachable callee
   is judged on the same MIR) but the summary costs a module walk per compile — measure; if it
   shows up, restrict `fromModule` to the reachable set.

## Lead decisions on the open questions (2026-11-17)

1. **`x28` as the pending-exception register:** adopted. Step 1 measures `spills`, `opt_string_spill` and `mandel` with x19–x27 against x19–x28. If a case loses more than 2%, fall back to the memory slot (only the Isel code for the new ops changes).
2. **Uncaught stderr line:** keep the LLVM binary's current form for parity. stdout plus the exit code (255) is the gate. php's full form (`in file:line`, stack trace) is a separate change for both backends, tracked as its own issue, not in this epic.
3. **Stub exception objects:** replaced. `docs/design/native/objects.md` now exists. Step 3 uses objects slice 1 (`Native\ClassTable`, `__nrt_obj_new`) instead of stubs, so slice 1 lands before exceptions step 3. Steps 1–2, which need no exception object, may land first.
4. **`NothrowSummary` scope:** limit it to the reachable set only if the backend phase shows it in profiles. Measure before changing.

## As built, steps 1-2 (2026-11-17)

Landed as designed except where listed under Deviations.

**Step 1.** `chkexc` (terminator, `[t1, t2]`), `setexc`, `takeexc` in `LirOp` / `LirBlock::successors` /
`LirBuilder` / `Isel` (`cbnz x28` + `b`, or `cbz x28, t2` when the landing is next; `mov x28, v`; `mov d, x28; mov x28, xzr`).
No new instruction was needed in `Encoder` / `AsmText`. `RangeScan::CALLEE` is `x19-x27`; x28 is never an
Isel scratch. `Isel::mainStub($exc)`: when the program holds any `chkexc`/`setexc` (or `NBE_EH_ASSERT=1`) it saves
the C caller's x28, zeroes it, calls `__main`, tests it (nonzero -> `__nrt_uncaught`), restores it; a program
without them gets the old stub and does not link the handler. `__nrt_uncaught` takes the pending value with
`takeexc` first (cleanup code runs with it clear, which also lets the assert mode instrument the runtime it calls),
flushes stdout, `dprintf(2, "PHP Fatal error:  Uncaught Exception: \n")` (generic class, empty message until
objects), `exit(255)`. `tests/native/run.sh` compares stdout alone; `expected/<name>.rc` (default 0) and
`expected/<name>.err` (verbatim stderr) are optional sidecars. Optimizer audit: only `CfgClean` needed code
(a `chkexc` target is forwarded through `br`-only blocks like any edge; a `chkexc` is never turned into a `br`).
`LocalOpt`, `Dce`, `Gcse`, `Sink`, `Retarget`, `Licm` need none: the three ops are in no `PURE` list, `chkexc` ends a block
so every block-local pass stops at it, and the dataflow passes follow `successors()`.

**Step 2.** `Program::build` builds `NothrowSummary::fromModule($module)` and hands it, with the `Runtime`, to
`Lower::useExceptions` (`LowerExceptions` trait). A user call with `callMayThrow` gets `chkexc pad, cont`; a helper
call (`Lower::call`) gets one iff `Runtime::mayThrow($sym)`, read off the helper's generated LIR (it or a helper it
reaches holds a `setexc`; the generated bodies are cached, so analysis and emission share them). Today the only
landing is the frame's propagate pad: `arena_leave` (not in `__main`), `ret`. `EhVerify` (after Lower and the
runtime, before Optimize): `leaves(f)` by forward may-analysis (`chkexc` sends "pending" down its landing edge and
"clear" down its continue edge) with a fixpoint over the call graph; `check` fails the compile, naming caller and
callee, when a call to a leaving function is not directly followed by `chkexc`. `NBE_EH_ASSERT=1` inserts
`chkexc -> trap` after every call to a program function judged nothrow and not already checked.
`Program::link($lirs, $rt, $data, $assert)` is the tail of `build` split out so tests can link hand-built LIR.

**Tests.** `tools/native_eh_test.php` (new): hand-built LIR linked through both emitters (own Mach-O writer, cc over
AsmText), run, compared on stdout / stderr / exit code: uncaught (stdout flushed first, `PHP Fatal error:  Uncaught
Exception: `, 255), propagate through a frame, `takeexc` catch, no-exception program, all with and without
`NBE_EH_ASSERT`; `EhVerify::leaves` / `check` positive and negative; the assert trap. `tools/native_gcse_test.php`: the
random generator now emits `setexc` / `takeexc` / `chkexc` over a modelled x28, and checks `Gcse`+`Sink` and the
`Optimize` pipeline minus `LocalOpt` (its exact-int folding disagrees with the interpreter's mod arithmetic); `Licm`
is in the pipeline: it once hoisted constants out of a loop headed by the entry block into a later block (the function
entry is an implicit entry edge; fixed by skipping loops with lo = 0).
`tools/native_lir_test.php`: `LocalOpt` keeps the three ops in order. `tests/native` 32/32 in both modes.

**x28 measurement** (arm64, best of 25-80 runs; A = x28 allocatable, no exceptions; B = x28 reserved; C = B plus
`chkexc` wiring; the three differ in what the compiler emits, nothing else):

| case | instructions A / B | time A / B / C |
|---|---|---|
| `spills` (`hot` looped x30M) | 579 / 589 (+1.7 %) | 234.2 / 235.6 / 236.1 ms (+0.6 %) |
| `opt_string_spill` (`build(5000)`) | 1535 / 1537 (+0.1 %) | 28.3 / 28.5 / 28.4 ms (+0.7 %) |
| mandel (`bench/cases/mandelbrot`) | 308 / 308 | 42.7 / 42.9 / 42.9 ms (+0.5 %) |

No case loses 2 %: x28 stays a register, the memory-slot fallback is not needed. C = B in all three (their
functions are nothrow, so no `chkexc` is emitted). A program with may-throw calls pays one `cbnz` per call, a
cold pad per function and a larger `main` stub (`loop_mod`: 358 -> 404 instructions, 5 call sites).

**Deviations.**
- The `Retarget` / `Sink` extension across a `chkexc` edge is not done: it needs liveness at the landing, and the
  only landing today is a bare `ret`. A checked call result is therefore copied by a `mov` in the continuation
  block (`t = call; chkexc; mov d, t`). Do it with step 4, when landings read locals.
- The pad drops nothing and releases no pending temps (`userCall`'s fresh string args leak on an exceptional edge):
  step 4. Nothing raises yet, so no run can reach it.
- `NBE_EH_ASSERT` traps with `brk` only; it does not name the callee like `MANTICORE_EH_ASSERT` does.
- The helper-call check lives in `Lower::call`; helper calls emitted straight with `emit(new LirOp('call', ...))`
  (the array runtime) are covered only by `EhVerify`, which fails the compile if such a helper ever leaves.
- `EhVerify` runs once, before `Optimize`; it is not re-run on the optimized LIR.
- `NothrowSummary::fromModule` runs over the whole module per compile (open question 4): not measured yet.

## As built, steps 3-7 (2026-11-17)

**Step 3: exception objects and raise sites.** Exceptions are the prelude Throwable objects built by the objects
lowering (lead decision 3, no stubs): `new Exception($msg)` / `getMessage()` / `throw` / catch variables are ordinary
`NewObj` / `MethodCall_` / object locals. Two layout gaps closed for the prelude classes: a bare `array` slot
(`Exception::$trace`, type unknown) lowers as an erased vec, and the init bitmap is granted natively
(`ClassTable::grantInitMaps`, the `EmitLlvm::grantInitMaps` rules minus unset / lazy ghosts / readonly). A raise site
calls `nrt_new_<class id>(msg)` (per class, generated by `LowerExceptions::raiseFunctions`: `obj_new`, the class's
`____mc_defaults`, its constructor with code 0 and no previous; the caller owns the +1), then `setexc` and a branch to
the site's pad; the block sits after the body (cold). `Lower::reachable` adds the constructor and defaults of every
class a node may raise (`raiseClasses`). Sites, all with the LLVM path's messages: `%` by 0 (`Modulo by zero`; `% -1`
needs no guard, arm64 `sdiv` does not trap and `msub` answers 0), `intdiv` (now a native builtin) and an int `/` by 0
and `PHP_INT_MIN / -1`, float `/` by 0.0, a shift by a negative amount (`ArithmeticError`, `Bit shift by negative
number`; the shift op then carries imm 2, "amount ≥ 0", and Isel drops its own guard), `str_repeat` with a negative count (checked at the call site; the helper's
own guard stays an internal trap), a read of an uninitialized typed property (`Error`, `Typed property C::$p must not
be accessed before initialization`, C = the declaring class; every store into a tracked slot sets its bit), and the
superset rule for a missing array key: the miss path of a read raises `OutOfBoundsException` with php's warning text
(`Undefined array key 5` / `Undefined array key "y"`, built by `__nrt_key_msg{,_s,_c}`); the read goes through
`lookup*` (element address or 0) instead of `get*`, the inline packed hit path is unchanged, and isset / `??` /
`array_key_exists` / writes keep `has` / `lookup` / `get`. `__nrt_uncaught` names the class through a compare chain
over the class ids of the Throwables the program instantiates (`Runtime::$throwables`) and prints the message with
`%.*s` (`PHP Fatal error:  Uncaught C: m`, exit 255). `abs(PHP_INT_MIN)` still traps.

**Step 4: frame propagation.** Every user, static and method call (direct, compare-chain arm or table `calli`) and the
constructor call of a `new` is followed by `chkexc pad, cont`. A pad (`LowerExceptions::pad`, deduplicated by content,
laid out after the body) is `x = takeexc`, the held fresh temps released (string, array, object; an object whose
constructor threw is unregistered and marked destructed first, so php's rule "no destructor after a failed
constructor" holds), every loop between the site and the target left (owned foreach copy released, arena mark
restored), then either `br` to the innermost handler's landing (no local drops) or the plan's drops
(`Call::$ownLive` / `MethodCall_` / `StaticCall_` / `NewObj` `::$ownLive`, `Throw_::$ownLive`, `TryCatch_::$ownCatch` /
`$ownFinally`, the leaf statement's `FunctionDef::ownStmt*` set for a raise), `arena_leave`, `setexc x`, `ret`. The
`takeexc` / `setexc` bracket means cleanup code (a destructor run by a drop) always runs with x28 clear. Temps are held
while later operands run: call arguments (`argVals`), concat parts, a fresh receiver, the object of a `new` during its
constructor, the string of `str_repeat`, a fresh string key during a missing-key raise. `throw $local` moves the
local's +1 when `Throw_::$ownMove`, else retains (a fresh object hands its own). `Retarget` now also fuses
`t = call; chkexc L, C` + `mov d, t` in C (single predecessor) into `d = call` when `d` is not live into L.

**Step 5: try/catch.** A handler is `{landing, exc vreg, loop depth}`; pads targeting it take the exception into its
vreg. The landing loads the class id (two `ldh`) and tests each arm: all for `Throwable` or an unknown class, a compare
chain for at most 8 accepted ids (`ClassTable::idsOf` of every caught type), else `__nrt_cid_in` over a sorted id table.
An arm binds the catch variable through `CaughtValue_` (its +1 moves into the variable; without a variable the
statement releases it). No arm matched: `setexc exc` and the pad of `TryCatch_::$ownCatch`, i.e. the outer handler or
the frame exit. The handler is popped before the arms, so a throw in a catch body goes outward.

**Step 6: finally.** Pending flag / value vregs per try (zeroed at try entry). The try body's and the catch bodies'
handler is the finally landing (`pv = exc; pf = 1`), as is the no-arm-matched path; every normal exit branches to the
canonical finally body, after which `pf ≠ 0` re-raises `pv` through the pad of `$ownFinally`. A `return` evaluates its
value, releases the pending value of every canonical finally being lowered (`pf = 0`, discard), then inlines the open
finally bodies innermost first, each lowered with the handlers and finallys outside its own try, then runs its drops.
`break` / `continue` inline the finallys opened inside the target loop (`loopFin`). A throw out of a canonical finally
body while an exception is pending there chains: the pad calls the prelude `__mc_finally_chain(new, pending)` (compiled
natively; reachable whenever a try has a finally) and releases the pending one.

**Nothrow decisions (deviation from §2).** `NothrowSummary` is no longer used by the native backend. `Lower` checks
after every call it emits, and `Program::link` strips the check after a call to a function that cannot leave
(`EhVerify::strip`, then unreachable pads are pruned): `EhVerify::leaves` is the least fixpoint over the whole program's
LIR, where a check after a call to a non-leaving callee does not reach its pad. This is exact for the native-only raise
sites NothrowSummary cannot know (a missing array key, an uninitialized property), and a `calli` carries its targets
(comma-separated in `sym`) so table dispatch is judged by its candidates. `__nrt_uncaught` and the x28 guard in `main`
are linked only when a check or `setexc` survives the strip.

**Tests.** `tests/native`: `exc_uncaught`, `exc_str_repeat_negative`, `exc_div_zero_uncaught`, `exc_intdiv_overflow`,
`exc_fdiv_zero`, `exc_missing_key`, `exc_uninit_prop`, `exc_shift_negative` (`.rc` 255 + `.err`), `exc_propagate_frames`,
`exc_loop_arena_unwind`, `exc_nothrow_calls`, `exc_throw_catch_basic`, `exc_div_zero_caught`, `exc_catch_class_match`,
`exc_nested_try`, `exc_finally_paths`, `exc_finally_pending_rethrow`; leak cases `leak_exc_owned_locals`,
`leak_exc_pending_temps`, `leak_exc_catch_var`, `leak_exc_finally_return` (40k throws, peak RSS growth < 3 MB). Each of
the pad-dependent leak cases goes red with the pad's drops (`owned_locals`, `finally_return`) or temp releases
(`pending_temps`) disabled. All 65 cases pass with `run.sh`, `--asm` and `NBE_EH_ASSERT=1`. `run.sh` takes `MC=` (an
alternative compiler, e.g. `bin/manticore.fast`).

**Measurements** (arm64, best of 7-9 runs).

| bench | native before | native after | LLVM -O2 |
|---|---|---|---|
| `fibx(35)` with a `throw` guard (never taken) | — (refused) | 56.3 ms | 49.2 ms |
| same, guard returns -1 (no throw site) | 56.5 ms | 56.5 ms | 44.5 ms |
| 2M calls 3 frames deep, 500k throws caught | — | 30.4 ms | 24.0 ms |
| `fibx(32)` + 20M array reads, may-throw guard | — | 33.1 ms | 34.2 ms |
| same, no throw site | 32.9 ms | 33.1 ms | 32.8 ms |

The check costs nothing measurable on a recursive call (`bl; cbnz x28` predicted not taken). The throw-heavy gap to
LLVM is the object allocation (`calloc` + defaults + constructor per `new`, objects.md ceiling), not the propagation.
Static size (`tests/native`, instructions): programs without a raise site are unchanged (fib 306, spills 623,
opt_modmul_const 8701, obj_basic 1239); a program with any raise site pays ~180-400 instructions once for the prelude Throwable it may
build (its defaults, constructor, drop fn, `nrt_new_*`) and `__nrt_uncaught`; array programs +300-760 (every read may
raise now), bitops 431 → 796 (a shift by a variable amount may raise). obj_dtor 1098 → 1063 and leak_obj_dtor 708 →
674: the LIR fixpoint proves nothrow calls NothrowSummary had judged may-throw, so their checks go and Gcse reuses values
across the former check.

**Ceilings / not done.**
- `NBE_EH_ASSERT` still traps with a bare `brk` (no callee name).
- Object releases that may run a throwing destructor are not bracketed or checked (step 8; `__nrt_obj_release` is
  judged nothrow because its `calli` to the drop fn has no target list).
- Line / file / trace of an exception object stay at their defaults (step 8); `set_exception_handler` not supported.
- A pad's dedupe key is textual (temps, loop range, chain entries, drop op ids); pads are not shared across handlers.
- `EhVerify` runs once, before `Optimize`, as in steps 1-2.
## As built, step 8 (2026-11-17, branch `spike/native-m3`)

**Throwing destructors.** A program with a user `__destruct` sets `Runtime::$dtorsThrow`; without one nothing below
is emitted and the code is unchanged.
- *Release bracket* (`ObjectRuntime` slow release): `save = takeexc`; `calli drop` (sym = every drop fn, set by
  `Runtime::setDropTargets` once the classes are known, so the LIR fixpoint judges a release by the destructors it may
  run); `chkexc` → thrown: `x28 = __nrt_exc_merge(new, save)` (the prelude `__mc_finally_chain` puts `save` as the
  deepest `previous`), else `setexc save` with cond `r` (a *restore*: `EhVerify` does not count it as a new pending
  exception, because a function is judged entered clear). A destructor always runs with x28 clear.
- *Cleanup helpers carry on* (`EhVerify::tolerate`, applied by `Program::link` to `__nrt_*`, drop fns and `nrt_new_*`):
  a call to a leaving callee without a check gets `chkexc c, c`, so a drop fn / cell drop / array release frees the rest
  and returns with the exception pending (php frees members after a throwing destructor too).
- *Pads*: while a pad is lowered (`mergeX`), a release that may throw is followed by a merge into the pad's exception
  instead of a new pad: php's chaining when a destructor throws during unwinding.
- *Release sites* in user code: a drop empties its slot before the release (php unsets first), so a handler in the same
  frame never sees the freed value. A run of scope-exit `drop` statements gives each drop's pad the drops after it
  (they are written after OwnershipFlow records leaf sets); a return's drops likewise, with the return value held, and
  out of the frame past its own trys (php's leave helper). A store's old-value release holds the new value. A builtin
  that raises uses its `Call::$ownLive` (the leaf set omits the locals the statement names: `$b->v = intdiv(1, $z)`
  leaked `$b` to shutdown before).
- *Shutdown*: the sweep stops at the first destructor that throws (php bails out) and the exception is uncaught. An
  uncaught exception leaves `__main`'s locals (the globals) to a sweep that runs after the fatal line, php's order.
- M1's "overflow in a destructor traps" ceiling is gone: a destructor raises like any function.

**line / file / trace.** `new` of a Throwable and every raise site store the node's line and the source file (two
stores, at construction, as php). The trace is a **shadow stack**, built only when the program queries one
(`Module::$needsBacktrace`, the LLVM path's gate): bss `nrt_bt` holds `{name, line}` entries (4096, indexed modulo),
`nrt_bt_depth` the next callee's index. A frame loads its index at entry (and its entry address); a frame with a named
call outside its raise paths stores index + 1 into the depth word there and its own index back before each `ret` (an
exceptional exit is a `ret` too, error-return model), so every callee reads index + 1; a frame whose named calls all sit
on raise paths (a throw's constructor) brackets those calls instead (index + 1 before, index on both edges of the
call's `chkexc`), so a small callee inlined into a loop only reads the word (an entry store and a ret store per copy
chained the iterations through memory: 0.09 → 0.16 s on 9e7 calls). The protocol's ops (`LirOp::isTraceBook`) do not
count toward inlining sizes. Each call to
a program function stores the callee's php frame name (`f`, `C->m`, `C::m`, the declaring class), the call line and the
file into the frame's entry, before the `call` (8 arm64 instructions; the depth word per call was 5 more, gone since
2026-12-15). An inlined callee keeps its frame (its entry load reads the caller's store, its rets became branches). A capture
(`__nrt_bt_capture`) copies the entries above the frame into the `traceNames` / `traceLines` vecs.
A frame walk over fp was not taken: it needs a return-address → line table with relocations into text in both
object writers, and inlined frames would vanish.
Cost (arm64, best of 7, ms; "trace" = the same program plus a `getTraceAsString()` reference):

| bench | native | native trace | LLVM | LLVM trace |
|---|---|---|---|---|
| `fibx(35)` (a throw guard, never taken) | 60.0 | 77.7 (+30 %) | 51.9 | 87.3 (+68 %) |
| 2M calls 3 deep, 500k throws caught | 27.4 | 53.5 | 25.6 | 68.4 |

Programs that never query a trace pay nothing on calls; a throw pays two stores.
The uncaught line stays the LLVM binary's (`PHP Fatal error:  Uncaught C: m`, lead decision 2).
`getTraceAsString` needed `$a[$k] ?? ''` over a string vec: `coalesce` now lowers string elements (a +1 from either
arm, CondOwn).

**`set_exception_handler` / `restore_exception_handler`** with a function-name string: builtins pushing / popping a
function pointer on a runtime stack (64 deep). `__nrt_uncaught` hands the exception to the top handler (stack cleared
first); its return ends the program as php: shutdown destructors, flush, exit 0. A throw from it is the uncaught one
(fatal line, 255). The errors.php shutdown drain is a no-op (`register_shutdown_function` is not lowered).

**EH_ASSERT.** `NBE_EH_ASSERT=1` writes `EH ASSERT: exception set after nothrow call to <sym>` to fd 2 and traps
(one failure block per callee). Cleanup functions that tolerate a pending exception are not instrumented.

**Tests.** `exc_dtor_throw`, `exc_dtor_throw_helpers`, `exc_line_trace`, `exc_handler`, `exc_handler_throws`,
`exc_uncaught_global_dtor`, `leak_exc_dtor_throw` and `leak_exc_trace` (200k iterations, flat); `native_eh_test`
checks the assert message. 128/128 in `run.sh`, `--asm`, `NBE_EH_ASSERT=1`, `NBE_OFF=inline`, `--linux`,
`--linux --asm`.

**Ceilings.**
- A property overwrite whose old value's destructor throws does not drop the holder local named in the statement
  (`$b->v = 3` in a frame then unwound): it is destroyed at shutdown. Lone mid-scope drops: their pad drops only the
  leaf set.
- `getFile()` / `getTraceAsString()` called through `Exception` / `Throwable` dispatch reach `ErrorException::getFile`
  (`??` on a nullable string, M1); call them on a concrete class. `getTrace()` needs `backtrace.php` (substr / strpos,
  M2). Trace frames have no args (php prints them; the LLVM binary does not); a raise inside a builtin has no
  builtin frame; a raise inside a runtime helper (cell TypeErrors) has line 0.
- Handlers: function-name strings only (closures / callable arrays wait for M5); the previous handler is answered null.
- LLVM path: a throwing destructor at scope exit skips the other locals (issue #750); native follows php.
