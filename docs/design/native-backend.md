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

### Measured inside the native compiler (phase 3)

2026-11-17, `bin/manticore compile --backend=native` (self-hosted; the Native code
compiled first try, no source changes needed; gen-2 built by gen-1 also fine).
Machine loaded (load avg 8-10 throughout). Best of 3 wall, **no compile cache**:
each run uses a fresh empty `MANTICORE_HOME`+`HOME` temp dir (deleted after) with
`MANTICORE_OBJ_CACHE=0 MANTICORE_THINLTO_CACHE=0 MANTICORE_BUILD_CACHE=0`, `--no-analyze --quiet`.

| program | native total | -O2 | -O0 | front end (lower_module) | backend (lower+regalloc+isel+emit) | link (`cc`) |
|---|---|---|---|---|---|---|
| fib (scratchpad, fib+loop) | 274 ms | 1012 ms | 802 ms | ~130 ms | <1 ms | ~115-180 ms |
| tests/native args8 | 305 | 803 | 566 | 135 | ~1 | ~143 |
| bitops | 272 | 783 | 553 | 128 | ~2 | ~120 |
| bools | 279 | 801 | 562 | 133 | ~1 | ~115 |
| fib | 269 | 791 | 551 | 132 | ~1 | ~113 |
| loop_mod | 268 | 812 | 574 | 131 | ~1 | ~115 |
| negatives | 267 | 777 | 558 | 128 | ~1 | ~121 |
| spills | 1009 | 1523 | 1317 | 871 | ~1 | ~131 |
| while_do | 270 | 812 | 564 | 132 | ~2 | ~110 |

Front end / backend / link split from `MANTICORE_PHASE_TRACE=1` (ms resolution).
Native is ~3x faster than -O2 and ~2x than -O0 end to end; backend is noise
(<1-2 ms), the cost is the shared front end plus `cc` link.
`bash tests/native/run.sh --native` runs every case through the native compiler.

## Optimizations (`spike/native-opt`)

Int/bool subset only. Every pass is linear (or near-linear) in the op count and lives in
its own file under `src/Compile/Native/`; edits to `Lower` / `LinearScan` / `Isel` are
local. Driver order (`tools/native_probe.php`, `CompileCommand`):

```
Lower → Optimize::run (CfgClean → LocalOpt → Dce → Retarget → CfgClean → Dce → Licm)
      → RangeScan::run (Ranges)  → Isel → Encoder
```

| pass | file | does |
|---|---|---|
| CFG clean | `CfgClean` | jump threading through `br`-only blocks, `cbr` same targets → `br`, unreachable pruning, merge block into sole predecessor |
| local opt | `LocalOpt` | const-prop/fold (single-def consts global, others per block), imm forms (`addi/subi`, `cmpi/cmni`, `andi/orri/eori` logical immediates, `lsli/lsri/asri`), strength reduction, block-local CSE |
| strength | `LocalOpt`, `MagicDiv` | `x*c`: `lsl`, `lsl+add/sub` (2^k±1), `-2^k`; `x%c`: 2^k → `and/negs/and/csneg`; other → `smulh` + shift + sign fix + `msub`; `x/c`: 2^k → shift with bias, other → magic; `c ∈ {0,-1,INT_MIN}` keep `sdiv` + trap path |
| DCE | `Dce` | unread pure ops (and proven-safe div/mod), fixpoint |
| retarget | `Retarget` | `t = op; mov d,t` → `d = op` (ternary joins, call results into locals) |
| LICM | `Licm` | constants of call-free loops → the loop's single outside predecessor (≤4, widest first) |
| ranges | `Ranges` | exact live ranges with holes (replaces the hull of `Liveness`) |
| allocator | `RangeScan` | linear scan over ranges; crossing a call is a per-range-point test; hints: param → x_i, call arg → x_k, call result / `ret` → x0, `mov` partners; pool for non-crossing: x9–15, x7…x0, then x19–28 |
| isel | `Arm64\Isel` | params and call args as parallel moves (cycle via x8); leaf functions get no frame / no x29,x30; callee-saved saved with `stp/ldp` pairs |

New `Inst` ops (Encoder + AsmText + `tools/native_probe_encoder_test.php`): `lsli lsri asri
smulh cmni andi orri eori negs csneg`. New LIR ops: `lsli lsri asri smulh msub smod2 andi
orri eori`.

