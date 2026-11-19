# Native backend: fibers (M8a part 1, as built)

Branch `spike/native-m8a`, 2026-11-19. Code: `Native\FiberRuntime` (the switch and the stack's base frame as machine
code, the stacks and the per-fiber runtime state as LIR helpers), `Native\LowerFibers` (trait of `Lower`: the
builtins), `prelude/native/fiber.php` (`\Fiber`, `FiberError`); hooks in `Lower` (builtin dispatch, the reachable
walk, the trait), `LowerGenerators::genPass` / `genChainSkip` (destruction), `Runtime` (dispatch, the arena constants),
`Program::link` (adds the machine code), `Unwind` (`undef` mark), `Main` (the LLVM prelude/fiber.php stays out of a
native compile). Plan row: `gaps.md` M8a. Async (prelude/async.php, io_poll.php) is part 2.

## Representation

- **A context is a stack pointer.** The top of a suspended stack holds its callee-saved registers: arm64 x19–x30 at
  +0x00..0x58, d8–d15 at +0x60..0x98 (0xa0 bytes); x86_64 r15 r14 r13 r12 rbx rbp, then the return address (0x38).
- **`nrt_fiber_jump(to) → from`** (machine code, both encoders, Mach-O and ELF): pushes the running side's registers,
  `sp = to`, pops the target's, returns the context it left in x0 / rax. The pending-exception register (x28 / r15,
  `exceptions.md` §1, §9) is zero at every switch, since a switch happens inside a call and code only runs while it
  is clear: the switch zeroes it rather than restoring the saved word. x86_64 has no callee-saved vector registers.
