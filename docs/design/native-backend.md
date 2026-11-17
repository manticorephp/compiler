# Native backend probe (arm64)

Status: **spike** (`spike/native-backend`). Question it answers: how fast is a
Go-style backend (MIR → machine code → `.o`, no LLVM) at compile time, and how
far behind LLVM `-O2` is the code it produces.

## Scope (phase 1)

Functions whose every node and type is in the subset below. Anything else →
the probe refuses the program (later: per-function fallback to EmitLlvm).

- types: `int`, `bool` (in a 64-bit X register; bool = 0/1)
- nodes: `IntConst`, `BoolConst`, `LoadLocal`, `StoreLocal`, `Add`, `Sub`,
  `Mul`, `Div` (int÷int only when MIR types it `int`), `Mod`, `Neg`, `Not_`,
  `BitOp`, `BitNot_`, `Cmp`, `Ternary`, `IncDec`, `If_`, `While_`, `DoWhile_`,
  `For_`, `Break_`, `Continue_` (level 1), `Return_`, `Call` (user function in
  the subset), `Block`, `Echo_` of int / string constant, `MemoryOp_` (ignored —
  no rc types in the subset)
- PHP semantics kept: int arithmetic wraps; `%` / `intdiv` by zero and
  `PHP_INT_MIN % -1` → `brk` trap (probe; real build throws
  `DivisionByZeroError`); `PHP_INT_MIN % -1 = 0`
- echo: `printf("%lld")` / `printf("%s")` from libc (Apple arm64: variadic args
  on the stack). ponytail: probe only, real backend calls the runtime echo
- entry: `_main` calls `__main`, returns 0
- target: arm64 Mach-O (macOS host). ELF arm64 = phase 2, amd64 = phase 3

## Pipeline

```
MIR (lower_module, unchanged)
  → Native\Lower      tree → LIR: basic blocks, virtual regs, 3-address ops
  → Native\Liveness   live intervals (non-SSA; locals are vregs)
  → Native\LinearScan regs x19–x28 callee-saved for values live across calls,
                      x9–x15 otherwise; spill to [x29, #-off]
  → Native\Arm64\Isel LIR → list<Arm64\Inst> over physical regs
  → Arm64\AsmPrinter  .s text  (debug + `cc -c` cross-check)
  → Arm64\Encoder     bytes + relocations
  → MachO\ObjectWriter MH_OBJECT
  → cc fib.o -o fib   (system linker; libc only)
```

Source: `src/Compile/Native/`. Driver (Zend-hosted, like
`tools/compile_user_mir.php`): `tools/native_probe.php prog.php -o prog`.
Phase 3 wires `compile --backend=native` so it can be timed natively.

## Interface between Isel and Encoder: `Compile\Native\Arm64\Inst`

```php
final class Inst {
    public function __construct(
        public readonly string $op,
        /** @var int[] */ public readonly array $r = [],   // physical regs 0..31
        public readonly int $imm = 0,
        public readonly string $sym = '',                    // label or symbol
    ) {}
}
```

Reg 31 = `sp` or `xzr` by the op's encoding (as in the ISA). Labels are
function-local strings `.L<n>`; symbols are global names WITHOUT the Mach-O
`_` prefix (the writer adds it). All ops are 64-bit (X regs).

| op | r | imm / sym | meaning |
|---|---|---|---|
| `label` | — | sym | bind label |
| `movz` / `movk` / `movn` | [d] | imm = imm16 \| (hw << 16) | wide move |
| `mov` | [d, m] | — | `orr d, xzr, m` |
| `movsp` | [d, n] | — | `add d, n, #0` (to/from sp) |
| `add` `sub` `mul` `sdiv` `and` `orr` `eor` `lslv` `asrv` | [d, n, m] | — | 3-reg ALU |
| `msub` | [d, n, m, a] | — | d = a − n·m |
| `addi` `subi` | [d, n] | imm12 (0..4095) | |
| `cmp` | [n, m] | — | `subs xzr, n, m` |
| `cmpi` | [n] | imm12 | `subs xzr, n, #imm` |
| `cset` | [d] | imm = cond | cond: eq0 ne1 hs2 lo3 mi4 pl5 vs6 vc7 hi8 ls9 ge10 lt11 gt12 le13 |
| `b` | — | sym label | |
| `bcond` | — | imm cond, sym label | |
| `cbz` `cbnz` | [n] | sym label | |
| `bl` | — | sym symbol | BRANCH26 reloc |
| `ret` | — | — | |
| `ldr` `str` | [t, n] | imm byte offset, multiple of 8, 0..32760 | unsigned scaled |
| `ldur` `stur` | [t, n] | imm −256..255 | unscaled (frame slots below fp) |
| `stp_pre` | [t1, t2, n] | imm (−512..504, ×8) | `stp t1,t2,[n,#imm]!` |
| `ldp_post` | [t1, t2, n] | imm | `ldp t1,t2,[n],#imm` |
| `stp` `ldp` | [t1, t2, n] | imm | signed offset |
| `adrp` | [d] | sym data/func symbol | PAGE21 reloc |
| `addpo` | [d, n] | sym | `add d, n, sym@PAGEOFF` (PAGEOFF12 reloc) |
| `brk` | — | imm16 | trap |

Data: `Encoder` also takes `array<string,string> $cstrings` (symbol → bytes
incl. NUL) placed in `__TEXT,__cstring`.

## Measured (fill in)

2026-11-17, M-series, machine loaded (rough). Backend = Lower+regalloc+isel+emit,
Zend-hosted; `lower_module` (~0.5 s) is shared by both pipelines and excluded.

| program | backend (Zend) | link (`cc`) | bin/manticore -O0 / -O2 compile, cold cache | run: probe | run: -O0 | run: -O2 |
|---|---|---|---|---|---|---|
| fib(30) + loop(1e8) | ~3 ms | ~75 ms | 0.82 s / 1.05–1.7 s | 0.08 s | 0.26 s | 0.08 s |
| fib(35) + loop(1e9) | | | | 0.91 s | 2.66 s | 0.80 s |

Probe code: ~14% behind -O2, 2.9× ahead of -O0, with no coalescing, no
splitting, no strength reduction. `.o` path saves ~25 ms of `cc -c` vs `.s`.
Side finding: a changed source with the populated `~/.manticore` cache took
9–12 s vs 0.8 s with an empty cache — compile-cache issue, separate.
