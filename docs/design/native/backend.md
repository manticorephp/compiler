# Native backend probe (arm64)

Status: **shipped**, the default backend of `compile` / `build` (`--backend=llvm` selects LLVM; libraries are
always LLVM; Linux not yet verified). Started as a spike (`spike/native-backend`): how fast is a Go-style backend
(MIR → machine code → `.o`, no LLVM) at compile time, and how far behind LLVM `-O2` is the code it produces.
Exceptions: steps 1-7 landed (`x28` pending-exception register, prelude Throwable objects, raise sites with php's messages, pads with the ownership plan's drops, try/catch/finally, nothrow by LIR fixpoint); see `exceptions.md`.
Exceptions step 8 landed: throwing destructors (release bracket, chaining, shutdown order), line / file, shadow-stack traces when a program queries one, `set_exception_handler`, EH_ASSERT naming the callee; see `exceptions.md`.
References: steps 0, 0d, 1–6 landed (by-ref params with frame-slot copy-in/out, module cells as static boxes, `=&` / `&f()` / by-ref returns over concrete kinds, element by-ref args, scoped by-ref foreach; REF cells / property refs / closures refused); see `references.md`.
Stdlib (M2): stdlib and prelude functions are compiled from their PHP bodies (a demand-pruned source unit cut from `src/Runtime` + `prelude/native`), libc `#[Ffi\Symbol]` bindings are direct calls, `var_dump` / `print_r` / `var_export` / `printf` route to their prelude / stdlib PHP; see `stdlib.md`.
Cells: slices C1–C4 landed (NaN-boxed `c` values: numeric / string / bool / null / array / object atoms, inline two-int fast paths, php 8 comparisons and typed boundaries, TypeErrors raised from cell helpers, cell elements / keys / properties); see `cells.md`.
ELF / Linux: M10 landed (`--os linux`: ELF64 ET_REL writer + GNU as text, linked by `cc` on Linux; per-OS table `Native\Target`); see `elf.md`.
x86_64: M14 landed (`--arch x86_64`: `Native\X64` Isel / Encoder / Intel-syntax AsmText, SysV on Darwin and Linux, r15 pending exception, PIE-clean relocations; every tests/native case passes on Rosetta and Linux amd64, arm64 output byte-identical); see `amd64.md`.

## Hand-writing guide (index)

Reference for writing or debugging backend code by hand (LIR, runtime helpers, encodings); read off the code, with `file:line` citations.

| doc | covers |
|---|---|
| [lir.md](lir.md) | the LIR data model, every op (operands, semantics, terminators, traps, which passes touch it), the invariants (cold blocks, pads, `chkexc`, `ovf`) |
| [runtime-helpers.md](runtime-helpers.md) | writing a helper with `LirBuilder`: API, fast / slow split and what the inliner relies on, raising, refcount rules, `callInt32`, variadics, registration, a worked example |
| [abi.md](abi.md) | per target (arm64 / x86_64, Darwin / Linux): registers and pools, the pending-exception register, frames, calling convention, the memory layouts (string, array, object + descriptor + pool-class word, cell, ref box) |
| [encoding.md](encoding.md) | `Inst` to bytes: both encoders' complete op tables, adding an instruction, relocations to Mach-O / ELF, the object writers, the `--asm` / encoder-test cross-checks |
| [debugging.md](debugging.md) | every `NBE_*` knob, flag and tool that exists today, and recipes |
| [parallel.md](parallel.md) | the parallel inline loop: `-j N` workers forked before optimization, a per-caller inline budget, scheduling by call-graph height, determinism |
| [cache.md](cache.md) | the compile cache (one entry per function: optimized LIR + machine code, Merkle keys over callees), the stdlib rounds hint, `-j`, determinism (M12) |

## Scope (phase 4)

Functions whose every node and type is in the subset below. Anything else →
the backend refuses the program, naming function, node kind and type. There is
no fallback to EmitLlvm, ever (see "Runtime: the no-LLVM rule").

- types: `int`, `bool` (X register; bool = 0/1), `float` (d register),
  `string` (X register: the data pointer of a MemoryAbi-headered string),
  `array` (X register: the header pointer of a MemoryAbi unified array, NULL = empty;
  vec / assoc / sparse int keys of int, float, bool, string or nested arrays — see
  "Arrays (phase 5)"), `cell` (NaN-boxed, `cells.md`)
- nodes: `IntConst`, `BoolConst`, `FloatConst`, `StringConst`, `LoadLocal`,
  `StoreLocal`, `Add`, `Sub`, `Mul`, `Div`, `Mod`, `Neg`, `Not_`, `BitOp`,
  `BitNot_`, `Cmp` (int/bool, float, mixed int/float), `Cast` (int ↔ float ↔
  bool, int/float/bool → string), `Concat`, `Ternary` (scalar, float, or a
  string ternary over literals only), `IncDec`, `If_`, `While_`, `DoWhile_`,
  `For_`, `Break_`, `Continue_` (level 1), `Return_`, `Call` (user function in
  the subset, or a builtin below), `Block`, `Echo_`, `MemoryOp_`, `ArrayLit`,
  `ArrayAccess_`, `StoreElement`, `Foreach_` (by value), `Isset_` / `Unset_`
  (element targets), `NullCoalesce_` (element `??` scalar)
- builtins: `strlen`, `strtoupper`, `str_repeat`, `abs`, `sqrt`, `floor`,
  `ceil`, `memory_get_peak_usage`, `count` / `sizeof`, `in_array` (int / bool, or
  strict string), `array_key_exists`, `implode` (string elements), `array_sum`
  (int or float elements), and the M2 set (`stdlib.md` §2). Never
  `lib/manticore_stdlib.o`: every other stdlib / prelude function is compiled from
  its PHP body (`stdlib.md`)
- float semantics: mixed arithmetic converts the int operand (`scvtf`) where
  MIR types the node `float`; `/` by 0.0 traps (php: DivisionByZeroError);
  every comparison with NaN is false except `!=` (`fcmp` + `mi ls gt ge eq ne`);
  `(int)$f` is `fcvtzs` — saturating, which is what EmitLlvm's `fptosi`
  becomes on arm64 (php wraps out-of-range values; neither backend matches
  php there)
