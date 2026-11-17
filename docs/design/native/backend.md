# Native backend probe (arm64)

Status: **spike** (`spike/native-backend`). Question it answers: how fast is a
Go-style backend (MIR → machine code → `.o`, no LLVM) at compile time, and how
far behind LLVM `-O2` is the code it produces.

## Scope (phase 4)

Functions whose every node and type is in the subset below. Anything else →
the backend refuses the program, naming function, node kind and type. There is
no fallback to EmitLlvm, ever (see "Runtime: the no-LLVM rule").

- types: `int`, `bool` (X register; bool = 0/1), `float` (d register),
  `string` (X register: the data pointer of a MemoryAbi-headered string)
- nodes: `IntConst`, `BoolConst`, `FloatConst`, `StringConst`, `LoadLocal`,
  `StoreLocal`, `Add`, `Sub`, `Mul`, `Div`, `Mod`, `Neg`, `Not_`, `BitOp`,
  `BitNot_`, `Cmp` (int/bool, float, mixed int/float), `Cast` (int ↔ float ↔
  bool, int/float/bool → string), `Concat`, `Ternary` (scalar, float, or a
  string ternary over literals only), `IncDec`, `If_`, `While_`, `DoWhile_`,
  `For_`, `Break_`, `Continue_` (level 1), `Return_`, `Call` (user function in
  the subset, or a builtin below), `Block`, `Echo_`, `MemoryOp_`
- builtins: `strlen`, `strtoupper`, `str_repeat`, `abs`, `sqrt`, `floor`,
  `ceil`, `memory_get_peak_usage`. No stdlib (`lib/manticore_stdlib.o`)
  function: those arrive when the backend compiles their PHP bodies itself
  (the reachable-function walk would then include them)
- float semantics: mixed arithmetic converts the int operand (`scvtf`) where
  MIR types the node `float`; `/` by 0.0 traps (php: DivisionByZeroError);
  every comparison with NaN is false except `!=` (`fcmp` + `mi ls gt ge eq ne`);
  `(int)$f` is `fcvtzs` — saturating, which is what EmitLlvm's `fptosi`
  becomes on arm64 (php wraps out-of-range values; neither backend matches
  php there)
- int semantics kept from phase 1: wrapping arithmetic; `%`/`intdiv` by zero,
  `PHP_INT_MIN % -1`, `abs(PHP_INT_MIN)`, `str_repeat` with a negative count →
  `brk` trap (php throws; no exceptions in the subset yet)
- calls: AAPCS64 for everything — X-class args x0–x7, float args d0–d7, result
  x0 / d0. Native PHP functions only ever call native PHP functions, the
  native runtime and libc, so no i64 float ABI is needed
- strings and refcounts: the ownership plan OwnershipFlow wrote into the MIR
  (`StoreLocal::$ownOld` / `$ownNew`, `drop` / `own_retain` ops, a return's
  `ownDrops` / `ownMove`) is executed op for op, plus the temp rule
  `Ownership::tempStrOwned` and `Ownership::returnRetain` — the two shared
  predicates EmitLlvm asks. `$s = $s . …` consumes the old reference through
  the in-place `append` exactly like `__mir_str_append`
- arena: hybrid memory mode (the default) is honoured: `arena_enter/leave`
  scopes, arena-kind `Concat` / string `Cast` bump-allocate immortal strings,
  and a loop resets the arena per iteration when the shared
  `ArenaContext::canResetPerIteration` says so (the verdict ApplyMemoryMode
  and EmitLlvm read)
- entry: `_main` calls `__main`, flushes the stdout buffer, returns 0
- target: arm64 Mach-O (macOS host). ELF arm64 = next, amd64 = later
## Pipeline