- **`nrt_fiber_start`** (machine code) is the base frame of every fiber stack. `__nrt_fib_make(top, fiber)` writes a
  context whose callee-saved slots hold the entry (`__nat_fib_run`), the fiber, a zero frame pointer and the base
  frame as the return address, so the first switch "returns" into it; it calls `__nat_fib_run(fiber, from)`. The entry
  never returns except for an exception it let through (exit's marker): the base frame hands it to `__nrt_uncaught` on
  the fiber stack (exit runs the shutdown functions and exits from there).
- **Stacks**: `mmap` of the size plus a 16 KB `PROT_NONE` guard below it (16 KB: the largest page of any target; the
  frame probes of M16 step by 4 KB, so a frame of any size faults on the guard instead of stepping over it). Size: the
  LLVM path's knob and default, `MANTICORE_FIBER_STACK` (bytes, read by `__nrt_fib_env`) or 1 MiB, rounded to 16 KB,
  at least 64 KB; `Fiber::setStackSize` (superset). Freed stacks go to a pool of 128 (LIFO, same length only) before
  `munmap`: a short fiber costs no system call (`leak_fiber` 6.1 s → 0.8 s, php 7.1 s).
- **Per-fiber runtime state** (`FiberRuntime::CTX`, 96 bytes, `calloc`; main's is the bss `nrt_fib_main`): every
  switch saves the leaving side's and loads the entering side's.
  - *Arena* (Runtime `nrt_ar_*`): current chunk, chunk chain, mark depth, and the live part of the fixed mark array
    copied out / in. Each fiber allocates on its own chunks (freed with the fiber: arena values are frame-confined);
    a mark a suspended fiber pushed is never popped by its resumer.
  - *Shadow stack* (programs that build traces, `nrt_bt`): a context owns the ring entries from the depth it was
    first entered at (its base) to its depth when it leaves; save parks them, load puts them back at the same indices
    (the frames keep their entry addresses) and restores the depth word. A fiber's frames go on top of the resumer
    that started it.
  - The running fiber: `nrt_fib_cur` (raw, borrowed).

## The protocol in PHP

`prelude/native/fiber.php` is php's zend_fibers.c over the builtins (`LowerFibers::FIB_NAT`): stack / unstack, make,
jump, ctx / unctx / main / save / load, cur (+1) / set / in, suspend, kill, env. The LLVM path's prelude/fiber.php is
the model (same fields and switch bracketing); the native one differs where php differs from it:
- php 8.5's FiberError messages: "Cannot get fiber return value: The fiber has not been started" / "…threw an
  exception" (the LLVM prelude says "has not returned" for both: issue #767), states 0 init, 1 running,
  2 suspended, 3 returned, 4 threw.
- **Destruction** of a suspended fiber is php's unwinding: `__destruct` resumes it with the generators' destroy
  marker (`nrt_gen_kill`) raised at the suspension point; in a program with fibers **every** catch lets the marker
  pass (`genPass`, a compare per catch landing, only in fiber programs) and a throw from a finally run for it does not
  chain under it (`genChainSkip`); finally bodies run, the frames' locals are released, code after a finally does not
  run. `natRun`'s finally (reached by everything, the marker included) does the last switch. The LLVM prelude throws
  a `FiberExit extends Exception` instead, which `catch (Exception)` catches (issue #768).
- **A suspended stack holds no count of its own fiber.** `Fiber::suspend` calls `natSuspend` through the
  `__nat_fib_suspend` builtin, whose receiver is the raw running fiber (a PHP local would keep +1 across the
  suspension, and `unset($f)` would not destroy it). `enter` keeps the resumer fiber as a counted local, which is
  live anyway.
- `__destruct` of a running fiber (exit from inside it) frees nothing: the stack is in use.

## Debugging and unwinding

- CFI: the switch is a frameless function whose CFA is sp + the saved area with x29 / x30 (rbp / return address) in
  it, which holds on both stacks (the target's registers sit at the same offsets); Mach-O compact unwind: arm64
  frameless with its stack size, x86_64 none (encoding 0). The base frame's return-address column is
  `DW_CFA_undefined` (new `undef` mark in `Unwind`) and its compact encoding 0, so lldb, gdb and perf stop there.
- The crash trace walks the frame-pointer chain to the base frame (a zero frame pointer ends it):
  `crash_fiber` prints `leaf`, `body`, the closure, the dynamic call frames, `Fiber::natRun`, `__nat_fib_run`,
  `nrt_fiber_start`. lldb (`-g`, macOS) and gdb (Linux) `bt` at a breakpoint inside a fiber list the same frames and
  stop at `nrt_fiber_start`. A stack overflow faults on the guard and the handler (on its alternate stack) prints the
  trace down to the base frame: checked by hand on macOS (SIGBUS: Darwin reports a `PROT_NONE` page so) and Linux
  (SIGSEGV) with unbounded recursion through a 5 KB frame on a 256 KB stack; not a suite case, since the signal, and so
  the `.err` / `.rc`, differ by OS. DWARF line tables need nothing: fiber code is ordinary code.

## Fixed on the way (native)

- A function typed `cell` that ends without `return` returned a stale register (an untyped closure is typed cell: a
  void closure called dynamically gave `float(0)` or crashed); it returns the null cell (`Lower::lowerFunction`).
- A `?C` value holding null (typed `obj<C>` by the front end) boxed to an object cell of address 0: `var_dump` of it
  crashed; it boxes to the null cell (`LowerCells::cellOf`, as `?string` already did).
- `nrt_ocmp` (property-wise `==` / `<=>`) dropped an exception a property compare raised (EhVerify refused any
  program with a class whose untyped property met a loose compare); it leaves with it pending.
- An untyped function with no `return <value>` that the front end leaves `unknown` (one whose body calls
  `Fiber::suspend`) was refused ("unsupported return type : unknown"); it is lowered as void.
- `tools/native_dev.php` sets the native backend in `CompileArgs` (the driver's own choices, e.g. this fiber prelude,
  key on it).

## Tests

`tests/native/cases`: `fiber_basic`, `fiber_errors`, `fiber_exceptions`, `fiber_destroy`, `fiber_nested`,
`fiber_generators`, `fiber_trace`, `fiber_untyped`, `fiber_stack` (big frames on a fiber stack), `leak_fiber` (200k iterations, flat),
`crash_fiber` (`.err`, `.rc` by hand), `fiber_superset` (by hand), `void_null_results`.

## Ceilings

- `getTrace()` inside a fiber also lists the native Fiber's own frames (`Fiber->natRun`, `natCall`, `enter`,
  `__nat_fib_run`) and the dynamic call's (`__nat_call_arr`, the closure thunk) where php prints
  `[internal function]: {closure}()`; a fiber resumed from a shallower point than it was started at shows stale
  frames between the resumer's depth and its base (no wrap past `NBE_BT_CAP` either).
- An exception a finally body throws while its fiber is destroyed propagates out of `__destruct`; `Fiber::suspend` in
  such a finally raises FiberError ("Cannot suspend in a force-closed fiber") inside the fiber.
- No `MANTICORE_FIBER_GUARD=0` (every fiber costs two mappings: Linux `vm.max_map_count` 65530 caps ~32 000 live
  fibers), no named "fiber stack overflow" message (the crash trace reports the SIGSEGV), no FiberError hint text on a
  failed mapping.
- Single-threaded (as the LLVM path): one current fiber, one pool.
- By-reference captures in fiber closures wait for M6 (refused).

## What async (part 2) needs

`prelude/async.php` (the scheduler, 228 KB) and `io_poll.php` (kqueue / epoll through FFI) compile on top of this
`\Fiber` (it has the LLVM prelude's superset `reclaim()` and `setStackSize()`). To check there: their use of
`Fiber::getCurrent()` identity, by-reference captures (M6), FFI structs for kevent / epoll_event, signal dispatch (pcntl), and the native refusals
`tools/native_refusals.sh --run` reports over the async cases.