- int semantics kept from phase 1: wrapping arithmetic; `%`/`intdiv`/`/` by zero,
  `PHP_INT_MIN / -1`, a negative shift, `str_repeat` with a negative count throw php's Error
  (`exceptions.md`, step 3); `PHP_INT_MIN % -1` is 0; `abs(PHP_INT_MIN)` still traps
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
                      X x19–x27 across calls / x9–x15, x7…x0, x19–x27 otherwise (x28 = pending exception),
                      d8–d15 across calls / d16–d31, d8–d15 otherwise; spill to [sp, #off]
  → Native\Arm64\Isel LIR → list<Arm64\Inst> over physical regs
  → Arm64\AsmText     .s text  (debug + `cc -c` cross-check; X64\AsmText for x86_64)
  → Arm64\Encoder     bytes + relocations
  → MachO\ObjectWriter MH_OBJECT (__text, __const, __bss)
  → cc prog.o -o prog (system linker; libc only)
```

Source: `src/Compile/Native/`; `Native\Program::build` runs the whole chain. Driver:
`bin/manticore compile --backend=native prog.php -o prog`. `--emit-asm` writes text
assembly that cc assembles instead of our object (cross-checks the encoder); `--keep-ir`
keeps the `.s` **only together with `--emit-asm`** (otherwise the native `.o` is deleted after the link). The first Zend-hosted
probe driver (`tools/native_probe.php`) is gone; its successor `tools/native_dev.php` still works while the code it reaches runs
under Zend (see "Dev loop"; `src/` must parse under Zend but need not run there, AGENTS.md).

## Interface between Isel and Encoder: `Compile\Native\Inst`

*The complete op tables of both encoders (arm64 and x86_64), the `Inst` field contract, relocations and the object writers are in [encoding.md](encoding.md). The table below is the original phase-4 subset and is kept for history.*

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
(null and immortal rc < 0 skipped, free at 0), `concat` (+ arena twin; the pair
of two plain strings), `reserve` (the `.=` primitive, below), `int_len` /
`put_int` (digit count off the negated value, so `PHP_INT_MIN` needs no case; digits
written backwards into the destination) with `itoa` (+ arena twin) built from them,
`ftoa` (+ arena twin) / `out_float` over `Native\FloatRuntime`, `out` / `out_str` /
`out_int` / `flush` / `write_all` (a 64 KiB stdout buffer in
`__bss`, flushed when full and by `main` after `__main`; `write(2)`
loops on short writes), `strtoupper`, `str_repeat`, `peak` (getrusage
`ru_maxrss`), and the arena: `arena_alloc` (bump in 64 KiB chunks chained and
reused, never freed), `arena_enter` / `arena_leave` (a mark stack in `__bss`),
`arena_cur` / `arena_used` / `arena_restore`. Every string header field comes
from `MemoryAbi` (offsets, `STRING_RC_IMMORTAL`, and the literal hash
`MemoryAbi::stringHash`, now shared with EmitLlvm), so a literal or a runtime
string has exactly the LLVM path's layout and the helpers can move into PHP
unchanged. libc calls: malloc, realloc, free, memcpy, memset, write, getrusage; no
formatter.

### Strings: fused concat

`Lower::concat` flattens a `Concat` chain (interpolation lowers to the same nodes), merges
adjacent literals, and, except for exactly two plain non-literal strings (which keep the
`concat` helper), does what `EmitLlvm::emitConcatFused` does: evaluate every part left to
right, sum the lengths, ONE allocation (`str_alloc`, or the arena twin when the node's
`allocKind` says so), then copy each part in. A string part is `ld len` + `memcpy` (a literal
of at most 8 bytes is stored inline as `stb`, its length a constant), an int is
`int_len` before and `put_int` straight into the buffer, a float is formatted by `ftoa_buf`
into one of 4 bss scratch slots and copied (no intermediate allocation). Floats are
formatted only after every part ran, so a nested concat in a later part cannot clobber a slot;
a fifth float, a bool or a cell part goes through `strOperand` (a fresh string, as before).
Ownership is the plan's, unchanged: each part for which `freshStr` (`Ownership::tempStrOwned`)
holds is released after the copy; ints and floats leave nothing to release.

`$s = $s . a . b …` (`.=`): `ownOld` runs, parts are evaluated, `reserve(s, extra)` CONSUMES
`s` and returns a buffer with room (`s` itself while `rc = 1`, its cap doubled in place via
`realloc`; else a fresh copy with `s` released), and the parts are written straight after
the old bytes; `len`, NUL and hash are stored last. A part that is the local itself
(`$s .= $s`) builds a fresh string and releases the old one. This replaced the `append`
helper (its `rest` temp and second copy are gone).

### Float → string

php `echo` / `(string)$f` / concat use `precision` = 14 (var_dump / json use
`serialize_precision` = -1, a different, shortest-digits algorithm). `Native\FloatRuntime`
produces 14 correctly rounded digits, round-half-even on the exact binary value, in the
`zend_gcvt` layout: scientific when the decimal exponent is < -4 or >= 14 (`1.0E+25`, `1.5E-7`,
exponent without padding), else fixed with trailing zeros stripped; `-0`, `INF`, `-INF`,
`NAN` (unsigned). Standalone LIR, no libc: `dtoa14(m, e)` picks a path by the decimal
exponent d (start `floor(log10(2^(e+52)))`, `+1` when the truncated quotient reaches 1e14):

| path | range | how |
|---|---|---|
| A | 1e-5 <= x < 1e14 | `N = m * 10^(13-d) >> -e` in 128 bits (`mul` + `smulh`; both operands stay non-negative), shifted by s-1 with a sticky bit, so the half-way test is exact |
| B | 1e14 <= x < 2^63 | one int64 `div` by `2^s * 10^(d-13)` (or `10^(d-13)`), remainder compare |
| slow | everything else (tiny, huge, subnormal) | dragon-style digit loop over two 40-limb bignums (32-bit limbs in 64-bit slots: `big_mul`, `big_cmp`, `big_sub`), `malloc`ed scratch |

zend_dtoa quirk reproduced: an integer-valued double in [1e14, 1e15) that ties exactly at the
14th digit and rounds down keeps its trailing zero (`100000000000005.0` → `1.0000000000000E+14`,
while `100000000000004.0` → `1.0E+14`): the small-integer path leaves the zeros unstripped.

Verification: the algorithm was prototyped in PHP (GMP for the 128-bit step) and matched `(string)$f`
on 400k random doubles (random bit patterns, decimal-ish values, exact ties, subnormals, huge);
the LIR transcription matched php byte for byte on 18k more, compiled natively
(`tests/native/cases/float_str.php` is the committed edge-case set).

Feasibility of compiling the prelude's dtoa instead: **no**. `__mc_dtoa_core` is Ryu *shortest*
(serialize_precision -1: var_dump / json / var_export), not precision 14, and its 128-bit
power-of-five table sits behind the `__ryu_msp` codegen builtin (LLVM-only). The LLVM path's
echo itself is `snprintf("%.14G")` plus a rewrite of the exponent, so there is no PHP source
to reuse. A PHP version of the algorithm above would need 64-bit wrapping `mul` / `smulh`
that PHP ints do not have, plus limb arrays per call. It stays LIR.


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
hull). String code was ~1.7× behind -O2 (pairwise concat + snprintf); fused concat and the
native float formatter closed it, see "Measured: fused concat + native float formatting".

### Measured: fused concat + native float formatting

2026-11-17, Apple M-series, `uptime` load average 50–85 throughout (rough; best of 3, user
seconds, real within 5%). Native = `bin/manticore compile --backend=native` self-built from this
tree; -O2 = the main checkout's `bin/manticore compile -O2`, read only.

| program | run: native | run: -O2 | before (native) |
|---|---|---|---|
| concat: 40k × 50 `$s = $s . $j . ":" . ($j * 0.5) . ","` | 0.08 s | 0.28 s | 0.46 s |
| word count 3e6, `assoc<string,int>`, key `"w" . ($i % 100000)` | 0.16 s | 0.13 s | 0.21 s (other key set) |
| float → string: 3e6 × `strlen("v" . ($i * 0.37 + 1.0 / ($i + 1)))` | 0.12 s | 0.57 s | — (snprintf path) |

Reading: concat is 3.5× ahead of -O2 (it was 1.6× behind): one allocation, ints formatted in
place, the float through a 64-byte scratch, `.=` appended in place after one `reserve`. The
-O2 binary pays `snprintf("%.14G")` (locale + dtoa per call) for every float; the native
algorithm is a 128-bit multiply, a shift and a digit loop, so the float loop is 4.7× ahead.
Word count is within ~25% of -O2: the string side is now one allocation per key, what is
left is the array runtime (hash insert / probe), at the parity the arrays section measured.
Binary size unchanged (~34 KB). Leak check: `concat_leak` (200k iterations of fused concat,
`.=`, floats) flat.

### Open problems (phase 4)

- **MemoryMode::RC leaks on the LLVM path too.** With `MANTICORE_MEMORY=rc` a
  loop like `for (…) { $t = strtoupper("ab") . str_repeat("x", 100); … }`
  grows ~160 B / iteration in BOTH backends (the local is registered
  `own_local_b` and its old value is never dropped); the default hybrid mode
  is flat because the arena reclaims it. The native backend therefore follows
  hybrid mode (arena included) rather than forcing RC. Front-end ownership bug,
  not filed yet: it does not reproduce under the default mode the xfail
  harness compiles with.
- Exceptions: see `exceptions.md` (no generators, fibers; handlers are function names only).
- No stdlib: `lib/manticore_stdlib.o` may never be linked; stdlib functions
  come when their PHP bodies compile natively.
- ftoa slow path (x < 1e-5, x >= 2^63, subnormals): 40-limb bignums, ~tens of µs per call; a Ryu-printf style 128-bit table is the upgrade if a workload prints such floats in a hot loop. NaN formatting is not covered by a php-diffed test (php 8.5 warns on coercing NAN to string; the native binary, by project rule, does not).
- ELF / Linux not started; `peak` reads Darwin's `ru_maxrss` (bytes).

## Arrays (phase 5)

Same layout and refcount contract as the LLVM path, so the helpers can move into PHP (or be
diffed against `UnifiedArrayRuntime`) unchanged: `MemoryAbi` §4.1 is the single owner of
every offset, tag, flag and hint used (one addition: `CELL_TAG_INT` / `CELL_TAG_PTR`, the
nibbles `key_cell_at` writes, previously only spelled as literals in `UnifiedArrayRuntime`).
MIR's ownership plan decides every retain / release / copy; the backend executes it.

**Representation.** An array is the header pointer (tag word at -8: `ARRAY_TAG_MAGIC` heap,
`ARRAY_TAG_ARENA` arena), 56-byte header, packed i64 slots or 24-byte hashed entries. An
element is one word: int / bool raw, float as its bits (`fbits` / `bitsf`, two new LIR ops →
`fmov`), string / nested array by pointer. The element hint (`ARRAY_ELEM_HINT_*`) is stamped
on every store from the declared element (else the value), and is what the release / copy
walks dispatch on. Differences from the LLVM path, all representation-only: an empty `[]` is
NULL until its first write (every helper accepts NULL; the LLVM path points at an immortal
singleton), and a constant literal is built at run time (no immortal `.ilit` table: that
needs a writable data section with relocations — ponytail).

**Runtime** (`Native\ArrayRuntime`, LIR, ~1.4k lines, generated on demand like `Runtime`):
`alloc` / `alloc_a` (heap / arena), `realloc` (libc realloc; arena: a fresh block, old
abandoned), `retain` / `release` / `release_buf` (rc ± 1 on a heap buffer; at 0 `dtor` drops
string keys and — not for `…buf` flavors — the hint-named elements, frees the index and the
block), `copy` (value copy: fresh rc-1 heap buffer, same entries at the same positions, index
duplicated, a count taken on every key / rc element — `__mir_array_copy`), `cow` (copy when
rc > 1, give the source one count back), `get` / `has` / `lookup` / `set` / `append` /
`unset` by int key, `get_s` / `has_s` / `lookup_s` / `set_s` / `unset_s` by string key (php's
int-string rule via `canon_int`: `"10"` is key 10, `"007"` stays a string), `*_c` by key cell
(tag dispatch), `promote` (packed → hashed, arena-ness kept), `hinsert` / `push` (the
next_int fast append; a full buffer compacts when tombstones ≥ 1/`Debug::$tombRatio` of it,
else grows ×2), `find_int` / `find_str` (linear below 8 entries, else the index), the v16
bucket index `ix_build` / `ix_add` (0.7 load factor) / `ix_remove` (backshift) / `ix_drop`,
`hash_str` (= `MemoryAbi::stringHash`, cached in hash@-32 of a heap string), `compact` /
`live_len` (tombstones removed in order before a full walk), `count`, `key_cell_at`,
`cell_str` / `cell_retain` / `cell_drop`, and the builtins `in` / `in_s` / `sum` / `sum_f` /
`implode`. libc added: memset, memcmp.

**Lowering** (`Native\LowerArrays`, a trait of `Lower`), each rule the LLVM emitter's:

| MIR | native |
|---|---|
| `ArrayLit` | alloc (arena when `allocKind` says so) + direct slot stores for a dense list, else append / set / set_s per element; each element co-owned (`rcRetainByType`: a fresh value moves in, a borrow takes +1); hint stamped |
| `ArrayAccess_` read | int key: packed arm inline (non-NULL, not hashed, `i <u len` → load), else `get`; string / cell key → `get_s` / `get_c`; a missing key reads 0 (as `__mir_array_get_*`) |
| `StoreElement` | separate the base (local: COW inline, call only when rc > 1; nested: top-down, `emitSeparatedArray`), key, value + co-owner retain, read the displaced element (string / array slots), set (packed overwrite / room-left append inline), drop the displaced one, release a fresh key, stamp, write back up the chain |
| `StoreLocal` array | `elemReadCoOwn` retain, `VecCopyOnAssign::copies` → `copy`, `InsertMemoryOps::arrayAliasCoOwns` → retain, then `ownOld` / `ownNew`; strings also take `elemReadCoOwn` now |
| param | `VecCopyOnAssign::paramCopiedOnEntry` → `copy` at entry (flat copy + adopt; the LLVM path deep-copies a nested vec, equivalent under per-level COW) |
| return | `Ownership::returnRetain` with `erasedArrayReturn` (TYPED / OBJ / ERASED → retain) |
| call arg / discarded result | a fresh array temp (literal, call) is released after use |
| `MemoryOp_` | `vec*` / `assoc*` / `erasedarr` flavors → array retain / release (`…buf` → `release_buf`), `cell` → cell drop; `LoadLocal::$ownShare` → retain |
| `Foreach_` | `live_len` once; a body that writes the subject (`foreachBodyMutatesBase`) walks a `copy`; element `i` at `base + i·stride` (stride 8 / 24 chosen once); value co-owned when `ownCoOwn` (retain, then `ownDropValue`); key = index / entry key, or `key_cell_at` over a string-keyed array; arena reset by `ArenaContext::canResetForeach`; an owned subject is released at exit and on `return` |
| `Isset_` / `??` / `Unset_` | `has*`; one `lookup*` probe; COW + `unset*` (packed in-range promotes) + write back |

**Tests** (`tests/native/cases/arr_*.php`, expected = `php -d xdebug.mode=off`): `arr_vec`
(int / float / string / bool lists, COW, params / returns, growth), `arr_foreach` (key / value,
break / continue, nested, snapshot under writes, unset during and after the loop),
`arr_assoc` (string / int / numeric-string keys, isset / `??` / unset / reinsertion order,
cell keys), `arr_hash` (20k keys, half unset, re-add, 4096-stride and negative int keys,
1e5 set/unset churn), `arr_nested` (grids, nested COW, nested writes into missing levels),
`arr_builtins` (300k growth, builtins, arena sieve), `arr_leak` (200k iterations of string /
nested / assoc copies, overwrites, unsets — flat). All 27 cases pass in all three modes, and
the array cases run clean under Guard Malloc (`libgmalloc`, scribble on).

**Leak check.** `arr_leak` (200k × string lists, copies, COW, element overwrites, assoc with
string keys + unset, a nested copy written two levels deep, a 20-element builder): max RSS
2.1 MB, the `memory_get_peak_usage` idiom reports flat.

### Measured: arrays

2026-11-17, Apple M-series, `uptime` load 8–15 (rough). Native = `bin/manticore compile
--backend=native` self-built from this tree; -O2 = the main checkout's `bin/manticore`.
Run: best of 3. Compile: best of 3 wall, no cache (fresh `MANTICORE_HOME`+`HOME`,
`MANTICORE_OBJ_CACHE=0 MANTICORE_BUILD_CACHE=0 MANTICORE_THINLTO_CACHE=0`, `--no-analyze`).

| program | run: native | run: -O2 | compile: native | compile: -O2 | size native / -O2 |
|---|---|---|---|---|---|
| sieve(2e6) ×10, `vec<bool>` in the arena | 0.20 s | 0.30 s | 0.27 s | 0.76 s | 35 / 109 KB |
| word count 3e6, `assoc<string,int>`, key `"w" . int` per iteration | 0.21 s | 0.13 s | 0.28 s | 0.80 s | 36 / 109 KB |
| same, keys read from a prebuilt `string[]` | 0.08 s | 0.07 s | — | — | 36 / 109 KB |
| all-pairs over `vec<int>` 20k (4e8 reads) | 0.43 s | 0.36 s | 0.28 s | 0.80 s | 35 / 109 KB |

Reading: the array runtime itself is at parity (sieve ahead — the packed read / overwrite /
append arms are inline and the arena array never reallocates through libc; the prebuilt-key
word count within ~15%). The word-count gap was the string side (`"w" . $i` cost an itoa allocation, a pairwise
concat allocation and two releases per iteration); fused concat removed it (0.16 s vs 0.13 s, see
"Measured: fused concat + native float formatting"). The all-pairs
gap is the inline read's three checks per element (NULL, hashed bit, bound) that the optimizer
cannot hoist (`ld` never moves, no LICM of loads, no bounds-check elimination).

### Ceilings (arrays, `ponytail:` in code where it applies)

- Cell elements, keys and atoms: see `cells.md` (slices C1–C4 and their ceilings).
- A local keeps one value class per function: reusing a foreach `$v` for an int and a float
  array (php allows it) is refused.
- `unset` does not drop the removed VALUE (LLVM parity: `emitUnsetScan` — an element read is
  a borrow there); an unset of a string / array element leaks that element.
- Constant literals are rebuilt per evaluation (no immortal literal tables in a writable
  data section); `[]` is NULL rather than the immortal singleton.
- No by-ref foreach, no `&$a[$k]`, no internal pointer (`current` / `next`), no string
  offsets (`$s[0]`), no object / closure elements, no fresh array temp as an element base
  (`f()[0]` — MIR spills those anyway), nested writes only with side-effect-free keys.
- Loose `in_array` over strings and `implode` of non-string elements are not lowered; the
  rest of the array stdlib comes when the prelude / stdlib PHP bodies compile natively.
- A missing key reads 0 (`__mir_array_get_*`'s answer); php warns and reads null.

## Shared ownership decisions

mir.md §6: an emitter executes the memory ops MIR plans and never invents one. Where a
retain / release is still chosen at emission time, the CHOICE lives in one pure place,
`Compile\Mir\Ownership` (built per module from `OwnershipContext::fromModule`, so
`OwnershipFlow`, EmitLlvm and `Native\Lower` read the same facts); each backend only
executes the flavor it is handed. EmitLlvm's IR was byte-identical across the move.

Moved out of EmitLlvm (the EmitLlvm methods are now one-line delegates):

| Decision | Inputs | Was | Now |
|---|---|---|---|
| `storeRetainFlavor`: does a container store (element, property, static slot, literal entry) co-own the value, and at which flavor (`closure` / `str` / `obj` / array depth) | value node (kind, type, producer), destination type (`$fallback`), class table (struct / enum / closure / `Ffi\Ptr`), `condOwnedTemp`, `tempStrOwned` | decision interleaved with IR in `EmitLlvmMemory::rcRetainByType` | `Ownership::storeRetainFlavor`; `rcRetainByType` emits the retain for the flavor |
| `arrayRetainFlavor` / `nestedArrFlavor`: the DEPTH an array retain co-owns to | value type, destination type, `Debug::$rcElemType` | `EmitLlvmMemory` | `Ownership` |
| `elemSlotDropFlavor`: what an element overwrite / `unset($a[$k])` releases | container type only (+ `Debug::$rcElemSlotDrop` / `$elemDropKinds`) | `EmitLlvm` (dead `$cellElemOwned` param dropped) | `Ownership`; also `Native\LowerArrays::storeElement` / `unsetStmt` (`elemSlotDrop` executes `str` / `vec*` / `assoc*`, rejects the rest) |
| `propSlotDropFlavor`: what a property overwrite releases (library module, extern holder, narrowed width, boxed cell, closure, `releaseFlavor`) | store node, declared property type, class table, `OwnershipContext::$isLibrary` (new) | `EmitLlvmObjects::propSlotDropsOldValue` | `Ownership::propSlotDropFlavor`; the emitter adds only the `…own` suffix (below) |
| `cellPropBoxed` | declared property type | `EmitLlvmExpr` | `Ownership` (static) |
| `boxedTempOwned`: what happens to the cell a read-only helper consumed (`'cell'` release, `'float_free'` for the count-0 element-read box, `''` borrow) | operand node (a `Box_`'s `$owned`, fresh cell temp, int), `$preEvaluated`, `$lastCallWasBuiltin` | `EmitLlvm::dropOperandCell` | `Ownership`; the emitter emits the flavor |
| `cellBoxRetains`: does a cell slot boxing a value co-own its payload | value node (kind, element type, producer through `__mir_to_cell`, `condOwnedTemp`, `castArrayMints`), `$erasedCond` | `EmitLlvm::retainCellPayload` | `Ownership`; the emitter picks the retain arm (tag retain vs `rcRetainByType`) |
| StoreLocal box-back rebind / co-own / self-drop | `own_local` registrations, `AliasOwn::coOwns`, `ownOld` | `EmitLlvmLocals` (`frame->ownLocals`) | `StoreLocal::$boxBack` bits written by OwnershipFlow; storage facts (global-backed, reference box, by-ref capture) stay with the emitter |
| box allocation of a materialized `Box_` (cells.md "Implicit boxing inventory") | `Ownership::boxMints` (an int may box into a BIGINT) | implicit in `dropOperandCell` (`KIND_INT`) | `Box_::$owned` written by OwnershipFlow |

Already shared before this step: `releaseFlavor` (EmitLlvm's `discardReleaseFlavor`, also the
static-property and local `unset` drops), `condFlavor`, `elemObjFlavor`, `propStoreRetainType`,
`containerStoreRetains` / `containerMoves` (OwnershipFlow), `returnRetain` / `returnBorrows*`,
`tempStrOwned`, `storeRetainFallback` / `storeElemBoxesValue` / `erasedElemCopy`.

Two emitter-state inputs of `storeRetainFlavor` stay parameters, defaulted for a backend
without them: `$preEvaluated` (the operand was evaluated ahead of its statement, so its
string is not a fresh temp) and `$erasedCond` (the conditional an erased-array return is
emitting — owned on every arm). Both are facts about the emitter's own scheduling, not the
program; moving them means MIR naming pre-evaluated operands, which it does not yet.

Not moved, and why:

- **The `…own` property-drop suffix** (`propOwnElem` / `propOwnElemVeto`,
  `markPropOwnElem`): a module-wide census the emitter runs before emission, keyed by
  `cellPropKey` (the declaring class, an emitter lookup); `classDropFlavorFor` reads it too.
  Movable as a whole into a pre-emission pass writing a per-slot flag on `ClassDef`; the
  native backend has no object slots yet, so it waits for objects slice 1.
- **`rcReleaseFlavor`'s `…own` suffix for local slots**: reads `frame->ownElemLocals`,
  collected per function by the emitter from the plan; same remedy (a flag on the MemoryOp_).
- **`storeBaseReleaseType`, `elemReadCoOwn`, `foreachValueOwns`**: already execute plan
  facts (`ownLocals`, `ownCoOwn`, `mixedFlagSlots`) the emitter collected per function — the
  decision is in MIR, only its per-function index is emitter state.
- **Twin left**: `containerStoreRetains` (OwnershipFlow's "does the store retain, else the
  local's ref MOVES") restates the retain gate of `storeRetainFlavor` without the producer
  rules. Unifying them changes the plan, so not under the byte-identity rule.
- **Native `coOwn`** (element / literal retain) still uses its own fresh-producer test, not
  `storeRetainFlavor`: the LLVM answer for a conditional or `(array)` cast assumes producers
  that hand out +1 (`condOwnsResult` normalization), which native does not lower yet, and
  native arrays retain shallow where `rcRetainReg` retains to depth. Switch when native
  executes those producers.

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
| allocator | `RangeScan` | spill weights by loop depth from the control flow (`Loops`; a raise path weighs 1); linear scan over ranges, two register files; crossing a call is a per-range-point test; X hints: param → x_i, call arg → x_k, call result / `ret` → x0; `mov` partners in both classes; non-crossing pools x9–15, x7…x0, x19–27 / d16–31, d8–15; crossing x19–27 / d8–15 (x28 is the pending-exception register). Replaced `LinearScan` (deleted; no switch) |
| isel | `Arm64\Isel` | X params and call args as parallel moves (cycle via x8), float ones as plain `fmov`; leaf functions get no frame / no x29,x30; callee-saved X saved with `stp/ldp` pairs, d8–d15 with `str/ldr` |

New `Inst` ops (Encoder + AsmText + `tools/native_probe_encoder_test.php`): `lsli lsri asri
smulh cmni andi orri eori negs csneg`. New LIR ops: `lsli lsri asri smulh msub smod2 andi
orri eori`.

Measurement switch: `NBE_OFF=cfg,local,cse,strength,dce,gcse,sink,retarget,licm,leaf`
(comma list). Tests: `bash tests/native/run.sh [--asm]` (20 cases at the time, all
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
cross-block CSE, closed by `Gcse` (below). concat was unchanged (~1.6× behind -O2) at this point: it was bound
by pairwise concat + snprintf in the runtime, not by codegen (fixed, see the fused concat section). fib / loop are at their int-probe numbers, ~10% behind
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

## Objects (slices 1–3 + destructors)

Design and status: `objects.md`. Measured 2026-11-17, Apple M-series, `uptime` load 12–17
(rough). Native = this tree's `bin/manticore compile --backend=native`; -O2 = main checkout's
`bin/manticore compile -O2`. Run best of 3; compile best of 3 wall, no cache (fresh
`HOME`/`MANTICORE_HOME`, `MANTICORE_OBJ_CACHE=0 MANTICORE_BUILD_CACHE=0
MANTICORE_THINLTO_CACHE=0`, `--no-analyze`).

| program | run: native | run: -O2 | compile: native | compile: -O2 | size native / -O2 |
|---|---|---|---|---|---|
| vector class: 5e6 × (`new`, `add`, `scale`, `dot`) | 0.22 s | 0.10 s | 0.33 s | 0.99 s | 35 / 109 KB |
| linked list: 50 × build + walk 1e5 nodes | 0.19 s | 0.09 s | — | — | 34 / 109 KB |
| virtual dispatch: 3 receivers × 3e7, abstract base, 3 classes (compare chain) | 0.11 s | 0.25 s | 0.31 s | 0.80 s | 34 / 110 KB |

Reading: dispatch is 2.3× ahead (the compare chain's arms are direct calls; -O2 goes through
the per-shape `vdisp` helper). Allocation-heavy code is ~2× behind: every object is a `calloc`
+ `free` and every retain / release a call, where -O2 has the pool allocator and inlined rc.
Upgrade path: the MemoryAbi pool allocator in LIR, inline rc fast paths, an instance template.
Leak checks: `leak_obj` (200k objects with string / array / object slots, a 2000-node chain
×50) max RSS 2.1 MB, `leak_obj_dtor` 1.8 MB, both flat; all `obj_*` cases clean under Guard
Malloc. 44/44 native cases pass in both modes.

## Dev loop: `tools/native_dev.php`

`php -d error_reporting=0 tools/native_dev.php <file.php> <out>` runs the compiler's own sources under Zend
(`lower_module` + `Program::build` + the Mach-O writer + `cc`), about 0.7 s a case, no `bin/build` needed after a
change under `src/Compile/Native`. It deletes `<out>.native.o` (`--keep-o` keeps it). Its binary is NOT
byte-identical to `bin/manticore compile --backend=native` (about 1% more instructions on the compared cases,
extra register moves, so some optimizer step orders differently under Zend); the output of every `tests/native` case
is the same. Use it to iterate, `bin/build` + `tests/native/run.sh` for evidence and timing. Status: Mach-O only (no `--os linux`), `--x86_64` / `--asm` supported, `NBE_OFF` is not read (the other `NBE_*` are), and it works only while the code it reaches happens to run under Zend (AGENTS.md); `debugging.md` §4.1 lists the caveats.

### Measured: M2 (stdlib from source)

2026-11-17, M-series, load average 8-20. `var_dump` of a 5-element mixed array + one `printf`, best of 3,
fresh `HOME` / `MANTICORE_HOME`, object / ThinLTO / build caches off.

| | native | -O2 |
|---|---|---|
| compile (wall) | 0.48 s | 1.14 s |
| binary | 89.7 KB | 178.7 KB |

Native split (`MANTICORE_PHASE_TRACE=1`): stdlib index 92 ms (lexing all of `src/Runtime`, the largest single
item: a disk cache keyed by compiler + file hash, like `PreludeDemand::definedFunctions`, is the next step),
front end ~100 ms (one round, a 19.6 KB unit), backend 33 ms (115 functions), emit 10 ms, link 50 ms.

### Measured: default output size (2026-12-15, `spike/native-backend-3`)

The native backend has one pipeline: `-O` does not reach it (`Optimize::run` is the same at every level), so the size
work goes into what it always emits. Instruction census of the symfony-demo binary at eeb11ae8f (`objdump` over the
whole 524 MB `__text`, 131.1 M instructions):

| what | instructions | share |
|---|---|---|
| shadow-stack bookkeeping per traced call (name 4, line 2, file 4, depth word 3; ~1.9 M traced calls) | ~24.7 M | ~19 % |
| `adrp` (each with its `add`): 10.5 M, of which `nrt_bt` / depth word 2.2 M | ~21 M | ~16 % |
| `add #32` after a string literal's adrp + add (the header) | 5.8 M | 4.4 % |
| `mov` register-register (5.7 % into x0–x7: argument set-up), immediate 5.3 %, `xzr` 3.5 % | 24.8 M | 19 % |
| `movk` (64-bit constants: class ids, NaN-box tags) | 7.8 M | 6 % |
| spill `ldr` / `str` `[sp]` (+ 2.5 M prologue / epilogue pairs) | 4.9 M | 3.8 % |
| far spill slots (> 4 KB frames: `mov` + `add xN, sp, xM` per access) | ~1.8 M | ~1.5 % |
| dead constant defs overwritten in the block | ~0.1 % | |

By symbol: user functions 63 %, closures 11 %, LSB clones 8 %, `__cellmm_` 7 %, `__cellp_R` 3.7 %, `__ndyn` 2.5 %,
`__cellp_D` 1.8 %, `nrt_ocmp_in` 5.8 MB (1.1 %).

What changed (one commit each, a guard in `tests/native` each):

| change | guard |
|---|---|
| an `adr` offset ≤ 4095 rides in the PAGE21 / PAGEOFF12 addend (`ARM64_RELOC_ADDEND`, ELF RELA): a literal is adrp + add | `trace_call_size.sh` (no `add #0x20`) |
| the depth word is stored at frame entry and restored before each `ret`, not before every call (13 → 8 per traced call); a frame whose named calls all sit on raise paths brackets them instead, and the protocol's ops do not count toward inlining | `trace_call_size.sh` (g: 3535 → 2739 instructions; no store before f's first branch) |
| a call site's edge into an internal body passes the Throwable to `__nrt_exc_site` only; the marker class test and the line / file offsets live in the helper (~20 instructions less per site pad) | `site_pad_size.sh` (g: 6854 → 5852) |