```
MIR (lower_module, unchanged)
  → Native\Lower      tree → LIR: basic blocks, virtual regs, 3-address ops
  + Native\Runtime     the helpers the program calls, generated as LIR (same
                      optimizer / regalloc / isel), only those reached
  → Native\Optimize   LIR → LIR passes (see "Optimizations")
  → Native\RangeScan  exact live ranges (Native\Ranges), per class:
                      X x19–x28 across calls / x9–x15, x7…x0, x19–x28 otherwise,
                      d8–d15 across calls / d16–d31, d8–d15 otherwise; spill to [sp, #off]
  → Native\Arm64\Isel LIR → list<Arm64\Inst> over physical regs
  → Arm64\AsmPrinter  .s text  (debug + `cc -c` cross-check)
  → Arm64\Encoder     bytes + relocations
  → MachO\ObjectWriter MH_OBJECT (__text, __const, __bss)
  → cc prog.o -o prog (system linker; libc only)
```

Source: `src/Compile/Native/`; `Native\Program::build` runs the whole chain. Driver
(Zend-hosted, like `tools/compile_user_mir.php`): `tools/native_probe.php prog.php -o prog`.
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
`_` prefix (the writer adds it). Integer ops are 64-bit (X regs); `f*` ops are
double precision over d registers (the register number is the d register).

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
| `fadd` `fsub` `fmul` `fdiv` | [d, n, m] (d regs) | — | double ALU |
| `fneg` `fabs` `fsqrt` `frintm` `frintp` `fmovd` | [d, n] (d regs) | — | unary; frintm = floor, frintp = ceil, fmovd = `fmov d, d` |
| `fmov_dx` | [d (d reg), n (X)] | — | bits X → d (`n` 31 = xzr: +0.0) |
| `fmov_xd` | [d (X), n (d reg)] | — | bits d → X |
| `scvtf` | [d (d reg), n (X)] | — | int → double |
| `fcvtzs` | [d (X), n (d reg)] | — | double → int, toward zero, saturating |
| `fcmp` | [n, m] (d regs) | — | flags; unordered = C,V set |
| `fcmpz` | [n] (d reg) | — | `fcmp dn, #0.0` |
| `ldrd` `strd` | [t (d reg), n] | imm, multiple of 8, 0..32760 | spill / callee-save of a d register |
| `ldrb` `strb` | [t (W), n] | imm 0..4095 | byte load (zero-extended) / store |

Conditions in use: eq0 ne1 hs2 lo3 mi4 pl5 vs6 vc7 hi8 ls9 ge10 lt11 gt12 le13.
After `fcmp`, `mi ls gt ge eq` are false on NaN, `ne` true, `vs` = unordered.

Data: `ObjectWriter` / `AsmText` take `array<string,string> $data` (symbol →
bytes, each 8-aligned in `__TEXT,__const`: string literals with their MemoryAbi
header, C format strings) and `array<string,int> $bss` (symbol → size,
16-aligned zero fill in `__DATA,__bss`: the stdout buffer, arena state).
Data symbols are local (`l_<name>`); `adrp` + `addpo` reach them.
`tools/native_probe_encoder_test.php` runs a hand-written program through the
Encoder + ObjectWriter and checks every float / byte / memory op's bytes
against the system assembler's encoding of AsmText's spelling.

## Runtime: the no-LLVM rule

**A native binary links only objects this backend wrote plus system
libraries** (libc/libm now; PCRE2/OpenSSL/zlib later, called like any C
function). Nothing EmitLlvm or clang produced is ever linked in: no
LLVM-compiled runtime object, no `lib/manticore_stdlib.o`, no per-function
fallback. A program the backend cannot lower is refused.

Options considered for the helpers native code needs (string alloc /
refcount / concat, number formatting, output):

| option | cost | verdict |
|---|---|---|
| link an LLVM-built runtime object (EmitLlvm over a stub, cached per compiler) | one clang -O2 per compiler build; reuses every `__mir_*` helper as is | **ruled out** — pairs with LLVM |
| link `lib/manticore_stdlib.o` for its weak `__mir_*` copies | none, but incomplete (inlined helpers missing) and 17 MB of LLVM code | ruled out — same rule |
| helpers generated by this backend as LIR (`Native\Runtime`) | ~550 lines of LIR builders; same regalloc / isel as user code | **chosen** for the primitives |
| helpers written in PHP (prelude) and compiled by this backend | needs the backend to cover the prelude's subset (arrays, byte strings, loops over chars) | the long-term home; not yet reachable |

