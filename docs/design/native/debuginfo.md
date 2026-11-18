# Native backend: debug info and tooling (M16)

Status: landed on `spike/native-m16`. Every native binary has readable PHP symbol names, DWARF 5 line tables, unwind
tables for every function on both architectures and both object formats, and a crash backtrace; `-g` adds subprograms
and inlined frames, `--strip` drops the symbols, `NBE_CHECK=1` builds runtime asserts. Frames of any size are
supported (slice 0). No LLVM tool takes part in the pipeline; `dwarfdump`, `readelf`, `lldb`, `gdb` only verify.
`dsymutil` (macOS, `-g` only) is the one external step, as in the M16 scope.

| piece | where | test |
|---|---|---|
| large frames, stack probing | `Arm64\Isel::spDown` / `spMem`, `X64\Isel::rspDown` | `tests/native/cases/frame_large`, `frame_deep_recursion` |
| symbol names | `Lower::debugNames`, `Debug::symbolNames`, both writers | `tools/native_debuginfo_test.php` (nm, `--strip`) |
| line tables, `.debug_info` | `LirOp::$line/$scope`, `Lower::emit`, `Inline::inlineAt` (scopes), Isel `loc` marks, `Dwarf` | same tool: lldb (debug map and dSYM), gdb, `dwarfdump --verify`, `readelf` |
| unwind tables | Isel prologue / epilogue `cfi` marks, `Unwind` | same tool: lldb `image show-unwind`, `readelf --debug-dump=frames` |
| crash backtrace | `CrashTrace` (handler, embedded table), `mainStub` | `tests/native/cases/crash_null_read` (`.err`, `.rc`) |
| `-g`, `--strip`, `--keep-ir` | `CompileCommand::runNative`, `Debug::$full` | the tool |
| `NBE_CHECK=1` | `Program::$check`, `Runtime::checkIf` / `CHECK_FAIL`, `ObjectRuntime`, `ArrayRuntime`, `LowerArrays` | `tests/native/cases/check_string_rc` (`// @nbe-check`) |

## 1. Frames of any size (slice 0)

The arm64 frame used to be refused past 4095 bytes (the `sub sp` immediate). Now:

- `sp` moves by `sub sp, sp, #1, lsl #12` per 4 KB page and a final `sub #rest`; every new page is touched with
  `str xzr, [sp]`, so a frame larger than the guard page cannot step over it. Up to four pages unrolled, more in a
  loop counted in `x16` (free at entry). x86_64 does the same with `sub rsp, 4096` + a store and `r11` as the counter.
  4 KB is the smallest guard of any target (Linux thread stacks; Darwin's is 16 KB), so it is right everywhere.
- Spill-slot, frame-slot and save offsets past the scaled `ldr`/`str` reach (32760) are built in a register:
  `movz/movk` + `add xS, sp, xS, uxtx` (new encoder op `addx`), the loaded register itself for an X load, `x8` for a
  float load, `x17` for a store (`Isel::spMem`). `fslot` past 4095 uses the same `addx`.
- New encoder ops: `addi12` / `subi12` (`add/sub d, n, #imm, lsl #12`), `addx`, and (slice 3) `stpd` / `ldpd`.

Small frames emit exactly the code they did before (checked with `--emit-asm` on five cases, both architectures,
byte-identical `.s`). A frame over 4095 bytes always gets a frame record (§3), so its epilogue is `mov sp, x29`.

## 2. Symbols (slice 1)

With a `Debug` (the driver always passes one) both writers name every function by its PHP name:
`foo`, `Ns\foo`, `Class::method` (the late-static-binding copies too), `{closure}#N`, `{main}` for the script body;
runtime helpers keep their `__nrt_*` names. Names come from `Lower::debugNames` (one pass over the class table and the
callees: linear). Function symbols are **local** (`N_SECT` without `N_EXT` / `STB_LOCAL STT_FUNC`) except `main`;
relocations name symbols by index, so no mangled twin is needed for linking. A name equal to another function's or to
an undefined external (a PHP function called `write`) gets `#2`, `#3`, … (`Debug::symbolNames`). Mach-O prefixes `_`
as for C, so `nm` prints `_P::rec` and lldb / `sample` print `P::rec`.

`--strip` links with `-Wl,-S -Wl,-x`: local symbols and debug sections go, `main` and the unwind tables stay. The
object keeps its symbols either way (relocations need them). `--emit-asm` text keeps the mangled global names (it is
the encoder cross-check, not a debug build).

## 3. Line tables and `.debug_info` (slice 2)

**Threading.** `LirOp` has two mutable fields, `line` and `scope` (not constructor arguments, so no LIR producer
changes). `Lower::emit` stamps `curLine` (the statement or expression being lowered); ops pushed directly or created
later have 0 and inherit the line of the op before them. `LirOp::at($from)` copies a position when a pass rewrites an
op (the inliner does). `LirFunc::$file` is the function's source (`''` for runtime helpers, drop fns and prelude code)
and `LirFunc::$scopes` the inline tree: scope id → [callee symbol, parent scope, call line].

`Inline::inlineAt` opens a scope per inlined body under the call's scope, appends the callee's own scopes after it,
and gives each copied op its line and scope; a callee without a file (a runtime helper) has no lines of its own, so its
ops take the call line (its scope still names it, which keeps the crash trace identical with the inliner off).
Optimizer passes keep `line`/`scope` on the ops they keep; ops they create carry 0 and inherit.

Isel emits a `loc` pseudo-instruction (`Inst('loc', [scope], line)`) whenever the (line, scope) pair changes. `loc`
and `cfi` are **marks**: the encoders emit no bytes for them and record `[offset, mark]` (`CodeEncoder::marks`),
`AsmText` skips them. `Text::encode` encodes every function once and hands bytes, offsets, relocations and marks to
both writers, the DWARF and unwind builders and the crash table.

**DWARF 5** (`Dwarf::build`), one compile unit:

- `.debug_line`: version 5, `minimum_instruction_length` 4 (arm64) / 1 (x86_64), `line_base` -5, `line_range` 14,
  `opcode_base` 13; directories (compile directory first, then each source directory) and files (basename +
  directory index) as `DW_FORM_line_strp`. One sequence per function that has a file: `DW_LNE_set_address`, a row per
  `loc` (special opcode when it fits, else `advance_pc` / `advance_line` / `copy`; `set_file` when the scope's file
  changes; the first row moved to the function start), `end_sequence`. File-less functions have no rows.
- `.debug_info`: `DW_TAG_compile_unit` (producer, `DW_LANG_C99` — DWARF has no PHP —, name and comp dir as `strp`,
  `stmt_list`, `low_pc` / `high_pc`). With `-g`: per function with a file a `DW_TAG_subprogram` (name, `low_pc`,
  `high_pc` length); per callee that was inlined anywhere an abstract `DW_TAG_subprogram` (name, `DW_AT_inline`); per
  contiguous byte range of an inline scope a `DW_TAG_inlined_subroutine` (`abstract_origin`, `low_pc`, `high_pc`,
  `call_file`, `call_line`), nested as the scopes nest. The inliner lays a callee's cold blocks out last, so one
  scope can have several ranges: one DIE each (no `.debug_rnglists`).
- `.debug_abbrev`, `.debug_str`, `.debug_line_str`. No `.debug_str_offsets` / `.debug_addr` (plain `strp` and
  `addr` forms are DWARF 5 too).

**Mach-O.** Sections in `__DWARF` (`S_ATTR_DEBUG`), addresses as in the object (text at 0). Two facts cost a probe
each: ld64 builds the debug map (`N_OSO`, `N_FUN` stabs) only when the compile unit's name and directory are `strp`
(it did not with `line_strp`), and `dsymutil` keeps only the DIEs and line sequences whose address field carries a
relocation: every code address in `__debug_info` / `__debug_line` has an `ARM64_RELOC_UNSIGNED` /
`X86_64_RELOC_UNSIGNED` (length 3, not extern, section 1) although the field already holds the value. The linker does
not copy DWARF into the binary: lldb reads it from the object through the debug map (`--keep-ir` keeps
`<out>.native.o` next to the binary) or from `<out>.dSYM` (`-g` runs `dsymutil`). Both are tested.

**ELF.** Sections `.debug_*` (the two string sections `SHF_MERGE|SHF_STRINGS`), each address or cross-section offset
relocated against a section symbol (`R_AARCH64_ABS64/ABS32`, `R_X86_64_64/32`), the field zeroed (RELA). The linker
copies them into the binary: gdb and addr2line read them directly.

## 4. Unwind tables (slice 3)

Exceptions never unwind (error-return model, `exceptions.md`); the tables are for debuggers, profilers and the system
crash reporter. Isel describes each prologue and epilogue with `cfi` marks (`compact` encoding; `cfa` reg+offset;
`off` reg at CFA+n; `remember` / `restore` state around each epilogue; `same` = back to the CIE rule):

- **ELF `.eh_frame`** (`Unwind::ehFrame`): one CIE (`zR`, pc-relative sdata4 pointers; code alignment 4 / 1, data
  alignment -8, return address x30 / rip; initial CFA sp+0 / rsp+8) and one FDE per function, pc_begin relocated
  `R_AARCH64_PREL32` / `R_X86_64_PC32`. Every epilogue is bracketed by `remember_state` / `restore_state`, so a
  sample anywhere in the function unwinds.
- **Mach-O `__LD,__compact_unwind`** (`Unwind::compact`): one 32-byte entry per function (address relocated
  `UNSIGNED` against the function's symbol, length, encoding); ld64 builds `__unwind_info`. No `__eh_frame` is
  needed because every frame is representable:

**arm64 frame layout (changed).** Compact unwind can only describe callee-saved registers saved in pairs
(x19/x20 … x27/x28, d8/d9 … d14/d15) directly below the frame pointer, x19 at fp-8, x20 at fp-16, and so on. The
prologue now saves exactly that: a pair whenever either half is used (`stp x20, x19, [x29, #-16]`, `stpd`), always
x29-relative, so the offset never exceeds the `stp` range whatever the frame size. x28 (the pending-exception register)
is stored with x27 and never reloaded. The frame size becomes `round16(outArea + 8*(slots + frameSlots)) + 16*pairs`.
Encoding: `UNWIND_ARM64_MODE_FRAME` | pair bits. Libunwind's frameless decoding with saved registers is not something
to rely on, so **a leaf that saves registers or has a frame over 4095 bytes gets a frame record**; a leaf with neither
is `UNWIND_ARM64_MODE_FRAMELESS` with its stack size (a single `sub sp`, CFA sp+frame).

**x86_64: frame pointers (decision).** The x86_64 backend had no frame pointer. The two options were rbp frames, or
DWARF CFI for rsp-relative frames. CFI alone would serve `.eh_frame` but not Mach-O compact unwind (frameless
encodings cover only small fixed frames with a permuted register list) nor the crash trace's frame-pointer walk (it
would need a per-pc stack-depth table) nor `perf --call-graph=fp`. So: **every function except an empty leaf (no call,
no callee-saved register, no slot) sets up rbp**: `push rbp; mov rbp, rsp; push <callee-saved>; sub rsp, frame`, the
mirror of arm64. rbp leaves the allocation pool (`CALLEE = [rbx, r12, r13, r14]`, `POOL` 9 registers). Encoding:
`UNWIND_X86_64_MODE_RBP_FRAME` with the pushed registers at rbp-8·n; the empty leaf is `MODE_STACK_IMMD` of one word.
Stack parameters past the sixth are found 8 bytes further up. `main` gets an rbp frame too. The cost is measured in §7.

## 5. Crash backtrace (slice 4)

`main` calls `nrt_crash_init` first. Unless `MANTICORE_BACKTRACE` starts with `0`, it installs `nrt_crash` for
SIGSEGV, SIGBUS, SIGILL, SIGTRAP and SIGFPE with `SA_SIGINFO | SA_ONSTACK | SA_RESETHAND` on a 64 KB alternate signal
stack (`sigaltstack`), so a stack overflow still reports. The handler (generated LIR, like the rest of the runtime):

1. prints `PHP native crash: SIGSEGV` (the signal's name),
2. reads pc, fp, sp and lr from the `ucontext` (Darwin: `uc_mcontext` pointer at +48, `__ss` at +16 of it; Linux:
   `uc_mcontext` embedded at +176 (arm64) / +40 (x86_64); offsets in `CrashTrace::handler`),
3. prints the faulting frame; if the function has no frame record or the pc is before the instruction that sets the
   frame pointer (the table's setup offset: 8 on arm64, 4 on x86_64), the caller is reached through lr (arm64) or the
   word at sp (x86_64; sp+8 after `push rbp`),
4. walks the frame-pointer chain (`[fp]` caller's fp, `[fp+8]` return address; stops at a misaligned or non-increasing
   fp, at a return address outside the program (the C start), or after 64 frames with `...`),
5. with a shadow stack (programs that build exception traces) prints its PHP frames too,
6. re-raises (the handler was reset to the default action): the process dies by the signal, exit status 128+n.

Each frame line is `  #n name at file:line`; an inlined frame is printed as a frame of its own (innermost first), so
the trace reads the same with the inliner on or off. The file is the basename (the `.err` sidecar is compared
verbatim and checkouts differ). Async-signal-safe: `write`, `strlen`, `raise`, no allocation; the numbers are
formatted into a static buffer.

The table is embedded data, never DWARF (`CrashTrace::finish`, after encoding, since it needs code offsets):
`nrt_ct_fns` (count, then 40 bytes per function: address (relocated), size, name, file, first row, rows, flags with
the frame-record bit and the setup offset, first scope), `nrt_ct_rows` (8 bytes: offset, a 20-bit line, a 12-bit scope
within the function), `nrt_ct_scopes` (16 bytes: name, file, call line, parent), `nrt_ct_str` (deduplicated). With `--emit-asm` on x86_64 the rows are left out (the assembler relaxes
branches, so our offsets would be wrong) and the trace has function granularity.

## 6. `-g` policy (slice 5)

- Always: symbols, `.debug_line` + the compile unit, unwind tables, the crash table. Separate sections, no
  instruction is added for them except the crash handler's installation in `main` (one call, a getenv and six
  syscalls at startup).
- `-g`: subprograms and inlined frames in `.debug_info`; on macOS `dsymutil <out>` after the link.
- macOS keeps DWARF in the object and the linker records the object's path (the debug map). Without `-g` or
  `--keep-ir` the object is deleted after the link, so the Mach-O writer leaves DWARF out (`Debug::$machoDwarf`): a
  debug map to a missing file is only bytes in `__LINKEDIT`. A default macOS binary therefore has symbols, unwind info
  and the crash trace; line info comes with `--keep-ir` (debug map) or `-g` (dSYM). Linux binaries always carry their
  DWARF.
- `--strip`: `-Wl,-S -Wl,-x`.

**Production builds: use `--strip`.** It removes the local symbols and every debug section (`.debug_*`, the macOS
debug map), so `nm`, debuggers and `perf` see only `main` and addresses. Two things stay, by design:
- the unwind tables (`.eh_frame` / `__compact_unwind`): needed by any unwinder, a few bytes per function;
- the crash table (function names, file paths, line rows) is program data, not a debug section, so a crash in a
  stripped binary still prints `Class::method (file.php:N)`. Set `MANTICORE_BACKTRACE=0` at run time to silence it;
  a build without the table has no flag yet (add one if file paths in the binary become a concern).

## 7. Measurements

Base = `e9d5d4a0e` (before M16), built and measured side by side on the same machine (macOS arm64; load average 9–37
from other work, so wall times carry ±10% noise; x86_64 runs under Rosetta).

**Binary size, 169 `tests/native` cases (all but `frame_large`), summed:**

| | base | M16 default | M16 `-g` |
|---|---|---|---|
| arm64 Mach-O | 11.27 MB (66.7 KB avg) | 12.60 MB (+11.7%, +7.8 KB avg) | 13.44 MB binary (+19.2%) + 2.10 MB dSYM |
| x86_64 Mach-O | 8.39 MB (49.7 KB avg) | 10.21 MB (+21.7%, +10.8 KB avg) | — |

The default growth is the crash table (names, 8-byte rows, scopes), the handler (~2 KB of code), `__unwind_info`
and the longer local symbol names; x86_64 adds the rbp prologues. Mach-O arm64 binaries grow in 16 KB pages, so a small
program moves by 0 or 16 KB (`acc` 36.6 → 52.5 KB, the others unchanged). With `-g` the binary also gets the debug
map (stabs). Halving the rows from 16 to 8 bytes and leaving Mach-O DWARF out when the object is deleted took the
default arm64 growth from +20.8% to +11.7%.

**Compile time, same 169 cases, summed wall:** base 42.3 s, default 43.3 s (+2.3%: encoding once more for the table,
DWARF, unwind), `-g` 49.6 s (+17%: `dsymutil` per binary).

**Run time, `tests/native/bench/run.sh -n 7`** (best of 7, seconds):

| case | arm64 base | arm64 M16 | x86_64 base | x86_64 M16 |
|---|---|---|---|---|
| acc | 0.13 | 0.13–0.15 | 0.14 | 0.15 |
| concat | 0.13 | 0.13 | 0.18 | 0.20 |
| dispatch | 0.09 | 0.09 | 0.10 | 0.10 |
| fib | 0.18 | 0.19 | 0.22 | 0.20 |
| list | 0.11 | 0.12 | 0.10 | 0.11 |
| mandel | 0.47 | 0.44 | 0.48 | 0.48 |
| vec | 0.08 | 0.07 | 0.11 | 0.09 |

No regression beyond the noise on either architecture. The x86_64 frame pointer (one register fewer, three
instructions per non-empty function) does not show in these benches under Rosetta; native x86 hardware may differ by
a few percent on register-bound code.

## 8. `NBE_CHECK=1` (slice 6)

Read by the compiler (`Program::$check`), like `NBE_POOL_POISON`. Each failure prints `NBE CHECK: <check>`, then the
frames above the failing helper (the crash trace's walker, from the `fp` LIR op), then `abort()` (SIGABRT, 134):

| check | where |
|---|---|
| rc underflow | object release with rc ≤ 0 (`ObjectRuntime::release`), string release with rc 0 (`Runtime::rc`), array release with rc ≤ 0 (`ArrayRuntime::release`) |
| double free | object block freed twice (tag word `FREED`, `ObjectRuntime::freeBlock`); string released while in the quarantine ring |
| use of a freed object | object retain / release whose tag word is not the live magic (`FREED`, or `0xDE…` under `NBE_POOL_POISON`); string retain while in the ring |
| out-of-bounds element index | `foreach` over an array: the element index re-checked against the live length before every element load (`LowerArrays::foreachArray`) |

Freed strings keep their block in a 4096-entry ring (rc word = a marker) and go to libc when evicted; a pooled object
block keeps its `FREED` tag until reused (the pool restores the magic at allocation).

## 9. Ceilings

- The crash trace walks frame pointers: a fault inside a libc function without one (glibc x86_64) loses the frames
  between it and the program. A fault in the first instructions of a prologue is handled; one in the last two of an
  epilogue (after `ldp x29, x30`) prints the caller twice at most.
- `-g` has no variables or types (`DW_TAG_variable`): frames, files, lines, inlined frames only.
- One `DW_TAG_inlined_subroutine` per contiguous range instead of `.debug_rnglists`.
- `NBE_CHECK` sees retain / release through the helpers; rc updates the inliner put inline in user code and arena
  objects are not checked; array double free is not (an array's tag word is libc's after `free`); the string ring is
  4096 deep.
- The large-frame test compiles slowly (`Licm` and range scan grow with the 4200 live values; a compile-time ceiling of
  those passes, not of the frame code).