Measurement switches (probe only): `NBE_OFF=cfg,local,cse,strength,dce,retarget,licm,leaf`
(comma list) and `NBE_LINEAR=1` (old hull allocator). Tests: `bash tests/native/run.sh [--obj]`
(13 cases, both modes), `php tools/native_probe_encoder_test.php`,
`php tools/native_magic_test.php` (smulh vs GMP, magic constants vs `intdiv`),
`php tools/native_lir_test.php` (LocalOpt on hand-built LIR through an interpreter: div/mod/mul
by ±{pow2, magic, INT_MIN neighbourhood} × boundary values — the only coverage of `Div`, which
no PHP source reaches in the subset yet: `intdiv` is a builtin call, `/` is float).

### Results (Apple M-series, shared machine, load average 7–22; best of 5, seconds)

Micro-benchmarks (`scratchpad/m_*.php`: lcg = `x=(x*A+C)%2^31; s+=x%1000` ×5e8, leaf = leaf call
×5e8, args = 3-arg call ×3e8, poly = const mul/mod mix ×5e8). "all off" = old pipeline
(hull allocator, no LIR passes, full frames).

| config | lcg | leaf | args | poly |
|---|---|---|---|---|
| all off | 2.60 | 0.53 | 0.40 | 0.85 |
| **final** | **1.38** | **0.51** | **0.31** | **0.78** |
| − strength reduction | 2.38 | 0.49 | 0.33 | 0.74 |
| − LICM | 1.34 | 0.49 | 0.31 | 0.86 |
| − leaf frames | 1.33 | 0.59 | 0.32 | 0.78 |
| − RangeScan (hull allocator) | 1.33 | 0.48 | 0.45 | 0.78 |
| − CFG clean + retarget | 1.33 | 0.49 | 0.31 | 0.78 |
| − CSE | 1.34 | 0.49 | 0.31 | 0.78 |
| `bin/manticore -O2` | 0.76 | 0.49 | 0.32 | 0.29 |

What paid: strength reduction on a latency-bound chain (lcg −42%; it costs ~5% on
throughput-bound `poly`, where Apple's divider is fast — sdiv+msub is 2 uops, the magic
sequence 6–7); RangeScan + hints + parallel moves on call-heavy code (args −31%);
leaf frames (leaf −14%); LICM of magic constants (poly −9%). CFG clean, retarget and CSE
shrink the code (instruction counts: 2844 → 2690 on `opt_modmul_const`, 1961 → 1512 on
`opt_logic_imm`, 574 → 470 on `opt_args_shuffle`) but are below noise in run time on these
benchmarks; kept because they are cheap and remove copies the allocator would otherwise
have to coalesce.

Macro (`b_fib` = fib(40), `b_loop` = loop(1e9), collatz(2e6), sieve(3e6)), same session:

| | fib(40) | loop(1e9) | collatz | sieve |
|---|---|---|---|---|
| probe before (dad18459) | 0.46 | 0.86 | 0.39 | 0.31 |
| probe final | 0.46 | 0.87 | 0.42 | 0.31 |
| `-O2` (same minute) | 0.45 | 0.94 | 0.45 | 0.30 |

(`-O2` measured 0.40 / 0.77 / 0.40 / 0.29 at a quieter moment: parity within ~10%.)
These are bound by the microarchitecture, not by instruction count: fib by the
store-to-load forward of callee-saved registers through the recursion (~4.3 cycles/call,
same with `-O2`), loop by taken-branch / mul-unit throughput (a csel-converted hand
version ran 0.82 too), collatz by the unpredictable parity branch.

Backend compile time (Zend-hosted, per phase, 148-function / 2.7k-instruction case):
Lower 1.7 ms, **opt 3.5 ms** (was 0), **regalloc 2.2 ms** (was 1.0), isel 1.1 ms, emit 1.3 ms;
on the fib/loop/collatz/sieve program: opt 1.6–2.3 ms, regalloc 0.7 ms. `cc` link
(~70 ms) and `lower_module` (~450 ms) dominate; natively compiled these phases are
~10× cheaper than the Zend-hosted numbers.

### Ceilings (`ponytail:` in code)

- `LocalOpt`: no cross-block propagation of multi-def locals, no value ranges, no
  algebraic reassociation (`x*8 + x*15 - x*31` stays three multiplies; LLVM folds it).
- CSE is block-local and replaces with a `mov` (the allocator coalesces it).
- `Licm`: constants only, ≤4 per loop, call-free loops with one outside predecessor.
- `RangeScan`: whole-interval spill/evict, no splitting, no slot reuse; a hole-aware range
  test is the only live-range feature (no second-chance bin packing).
- No divisibility-test trick for `x % c == 0`, no `csel` if-conversion, no tail-duplication of
  the return block, no loop alignment, no tail-call-to-loop (LLVM's fib is half the calls).
- `smod2`/`andi` assume `k ≤ 62`; INT_MIN divisors keep the `sdiv` path.
- Logical immediates cover single rotated runs of ones at element size 64 only (`0x5555…` goes
  through a register).