`Native\Runtime` emits, on demand (only the helpers the program reaches,
transitively): `str_alloc` (+ arena twin), `str_retain` / `str_release`
(null and immortal rc < 0 skipped, free at 0), `concat` (+ arena twin),
`append` (consumes the old reference; grows in place ×2 while rc = 1, else
concat + release — `__mir_str_append`'s contract), `itoa` (digits off the
negated value, so `PHP_INT_MIN` needs no case), `ftoa`, `out` / `out_str` /
`out_int` / `out_float` / `flush` / `write_all` (a 64 KiB stdout buffer in
`__bss`, flushed when full and by `main` after `__main`; `write(2)`
loops on short writes), `strtoupper`, `str_repeat`, `peak` (getrusage
`ru_maxrss`), and the arena: `arena_alloc` (bump in 64 KiB chunks chained and
reused, never freed), `arena_enter` / `arena_leave` (a mark stack in `__bss`),
`arena_cur` / `arena_used` / `arena_restore`. Every string header field comes
from `MemoryAbi` (offsets, `STRING_RC_IMMORTAL`, and the literal hash
`MemoryAbi::stringHash`, now shared with EmitLlvm), so a literal or a runtime
string has exactly the LLVM path's layout and the helpers can move into PHP
unchanged. libc calls: malloc, realloc, free, memcpy, write, snprintf,
getrusage.

Float → string (php `echo`, precision 14): libc `snprintf("%.14G")` picks the
same fixed / exponent split as `zend_gcvt` (exponent < -4 or ≥ 14); the helper
then rewrites the exponent without zero padding and gives a one-digit mantissa
`.0` (`1E+25` → `1.0E+25`); NaN prints `NAN`. ponytail: snprintf, not
`zend_dtoa` — compile the prelude's dtoa (`__mc_dtoa_core`) natively once the
backend covers its subset.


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

### Measured: phase 4 (float, strings, own runtime)

2026-11-17, `bin/manticore compile` (self-built from this tree), machine
moderately loaded. Compile: best of 3 wall, **no compile cache** (fresh empty
`MANTICORE_HOME`+`HOME` per run, deleted after; `MANTICORE_OBJ_CACHE=0
MANTICORE_THINLTO_CACHE=0 MANTICORE_BUILD_CACHE=0`, `--no-analyze --quiet`).
The split is `MANTICORE_PHASE_TRACE=1`. There is no runtime-object step: the
runtime is generated with the program (it is inside "backend").

| program | native total | -O2 | -O0 | front end | backend (incl. runtime) + emit | link (`cc`) |
|---|---|---|---|---|---|---|
| mandel (float loop) | 276 ms | 800 | 565 | 128 | ~1 | 116 |
| concat (string loop, int+float operands) | 280 | 815 | 598 | 130 | ~2 | 119 |
| tests/native strings | 275 | 823 | 578 | 129 | ~2 | 122 |
| tests/native floats | 274 | 771 | 573 | 134 | ~2 | 123 |
| tests/native mixed | 278 | 795 | 576 | 127 | ~2 | 123 |

Run time (best of 3):

| program | native | -O2 | -O0 |
|---|---|---|---|
| mandel 800×600, ≤2000 iterations | 0.89 s | 0.76 s | 1.68 s |
| concat: 40k × 50 `$s = $s . $j . ":" . ($j * 0.5) . ","` | 0.48 s | 0.28 s | 0.35 s |
| same without the float operand | 0.35 s | 0.20 s | — |

Binary size (fully ours: program + generated runtime + libc imports):
~34 KB native vs ~109 KB -O2 / ~126 KB -O0.

Leak check (`tests/native/cases/leak_strings.php`, the `memory_get_peak_usage`
idiom): flat — max RSS 2.0 MB at 200k and at 1M outer iterations (the LLVM
binary: 2.6 MB).

Reading: float code is ~17% behind -O2 and 1.9× ahead of -O0 — the same
shape as the int probe (no coalescing, every loop-carried value pinned by its
hull). String code is ~1.7× behind -O2 and behind -O0: EmitLlvm fuses an N-way
concat into one allocation and formats ints straight into the buffer, while
native concatenates pairwise (an allocation + copy + release per operand) and
formats floats through snprintf. Fused concat in `Native\Runtime` is the
lever; it is not an optimizer job.

