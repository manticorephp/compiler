# Native backend: x86_64 / amd64 (M14)

Status: landed on `spike/native-amd64`. `compile --backend=native --arch x86_64` selects a second instruction
selector, encoder and assembly printer (`Compile\Native\X64`) behind the same LIR, optimizer, register allocator
and object writers. Darwin (Mach-O, linked with `cc -arch x86_64`, runs under Rosetta 2 on an arm64 Mac) and Linux
(ELF, `--os linux`). arm64 output is byte-identical to the base compiler (every `tests/native` case: Mach-O `.o`,
ELF `.o`, Apple `.s`, GNU `.s`).

## Target selection

`--arch arm64|x86_64` beside `--os linux|darwin` (native backend only, `CompileArgs::$targetArch`); empty = the host
(`host_arch()`). Darwin links either arch (`cc -arch x86_64` when it is not the host's); a foreign arch on Linux, like
a foreign OS, writes the object (or `.s`) at `-o` and does not link. The choice is `Target::$x64`; `Target` holds every
per-OS and per-arch table (Mach-O cputype / relocation bits, ELF machine / relocation types / addend, encoder,
assembly printer). `tools/native_dev.php ... --x86_64 [--asm]` is the Zend fast loop for it.

## Pieces

| File | Role |
|---|---|
| `Native/X64/Isel.php` | LIR + `Alloc` → `Inst[]`: frame, SysV calls, condition mapping, idiv / shift / mul-high sequences, the register sets RangeScan reads |
| `Native/X64/Encoder.php` | `Inst[]` → bytes + `Reloc`s: REX / ModRM / SIB by hand, every branch rel32 |
| `Native/X64/AsmText.php` | `.intel_syntax noprefix` text, Apple or ELF directives |
| `Native/Inst.php`, `Native/Reloc.php` | moved out of `Arm64\` (one instruction type for both targets: Program, writers and printers take one shape) |
| `Native/CodeEncoder.php` | interface of the two encoders; `Target::encoder()` picks one |
| `Native/AsmData.php` | the data sections of a listing, shared by both AsmTexts (moved out of `Arm64\AsmText`) |
| `Native/Target.php` | per-target tables; the object writers call it instead of hard-coding arm64 numbers |
| `Native/RangeScan.php` | register files per target (`X64\Isel::POOL / CALLEE / ARGS / POOL_F`) |
| `tools/native_x64_encoder_test.php` | 4053 instructions byte-compared with `cc -arch x86_64 -c` (otool), plus a hand-written program linked through the writer and through AsmText under Rosetta |
| `tests/native/run.sh --arch x86_64 [--linux] [--asm]` | the case suite on either OS |

## LIR neutrality

No LIR op had to change; the arm64-isms were in the selector, the register sets and the writers. The op contract
now says what each op means rather than which arm64 instruction it is (`LirOp` doc):

| LIR construct | arm64 | x86_64 |
|---|---|---|
| `ovf add/sub/mul` | `adds`/`subs` + `b.vs`; `smulh` vs the low word's sign | `add`/`sub`/`imul` + `jo` |
| `smulh` / `umulh` (MagicDiv) | one instruction | `mov rax, a; imul/mul b` → rdx |
| `div` / `mod` | `sdiv` (+ `msub`); `sdiv` does not fault | `cqo; idiv`; `div` keeps the PHP_INT_MIN / -1 trap; `mod` by -1 branches to 0 (idiv faults on PHP_INT_MIN / -1) |
| `shl` / `sar` / `shr` by register | `lslv` / `asrv` / `lsrv` | count in `cl`; same < 0 trap and ≥ 64 saturation as arm64 |
| `f2i` | `fcvtzs` (saturating, NaN → 0) | `cvttsd2si`, then only the 0x8000… answer is re-decided (NaN → 0, positive → PHP_INT_MAX): `cell_truthy_cast` caught it |
| `cset` / `cbr` conditions | arm64 names are the LIR vocabulary | int: table (`hs` → `ae` …); float: `ucomisd`, `<` / `<=` swapped to `>` / `>=` (false on NaN), `==` = ZF ∧ ¬PF, `!=` = ¬ZF ∨ PF |
| `fslot` | `add xd, sp, #off` | `lea rd, [rsp + off]` |
| `chkexc` / `setexc` / `takeexc` | x28 | r15 |
| `call` `hasImm` (variadic) | Darwin: stack | SysV: registers + `al` = vector count |
| `callInt32` | sign-extend w0 | same (SysV leaves the upper half of eax unspecified too) |

Kept, harmless: `LocalOpt` only forms `andi` when the mask is an arm64 logical immediate (x86 takes any imm32, or a
scratch register for a wider one) — a missed fold on x86, no correctness effect.

## ABI and register choices

| | Darwin x86_64 | Linux x86_64 |
|---|---|---|
| object | Mach-O, cputype 0x01000007 / subtype 3 | ELF64, e_machine 62 |
| call | `call rel32`: X86_64_RELOC_BRANCH (pcrel, extern) | R_X86_64_PLT32, addend -4 |
| data / function address | `lea r, [rip + sym]`: X86_64_RELOC_SIGNED | R_X86_64_PC32, addend -4 |
| pointer word in data | X86_64_RELOC_UNSIGNED, length 3 | R_X86_64_64 in `.data.rel.ro` / `.data` |
| global symbol | `_name` | `name` |
| `.s` | `.intel_syntax noprefix`, `L` labels, `.zerofill` | same syntax, `.L` labels, `.type @function`, `.size`, `.note.GNU-stack` |

| Registers | Use |
|---|---|
| rdi rsi rdx rcx r8 r9 / xmm0–xmm7 | args (SysV); integer args past the sixth on the stack in argument order (call and param sides); more than 8 float args refuse, like arm64 |
| rax / xmm0 | result |
| rbx r12 r13 r14 rbp | callee-saved pool (values live across a call); rbp is not a frame pointer |
| r10 r9 r8 rsi rdi | caller-saved pool, then the callee-saved ones |
| **r15** | pending exception (never allocated, never scratch) |
| rax r11 rcx rdx | Isel scratch, never allocated: operand A / spilled result, operand B, shift count / divisor, idiv / mul-high / temps |
| xmm8–xmm15 | float pool; xmm0–xmm3 scratch, xmm4–xmm7 unused |

Frame: push the used callee-saved registers, `sub rsp, F`; `[rsp]` outgoing stack args, then spill slots, then frame
slots. A function that calls pads F so rsp is 16-aligned at every call; a leaf does not pad. No frame pointer, no
unwind tables (the backend has none on arm64 either). `main` pushes r15 (which also aligns), zeroes it, calls `__main`,
tests it.

### Decisions

- **Pending-exception register: r15.** A callee-saved GPR survives every libc call for free, and `chkexc` after a call
  is `test r15, r15; jnz` — no memory traffic. A TLS / global slot would turn each check on the call-heavy paths
  (every may-throw call in `fib`-like recursion, every cell helper) into a load (+ a store for `setexc`), and the slot
  would need a TLS model per OS. The cost of r15 is one of six callee-saved registers (rbx rbp r12–r15): five remain.
- **Floats across calls: spilled.** SysV has no callee-saved xmm register, so `CALLEE_F` is empty and a float live
  across a call takes RangeScan's spill path (its whole interval in a frame slot; loads at each use). That is what a
  splitting allocator would also do around the call; the ceiling is the loads at uses away from calls (no splitting).
- **Red zone: not used.** Every frame is allocated with `sub rsp`, so the same code is valid in contexts that forbid
  the red zone (signal handlers on alt stacks, kernels, a future fiber switch) and the frame layout is one rule. Cost:
  one `sub`/`add` pair in a leaf that has spill slots; a leaf without slots or saved registers has no frame at all.
- **Scratch registers rax, rcx, rdx, r11 reserved** instead of allocating them and saving around `idiv` / shifts /
  `imul` high: the fixed-register instructions then need no liveness. Cost: arguments 3 and 4 (rdx, rcx) are never
  pre-allocated (a `mov` each at a call) and call results move out of rax.
- **SSE4.1 assumed** (`roundsd` for `floor` / `ceil`): x86-64-v2, every x86-64 CPU since 2008 and Rosetta 2.
- **Intel syntax** for the text path: clang's assembler and GNU as both take `.intel_syntax noprefix`; every symbol
  is prefixed (`php_`, `__nrt_`, `l_`, Darwin `_`) or a libc name, so no symbol collides with a register or operator.

## PIE

Code and data are addressed only RIP-relative (`lea r, [rip + sym]` → PC32 / SIGNED, `call` → PLT32 / BRANCH); no
R_X86_64_32 / 32S is ever emitted; pointer words stay R_X86_64_64 in `.data.rel.ro` / `.data` (RELATIVE / GLOB_DAT
for the dynamic linker). The objects of 8 cases (953 R_X86_64_64, 1630 PC32, 3931 PLT32, nothing else) link and print
php's output with `-pie`, `-static-pie` and `-no-pie` (glibc, x86_64-linux-gnu-gcc 15, qemu-user), and with Alpine's
default PIE gcc on musl for both amd64 and arm64. The whole `tests/native` Linux amd64 run is PIE too (Ubuntu's
gcc default).

## Testing

| Mode | How |
|---|---|
| `run.sh --arch x86_64 [--asm]` | macOS: `cc -arch x86_64`, run under Rosetta 2 |
| `run.sh --arch x86_64 --linux [--asm]` | objects cross-written on the Mac; in the lima VM `docker`: `x86_64-linux-gnu-gcc` links, `qemu-x86_64 -L /usr/x86_64-linux-gnu` runs (`$X64_CC`, `$X64_RUN` override; per-binary timeout 180 s under qemu). VM packages: `gcc-x86-64-linux-gnu libc6-dev-amd64-cross qemu-user qemu-user-binfmt` |

`docker run --platform linux/amd64` does not work in that VM: its docker is rootless, and the kernel's binfmt_misc
registration (`qemu-x86_64`, flags POF) is not visible inside the rootless daemon's user namespace (`exec format error`).
The cross toolchain + qemu-user route needs no container. The musl amd64 check used an Alpine x86_64 minirootfs entered
with `sudo chroot` (binfmt from the host namespace), `apk add gcc musl-dev`.

## Results (2026-11-18)

| Mode (141 cases; the 2026-11-18 first run had 136) | Result |
|---|---|
| `--arch x86_64` (Rosetta) | 141 / 141 |
| `--arch x86_64 --asm` | 136 / 136 |
| `--arch x86_64 --linux` (glibc, qemu) | 136 / 136 |
| `--arch x86_64 --linux --asm` | 136 / 136 |
| arm64 `run.sh`, `--asm`, `NBE_EH_ASSERT=1`, `NBE_OFF=inline`, `NBE_POOL_POISON=1`, `--linux`, `--linux --asm` | 141 / 141 each (`NBE_EH_ASSERT=1`: 140 / 141, `cell_base_access` hits a compiler crash being fixed elsewhere) |
| arm64 byte-identity vs base (`75f0e1fd`), 136 cases (at the time; 141 now) × {Mach-O .o, ELF .o, Apple .s, GNU .s} | identical |
| `tools/native_*_test.php` (8, incl. the new x64 encoder test) | PASS |

### Bench (Rosetta 2)

2026-11-18, M-series Mac, load average 9–14 (rough). Best of 5 wall seconds, binary bytes; output checked against php.
`-O2` = the main checkout's LLVM compiler, arm64 (read only).

| case | native x86_64 (Rosetta) | size | native arm64 | size | LLVM -O2 arm64 | size |
|---|---|---|---|---|---|---|
| acc | 0.14 | 27992 | 0.13 | 36592 | 0.27 | 126232 |
| concat | 0.19 | 14528 | 0.12 | 35416 | 0.25 | 109128 |
| dispatch | 0.10 | 14264 | 0.08 | 35160 | 0.16 | 109432 |
| fib | 0.22 | 14304 | 0.17 | 35184 | 0.16 | 109144 |
| list | 0.10 | 14328 | 0.10 | 35224 | 0.11 | 109384 |
| mandel | 0.48 | 14480 | 0.43 | 35368 | 0.42 | 109064 |
| vec | 0.11 | 18128 | 0.07 | 34912 | 0.10 | 109208 |

Under Rosetta the x86_64 code runs 0–60% slower than the arm64 code (concat and vec the most: helper-heavy string / array code). Not
profiled: Rosetta's translation overhead and our extra moves (rdx / rcx args, results out of rax) are not separated. Binary size is smaller only
because the x86_64 Mach-O link uses 4 KiB pages (arm64: 16 KiB).

Rosetta translates x86_64 to arm64 ahead of time, so these numbers measure Rosetta's translation of our code, not an
x86 CPU: they are not comparable to native x86, only between each other. The LLVM path has no cross-arch target
(`host_arch()` is the target), so there is no `-O2` x86_64 row; the arm64 rows are context only.

## Deviations and ceilings

- `Inst` and `Reloc` live in `Compile\Native`, not `X64\` / `Arm64\`: one instruction shape keeps `Program::$functions`,
  the writers and `Target` monomorphic.
- Every branch is rel32 (no rel8 relaxation) and functions are not padded to 16: code is larger than an assembler's.
- No register splitting, no float callee-saved, scratch rax/rcx/rdx/r11 never allocated (see Decisions).
- `xmm4`–`xmm7` stay out of the float pool (mirrors arm64's d0–d7 rule); adding them is a one-line change.
- Large frames are not probed (Linux and Darwin grow the main stack on touch; a thread with a guard page would need probes).
- A self-hosted-compiler wrong answer met on the way: `$pool = $x64 ? X64\Isel::POOL : \array_merge(...)` handed back
  NaN-boxed elements read as raw ints inside the full compiler build (fine in a standalone program and under Zend, so no
  red repro yet, not filed). RangeScan uses `const ? const` instead.