| app | `__text` before → after | build wall | peak RSS |
|---|---|---|---|
| symfony-demo | 524.4 → 473.3 MB (−9.7 %) | 497 → 509 s (machine load) | 7.7 → 7.7 GB |
| laravel-app | 829.5 → 716.9 MB (−13.6 %) | 834 → 853 s (machine load) | 8.8 → 9.1 GB |

Run time unchanged: bench/cases unserialize, fib, oop, dyn_dispatch, throw_catch, closures, strcat, json_decode_object,
best-of-7 user time equal to 10 ms; a traced loop of 9e7 small inlined calls 0.09 → 0.08 s, a traced loop through an
inlined wrapper with a real call 0.26 → 0.27 s. Next by size: the name / line / file stores per traced call (8 instructions; the
callee could write its own name), spill-slot reuse (far slots and frame size), `mov` coalescing at call arguments.

### Measured: build phases and the second size round (2026-12-15, `spike/native-backend-3` from 917f39a1f)

Where the symfony-demo build goes (`-j 0` = 8 jobs on 10 cores, `NBE_CACHE=0 NBE_REFUSE_ALL=stub`,
`MANTICORE_PHASE_TRACE=1 NBE_TIME=1 NBE_MEM_TRACE=1`; seconds, parent RSS):

| phase | at 917f39a1f | after | notes |
|---|---|---|---|
| front end to `InferTypes` | 0–101 | same | shared with LLVM |
| TypeCheck, narrow rounds, `NarrowReturns` (full) | 101–165 | same | NarrowReturns 47 s; each narrow `InferTypes` 14–16 s |
| escape, SpillFreshBases, OwnershipFlow, Verify | 165–185 | same | 3.4 GB |
| native extern walk (serial) | 34 s | 23 s | stdlib demand check, every round |
| native fixups (serial) | 10 s | 9 s | |
| native reach walk (serial) | 37 s | 24 s | 157889 functions both |
| pre-fork (Lower ctor, `useTrace`, chunking) + lowering in 8 workers | 59 s | 52 s | workers 232 → 211 CPU s |
| merge, late functions, MIR release, eh leaves, strip, inline graph | 37 s | 30 s | parent peak 5.9 → 5.3 GB here |
| inline + optimize + regalloc + isel (8 workers) | 71 s | 63 s | CPU: opt 185, regalloc 101, inline 54, ranges 54, isel 42 |
| objects, emit, link | ~15 s | ~15 s | |