### Open problems (phase 4)

- **MemoryMode::RC leaks on the LLVM path too.** With `MANTICORE_MEMORY=rc` a
  loop like `for (…) { $t = strtoupper("ab") . str_repeat("x", 100); … }`
  grows ~160 B / iteration in BOTH backends (the local is registered
  `own_local_b` and its old value is never dropped); the default hybrid mode
  is flat because the arena reclaims it. The native backend therefore follows
  hybrid mode (arena included) rather than forcing RC. Front-end ownership bug,
  not filed yet: it does not reproduce under the default mode the xfail
  harness compiles with.
- No exceptions: every php `throw` site in the subset traps (`brk`).
- No stdlib: `lib/manticore_stdlib.o` may never be linked; stdlib functions
  come when their PHP bodies compile natively.
- ftoa via snprintf (ponytail); the prelude dtoa is the upgrade.
- ELF / Linux not started; `peak` reads Darwin's `ru_maxrss` (bytes).

## Optimizations

Written on the int/bool subset (`spike/native-opt`), merged onto phase 4: they run on every
function, user code and generated runtime alike. Every pass is linear (or near-linear) in
the op count and lives in its own file under `src/Compile/Native/`. Order (`Program::build`):

```
Lower (+ Runtime) → Optimize::run (CfgClean → LocalOpt → Dce → Gcse → Sink → Retarget → CfgClean → Dce → Licm)
                  → RangeScan::run (Ranges) → Isel → Encoder
```

Rules that keep the passes correct on phase-4 LIR:

- **Float**: nothing is folded or reassociated (`x + 0.0`, `x * 1.0`, `x - x`, `x * 0.0`
  stay — -0.0, NaN, inf). Float ops are only CSE'd as exact repeats within a block (same op,
  same operand versions; no commutation) and DCE'd when unread. A float `cset` / `cbr` keeps
  its operands and its NaN-false condition (`mi ls gt ge eq`, `ne`); Isel's branch inversion
  flips the arm64 condition code, the exact complement, so NaN still takes the false edge.
- **Side effects**: only ops in the passes' `PURE` lists are CSE'd / DCE'd — arithmetic,
  `mov`, `const` / `fconst`, `adr`, `cset`. `call` (runtime helpers: alloc, retain /
  release, concat / append, arena enter / leave / alloc, output), `ld` / `st` / `ldb` /
  `stb` and trapping `div` / `mod` / `fdiv` never move or vanish. LICM hoists only
  single-def constants (`const`, `fconst`) out of call-free loops.
- **Leaf**: a function with any `call` op (a runtime helper included) keeps the frame
  record; a leaf has none (sp moves only for spill slots / callee saves).