Both walks spent most of their time in one place: a method call on a cell receiver scanned the whole class table
(`isA`, `walkLive`, `methodFn` per class) at every site. `LowerObjects::cellArms` scans it once per method name and
afterwards only the classes instantiated since (Throwables and enums do not change).

Size changes (one commit each, a guard in `tests/native` each):

| change | guard |
|---|---|
| a traced callee writes its own frame name into its caller's entry at entry, not every call site; an inlined copy writes into the call site's entry (`Inline::inlineAt` retargets the `btn` store to the last `btl` store's entry) | `trace_call_size.sh` (g 2739 → 2445) |
| a pad's held trace arguments go into the Throwable through `__nrt_hold_{c,o,a}` (one call each) instead of an inline class test, retain, box, append and stamp | `hold_args_size.sh` (h 497 → 458, no inline `nrt_a_append`) |
| in a landing pad, a release that may run a throwing destructor and the merge of a new exception over the pad's go through one `__nrt_px<helper>` call; a `chkexc` whose two edges meet is a plain branch | `pad_merge_size.sh` (g 339 → 279, no inline `nrt_exc_merge`) |
| arm64: a data word read or written once through its symbol is `adrp` + `ldr/str [x, sym@PAGEOFF]` (`Reloc::PAGEOFF12_LD64`: Mach-O PAGEOFF12, ELF `R_AARCH64_LDST64_ABS_LO12_NC`) | `adr_fold_size.sh` (g 346 → 343; ELF not linked yet) |
| spilled values whose intervals never overlap share a stack slot (`RangeScan::shareSlots`, interval colouring in start order) | `spill_share_size.sh` (frame 464 → 208 bytes) |
| a traced frame stores its file into its entry once at entry (only its own code writes that word); a frame whose named calls sit on raise paths only stores it beside each bracketed call | `trace_call_size.sh` (g 2445 → 2046) |

The first change broke a protocol assumption: a callee that names its own frame writes into the entry below the depth
word's index, which is its caller's only when the caller bumped the word. A destructor run by a release helper, or a raise
helper's Throwable constructor, from a frame that had not (no named call on its hot path) renamed that frame's caller's
entry (`raise_shared`: `Error->__construct()` in place of `rdt()`). A call to a runtime helper that may run program code
(`Runtime::runsCode`: an indirect call, `__toString` or a PHP function) now counts as a named call for the entry-or-bracket choice (`traceExit`); a raise helper
`nrt_raise_<id>` sets the word to its capture depth + 1 around the constructor itself and restores it, so raise sites stay
unbracketed (bracketing them cost 7 % on the unserialize bench: a store-back block beside every null check); case
`trace_helper_frame` (the destructor's own frame now shows, as in php; the base showed none).

| app | `__text` | build wall | max RSS / peak footprint |
|---|---|---|---|
| symfony-demo, 917f39a1f | 473.3 MB | 450 s | 6.23 / 8.08 GB |
| symfony-demo, after the first five (5c157509e) | 422.9 MB (−10.7 %) | 402 s | 5.56 / 7.88 GB |
| symfony-demo, all six (40817a2f7) | 415.3 MB (−12.3 %) | 397 s | 6.05 / 7.92 GB |
| Laravel, 917f39a1f (earlier session) | 716.9 MB | 853 s | 9.1 GB |
| Laravel, all six (40817a2f7) | 634.7 MB (−11.5 %) | 689 s | 7.17 / 11.87 GB |

Both apps serve byte-identical to php afterwards (demo: blog, post, login, login POST, admin, edit, edit POST; Laravel:
`/`, `/up`). Bench (55 cases, best of 7, vs 917f39a1f): geomean 0.999; unserialize back to 1.00 after the raise-helper
change above. `typed_coerce` and `crc32` were ~5 % slower: a traced leaf called in a loop paid the callee-side name
store (load the depth word, mask, step back one entry, mask again, store: about five instructions more per call than the
caller's store into an entry it already holds). A leaf (no call of a compiled function, method call, invocation or `new`
in its MIR: `LowerExceptions::leafBody`) now keeps the call-site store; a guard entry in front of `nrt_bt` would save
one of those instructions only. After it: geomean 0.996, `typed_coerce` 0.99, `crc32` 0.98 (A/B alternating, 21 runs,
equal min on the noisy small cases); symfony-demo `__text` 415.3 → 415.5 MB (+0.04 %), bench cases' `__text` sum
equal (10.766 → 10.764 MB). Linux arm64 (lima): trace, exc_, str, fiber_, gen_, crash_, json groups pass (one
`new_dyn_registry` leak line fails with 917f39a1f too); the ELF objects carry `R_AARCH64_LDST64_ABS_LO12_NC`.

By family (symfony-demo, 917f39a1f → 5c157509e, MB): user functions 218.4 → 186.5, LSB clones 39.6 → 35.4, rtramp
36.9 → 32.5, other `__mc_` 36.2 → 34.2, `__cellmm_` 33.0 → 30.7, closures 29.6 → 26.5, `__ndyn` 26.6 → 25.1,
`__cellp_R` 12.7, `__cellp_D` 9.8 (unchanged: not traced).

Next by size: an rtramp argument read (~38 instructions with the missing-key raise and the reference unwrap, 7.7 % of the
demo in rtramps); `__nrt_a_alloc` inlined at a literal site keeps a `mul` and the size-class arithmetic of constant
arguments (its `esz` / `cap` have two defs, so `LocalOpt` does not fold them across blocks); the class-descriptor compare
chains (`adrp`, `add`, `cmp`, `b.eq` per arm: 5 M `b.eq` in the demo) as a table; `mov` is 21 % of all instructions.
Next by build time: the extern walk could be skipped in the final stdlib round when the reach walk reports the same
demand; the front end (185 s of 400) is shared with LLVM.

### Measured: the third size round (2026-12-16, `spike/native-backend-3` from cba2bc50e)

Census of the symfony-demo at cba2bc50e (`__text` 415.5 MB, 104.3 M instructions, 252528 text symbols). By family:
user functions 157.0 MB (37.8 %), LSB clones 34.6 (8.3 %; Twig `Node::__toString` alone 10.7 MB in copies), rtramps
32.4 (7.8 %, 30436 functions), closures 27.1, scoped `__cellmm_` 20.5 + shared 9.2, other `__mc_` 19.3, closure
`__ndyn` 14.6 (4 functions), scoped `__cellp_R` 12.7 (16 × ~1 MB), scoped `__cellp_` 10.8, `__mc_unser` 10.6,
`__ndyn` 10.4, `__mc_pset` 8.2, scoped `__cellp_D` 7.5, `nrt_ocmp_in` 5.8 (one function). 41 functions of 1 MB or more
hold 82 MB. Opcodes: `mov` 21.4 %, `cmp` 8.7 %, `add` 8.5 %, `adrp` 7.0 %, `b` 6.8 %, `bl` 6.6 %, `movk` 6.4 %.
Class-id compares (`mov` + 3 `movk` + `cmp` + `b.eq`, 24 bytes each): 842 k compares in 429 k runs towards one target
(a set membership: instanceof, catch, typed slot), 420 k of them in runs of three or more; rtramps 196 k, LSB 217 k.

Changes (one commit each, a guard in `tests/native` each, all run by a full host `run.sh`):

| change | guard |
|---|---|
| a class-set test past two ids (instanceof, instanceof of a cell, typed object slot, closure binding, catch) binary-searches one sorted, content-named id table (`__nrt_cid_in`); the class the site names is compared inline first (the exact class is the common case: without it a throw-and-catch loop paid 12 %) | `cid_in_size.sh` (72 → 0 bytes per class) |
| a reflection trampoline reads each argument of its pack through one `__nrt_x_elem_at` call (lookup, hint conversion, reference unwrap; the missing key raises beside it) | `rtramp_arg_size.sh` (157 → 61 bytes per argument) |
| a method scope that sees no non-public declaration of the property (none declared in its line, none of its ancestors) shares the global property read / isset helper instead of a scoped copy | `read_scope_share_size.sh` (14 → 3 helpers) |
| `static::class` in an instance method of a class reads `get_class($this)`: no per-descendant LSB copy of the method for it (shared front end, `LowerExprs`) | `lsb_static_class_size.sh` (100 → 60 copies) |
| `==` / `<=>` of two objects of one plain class (no compare mark or keys) find the class's property table (`{offset, kind, box, init word, init bit}` per property, identical layouts shared) by binary search and walk it in one loop | `ocmp_size.sh` (1222 → 0 bytes per class) |

| app | `__text` | build wall | max RSS / peak footprint |
|---|---|---|---|
| symfony-demo, cba2bc50e | 415.5 MB | 431 s | 5.78 GB |
| symfony-demo, first four (0f36e2520) | 323.8 MB (−22.1 %) | 390 s | 5.18 / 7.36 GB |
| symfony-demo, all five (836817672) | 318.1 MB (−23.4 %) | 407 s (load 30+) | 4.91 / 6.94 GB |
| Laravel, cba2bc50e | 634.7 MB | 689 s | 7.17 / 11.87 GB |
| Laravel, all (47e3890ec) | 579.2 MB (−8.7 %) | 693 s | 6.62 / 11.70 GB |

The LLVM build of the demo is ~338 MB: the default native output is now below it.

By family (symfony-demo, cba2bc50e → all five, MB): user functions 157.0 → 136.9, LSB clones 34.6 → 8.1, rtramps 32.4 →
18.1, closures 27.1 → 22.3, scoped `__cellmm_` 20.5 → 14.0 (their arms no longer carry the class-set chains), scoped
`__cellp_` 10.8 → 0.8, scoped `__cellp_R` 12.7 → 8.4 (16 → 10 functions), scoped `__cellp_Rq` 3.8 → 2.8, shared
`__cellmm_` 9.2 → 6.9, `nrt_ocmp_in` 5.8 → 0.02; `__mc_unser` 10.6, `__ndyn` 10.4 → 9.6, closure `__ndyn` 14.6 → 13.2,
`__mc_pset` 8.2 → 7.8, scoped `__cellp_D` 7.5 unchanged.

Both apps serve byte-identical to php afterwards (demo: blog, post, page 2, rss, login, login POST, admin, edit, edit
POST, edit after; Laravel: `/`, `/up`). Native suite 798/0 plus every size guard; arraytypes gate clean. Bench (55
cases, best of 7, vs cba2bc50e, machine load 8–35 from other sessions): geomean 0.993; the outliers rerun A/B
alternating 21 times: `throw_catch` 1.13 → 0.98–1.00 after the inline named-class compare; `sort` 1.07–1.09,
`ksort_asort` 1.03–1.05, `json_deep` / `json_decode_records` 1.04 with every function on their path byte-identical
to the base (instructions equal, `adrp` pages differ: `nrt_ocmp_in` shrank 13.8 KB in front of them, a layout shift;
padding the base the other way moved `sort` 18.6–19.5 ms); `refslot` 0.65, `dijkstra` 0.88, the rest within ±3 %.

Not done, and why:

- the scoped store / unset helpers (`__ndyn`, `__cellp_u`) and the scoped method-call helpers (`__cellmm_`): their
  messages name the calling scope (`Cannot modify readonly property X::$p` from scope / "Call to private method
  X::m() from scope S"), so a shared helper needs the scope name as a run-time argument;
- LSB copies made by a forwarding `self::` / `parent::` call (`sawStaticUse` at the call): a method that only forwards
  to a method that never reads `static` needs no copy, which wants a fixpoint over the call graph before the drain; the
  remaining 8.1 MB is a long tail (375 bases, the largest 1.1 MB);
- `__mc_pset` (8609 per-property setters, ~120 instructions each with the type check and the TypeError message):
  a shared cold raise helper would save ~0.7 MB.

The structural ceiling. What still separates this output from a compact one is whole-program dispatch by name,
materialized per scope: the dynamic property switches (`__cellp_R/D/Rq`, `__ndyn`, closure `__ndyn`, about 45 MB in a
few dozen functions of 1–4.6 MB each) compare the name against every declared property and then the class id against
every class that declares it. A per-class name → slot table (hashed, built at compile time beside the descriptor) read
by one runtime helper would turn those 45 MB into tables of a few MB, at the price of a hash probe per dynamic access
(today's switch is a string compare chain, so probably not slower). The same table would serve `__mc_pset` / `pget`
and the unserialize stores. The rest is user code (137 MB, 43 %): `mov` is a fifth of all instructions (spill traffic
of a linear-scan allocator without rematerialization of constants), and a class id is a 64-bit hash (4 instructions
per compare; dense per-program ids would make it 1–2 and allow range tests for a class and its subclasses).
Laravel shows the same shape louder: method calls on a cell receiver (`__cellmm_`, shared 66 MB + scoped 66 MB, 23 %)
and closures (89 MB) lead, and its scoped dynamic reads (`__cellp_R/D/Rq`, 66 MB in 141 functions) did not collapse:
almost every Laravel class declares some non-public property, so a dynamic name keeps its scope. A per-class method
table by name (the same hashed table, methods beside properties) is the matching structural step for `__cellmm_`.
Estimated from the families those two tables replace: the demo near 260 MB, Laravel near 400 MB; peepholes on what
remains are worth a few percent each.

### Measured: the fourth size round (2026-12-17, `spike/native-backend-3` from 0bde982fc)

Census at 0bde982fc (after name tables stage 2). symfony-demo `__text` 266.0 MB (nm families, 253.7 MB): user
functions 153.3 MB (60 %), closures 20.4, rtramps 17.3, `__mc_unser` 10.0, LSB clones 7.7, `__mc_pset` 7.4 (8609),
shared `__cellmm_` 4.5. 66.5 M instructions: `mov` 16.3 M (2.66 M of them `mov xN, xzr`), `bl` 5.4 M, `adrp` 4.7 M;
spill traffic through x16: `mov x16, xzr; str x16` 392 k, `ldr x16; mov xN, x16` 446 k; 12684 `get_debug_type` calls,
10008 of them in `__mc_pset` typed-slot messages. Laravel `__text` 423.1 MB (403.5 MB in families): user 161.7,
closures 64.8 (rebound closures of 2.2–5.6 MB each: `$this->$k` in a `Closure::bind` body lowered the switch over
every class inline), shared `__cellmm_` 50.4 (1594 helpers over 20 KB, 47.7 MB: names few classes declare and dozens
of `__call` classes answer stayed switches under the table threshold), LSB 23.7, rtramps 22.4, scoped `__cellmm_` 18.5;
magic method bodies `__serialize` 12.2 MB, `__get` 5.4, `__isset` 3.4 (each with its own scoped helpers).

Changes (one commit each, a guard in `tests/native` each):

| change | guard |
|---|---|
| magic methods share their class scope's dynamic-name and cell-call helpers (`dynScope` keeps only clone, hook and `__mc_` bodies apart) | `magic_share_size.sh` (84480 → 12320 bytes) |
| arm64 isel: a spilled zero stores `xzr`; a spilled move source loads into the destination's register; x16 reuses the constant it already holds | `spill_move_size.sh` (1411 zero spills, 1535 load-move pairs → 0 / 1) |
| the typed array-slot guard's TypeError (`TypeCheck::arrayPropGuard`: `'Cannot assign ' . get_debug_type($v) . …`) is one shared cold raise naming the value (`raiseVal`); it also prints `true` / `false` as php does where it printed `bool` | `prop_type_raise_size.sh` (0 `get_debug_type` calls) |
| a class answering a name through `__call` counts toward the method-table threshold (name-tables.md) | `mtab_call_size.sh` (2388 → 420 bytes) |
| a rebound closure's `$this->$k` read and isset call the bound scope's shared helper (the bound scope sees every member) | `rebound_dyn_size.sh` (62.5 → 7.0 KB) |
| a raise whose message names a value or a class calls `nrt_raisep[n]_<shape>_<cid>(parts…, line, file[, depth])`: lookups, concatenations and releases leave the site's cold block | `raise_parts_size.sh` (40 raising functions 134.2 → 99.8 KB) |
| `get_defined_vars()` demands `__mc_gdv_filter` statically: Laravel ran the whole front end twice for it (build time, not size) | `cases/get_defined_vars_demand.php` under `NBE_ROUNDS=1` |

| app | `__text` | build wall | max RSS / peak footprint |
|---|---|---|---|
| symfony-demo, 0bde982fc | 266.0 MB | 343.0 s | 4.91 / 7.33 GB |
| symfony-demo, 006bdee82 | 245.0 MB (−7.9 %) | 342.3 s | 5.15 / 7.41 GB |
| Laravel, 0bde982fc | 423.1 MB | 584.4 s | 6.61 / 10.97 GB |
| Laravel, 006bdee82 | 318.1 MB (−24.8 %) | 348.6 s (−40 %) | 5.81 / 7.88 GB |

The demo's RSS line is page residency, not the heap: the main process's live heap is lower at every memtrace point
(inline graph 3745 → 3726 MB, inline loop done 4528 → 4471 MB) and its peak is the inline loop, whose rss moved with
the machine's memory pressure (after the loop: 1287 MB base, 1854 MB new, live equal). Both apps' default output is
now below the LLVM build (demo ~338 MB).

By family, MB (demo / Laravel): closures 20.4 → 15.6 / 64.8 → 32.4; shared `__cellmm_` 4.5 → 0.9 / 50.4 → 16.5;
scoped `__cellmm_` 0.85 → 0 / 18.5 → 16.6; user functions 153.3 → 146.0 / 161.7 → 136.5; `__mc_pset` 7.4 → 5.3 /
4.1 → 3.4; rtramps 17.3 / 22.4 → 17.6; LSB 7.7 → 6.9 / 23.7 → 22.6.

Build phases after the round (`MANTICORE_PHASE_TRACE=1 NBE_TIME=1`, `-j 0`, cache off, s; base in parentheses):

| phase | demo | Laravel |
|---|---|---|
| stdlib index | 2.9 (3.3) | 2.4 (2.4) |
| front end, input → Verify | 176.1 (169.3) | 148.5 (156.8 + 32.6 extern walk + 143.1: two rounds) |
| extern walk | 25.4 (21.7) | 32.3 (32.5) |
| fixups + reach walk | 32.3 (31.0) | 41.1 (43.5) |
| lowering (fork + workers + merge) | 34.4 (36.1) | 33.2 (35.7) |
| MIR released, EH leaves / strip | 12.0 (13.6) | 14.9 (19.4) |
| inline built | 7.3 (8.6) | 10.5 (15.1) |
| inline + optimize + regalloc + isel loop | 34.5 (42.0) | 49.0 (74.7) |
| select, encode, emit, link | 11.2 (11.7) | 11.0 (13.4) |
| wall | 342.3 (343.0) | 348.6 (584.4) |

What no longer depends on output size: the front end (≈ 150–175 s, half the wall), the stdlib index and the
extern / reach walks (≈ 60–75 s) are functions of the PHP input; the lowering is of the reachable MIR (≈ 34 s either
app, its ops fell 23.3 → 21.7 M demo, 46.2 → 33.6 M Laravel). What still tracks the output: inline + optimize (the
loop fell 18 % demo, 34 % Laravel with the code), EH and encoding (≈ 20 s). Front-end variance between runs is
±10 s on this shared machine (load 3–8), so the demo's +7 s there is not this round's (no front-end change in it).

Bench (60 cases, best of 7, interleaved against 0bde982fc, load 3–7): geomean 0.997; every case within ±4 % but
`json_escape_heavy` 13 → 14 ms (1.077 at 1 ms resolution; 21 reps the same; instructions retired 199.74 → 199.72 M),
`bcmath_big` 0.86, `sort` 0.93. `cell_mcall_mega` 1.03 at 32 → 33 ms (instructions 624.8 → 608.8 M).

Smoke: demo blog, post, page 2, rss, login, login POST, admin, edit, edit POST (303), edit after, post after: byte-
identical to php (`php -S` + the plain Symfony front controller) up to the render timestamp, the port and the form
token; Laravel `/` and `/up` byte-identical. Native suite 804/0 plus every size guard; arraytypes gate clean.

Open:

- the static stdlib demand misses `get_debug_type` / `is_scalar` for a typed-array property store
  (`TypeCheck::arrayPropGuard`) and the reflection prelude's closure for `ReflectionProperty`; neither app hits them
  (a program that does pays one more front-end round; `NBE_ROUNDS=1` names them);
- the LLVM backend likely still prints `bool` in the typed-slot TypeError (shared front-end message), unverified;
- next by size: the rebound-closure stores and unsets beside the reads (Laravel closures still 32 MB), `__cellmm_`
  scoped 16.6 MB (the scope name as a run-time argument), LSB 22.6 MB, rtramps 17.6 MB.

### Measured: the fifth size round (2026-12-20, `spike/native-backend-3` from 4924070db)

Census of the Laravel binary (`__text` 318.7 MB, 112 k user functions 158.2 MB, closures 34.0, LSB 23.8, scoped
`__cellmm_` 19.7 + 16.3, rtramps 18.5, `__mc_unser` 9.2) found two closures / methods that were not outlined at all:
`$o->$n = v;` as a `switch` arm statement (`Carbon::set` 1.33 MB, three copies with the LSB clone) and
`$clone->$p = null;` (`Query\Builder::cloneWithout`'s closure, 2.75 MB: a store of a `null` literal has no value kind, so
`dynOutEligible` refused it). A profile (`sample`) of the build then showed the serial walks were quadratic.

| change | guard |
|---|---|
| `outlineDynStores` also walks a `Switch_` arm's statement list (its bodies are lists, not `Block`s) | `dyn_switch_size.sh` (242 → 15 blocks) |
| a null store through a dynamic name is a helper `(o, n)` storing the literal | same guard's `wipe` (98 → 30 blocks) |
| `reboundScan` (run per node of every reached function; a `->call(` / `->bindTo(` of an untyped receiver fails open) scanned all 177 k functions with a fresh `array_keys` per bind site: the closure list is built once and a site with a known operand class runs once | reach walk 37.2 → 14.6 s |
| `callableRound`'s per-function `hasPrefix` ran 3 821 `str_starts_with` per function; the class prefix is a probe of the class set at each `__` of the name | extern walk 34.7 → 12.8 s |

Laravel (`-O 0 -j 4`, `NBE_REFUSE_ALL=stub`, 4924070db → cc47623fb + the prefix commit): `__text` 318.66 → 313.32 MB
(−1.7 %: user 158.2 → 155.8, closures 34.0 → 31.2); build wall with a warm compile cache 356.0 → 327.0 s (−8.1 %), peak
footprint 7.17 → 7.19 GB; the two walks together 72 s → 27 s (front end 185–196 s, load-dependent ±10 s). `/up`, `/`,
`/hello` 200. Native suite 804/0 at the second commit.

Not done (measured, no cheap win): the front end is still ~190 s of the wall, eight full `InferTypes` runs (23.7, 12.3,
11.4, 12.2, 12.0 inside `TypeCheck`'s claim-drop redo, 18.3, 13.3 and 12.4 inside `NarrowReturns (full)`, whose rounds 6
and 7 narrow nothing: a closing full run after the light rounds, then one more because that run moved a fact). A `sample`
profile of them is flat (string-keyed lookups ~12 %, no frame pointers through the runtime, callers unattributable). The
claim-drop redo re-infers the whole module for the callees of a few dropped claims: a light round seeded by those
callees needs the last full run's `InferTypes` instance kept across `FuseSplitJoin` and `TypeCheck`. Scoped
`__cellmm_` helpers keyed by scope (4 960 + 1 366): only names below `MTAB_MIN_CLASSES` keep them; a scope with no relation
to any non-public declarer cannot share the global helper because the error text names the calling scope. LSB (496
`Illuminate\Console\Command` subclasses × `execute`, `__call`, …) and rtramps (every method of every rooted class once
`invoke` is reachable) need a design change, not a tweak. Found on the way, not fixed: `__set` recursion guard is
missing on both backends (`$this->$n = $v` inside `__set` of a class with `AllowDynamicProperties` recurses on native, php
creates the property), and `isset($o->p)` after a dynamic `unset` of a typed non-nullable property says set on both.

### Measured: front-end inference rounds (2026-12-20, `spike/native-backend-3` from 2db1267c6)

The claim-drop redo after `TypeCheck` was a whole-module `InferTypes` run for the callees of a few dropped docblock
claims. It is now a light round (`InferTypes::reinferAfterClaimDrop`, seeded by `TypeCheck::$droppedFns` and their
neighbours) through the instance of the `InferTypes native` run, kept alive across `FuseSplitJoin` and `TypeCheck`;
`NarrowReturns (full)` then has to close on a full run (`needsFullInfer`), which it already did on Laravel.

Comparing a light flow with a full one found that a full run is not idempotent in two places, each wrapping the same
value once more per run: `coercePromotedParams` prepended `$p = box($p)` once per `InferTypes` instance (its dedup key
lived on the instance: `Container::getAlias` carried 8 copies), and `TypeCheck::arrayPropGuard` / `intToFloatValue`
re-wrapped their own run-time guard on every `TypeCheck` run (3 nested `is_scalar` tests on one property store). Both
now see the guard already planted. With them fixed, `MANTICORE_TYPE_DIGEST=<file>` (one line per function: signature +
a crc of every node type, then every property type; stops after the front end) is byte-identical between the light
flow and `MANTICORE_INFER_LIGHT=0` (the old full redo) over all 143 510 Laravel functions, and the two Laravel binaries
have the same size for every one of 264 297 symbols.

| Laravel (`-O 0 -j 4`, `NBE_REFUSE_ALL=stub`, same compiler, A/B by `MANTICORE_INFER_LIGHT`) | full redo | light |
|---|---|---|
| `TypeCheck` (two checks + redo) | 26.9 s | 15.9 s |
| the redo | 12.9 s (full run) | 0.4 s (light) |
| full `InferTypes` runs from `InferTypes native` to `Verify` | 5 | 4 |
| `NarrowReturns (full)` | 48.5 s (3 runs) | 51.2 s (3 runs) |
| front end (to `Verify`) | 201.8 s | 201.0 s |

The host was loaded by another process throughout (the same compiler's backend took 114–230 s from run to run, and
every pass of the light run was ~5 % slower than the full one: `InferTypes #1` 27.5 vs 25.9 s), so the per-pass
deltas are the result: one full inference (~13 s) less, ~11 s net. Unloaded baseline at 2db1267c6: front end
192.8 s, build 330.1 s; at a quieter moment the variant below (first narrow round light too): front end 193.2 s, build 327.3 s. `/up`, `/api/ping`,
`/counter`, `/hello`, `/` 200.

Tried and not kept:
- `NarrowReturns` round 1 as a light round through the same instance: the closing full run then narrowed 25 more and
  needed a second closing run, so the pass still ran 3 full inferences (no gain).
- the `InferTypes native` run as a light round through `Monomorphize`'s instance seeded by what
  `eraseUnknownParams` retyped (2.6 s instead of 13 s): the digest differed in 3 functions, one of them a store
  base typed `vec[int]` while its local is `vec[cell]` everywhere else (`Cron\AbstractField::isInIncrementsOfRanges`).
  A body's inference reads node types the previous run left, so the order of runs matters; not shippable without
  making that order-independent.
- dropping the confirming full run of `NarrowReturns`: a run that moved no fingerprint can still change node types
  outside it, so a skipped run is not provably a no-op.

Found on the way, not fixed: in the full flow the native erasure + full run types
`Symfony\Component\Config\Resource\SkippingResourceChecker::$skippedResourceTypes` (`= array_flip(class-string[])`)
`vec[int]`; the light experiment typed it `assoc[string, int]`. A standalone repro is green on both backends.

## Memory profile of a native build (Laravel, `-O 0 -j 4`, 2026-12-21)

| what | size |
|---|---|
| parent peak RSS (`/usr/bin/time -l`; was 7.3 GB before `CallableFlow::reset()`) | 5.5 GB |
| lowering workers, footprint (sum of the tree) | ~10.7 GB |
| RSS sum of the tree during inline | 13–14.6 GB |

- The parent's RSS − live-heap gap is ~1.4 GB of allocator fragmentation plus ~1.3 GB outside malloc.
  `malloc_zone_pressure_relief` and `MANTICORE_PHASE_RECLAIM=1` change nothing.
- MIR bodies are already dropped during lowering (`bodies dropped` frees ~0.14 GB). What stayed
  alive was static state: `CallableFlow` held ~3 M MIR nodes until `reset()` ran before
  `lowering done`.
- `LirFunc::$skel` is a varint string (`Skel::pack` / `Skel::unpack`), not an int array: −0.6 GB live.
- Tools: `NBE_MEM_TRACE=1` (labels, `NBE_MEM_TRACE_STOP=<label>`); `NBE_MEM_REACH=1` prints what is
  reachable from the lowering results and from every static. Parent-only: worker footprints add on top.
- Host load skews wall time and footprint (swap showed once); compare parent RSS from the memtrace.