- **Registers**: RangeScan hands out x0–x7 to values that do not cross a call, so Isel
  emits incoming params and outgoing args as parallel moves (cycles through x8) and
  RangeScan first moves every `param` op to the head of the entry block. d0–d7 stay out of
  the float pool (args, results and Isel's float scratch d0–d2), so float arg / param moves
  never overlap and need no cycle breaking.

| pass | file | does |
|---|---|---|
| CFG clean | `CfgClean` | jump threading through `br`-only blocks, `cbr` same targets → `br`, unreachable pruning, merge block into sole predecessor |
| local opt | `LocalOpt` | const-prop/fold (single-def consts global, others per block), imm forms (`addi/subi`, `cmpi/cmni`, `andi/orri/eori` logical immediates, `lsli/lsri/asri`), strength reduction, block-local CSE |
| strength | `LocalOpt`, `MagicDiv` | `x*c`: `lsl`, `lsl+add/sub` (2^k±1), `-2^k`; `x%c`: 2^k → `and/negs/and/csneg`; other → `smulh` + shift + sign fix + `msub`; `x/c`: 2^k → shift with bias, other → magic; `c ∈ {0,-1,INT_MIN}` keep `sdiv` + trap path |
| DCE | `Dce` | unread pure ops (and proven-safe div/mod), fixpoint |
| global CSE | `Gcse` | available-expression dataflow over (pure op, single-def holder) pairs: a repeat whose holder is available on every path becomes `mov dst, holder`; multi-def operands are fine (any def kills the pairs that read it); never loads / calls / trapping ops; floats exact repeats only |
| sink | `Sink` | `t = op; …reads d…; mov d, t` → the op moves next to the `mov` (not past calls or defs of its srcs) so Retarget writes `d` directly |
| retarget | `Retarget` | `t = op; mov d,t` → `d = op` (ternary joins, call results into locals) |
| LICM | `Licm` | constants of call-free loops → the loop's single outside predecessor (≤4, widest first) |
| ranges | `Ranges` | exact live ranges with holes (replaced the hull `Liveness`) |
| allocator | `RangeScan` | linear scan over ranges, two register files; crossing a call is a per-range-point test; X hints: param → x_i, call arg → x_k, call result / `ret` → x0; `mov` partners in both classes; non-crossing pools x9–15, x7…x0, x19–28 / d16–31, d8–15; crossing x19–28 / d8–15. Replaced `LinearScan` (deleted; no switch) |
| isel | `Arm64\Isel` | X params and call args as parallel moves (cycle via x8), float ones as plain `fmov`; leaf functions get no frame / no x29,x30; callee-saved X saved with `stp/ldp` pairs, d8–d15 with `str/ldr` |

New `Inst` ops (Encoder + AsmText + `tools/native_probe_encoder_test.php`): `lsli lsri asri
smulh cmni andi orri eori negs csneg`. New LIR ops: `lsli lsri asri smulh msub smod2 andi
orri eori`.

Measurement switch (probe only): `NBE_OFF=cfg,local,cse,strength,dce,gcse,sink,retarget,licm,leaf`
(comma list). Tests: `bash tests/native/run.sh [--obj | --native]` (20 cases, all three
modes; `opt_float_fold`, `opt_float_licm`, `opt_string_spill` cover the optimizer on floats,
float loops / leaf float math / d8–d15 across calls, and string concat with spills;
every expected file is php's output; `opt_modmul_const` only multiplies pairs php keeps exact in int), `php tools/native_probe_encoder_test.php`,
`php tools/native_magic_test.php` (smulh vs GMP, magic constants vs `intdiv`),
`php tools/native_lir_test.php` (LocalOpt on hand-built LIR through an interpreter: div/mod/mul
by ±{pow2, magic, INT_MIN neighbourhood} × boundary values — the only coverage of `Div`, which
no PHP source reaches in the subset yet: `intdiv` is a builtin call, `/` is float).

### Results before the merge (int subset, `spike/native-opt`; Apple M-series, shared machine, load average 7–22; best of 5, seconds)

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

### Measured after the merge (phase 4 + optimizations)

2026-11-17, Apple M-series, shared machine: `uptime` load average 12–18 during both runs
(rough numbers). Native = `bin/manticore compile --backend=native` self-built from the
merged tree; -O2 = the main checkout's `bin/manticore compile -O2`. Compile: best of 3 wall,
no compile cache (fresh empty `MANTICORE_HOME`+`HOME` per run, deleted after;
`MANTICORE_OBJ_CACHE=0 MANTICORE_BUILD_CACHE=0 MANTICORE_THINLTO_CACHE=0`,
`--no-analyze --quiet`). Run: best of 3 (two sessions, best kept).

| program | run: native | run: -O2 | phase 4 native (before) | compile: native | compile: -O2 |
|---|---|---|---|---|---|
| mandel 800×600, ≤2000 iterations | 0.68 s | 0.58 s | 0.89 s | 0.26 s | 0.78 s |
| concat 40k × 50 `$s = $s . $j . ":" . ($j * 0.5) . ","` | 0.46 s | 0.28 s | 0.48 s | 0.26 s | 0.80 s |
| fib(40) | 0.46 s | 0.41 s | — (0.46 int probe) | 0.26 s | 0.78 s |
| loop(1e9) | 0.86 s | 0.77 s | — (0.87 int probe) | 0.27 s | 0.76 s |

Binary size: ~34 KB native vs ~109 KB -O2. Backend (Lower + runtime + opt + regalloc +
isel), Zend-hosted, on mandel: ~5.5 ms for 12 functions / 300 instructions; natively it is
noise next to the front end (~130 ms) and `cc` (~115 ms).

Reading: mandel gained ~24% (float constants hoisted, exact ranges let a dead `x` share
its d register, frameless leaf) and is ~17% behind -O2 — the remaining gap is the missing
cross-block CSE, closed by `Gcse` (below). concat is unchanged (~1.6× behind -O2): it is bound
by pairwise concat + snprintf in the runtime, not by codegen; fused N-way concat in
`Native\Runtime` stays the lever. fib / loop are at their int-probe numbers, ~10% behind
-O2 on this loaded machine (parity at quieter moments, see the table above).

### Cross-block CSE (`spike/native-cse`)

`Gcse`: forward must-analysis (iterative, RPO) over bit-vectors of (expression, holder) pairs.
Not SSA, so soundness comes from the kill rule: a pair exists only for a pure op whose dst has
one def and is not among its srcs; any def of a vreg clears every pair that reads it (per op, in
the transfer function and again in the rewrite walk); a pair is available at a block entry iff it
is available on all predecessor exits (entry: none). A later pure op with an equal key (op, imm,
cond, srcs in order; int-only commutation) and an available pair becomes `mov dst, holder`; the
holder cannot have changed since it has one def. This subsumes a dominator tree (available on all
paths implies dominated, with no intervening def), so none is built. Cost: pairs × blocks / 64
words, skipped past 6M. `Sink` then pulls `t = fadd …` down to its `mov x, t` over the ops that
read `x`, so Retarget removes mandel's loop `fmov`. Tests: `opt_gcse` (redef on one join path,
loop values that change, NaN / -0.0 repeats, values across calls; 21/21 default and `--obj`),
`php tools/native_gcse_test.php` (30k random multi-block LIR programs interpreted before / after).

Mandel inner loop 14 → 11 instructions (`x*x`, `y*y` once per iteration, no `fmov`), the same
count as `-O2`. Run (best of 5 user s, load average 20–70, so rough): 0.84–0.88 → 0.74–0.77
native, -O2 0.72–0.75. Gcse alone: 0.81–0.84; Sink supplies the rest. fib / loop emit
byte-identical assembly. Instruction counts: mandel 278 → 275, floats 801 → 799, mixed 796 →
791, opt_gcse 1196 → 1190, strings 1096 → 1094; other cases unchanged. Backend (Zend-hosted)
+0.5–1 ms per program (~10%, e.g. 40 → 48 ms on the 8.6k-instruction `opt_modmul_const`).

### Ceilings (`ponytail:` in code)

- `LocalOpt`: no cross-block propagation of multi-def locals, no value ranges, no
  algebraic reassociation (`x*8 + x*15 - x*31` stays three multiplies; LLVM folds it).
- `LocalOpt` CSE is block-local; `Gcse` is global but replaces with a `mov` (the allocator coalesces it), has no PRE and no phi for differing holders.
- `Licm`: constants only, ≤4 per loop, call-free loops with one outside predecessor.
- `Sink` moves one pure op per `mov` (no general scheduling); `Gcse` skips functions with pairs × blocks > 6M.
- `RangeScan`: whole-interval spill/evict, no splitting, no slot reuse; a hole-aware range
  test is the only live-range feature (no second-chance bin packing). Float params / args
  pay an `fmov` from / to d0–d7 (no float hints, d0–d7 not allocatable).
- No divisibility-test trick for `x % c == 0`, no `csel` if-conversion, no tail-duplication of
  the return block, no loop alignment, no tail-call-to-loop (LLVM's fib is half the calls).
- `smod2`/`andi` assume `k ≤ 62`; INT_MIN divisors keep the `sdiv` path.
- Logical immediates cover single rotated runs of ones at element size 64 only (`0x5555…` goes
  through a register).
