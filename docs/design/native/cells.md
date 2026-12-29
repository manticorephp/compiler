# Native backend: cells (`cell`, `numericCell`, `unknown`)

Status: slices C1–C4 implemented (branch spike/native-cells, 2026-11-17), see "Slices C1–C4: as built" at the end; shared-MIR preparation (steps 0, O1, Box, Atoms) landed before them. Scope: NaN-boxed values in `src/Compile/Native`
(MIR → LIR → optimizer → RangeScan → Isel → Mach-O). Companions: `backend.md` (LIR, optimizer
rules, shared ownership), `objects.md`, `exceptions.md`, `references.md` (REF cells; its §8
interface R1–R5 is answered in §2.6). Binding: no LLVM, no LLVM-built object, no fallback. Every helper
below is `Native\*Runtime` LIR or PHP compiled by this backend. Every bit pattern comes from
`MemoryAbi`; no constant is spelled in an emitter.

Native today: `Lower::kind()` maps `cell` to `c` (Lower.php:330), but a `c` value exists only as
the key var of a foreach over a string-keyed array (Lower.php:279, `key_cell_at`
ArrayRuntime.php:1141). Params / returns of kind `c` are refused (Lower.php:226, :235); a cell
store must be `cell ← cell` local (LowerArrays.php:646); echo / concat of a cell go through
`__nrt_cell_str`, which knows int and string only (ArrayRuntime.php:1484); `cell_retain` /
`cell_drop` handle the string tag only (ArrayRuntime.php:1505).

## 1. Inventory: where cells appear and what the LLVM path does

### 1.1 Types (mir.md §3, Type.php)

| type | meaning | producers |
|---|---|---|
| `cell` (`Type::cell(atoms)`, Type.php:781) | NaN-boxed tagged word; `atoms` narrows | `mixed` / `object` / `iterable` hints (LowerTypes.php:284), two different container kinds joined (Type.php:864ff), cell-element arrays |
| `numericCell` (Type.php:789, `isNumericCell` :796) | a cell whose arithmetic promotes at run time | `int\|float` union (LowerTypes.php:189), **`?int` / `?float` / `?bool`** (LowerTypes.php:287-290), arithmetic over a numeric cell or a numeric string (InferTypes.php:2749-2796), `-$x` (InferNodes.php:1525), `**` / builtins (InferCalls.php:411, :613, :941, :1209) |
| `unknown` | raw i64, no tag, no repr | lattice top when no refinement exists (Type.php:864ff), erased prelude channels |
| `union` | static object union, a bare object pointer | `objects.md` (not a cell; boxed with the object header when it reaches a cell sink) |

Consequence for native: a `numericCell` may hold **int, float, null, bool and numeric-string**
words (the `?T` producers), not only int|float. Every numeric helper accepts every tag.

### 1.2 Sites (LLVM path, file:line)

| MIR site | LLVM path | native slice (§7) |
|---|---|---|
| box int | `__manticore_box_int`: fits signed 48 → `(v & PAYLOAD) \| hdr(INT)`, else `malloc(BIGINT_BOX_SIZE)` rc=1 value@8, payload → value, `hdr(BIGINT)` (EmitLlvmExpr.php:125) | C1 |
| unbox int | `__manticore_unbox_int`: nibble 5 → load, else `sext48` (EmitLlvmExpr.php:146) | C1 |
| box bool / null | `(v&1)\|hdr(BOOL)`; `CELL_NULL` (EmitLlvmExpr.php:218, :225) | C1 |
| box float | raw bits; NaN → canonical `0x7FF8…`; denormal bits in (0xFFFF, 2^48) → `\| FLOAT_DENORM_TAG` (EmitLlvmExpr.php:250); decode `denormDecodeIr` (RuntimeLibrary.php:50) | C1 |
| box string / array / object | `(p & PAYLOAD) \| hdr(4/7/8)`, `p == 0` → `CELL_NULL` (EmitLlvmExpr.php:232-290) | C2 / C4 |
| box typed array | REBUILDS a `vec[cell]` / cell-assoc copy (EmitLlvmBuiltins.php:1310-1360), shallow box when allowed | C4 |
| box `unknown` | runtime probe `__mir_box_unknown` (allocator-magic read via `plausiblePtrIr`, EmitLlvmExpr.php:308; EmitLlvmBuiltins.php:851, :1400) | **never** (§2.5) |
| tag of a cell | `__manticore_tag` (deref REF, `ugt CELL_TAGGED_MIN` else synthetic FLOAT 6, BIGINT→1) (EmitLlvmExpr.php:200); inline `cellTagIr` (:408) | C1 |
| `+ - *` numericCell | `emitTaggedArith` (EmitLlvm.php:3578): box both, inline two-int-48 add/sub (`taggedIntStepInline` :3540), else `__manticore_tagged_<op>` (EmitLlvmExpr.php:2051): array+array = union, `__mir_cell_num_is_float` (:2020) picks float arm, int arm `llvm.s*.with.overflow` → float on overflow, re-box | C1 (C2 strings, C4 arrays) |
| TypeError guard | `__manticore_cell_int_bad` 0 ok / 1 null / 2 array / 3 non-numeric string (EmitLlvmExpr.php:822); `cellArithGuard` / `cellAddGuard` (:2421, :2441) → `Unsupported operand types: L op R` (:2474) | C3 |
| `-$x` numericCell | `tagged_sub(box 0, x)` (EmitLlvmExpr.php:2796) | C1 |
| `/` | always float in MIR (`emitDiv` EmitLlvmExpr.php:2768); cell operand → `tagged_to_double` (:2723) | C2 |
| plain-cell / int arithmetic | `coerceArithOperand` → `unbox_int` / `__mir_str_to_int` (EmitLlvmExpr.php:2697); `int` result: `emitCheckedInt` → **ArithmeticError "Integer overflow"**, float sink recomputes in double (:2519, :2536) | C5 (native wraps today, backend.md:40) |
| `++/--` on a cell local | inline 48-bit int step, else PHP body `__mir_str_increment/decrement` (EmitLlvmExpr.php:4535) | C7 |
| `(int)` / `(float)` / `(bool)` / `(string)` | `__manticore_tagged_to_int` (inline int + slow, :767), `tagged_to_double` (:894), `tagged_truthy` (:2155), `coerceCellToStr` → `tagged_to_str` (:4923, :667) + `cellStrResultOwnIr` (:4884) | C2 |
| string → number | `__mir_str_to_int` strtol, `.`/`e`/`E` → strtod + truncate (EmitLlvmExpr.php:737); `__mir_php_strtod` = libc strtod minus hex/inf/nan (RuntimeLibrary.php:5086) | C2 |
| truthiness | `__manticore_tagged_truthy`: int≠0, bool bit, null 0, `""`/`"0"`, float≠0.0, array live count, object 1 (EmitLlvmExpr.php:2155); `truthinessOf` (:7269) | C2 |
| echo / concat | `__manticore_echo_tagged` (EmitLlvmExpr.php:540; `Array` printed silently), object → `__toString` hook (:6683); concat via `coerceCellToStr` | C1 (int/float/bool/null/string), C4 (array/object) |
| `=== null` | inline tag test `== 3` (EmitLlvmExpr.php:5736) | C2 |
| `==` / `===` | `__manticore_tagged_loose_eq` / `strict_eq` (EmitLlvmExpr.php:1806, used :6504); raw side boxed first (:6490) | C2 |
| `< <= > >= <=>` | `__manticore_tagged_compare` (EmitLlvmExpr.php:1586): two inline ints direct; `juggleRows` (:1447) null/string, bool/null, objects, arrays; numeric strings numerically, else strcmp; NaN uncomparable = 1; operand swap `orderSwaps` (:5586); numericCell vs raw (:6553) | C2 |
| cell → typed param / return / slot | `unboxCellArg` (EmitLlvmExpr.php:6932) → `unboxCellToTypeRaw` (:7087): int → `cell_int_bad` raises `TypeError "Argument must be of type int, X given"`, then `__manticore_cell_to_int_arg` (:854); float → `tagged_to_double`; **bool → `and 1`** | C2 / C3 |
| typed → cell param / return / local | `boxToCell` at the sink (EmitLlvmBuiltins.php:1282); StoreLocal box-back (EmitLlvmLocals.php:800-905) | C1 |
| cell local | slot i64; cell flavor `MemoryOp_` → `__mir_cell_retain` / `__mir_cell_drop` | C1 |
| cell element | hint `ARRAY_ELEM_HINT_CELL` (MemoryAbi.php:1047), repr `ARRAY_REPR_CELL` (:1002); release walk `__mir_array_release_cell`; element read co-own `cellElemReadCoOwns` (Ownership.php:615) | C4 |
| cell key | `__mir_array_*_cell` tag dispatch; BIGINT key cell | C4 (native: int/str only, traps past 2^47) |
| cell property | boxed only when `Ownership::cellPropBoxed` (Ownership.php:1974); otherwise the slot is raw and NOT self-describing (EmitLlvmExpr.php:5724 comment) | C4 (boxed slots only) |
| cell payload rc | `__mir_cell_drop_slow`: tag 4 string, 8 object (payload > 0xFFFF and `RC_TAG_MAGIC` at -8, else closure/generator arms), 7 `array_release_cell`, 9 `ref_release`, 5 BIGINT (UnifiedArrayRuntime.php:2176, `bigintRcArm` :2687) | C1 (BIGINT), C2 (string), C4 (array/object) |
| count-0 BIGINT box | an array read mints a box with rc 0; read-only consumers free it via `__mir_cell_float_free` (UnifiedArrayRuntime.php:2662, EmitLlvm.php:3627) | **never** (§4) |
| provenance census | `EmitLlvmCellGuard` boxed / opaque / probed / raw (EmitLlvmCellGuard.php:1-45) | replaced by `CellVerify` (§2.5) |

### 1.3 LLVM-path findings (verified 2026-11-17 against the main checkout binary; repro + issue owed)

```php
function f(int $x) { return $x; }   function b(bool $x) { return $x ? "T" : "F"; }
function g(int $k): mixed { if ($k === 1) return 2.0; if ($k === 2) return 2; return "x"; }
echo f(g(1));  // php 2      LLVM 0   : float cell → int param reads the double bits (cellToIntArg `plain` arm, EmitLlvmExpr.php:854)
echo b(g(2));  // php T      LLVM F   : int cell → bool param is `and 1` (EmitLlvmExpr.php:7090)
g(3) + 1;      // php "Unsupported operand types: string + int"   LLVM "... mixed + int" (cellArithThrow names a non-local cell `mixed`, :2479)
```

Plus two warn→throw gaps: `"5 apples" + 1` computes 6 silently (php warns "A non-numeric value
encountered"; project rule says throw), and `echo` of an array cell prints `Array` silently (php
warns "Array to string conversion"). Native implements php's values for the three bugs (§3.4) and
the lead's decision for the two warn cases (open question 1).

## 2. Representation

### 2.1 Bit layout (MemoryAbi only)

| word (unsigned) | meaning | MemoryAbi |
|---|---|---|
| `≤ CELL_TAGGED_MIN` (`0xFFF0…0`) | raw double bits (finite, ±INF, canonical NaN `0x7FF8…`) | `CELL_TAGGED_MIN` :164 |
| top 16 = `0x7FF0`, low48 > `FLOAT_DENORM_MIN_BITS` | boxed risky denormal: value = low48 | `FLOAT_DENORM_TAG` :301, `FLOAT_DENORM_MIN_BITS` :303 |
| `> CELL_TAGGED_MIN` | tagged: nibble = `(w >> CELL_TAG_SHIFT) & CELL_TAG_MASK`, payload = `w & CELL_PAYLOAD_MASK` | :274-275, :306 |
| nibble 1 INT | signed 48-bit payload | `CELL_TAG_INT` :271 |
| nibble 2 BOOL | payload 0/1 | **new** `CELL_TAG_BOOL` |
| nibble 3 NULL | the one word `CELL_NULL` | `CELL_NULL` :144, **new** `CELL_TAG_NULL` |
| nibble 4 PTR | headered string data pointer | `CELL_TAG_PTR` :272 |
| nibble 5 BIGINT | payload → value; box `[rc@-8 \| value@0]` relative to payload | :287-292 |
| (6) | synthetic FLOAT tag reported by tag queries, never stored | **new** `CELL_TAG_FLOAT` |
| nibble 7 ARRAY | array header pointer | `CELL_ARRAY_TAG_BITS` :314, **new** `CELL_TAG_ARRAY` |
| nibble 8 OBJ | object pointer; payload ≤ `CELL_OBJ_MIN_PAYLOAD` = enum ordinal | :270, :277, `CELL_OBJ` :159 |
| nibble 9 REF | reference box | :269, `CELL_REF_TAG_BITS` :310 (§2.6) |

Step 0 adds, append-only, `CELL_TAG_BOOL = 2`, `CELL_TAG_NULL = 3`, `CELL_TAG_FLOAT = 6`,
`CELL_TAG_ARRAY = 7` and `MemoryAbi::cellHeader(int $tag): int` = `CELL_TAGGED_MIN | ($tag <<
CELL_TAG_SHIFT)`; `ArrayRuntime`'s private `CELL_INT` / `CELL_PTR` (ArrayRuntime.php:86-87) switch
to it. Cross-check in the unit test: `cellHeader(CELL_TAG_NULL) === CELL_NULL`,
`cellHeader(7) === CELL_ARRAY_TAG_BITS`, `cellHeader(9) === CELL_REF_TAG_BITS`. No ABI bump.

### 2.2 LIR value kind

`c` = an X-register vreg holding one cell word. Params, returns, locals and call args of kind
`c` follow AAPCS like `i`/`s`/`a` (x0–x7 / x0). A float operand handed to a helper as a word
goes through `fbits` (existing op), so every cell helper has an all-X signature.
`LirFunc` gains `/** @var array<int, true> */ $cellVregs`, filled by Lower at every def of a
`c` vreg (input to `CellVerify`, §2.5); Ranges / RangeScan / Isel ignore it.

### 2.3 arm64 sequences (Lower emits LIR; these are what Isel produces)

Constants `KTAG = CELL_TAGGED_MIN`, `HINT = cellHeader(INT)`, `CELL_NULL` are `const` vregs
(one `movz …, lsl #48`, hoisted by Licm). `PAYLOAD_MASK` is a logical immediate (one run of 48
ones), so `andi` encodes it.

| test / op | LIR | arm64 |
|---|---|---|
| is tagged | `cbr hi c, KTAG` | `cmp x0, x16; b.hi` |
| is raw double (incl. denorm-tagged) | `cbr ls c, KTAG` | `cmp; b.ls` |
| exact tag `n` (any of 1,2,3,4,5,7,8,9) | `t = asri c, 48; cbr eq t, n-16` | `asr x9, x0, #48; cmn x9, #(16-n); b.eq` (one header test, no mask; `-16+n` fits `cmni`) |
| nibble (switch) | `t = lsri c, 48; t = andi t, 15` | `lsr; and` (→ `ubfx x9, x0, #48, #4`, C6) |
| payload pointer | `andi c, PAYLOAD_MASK` | `and x9, x0, #0xffffffffffff` |
| int payload | `lsli c, 16; asri 16` | `lsl; asr` (→ `sbfx x9, x0, #0, #48`, C6) |
| fits 48 | `s = lsli v,16; s = asri s,16; cbr ne s, v → big` | `sbfx; cmp; b.ne` |
| box int (fits) | `t = andi v, PAYLOAD_MASK; c = orr t, HINT` | `and; orr` |
| box int (no fit) | `call __nrt_box_big(v)` (cold block) | `bl` |
| box bool (v ∈ {0,1}) | `orr v, HBOOL` | `orr` |
| box null | `const CELL_NULL` | `movz` |
| box float | `x = fbits d`; `cbr vs d,d → canonical NaN const`; `t = lsri x,48; cbr ne t,0 → done`; `t2 = lsri x,16; cbr eq t2,0 → done`; `x = orr x, KDENORM` | `fmov; fcmp; b.vs; lsr; cbnz; lsr; cbz; orr` — two cold edges |
| unbox float | `cbr hi c, KTAG → slow`; `h = lsri c, 52; cbr eq h, 0x7FF → slow` (INF/NaN/denorm-tagged, cold); `d = bitsf c` | `cmp; b.hi; lsr; cmp #0x7ff; b.eq; fmov d0, x0` |
| `=== null` | `cbr eq c, CELL_NULL` | `cmp; b.eq` |
| box string (`?string` may be 0) | `cbr eq p, 0 → CELL_NULL`; `orr (andi p, PAYLOAD), HPTR` | `cbz; and; orr` |
| box array | native `[]` is NULL (backend.md "Arrays"): `orr (andi p, PAYLOAD), HARR` with **no** null test — an ARRAY cell with payload 0 is the empty array | `and; orr` |
| box object | `orr (andi p, PAYLOAD), HOBJ` (objects; enum ordinal → singleton, later) | `and; orr` |

### 2.4 The two-operand fast paths (Lower, inline)

`$a + $b`, both `c` (sub identical; mul in §3.3):

```
  ta = asri a, 48 ; cbr ne ta, -15 → slow        // a is inline INT
  tb = asri b, 48 ; cbr ne tb, -15 → slow
  ia = asri (lsli a,16),16 ; ib = asri (lsli b,16),16
  r  = add ia, ib
  rs = asri (lsli r,16),16 ; cbr ne rs, r → slow  // result leaves 48 bits (BIGINT or float later)
  d  = orr (andi r, PAYLOAD_MASK), HINT ; br join
slow:
  d  = call __nrt_arith(a, b, mode)               // + chkexc once it may raise (§3.5)
join:
```

One operand statically `int` (raw i64, full 64 bits): skip its tag test, use it as is. The
48-bit fit test still catches 64-bit wrap: with `|ia| < 2^47` a wrapped sum lies within
`2^47` of `∓2^63`, so it never fits 48 bits. Both operands statically `float` never reach here
(MIR types the node `float`). Float fast path (C6): both "raw double, not top12 = 0x7FF" →
`bitsf`, `fadd`, inline box float; everything else stays in the helper.

### 2.5 The soundness rule: a native `c` vreg always carries a truthful tag

Memory: "`cell` is a static CLAIM, not a runtime GUARANTEE — fix at producers";
"`plausiblePtrIr` dereferences unvalidated words". Native makes the claim a guarantee:

1. **`unknown` is refused** everywhere (kind `''`, as today). No raw-word channel, no
   `__mir_box_unknown`, no allocator-magic probe, no `plausiblePtrIr`. A program whose MIR
   still carries `unknown` on a reached path is refused naming the node; the fix belongs in the
   front end (type the producer `cell`), never a native probe.
2. **One door in.** A `c` vreg is defined only by: `box(kind, v)` in `Native\LowerCells` (the
   single function that turns a typed value into a cell, by its static kind), a cell helper's
   result, a `call` to a native function whose return kind is `c`, `param` of kind `c`, `mov`
   from a `c` vreg, a `ld` from a slot stamped `ARRAY_ELEM_HINT_CELL` / a `cellPropBoxed`
   property, `key_cell_at`, or `const` of an encoded word.
3. **`CellVerify`** (new, after Lower, before Optimize, next to `EhVerify`): walks every op whose
   dst is in `$cellVregs` and fails the compile, naming function and op, when the producer is
   not in the list above. Closed world makes this complete: every caller and callee is native.
   Opt-in since 2026-11-24 (`NBE_CELL_VERIFY=1`, ~1.6 s of the self-compile's serial lowering): `tests/native/run.sh`
   and `tools/native_refusals.sh` turn it on for every compile they run.
4. Consequence: helpers dereference a payload only by its tag. Two guards stay because they
   are about VALUES, not provenance: `p == 0` for string / array payloads, and
   `payload > CELL_OBJ_MIN_PAYLOAD` before reading an object header (enum ordinals).

### 2.6 REF cells (coordinate with `references.md`)

Answers to `references.md` §8:

- **R1**: §2.1; `CELL_TAG_REF` = "payload = box `data`, box value is a cell"; header
  `cellHeader(CELL_TAG_REF)` = `CELL_REF_TAG_BITS`.
- **R2**: `__nrt_cell_retain` / `__nrt_cell_drop` get the REF arm (`ref_retain(payload)` /
  `ref_rel_c(payload)` from `Native\RefRuntime`) in references step 7.
- **R3**: C4 builds ONE cell-element read path and ONE cell-element store path in `LowerCells`
  (`cellElemRead`, `cellElemStore`); the REF deref / store-through arm lives there, and the copy /
  COW walk takes the rc-1 unwrap.
- **R4 — readers deref; consumers never see a REF.** A REF cell exists only in a cell-channel
  element or a cell property slot (references.md §2.1: a reference-bound LOCAL is a frame box
  reached by address, never a REF word in a vreg). So the single element-read and property-read
  paths deref (`tag == REF → ld [payload]`), and every other consumer (unbox, `cell_str`,
  compare, echo, arithmetic, inline tag tests) decodes tags 1–8 only. `CellVerify` enforces it:
  a `c` vreg defined by a `ld` from a cell slot is legal only through those two paths. The rc
  walks (`cell_retain` / `cell_drop`, copy, release) read raw slots and keep the REF arm (R2).
  The LLVM path derefs in every consumer because its bodies are `linkonce_odr`
  (EmitLlvmExpr.php:166-198); native needs neither that nor a per-program switch.
- **R5**: C1 (kind `c` locals, params, returns).

Until references step 7, a program that stores a REF cell is refused.

## 3. LIR ops and runtime helpers

### 3.1 New LIR ops

None for slices C1–C4. Every inline sequence above uses existing ops (`asri lsli lsri andi orr
cbr fbits bitsf const`). Overflow detection uses existing pure ops (§3.3). Optional in C6: a
fused terminator `brov` (see §3.3) only if measurement asks for it.

### 3.2 Helpers (`Native\CellRuntime`, new file, generated on demand like `ArrayRuntime`)

`__nrt_cell_str` / `__nrt_cell_retain` / `__nrt_cell_drop` move here from ArrayRuntime.
Operand descriptor `mode` = `op | (ka << 4) | (kb << 8)`: op 0 add, 1 sub, 2 mul (3 div, 4 mod,
5 pow later); kind 0 cell, 1 raw int, 2 raw float bits, 3 raw bool, 4 borrowed string pointer.
**A typed operand is never boxed to feed a helper** (no transient BIGINT box, no ownership
question; the LLVM path boxes and then needs `dropOperandCell`, EmitLlvm.php:3618).

| helper | signature | does | throws |
|---|---|---|---|
| `__nrt_box_big(v)` | i64 → c | `malloc(BIGINT_BOX_SIZE)`, `[base] = 1`, `[base+VALUE_OFFSET] = v`, `(base+VALUE_OFFSET) & PAYLOAD \| hdr(BIGINT)` | no |
| `__nrt_box_int(v)` | i64 → c | inline-fit or `box_big` (call form for cold sites) | no |
| `__nrt_cell_int(c)` | c → i64 | php `(int)`: int / BIGINT, bool, null 0, string `__nrt_str_to_int`, float truncation (as `fcvtzs`, backend.md:37), array live count ≠ 0 | no |
| `__nrt_cell_float(c)` | c → d | php `(float)`, denormal decode | no |
| `__nrt_cell_truthy(c)` | c → i64 | as `tagged_truthy` (EmitLlvmExpr.php:2155); object 1 | no |
| `__nrt_cell_str(c)` | c → s (+1 always) | int `itoa`, float `ftoa` (precision 14), bool `"1"`/`""`, null `""`, string **retained** (so the result is always owned; replaces `cellStrResultOwnIr`, EmitLlvmExpr.php:4884), array / object: §3.4 | C4 (object `__toString`, array) |
| `__nrt_cell_echo(c)` | c → void | per tag: `out_int` / `out_float` / `out_str` / `"1"`; null prints nothing | C4 (array, object) |
| `__nrt_arith(a, b, mode)` | i64, i64, i64 → c (+1) | normalize each operand by kind: int / float / null→0 / bool→0,1 / string → `__nrt_str_num` (int or float, leading-numeric per §3.4, non-numeric → TypeError) / array → `+`: union of two arrays, else TypeError. Either float → `fadd/fsub/fmul` + box float. Both int → op with overflow test (§3.3) → box int (BIGINT past 48) or, on overflow, redo in double | TypeError (C3) |
| `__nrt_cell_cmp(a, b, mode)` | → i64 −1/0/1 | `tagged_compare` incl. `juggleRows` order (null/string, bool/null, object, array, numeric strings, NaN → 1). Lower applies `orderSwaps` (EmitLlvmExpr.php:5586) before the call | object compare later (C4) |
| `__nrt_cell_eq(a, b, mode)` | → i64 0/1 | php 8 loose `==` (EmitLlvmExpr.php:1806) | no |
| `__nrt_cell_same(a, b, mode)` | → i64 0/1 | `===`: tags differ → 0 (INT vs BIGINT compare values); float `fcmp eq` (NaN ≠ NaN, -0.0 = 0.0, so never a bit compare); string len + `memcmp`; array strict eq (C4); object / null / bool word eq | no |
| `__nrt_str_num(s)` | s → kind | php numeric-string parse: 0 non-numeric, 1 int, 2 float, +4 leading-numeric (trailing garbage). Value in bss `nrt_num_i` / `nrt_num_f`, and in `nrt_num_side` the sign of an integer past int64 (0 for any other number), which a string comparison needs (ponytail: leaf helper, single value slot; return pair when LIR gets 2-word returns) | no |
| `__nrt_php_strtod(s, endp)` | s, ptr → d | libc `strtod` with php's reading: `i`/`n` after sign → 0 consumed, `0x` stops after `0` (RuntimeLibrary.php:5086) | no |
| `__nrt_str_to_int(s)` | s → i64 | `strtol`, float literal prefix → strtod + truncate (EmitLlvmExpr.php:737) | no |
| `__nrt_cell_to_int_arg(c, site)` | c, ptr → i64 | typed-boundary coercion: int, BIGINT, bool, integral float, numeric string → value; null / array / non-numeric string / object → TypeError; `site` = literal with the php message prefix (`f(): Argument #1 ($x) must be of type int`) | TypeError (C3) |
| `__nrt_cell_to_float_arg`, `__nrt_cell_to_bool_arg`, `__nrt_cell_to_str_arg` | same shape | php coercive typing (bool: int ≠ 0 → true, not `and 1`) | TypeError (C3) |
| `__nrt_cell_retain(c)` / `__nrt_cell_drop(c)` | c → void | tag dispatch: 4 string, 5 BIGINT (`bigintRcArm` port), 7 array (`release_cell` walk, C4), 8 object (`__nrt_obj_release`, payload > `CELL_OBJ_MIN_PAYLOAD`), 9 REF (`ref_retain` / `ref_rel_c`, references.md step 7); scalars no-op | drop: iff `__nrt_obj_release` may (destructors, exceptions.md §4) |

libc additions: `strtod`, `strtol` (C2). No formatter.

### 3.3 Overflow detection (pure LIR, no flags)

| op | LIR | arm64 today | peephole (C6) |
|---|---|---|---|
| add | `r = add a,b; t = and (eor a,r), (eor b,r); cbr lt t, 0 → ovf` | `add; eor; eor; and; cmp #0; b.lt` | `adds r,a,b; b.vs` |
| sub | `r = sub a,b; t = and (eor a,b), (eor a,r); cbr lt t, 0 → ovf` | 5 instrs | `subs; b.vs` |
| mul | `lo = mul a,b; hi = smulh a,b; cbr ne hi, (asri lo,63) → ovf` | `mul; smulh; asr; cmp; b.ne` | `cmp hi, lo, asr #63` |

Pure ops keep Gcse / Dce / LocalOpt valid with no new rule. The fast path of §2.4 needs no
64-bit test for add/sub (48-bit operands); mul of two 48-bit payloads does (96-bit product), then
the 48-bit fit test. `brov` (a terminator defining `dst` on both edges) is the alternative if the
peephole cannot match after scheduling; it would need a def-at-terminator rule in `Ranges`, so it
is deferred until a benchmark shows the 3-instruction cost.

### 3.4 Semantics decisions (php is the oracle for values)

- Numeric strings (php 8): leading / trailing whitespace allowed; `"1e3"` float; hex, `inf`,
  `nan` non-numeric; leading-numeric (`"5 apples"`) → value + php warning → **throw per project
  rule** (class / message: open question 1; until decided: trap, never a silent value).
- Array to string (echo / concat / `(string)` of an array cell): php warning → throw (open
  question 1).
- TypeError message `Unsupported operand types: L op R`: L/R from the RUNTIME tag
  (`int float string bool null array` / class name), php-exact; differs from the LLVM path's
  `mixed` (§1.3).
- Typed-boundary coercion: php coercive mode values (float 2.0 → 2; int 2 → bool true; fractional
  float → int per php 8.1+ truncation, deprecation ignored), not the LLVM bugs of §1.3.
- `KIND_INT` overflow: Manticore semantic is `ArithmeticError "Integer overflow"` (LLVM
  `emitCheckedInt`, corpus `int_overflow_checked`), float sinks recompute (`int_overflow_float`).
  numericCell overflow promotes to float (php). Native adopts both in C5.

### 3.5 Exceptions integration

- A helper that raises contains `raise TypeError, msg` (exceptions.md §3.1) followed by its
  propagate `ret`; `Runtime::mayThrow` sees it in the generated LIR and `Lower::call` emits
  `chkexc` after every call to it (exceptions.md as-built step 2). No hand list. `EhVerify`
  covers helper calls emitted with a raw `LirOp('call')`.
- The message is built inside the helper from literal pieces + `__nrt_cell_typename(c)` (an
  immortal literal per tag; a class name via `nrt_cname_<id>`, objects.md §2.4) and the existing
  fused concat runtime; `raise` consumes it.
- Inline fast paths never raise: only the slow helper does, so the hot path carries no
  `chkexc` beyond the one after the cold call (the join reads the helper's dst only on the
  continue edge).
- Until exceptions step 3 (TypeError constructible): the raise points are `trap`, exactly the
  backend.md "throw sites trap" rule. Slice C1 reaches no raise point when the program's numeric
  cells come from int / float / null / bool producers; a string or array operand traps.
- Cell drops on exceptional edges come from the plan (`Call::$ownLive`, exceptions.md §4) with
  flavor `cell` → `__nrt_cell_drop`; nothing cell-specific.

## 4. Ownership

The plan (OwnershipFlow / InsertMemoryOps) decides; Lower executes. Cell flavor `cell` exists in
every shared predicate already: `releaseFlavor` (Ownership.php:1132), `tempArgFlavor` (:974,
`'cell'` at :997), `tempCellOwned` (:872), `cellArithMints` (:208), `storeRetainFlavor` (:1260),
`returnRetain` (:1686), `cellElemReadCoOwns` (:615), `cellPropBoxed` (:1974). Native rules:

| point | rule | source |
|---|---|---|
| cell local `own_local` / `drop` / `own_retain` / `ownOld` / `ownNew` | `__nrt_cell_drop` / `__nrt_cell_retain` on the slot (Lower.php:593 already maps flavor `cell`) | MIR `MemoryOp_` |
| boxing a borrowed string / object / array | the cell borrows the payload (box keeps the pointer, no count) | representation |
| boxing an int past 48 bits | a fresh box, count 1, owned by whoever holds the cell | MemoryAbi §7c |
| arithmetic result | fresh (+1 when BIGINT / union array, else no payload) | `cellArithMints` / `tempCellOwned` |
| helper operands | borrowed for the call; never boxed (§3.2), so nothing to drop for typed operands; a fresh cell temp operand is dropped after the call iff `tempCellOwned` | shared predicate |
| `__nrt_cell_str` result | always +1 (helper contract); concat part released after copy (`freshStr`, Lower.php:430) | helper contract |
| call arg of kind `c` | callee borrows; caller drops a fresh temp after the call (`tempArgFlavor` = `cell`) | shared |
| return of kind `c` | `returnRetain` (retain a borrowed cell; a moved local / fresh temp transfers) | shared |
| element read of a cell element | BORROW (the stored word); co-owned into a local only when `cellElemReadCoOwns` | shared |
| count-0 boxes | **none**: native never mints a box with count 0; an int element boxed into a cell context is a fresh box like any other | — |

**To move into Ownership** (emitter-decided in the LLVM path; one step, O1, before C2; the LLVM
IR stays byte-identical, checked with `tests/aot -k cell`):

1. `dropOperandCell` (EmitLlvm.php:3618): "an operand boxed from `int`, or a fresh cell temp, is
   released after a read-only helper" → `Ownership::boxedTempOwned(Node $src, Type $sink)`. Native
   uses it for non-helper sinks that box an int but do not keep the cell (a cell param of a
   callee, `echo`), since BIGINT boxing allocates.
2. `retainCellPayload` (EmitLlvm.php:4371): the producer list (call / literal / new / clone /
   concat / `BitOp::mintsFresh` / `condOwnsResult` transfer, else retain) for a payload boxed into
   an owned cell slot → `Ownership::cellBoxRetains(Node $value): bool`.
3. StoreLocal box-back (EmitLlvmLocals.php:800-905): `rebind` / `capRebind` co-own via
   `AliasOwn::coOwns` + `frame->ownLocals`, and `selfDrop` (a slot boxing its own raw array) →
   a flag on `StoreLocal` written by OwnershipFlow (the per-function index is emitter state).
4. `__mir_cell_float_free` on element reads (EmitLlvm.php:3627) and the count-0 box minting it
   balances: an emitter-invented ownership state; becomes unnecessary once (1) covers element
   reads. Not ported.
5. `cellStrResultOwnIr` (EmitLlvmExpr.php:4884): moves into the helper (`__nrt_cell_str` always
   +1); the LLVM path can adopt the same helper contract independently.

Until O1 lands, native C1 needs none of these: its cells hold no string / object / array
payloads, only ints (BIGINT), floats, bools and null.

## 5. Optimizer impact

| item | rule |
|---|---|
| inline tag tests, box / unbox sequences | ordinary pure ops (`asri lsli lsri andi orr fbits bitsf const`): LocalOpt / Gcse CSE them, Dce removes unread ones. Repeated `asri a, 48` on the same single-def `a` is one op after Gcse |
| `fbits` / `bitsf` | pure (already); float rules unchanged (no folding of the boxed double) |
| `__nrt_box_big`, every `__nrt_cell_*` / `__nrt_arith` call | calls: never CSE'd, moved or hoisted (backend.md "Side effects") |
| read-only helpers (`cell_int`, `cell_float`, `cell_truthy`, `str_num`) | Dce may remove an unread call when `Runtime::readonly(sym)` holds: computed from the helper's LIR (no `st`/`stb`, no `setexc`/`raise`, calls only to read-only helpers), the `mayThrow` fixpoint's twin. Not CSE'd (a string can die between two calls) |
| Licm | `KTAG`, `HINT`, `CELL_NULL`, `KDENORM`, canonical NaN are `const` → hoisted from call-free loops. The ≤ 4-constants cap (backend.md Licm) is hit by a loop doing cell arith + compare; raise it to 6 when C1 measures it |
| `chkexc` after a raising helper | exceptions.md §5 unchanged; the helper call sits in a cold block, so the hot block has no `chkexc` |
| redundant tag branch (C6, `CondElim`) | available-condition dataflow over `(cond, single-def vreg, imm)` keyed like Gcse pairs, edge-sensitive: a `cbr` whose predicate is decided on every path folds to `br`. Generic (also kills repeated array NULL / hashed tests, backend.md arrays all-pairs gap) |
| box → unbox cancellation (C6) | Lower memo per block: `c = box(r)` records `c ↦ (kind, r)`; an unbox of `c` before any redefinition of `c` or `r` uses `r`. Covers `$x = $a + 1; echo $x * 2;` on numeric cells |
| type feedback | AOT, no runtime feedback. Static narrowing (a numericCell local whose every def is float) is a front-end job (fix at the producer); the backend does not re-infer types |
| Isel peepholes (C6) | `lsli 16 + asri 16` → `sbfx`; `lsri 48 + andi 15` → `ubfx`; overflow triples → `adds/subs + b.vs`. New `Inst` ops `sbfx ubfx adds subs` (Encoder, AsmText, `native_probe_encoder_test.php`) |
| RangeScan | `c` is X class; no change |

## 6. Test plan

`tests/native/cases/<name>.php` + `expected/<name>.out` = `php -d xdebug.mode=off` output;
`bash tests/native/run.sh -k cell` (`--asm` too). Native has no `var_dump`: cases print with
`echo` (float precision 14 = php echo). Leak cases use the `memory_get_peak_usage` idiom of
`leak_strings.php` (print `flat`).

| case | slice | covers |
|---|---|---|
| `cell_num_arith` | C1 | `function f(bool $b) { if ($b) return 10; return 2.5; }` sums / products / differences all four combos; ternary `int\|float`; if/else merge; `numericCell + int`; `-$x`; mirrors `tests/aot/cases/numeric_cell_arith.php` with echo |
| `cell_num_overflow` | C1 | inline 48-bit edge (`2^47-1 + 1`, `-2^47 - 1`), BIGINT results, `PHP_INT_MAX + 1` → `9.2233720368548E+18`, mul overflow → float, mul of two 2^30 → BIGINT |
| `cell_num_null_bool` | C1 | `?int` / `?bool` params (numericCell) with null / true / false in arithmetic and echo |
| `cell_num_loop` | C1 | 1e6-iteration accumulation in a numericCell local (int phase then float phase); instruction count of the inner loop recorded in backend.md |
| `leak_cell_bigint` | C1 | 200k iterations of BIGINT temps, locals overwritten, returned, discarded → `flat` |
| `cell_echo` | C1 | echo / concat of int, float (`INF`, `-0`, `1.0E+25`), bool, null, string cells |
| `cell_truthy_cast` | C2 | `if`, `!`, `(int) (float) (bool) (string)` of every tag; numeric strings `"1e3"`, `" 12 "`, `"0x1A"`, `"abc"`, `"0"`, `""` |
| `cell_cmp` | C2 | `== === <=> < > <= >=` over the php 8 juggling table: `0 == "a"`, `"1" == "01"`, `"10" == "1e1"`, `100 == "1e2"`, `null == false`, `"abc" <=> 5`, NaN, `-0.0 === 0.0`; mirrors `compare_juggling_table.php`, `compare_spaceship.php` |
| `cell_str_ops` | C2 | string cells: arithmetic on numeric strings (int vs float result), concat, compare; `leak_cell_str` (200k overwrites, flat) |
| `cell_params` | C2 | `mixed` params / returns across functions; the three §1.3 cases (expected = php: `2`, `T`) |
| `cell_arith_typeerror` | C3 | `"x" + 1`, `[1] + 1`, `1 - "abc"` caught: message = php's (runtime-tag names). Before exceptions step 5: uncaught variant with `.rc` 255 and `.err` |
| `cell_warn_throws` | C3 | `"5 apples" + 1`, `echo $arrCell`: hand-written expected = the decided exception (open question 1); a comment in the case says php warns instead |
| `int_overflow_native` | C5 | `int` `+ - * ++ -- neg` overflow → ArithmeticError; float sinks; hand-written expected = LLVM binary output (php promotes; Manticore superset), mirrors `int_overflow_checked.php` |
| `cell_containers` | C4 | `vec[cell]` / `assoc[string, cell]` literals, reads, writes, foreach, copy-on-write, nested; `leak_cell_elems` |
| `opt_cell_cse` | C6 | repeated tag tests / box-unbox in one block and across blocks; asm instruction count check |

AOT corpus (`tests/aot/cases`, drive with `--backend=native` through the allow-list
`tests/native/aot_ok.txt` that objects.md defines; outside the list: refused with a message, never
wrong output): `numeric_cell_arith`, `numeric_cell_compare`, `cell_float_arith`, `cell_float_cast`,
`cell_float_consume`, `cell_loose_eq`, `cell_identical_null`, `cell_string_ordering`,
`cell_string_to_int_param`, `compare_juggling_table`, `compare_spaceship`, `is_numeric_cell_tags`,
`numeric_string_eq`, `numeric_string_arith_pow`, `fractional_numeric_strings_truncated_in_arithmetic`,
`int_overflow_checked`, `int_overflow_float`, `bigint_cell`, `bigint_cell_no_leak`,
`big_int_cell_strict_eq`, `builtin_int_arg_float_cell`, `cell_read_temp_no_leak`,
`cell_promoted_string_no_leak`, `cell_merge_local`, `cell_alias_value_semantics`, `cell_elem_drop`,
`cell_array_param`. Most print with `var_dump`: they join the list when var_dump compiles natively
(prelude PHP). Run `-k` subsets only; the user runs the heavy gates.

Unit: `tools/native_lir_test.php` (the §2.4 / §3.3 sequences through the LIR interpreter against
PHP arithmetic at the 2^47 / 2^63 boundaries, before and after Optimize), `native_gcse_test.php`
(random programs with tag tests), `native_probe_encoder_test.php` (C6 `Inst` ops).

## 7. Implementation plan

Sizes: lines of PHP in `src/Compile/Native` (+ `Compile\Mir\Ownership` for O1), plus tests.

| # | step | depends | size |
|---|---|---|---|
| 0 | `MemoryAbi`: `CELL_TAG_BOOL/NULL/FLOAT/ARRAY`, `cellHeader()`; ArrayRuntime uses them; unit cross-check | — | 30 |
| C1 | **Minimal slice: numericCell int\|float arithmetic + echo.** `Native\LowerCells` trait (`box`, `cellOf`, fast paths §2.4); kind `c` allowed for params / returns / locals / Ternary arms; boxing at every sink (StoreLocal, Return_, call arg, Ternary) for int / float / bool / null; `Add Sub Mul Neg` on numericCell; `Native\CellRuntime`: `box_big`, `arith` (int / float / null / bool operands; string / array operand → trap), `cell_echo` (int / float / bool / null), `cell_str` extended likewise for concat, `cell_drop` / `cell_retain` + BIGINT; `key_cell_at` boxes BIGINT instead of trapping; `$cellVregs` + `CellVerify` | 0 | 600 |
| O1 | Ownership moves 1–3 of §4 (LLVM byte-identical on `tests/aot -k cell`) | — | 150 |
| C2 | Strings in cells: `box` string, `str_num`, `php_strtod`, `str_to_int`; string operands in `arith`; `/` on cells; truthiness, casts, `=== null` inline; `cell_cmp` / `cell_eq` / `cell_same` with fast paths; cell → typed param / return / local (`*_arg` helpers, php values incl. §1.3); string payload rc | C1, O1 | 700 |
| C3 | Raising: TypeError in `arith` / `*_arg` (runtime-tag messages), warn→throw cases per decision; `chkexc` via `Runtime::mayThrow` | C2, exceptions step 3 (+ step 5 for caught tests) | 200 |
| C4 | Containers and heap atoms: `vec[cell]` / `assoc[…, cell]` elements through ONE read / ONE store path (`cellElemRead` / `cellElemStore`, the home of references.md's REF arm; hint CELL, `release_cell` walk, copy retain, `cellElemReadCoOwns`), general cell keys, boxed cell props (`cellPropBoxed` only), array / object atoms (`box` array with payload-0 = empty, `box` object, drop arms 7 / 8, echo / str / cmp of array and object, `__toString`) | C2, objects slice 1 | 600 |
| C5 | `KIND_INT` `+ - * ++ -- neg` overflow → ArithmeticError, float sinks recompute (`emitNodeFloatSink` parity) | exceptions step 4 | 150 |
| C6 | Perf: Isel `sbfx ubfx adds subs` peepholes, inline float fast path, `CondElim`, box→unbox memo, Licm cap, concat `cell_len` / `put_cell` without an intermediate string; measure vs `-O2` on `cell_num_loop` and `numeric_cell_arith` shapes | C1 | 350 |
| C7 | REF cells: references.md step 7 (deref arm in the C4 read / store paths, rc arms of R2); `++/--` on cell locals (inline int, float step; string increment when its PHP body compiles natively) | references.md, C2 | per design |

Gate per step: its `tests/native` cases in both modes plus `-k cell` corpus subsets; refusals
name the node. C1 is independent of objects, exceptions and O1.

## Open questions

1. **Warn→throw cases** (`"5 apples" + 1`, array to string): which class and message? Proposal:
   `TypeError` with php's warning text (`A non-numeric value encountered`, `Array to string
   conversion`). Both backends must change together; the LLVM path is silent today, so this is an
   issue against both.
2. **Native empty array in a cell**: native `[]` is NULL, so an ARRAY cell with payload 0 means
   "empty array" (the LLVM path maps a 0 array pointer to `CELL_NULL`, since its `?array` null rides
   raw 0). Acceptable as a native-private encoding (no LLVM object is ever linked), or should
   native gain an immortal empty-array record in `__DATA,__const` and box that?
3. **Implicit boxing in MIR**: boxing is implicit (a type mismatch at a sink), so the BIGINT
   allocation it may cause is outside the plan; `boxedTempOwned` (O1) patches that. The clean fix
   is an explicit `Box_` node inserted before OwnershipFlow, planned like any producer. Worth it
   before C4?
4. **TypeError messages**: native derives operand names from runtime tags (php-exact); the LLVM
   path prints `mixed` for a non-local cell. Fix the LLVM path (repro + issue) or keep parity?
   Same for typed-boundary messages (php: `f(): Argument #1 ($x) must be of type int, string
   given, called in … on line N`; LLVM: `Argument must be of type int, string given`).
5. **numericCell atoms**: `?int` / `?float` / `?bool` lower to `numericCell` (LowerTypes.php:287-290),
   so the type cannot say "int|float only". Should the front end give `numericCell` an atom set
   (`int|float` vs `int|float|null|bool`) so native can drop the null / bool arms from fast paths
   and helpers, or is the generic helper enough?
6. The three §1.3 LLVM-path bugs need repros under `tests/aot/repro/wrong/` + issues
   (`tools/file_bug.sh`); not filed by this design (doc-only task).
7. references.md open question 3 (a typed out-param local initialised to null): from the cells
   side the natural answer is that MIR types such a local `cell` (or `numericCell` for `?int`),
   which C1 represents with `CELL_NULL`; native then needs no typed-null convention.

## Lead decisions on the open questions (2026-11-17)

1. **Class and message for warn→throw cases:** a leading-numeric string in arithmetic (`"5 apples" + 1`) throws `TypeError("A non-numeric value encountered")` (user decision 2026-11-17, issue #725 for the LLVM path). Array to string conversion (echo, concat, interpolation, string boundary) throws `TypeError("Array to string conversion")` (user decision 2026-11-17, issue #726).
2. **Native empty array = NULL payload:** accepted as a native-only encoding, because native binaries never mix with LLVM-built objects. Record it next to the array layout in `MemoryAbi`'s docs so the one-owner rule still holds.
3. **Implicit boxing:** add an explicit `Box_` MIR node that OwnershipFlow plans, the root-cause fix, rather than patching emitters with `boxedTempOwned`. The LLVM path consumes it too, with byte-identical IR.
4. **TypeError and typed-boundary messages:** both backends match php. php is the oracle for values and messages. LLVM-path mismatches get repro + issue.
5. **numericCell atom set:** yes. Give numericCell an atom set so `?int` / `?float` / `?bool` are explicit and native can skip the null/bool paths where they are impossible.
6. **Findings 1–3:** repro + issue (in progress).
7. **references.md open question 3:** agreed, such locals are cells.

## Shared-MIR preparation: status (2026-11-17, branch spike/native-cell-prep)

Each step was checked by comparing LLVM IR byte for byte (`dump-llvm-mir`, 85 `tests/aot` cases that
match `cell|mixed|numeric|null|box|bigint|nullable|int_overflow|union`, base compiler vs rebuilt):
no difference after any step.

| step | status | where |
|---|---|---|
| 0 | done: `CELL_TAG_BOOL/NULL/FLOAT/ARRAY`, `MemoryAbi::cellHeader()`; `ArrayRuntime` dropped its private `CELL_INT` / `CELL_PTR`; Zend-hosted cross-check `tools/native_cell_abi_test.php` | `MemoryAbi.php` |
| O1 | done for §4 items 1–3. (1) `Ownership::boxedTempOwned($n, $preEvaluated, $lastCallWasBuiltin)` → `'cell'` / `'float_free'` / `''` (EmitLlvm `dropOperandCell` executes it). (2) `Ownership::cellBoxRetains($value, $erasedCond)` (EmitLlvm `retainCellPayload` only executes the retain; `cellBoxSource` moved with it). (3) `StoreLocal::$boxBack` bits `BOX_REBIND` / `BOX_COOWNS` / `BOX_SELF_DROP`, written by OwnershipFlow from its `own_local` registrations; the emitter keeps only the storage facts (global-backed, reference box, by-ref capture), which describe slots, not ownership. Items 4–5 stay as §4 says | `Ownership.php`, `OwnershipFlow::markBoxBack` |
| Box | done for the first site class (below): `Box_` node (`Nodes.php`, `KIND_BOX`, Dump `box` / `box.own`, NodeClone, `children()`; Verify / Walk generic). `Passes\MaterializeBoxes` runs right before InsertMemoryOps; OwnershipFlow sets `Box_::$owned` from `Ownership::boxMints` (an int may box into a counted BIGINT). EmitLlvm lowers a `Box_` with exactly the old `boxToCell`; `emitTaggedArith` reads guards and messages from the typed value under it; `NothrowSummary` looks through it. Native refuses `Box_` (generic unsupported node) until C1 | `MaterializeBoxes.php` |
| Atoms | done: `Type::$numericAtoms` bit set `NUM_INT 1 / NUM_FLOAT 2 / NUM_BOOL 4 / NUM_NULL 8 / NUM_OTHER 16`, `NUM_ANY = 31` (the default; claims nothing, so the old `numericCell()` keeps its meaning). One interned instance per mask. Producers: `?int` int\|null, `?float` float\|null, `?bool` bool\|null, `int\|float` int\|float (LowerTypes); arithmetic and unary `-` → int\|float unless an operand may be `NUM_OTHER` (`Type::arithAtoms`); a numeric-string operand → int\|float; `unifyToCell` / `nullableOf` → the union of their arms. Join: two numeric cells OR their masks; a narrowed numeric cell joined with a plain cell widens to `NUM_ANY`. `exactString` adds the mask when it is not `NUM_ANY`; `toString` is unchanged, so no dump golden changed. Consumer API: `numericMay(Type::NUM_NULL \| Type::NUM_BOOL)` | `Type.php` |

### Implicit boxing inventory (LLVM path: `boxToCell` / `boxToCellShallow` callers, 146 sites)

Implicit boxing happens when a typed value reaches a cell sink and the emitter boxes it because the
types differ. Grouped by sink. **Materialized** means MIR now carries a `Box_` there.

| class | sites (method) | allocates? | status |
|---|---|---|---|
| numeric-cell `+ - *` operand (read-only helper) | `emitTaggedArith` | int → BIGINT | **materialized** |
| other read-only helper operands | `biPowCell`, `biAbs`, `minMaxFold2/N`, `biMinMax`, `emitCmp` (10), `truthinessOf`, `emitCast`, `emitNullCoalesceBody` (5), `emitCoalesceChain`, `biGettype`, `biVarDump`, `biPrintR`, `varExportStr`, `biJsonEncode*`, `biJsonSer`, `biSerNative`, `biImplode`, `biFormatRuntime`, `biNbuf`, `biArrayKeyExists`, `biArrayKeysSearch`, `hmapProbe`, `dsIntKey`, `emitIsCallableDyn`, `biCountableModeCall`, `coerceStrOffset`, `emitErasedIndexGet`, `erasedIndexCoreIr`, `emitErasedIssetElem` (4), `emitUnionToString`, `objectWithoutToStringIr` | int → BIGINT (released by `dropOperandCell` only on the arith / pow paths) | next: same shape as arith; each needs its guard / message reads moved to the typed value |
| local box-back | `emitStoreLocal`, `boxForViewSlot`, `foreachVarStore` | int → BIGINT, array → rebuilt cell array | O1 flag; Box_ next (the store's `selfDrop` / rebind arms read the value's own type) |
| return / generator | `emitReturn`, `genBoxOwned`, `hookResultAs` | yes | **materialized** for a plain function's return (M7); generator / closure-ABI / hook returns stay emitter boxes |
| property / static / static local | `emitStoreProperty`, `emitStorePropertyAllowed` (4), `emitCellStoreProperty`, `emitBagStoreValue`, `emitStoreStaticProp` (2), `emitStaticLocalDecl` | yes | **materialized** for a declared cell property of a known class and a cell static property (M7); static local, bag / union-receiver stores stay emitter boxes |
| element / literal entry | `emitStoreElement`, `emitStoreElemValue`, `emitArrayLitValue` (2), `hmapSet` (2), `emitArraySpreadUnified`, `rebuildEnumOrdinals` | yes (+ `retainCellPayload`) | **materialized** (M7): element store into a cell base / cell-element array, cell-literal entry; spread stays an emitter box |
| call argument into a cell param | `closureArgRepr` (2), `emitDynFnCall` (4), `dynfThunk`, `dynfSpreadThunk`, `emitDynfTablePath`, `emitDynfSpreadTablePath`, `emitDynClosureSpreadBody` (2), `emitClosureStructInvoke`, `emitErasedInvokeShared`, `emitSpreadFill` (3), `emitArgPack` (2), `emitParamDefault`, `boxOmittedDefault`, `emitNewObj`, `emitStaticCallInner`, `emitMethodCallInnerBody` (2), `emitDynMethodDispatch`, `emitDynMethodInlineFallback` (2), `emitMixedMagicCall` (3), `dynamicMethod*Helper` (2), `vdArmArgs*` (3), `vdArmPackVariadic`, `newDynChainIr`, `emitCloneOfClass`, `emitDynPropDispatch` | yes | next (several are emitter-built thunks with no MIR node: they stay emitter boxes) |
| by-ref / reference boxes | `emitByRefCellBox` (2), `emitByRefCellBoxArg`, `emitByRefCellRebox` (2), `emitDynByRefRebox`, `emitDynByRefValueArg`, `emitRefValueSlot`, `emitRefCell`, `byRefAddrOf`, `boxRefCellParamIr` | yes | with references.md |
| control-flow join arms | `emitTernary` (3), `emitMatch` (2), `emitSwitch` | yes | **materialized** (M7): full-ternary arms, match expression arms (`?:` keeps its condition raw; block / throw arms untouched) |
| explicit already | `biToCell` (`__mir_to_cell($x)`, a call node; Ownership looks through it) | — | could become `Box_` |
| boxing primitives | `boxToCell` / `boxToCellShallow` themselves, closures `f` / `g` / `m` / `mk` inside emitter helpers | — | n/a |

Not done in this pass: the other site classes. Each needs its consumer's type-directed reads
(guards, messages, `selfDrop`, arm normalization) to look under the `Box_`. The IR comparison is the
gate for that work. No site hit the stop rule (a box the old code leaked or handled twice). The
count-0 element-read box (§4 item 4) is still minted and released by `__mir_cell_float_free`.

## Slices C1–C4: as built (2026-11-17, branch spike/native-cells)

Code: `Native\LowerCells` (trait of `Lower`: the one boxing door `boxNode` / `cellOf`, operands, the inline fast
paths, sinks, comparisons, typed boundaries, element / slot word and read), `Native\CellRuntime` (the helpers,
generated as LIR on demand), `Native\CellVerify` (after Lower, before Optimize, from `Program::build`),
`LirFunc::$cellVregs`. Edits elsewhere are local: dispatch lines in `Lower`, `argVals` / `releaseArgs` / property
slot in `LowerObjects`, `slotWord` / `fromWord` / CELL hint / foreach in `LowerArrays`, the CELL arms of the
array dtor / element rc walk and the key canonicalisation in `ArrayRuntime`, `Runtime::$raiseSyms` /
`$raisedClasses` / `$needsCname`. No shared-MIR file changed (no LLVM IR identity run was needed); the slices only
READ `Box_`, `Type::$numericAtoms` and the `Ownership` predicates.

| slice | status | commit | tests (`tests/native/cases`) |
|---|---|---|---|
| C1 numeric cells | done: kind `c` for params / returns / locals / call results / ternary arms; `Box_` lowered by `boxNode`; inline `+ - *` of two inline ints (§2.4, mul via `smulh`); `__nrt_arith` (int / float / null / bool / string operands, overflow → float, BIGINT past 48 bits) and its lean twin `__nrt_arith_n` (picked when both operands' numeric atoms are int\|float: no null / bool / string arms, never raises, so no `chkexc`); `-x` as `x * -1`; `/` and `%` with a cell operand; echo / concat; `cell_retain` / `cell_drop` with the BIGINT arm; `key_cell_at` boxes a BIGINT instead of trapping; `CellVerify` | `faf3f771` | `cell_num_arith`, `cell_num_overflow`, `cell_num_null_bool`, `cell_num_loop`, `cell_echo`, `leak_cell_bigint` |
| C2 strings, casts, comparisons, boundaries | done: string payloads boxed by pointer (borrowed, co-owned by an owning slot); `__nrt_str_num` (php 8 numeric strings: whitespace, sign, fraction, exponent; integer text past int64 and every fraction through libc `strtod` over the validated prefix, so hex / inf / nan never parse); `(int) (float) (bool) (string)`; truthiness (inline for an inline INT); `== === <=> < <= > >=` by `EQ` / `SAME` / `CMP` (zend_compare's table: bool / null by truthiness, null vs string as "", numeric strings numerically, number vs non-numeric string by the number's text, NaN uncomparable even against a string) with an inline two-ints arm; `=== null` inline; `<=>` node (also for typed int / float); cell → int / float / bool / string params and returns with php's coercive values (#721 float 2.0 → 2, #722 int 2 → true, a fractional float truncates, out-of-range / NaN floats and null refused) | `eaaa4999` | `cell_truthy_cast`, `cell_cmp`, `cell_str_ops`, `cell_params`, `leak_cell_str` |
| C3 TypeError raising | done: helpers raise real Throwables (`raise` in CellRuntime: `nrt_new_<id>(msg)`, `setexc`, propagate `ret`; `Runtime::mayThrow` sees the `setexc`, `Lower::call` checks): `Unsupported operand types: L op R` from the runtime tags (class names through `nrt_cname`, #723), `A non-numeric value encountered` for a leading-numeric string (#725), `Array to string conversion` for echo / concat / interpolation / `(string)` of an array cell or a typed array (#726), `Modulo by zero` / `Division by zero`, boundary TypeErrors `f(): Argument #1 ($x) must be of type int, string given, called in F on line N` / `f(): Return value must be of type int, string returned`, `Object of class C could not be converted to string` (Error) | `eaaa4999` | `cell_arith_typeerror`, `cell_warn_throws` (hand-written expected), `leak_cell_exc` (hand-written) |
| C4 containers and heap atoms | done: `vec[cell]` / `assoc[…, cell]` literals, element reads (ONE read path `cellElemRead`, a borrow; co-owned into a local by the plan), element writes (ONE write path `cellElemWord`: box + co-own; the displaced cell dropped by `elemSlotDropFlavor` = `cell`), foreach values, hint CELL stamped, the array dtor and copy walk drop / retain CELL elements by tag; general cell keys (INT, BIGINT, string, bool, float truncated, null → ""); array atoms (payload 0 = native empty array, lead decision 2) and object atoms in cells with their drop arms; boxed cell properties (`cellPropBoxed`: read, store + co-own + drop of the old cell, class drop fn); `is_int` … `is_array` / `get_class` as native builtins | `3fbdebf0` | `cell_containers`, `leak_cell_elems` |

All 81 `tests/native` cases pass with `run.sh`, `--asm` and `NBE_EH_ASSERT=1`; the unit tools pass unchanged.

**Leak checks** (the `memory_get_peak_usage` idiom, all flat): `leak_cell_bigint` (200k iterations of BIGINT temps,
overwritten locals, returns, discarded results), `leak_cell_str` (200k string cells: aliases, concat parts, casts,
discarded results), `leak_cell_elems` (200k × cell vectors / assocs holding strings, BIGINTs, nested arrays and
objects, element overwrites, a COW copy, a cell property overwritten with a string, a BIGINT and an array),
`leak_cell_exc` (40k × three caught helper raises).

**Deviations from the design, and why.**
- Raises inside helpers: `Runtime::$raiseSyms` (class → `nrt_new_<id>`, set by `useExceptions` for TypeError,
  DivisionByZeroError, Error) and `$raisedClasses` (what a generated helper raises) — `raiseFunctions` emits those
  constructors too. `Lower::reachable` compiles the three constructors for any node with a cell value or operand
  (`cellRaiseClasses`, a superset), and `Program::build` generates the reached helpers before `raiseFunctions`.
- MIR types `cell * float` (and the `?float` entry coercion) as `float`: such a node runs the cell helper and reads
  the fresh cell back with `(float)` / `(int)`, then drops it (`typedResult`). A float-returning helper variant is a
  C6 item.
- An array / object operand of a helper is boxed by pointer (a borrow), not passed raw; a fresh one is released
  after the call (`operand`'s holder vreg).
- TypeCheck's `(string)` cast (keepNull) of a cell bound to a `string` parameter is peeled: `ARG_STR` does that
  conversion with php's message (`peelArgCast`).
- `noToString`: a cell's string form does not dispatch `__toString` (object helpers raise php's Error), so a program
  with a user class that has `__toString` is refused when it stringifies a cell — refused, never wrong output.
- Float boxing is the helper `__nrt_box_f` (no inline sequence), and there is no inline float fast path: both C6.
- No LIR-interpreter unit test of the fast paths (`native_lir_test` unchanged): `cell_num_overflow` covers the 2^47
  and 2^63 edges end to end.

**Ceilings** (`ponytail:` in code where it applies): `array + array` (the union) traps; two distinct arrays under
`==` / `===` / ordering trap (element-wise comparison not implemented), as do two distinct objects under ordering and
an object against a string; static properties of cell type, `?:` on cells, `??` on a cell element, `++` / `--` on a
cell (C7), element reads / writes on a cell-typed base (erased arrays), a local shared between a cell foreach and a
string / array foreach, REF cells (references step 7) are refused; a boundary TypeError from a method call has no
`called in` suffix (its line is not threaded through `callMethod`); BIGINT boxes inside an arena-allocated literal
are not freed (arena arrays are never released).

**Measured** (2026-11-17, Apple M-series, `uptime` load average 50–53 throughout, so rough; best of 3 wall). Native
= this tree's `bin/manticore compile --backend=native`; -O2 = the main checkout's `bin/manticore compile -O2` (read only).

| bench | native | -O2 |
|---|---|---|
| mixed-typed array sum: 20k × foreach over a 1000-element `vec[cell]` (int, float, `"7"`, `true`) into a numeric cell | 0.32 s | 0.41 s |
| numeric-string parsing: 5M × `$t = $t + $s[$i]` over `string[]` (`"693"`, `" 4.25"`, `"5e1"`) into an int\|float cell | 0.13 s | 0.15 s |
| int\|float accumulators: 30M × `$a = $a + step($i)` (int, every 8th a float) and an int-only twin | 0.35 s | 0.26 s |

Reading: the two loops whose operands are mostly ints or strings are ahead of -O2 (inline two-int arm, numeric-string
scan without libc for integer text). The accumulator is 35% behind: its float iterations pay `step`'s `__nrt_box_f`
call and an `__nrt_arith_n` call (no inline float arm) — the C6 float fast path and inline float box close it.

**LLVM-path bugs seen while diffing these cases through the LLVM backend** (reported, not fixed; besides the known
#721–#726): `/` and `%` with a non-numeric string, array or object cell operand return a number instead of php's
TypeError; `4 % $c` with a float cell 1.5 raises "Modulo by zero" (the float's bits read as int 0); `-"abc"` and
`-$obj` on a cell return garbage; a fractional float cell into an `int` param (2.9 → 562949953421310), `1e30` and
`"5 apples"` into an `int` param are accepted with garbage values; an `int` function returning a float cell 2.0
returns 0 (#721's return twin).
## M1 cell closure: as built (2026-11-17, branch spike/native-m1)

No shared-MIR file changed (nothing to diff against the LLVM IR): every slice lives in `Native\LowerCells`,
`CellRuntime`, `ArrayRuntime`, `LowerArrays`, `LowerObjects`, `LowerRefs` and four lines of `Lower` / `Program` /
`Runtime`. Tests: `tests/native/cases` (each with php's output, except the two marked hand-written); the Zend-hosted
loop (`MANTICORE_PRELUDE=… php nat.php`: lower_module + `Program::build` + the Mach-O writer, 0.7 s a case) ran
them all between slices.

| slice | what | tests |
|---|---|---|
| C7 `++` / `--` | inline INT arm (48-bit fit), else `__nrt_cell_incdec(c, dec)`: int / BIGINT overflow to float, float ±1, null (`++` 1, `--` stays null), bool unchanged, numeric string as its number (`"5"` → 6, `"1e2"` → 101.0), any other string alphanumerically (`"Az"` → `"Ba"`, `"zz"` → `"aaa"`, `"9z"` → `"10a"`, `""` → `"1"`), `--` leaves a non-numeric string (`""` → -1); array / object raise `Cannot increment\|decrement array\|Foo` (TypeError) | `cell_incdec`, `leak_cell_incdec` |
| `?:`, `??`, isset | `cellElvis` (the condition value is the first arm, evaluated once; the else arm drops what it owned), `cellCoalesce` (cell left: `!== null`; `$arr[$k]` left: one `lookup` probe, missing key is no read, a null cell element counts as unset); `isset($cell)` and `isset($arr[$k])` over cell elements test non-null | `cell_cond`, `leak_cell_cond` |
| cell static props / static locals | static property slot of kind `c` in `__DATA,__data`: default words null / bool / int / float / empty array verbatim, the front end's `__mir_to_cell(const)` wrapper and its boxed-null `int_const` understood; a string default is a tagged pointer, which a data reloc cannot carry (chained fixups keep 8 high bits), so `Lower::staticInits` prepends the store to `__main`. Static locals / `global` of cell type ride the module-cell box (no drop walk needed); frame boxes and by-ref params of a cell stay refused (references step 7) | `cell_static_prop`, `cell_static_local`, `leak_cell_static_prop` |
| C6 inline float | `fastNumArith`: two inline INTs → op + fit test (as before); otherwise each operand is an inline INT (`i2f`) or a plain finite double (exponent field != 0x7FF rules out INF, NaN, boxed denormals and every tag in one test), one fp op, and the result IS its cell word unless its top 16 bits are 0 (cold → helper). `boxFloat` inline (NaN / denormal cold); float constants are encoded words (`CellRuntime::floatWord`). `cellRc`: retain / drop of a cell is one unsigned compare against the PTR header, the helper only in a cold block (it was two calls per iteration). `CellVerify` admits `fbits` as a producer (a plain double's bits are its cell) | the cell suite, `cell_union_overflow` |
| C5 overflow | cells already promote int overflow to float and narrow at the boundary with php's TypeError; `cell_union_overflow` pins `+ - * -x ++ --` over `int\|float` at the 2^47 / 2^63 edges and `int` / `float` returns of cells. Front end vs native: a loop-carried `$s = $s + C` returned as `int\|float` is narrowed to `int`, and a `++` on an `int\|float` param is typed int: LLVM throws `ArithmeticError`, php yields a float (#744, #745, repros in `tests/aot/repro/wrong`); native throws like LLVM there (typed-int overflow check, below) — the fix belongs to the front end (keep the union) | `cell_union_overflow` |
| array `+`, `==`, `===`, `<=>` | `__nrt_a_union(l, r)` (copy of `l`, then the keys of `r` it lacks; operands and result must share ONE element type: a mixed-shape union is refused) and `__nrt_a_cmp(l, r, mode)` (count first; `==` / `<=>` look each key of `l` up in `r`, `===` walks both in order with identical keys; elements go through `CellRuntime::EQ / SAME / CMP` by each array's hint, nested arrays recurse). Typed arrays (`Lower::cmp`, `spaceship`) used to compare POINTERS silently; cells reach the same helper from `same` / `numNum` | `array_union_cmp`, `leak_array_union_cmp` |
| objects | `__toString` of object cells (echo, concat, interpolation, `(string)`, a `string` param, `==` / `<=>` against a string): `nrt_tostr(obj)`, a class-id chain over the instantiated classes whose user `__toString` is reachable (`ClassTable::userToString`; the prelude Throwables' stays uncompiled), exceptions propagate (`chkexc` in the helpers; `Runtime::mayThrow` knows `TOSTR`); typed objects echo / concat through the same door. `==` / ordering of two objects: `nrt_ocmp(a, b, mode)` property by property in declaration order, same class only (different classes: unequal, uncomparable), identity short-circuit, enum cases by identity; typed `$a == $b` / `<` of objects and string against string / object go through it | `cell_tostring`, `object_compare`, `leak_cell_tostring` |
| cell-typed array base | `ELEM(c, key, mode)`: the element of the array in a cell as a BORROWED cell (boxed by the array's hint), `MISSING` (all ones, no cell has it) for an absent key → `OutOfBoundsException`; probes (`??`, isset) never raise; a string base with an int / cell key answers its byte (immortal one-byte strings in `nrt_chars`); another base raises `TypeError: Trying to access array offset on value of type T`. Writes (`cellStoreElement`, an owned cell local only): key and value first, `SEP(c)` gives the array unique and cell-hinted (`cellify` re-boxes a typed array, `COW` copies a shared one, null / false autovivify, any other scalar raises `Error: Cannot use a scalar value as an array`), the store goes in, the local is the array again | `cell_base_access`, `cell_base_warn_throws` (hand-written), `leak_cell_base` |
| "called in F on line N" | `callMethod` / `dispatch` / `staticCall` pass `Node::$line`; method boundary TypeErrors name `Class::method()` (the longest class prefix of the function name) and number the parameter without `$this` | `cell_method_called_in` |
| BIGINT in arena literals | not reproducible: `InferAllocKind::isDefinitelyHeapArray` keeps every cell-element array on the heap (rc, dropped with its elements), so no BIGINT box sits in an arena literal; `leak_cell_bigint_literal` pins it flat | `leak_cell_bigint_literal` |

**Measured** (2026-11-17, load average 13-21, best of 3 wall, this tree vs the main checkout's `-O2`): the
int|float accumulator (30M × `$a = $a + step($i)`): native 0.14 s (was 0.34 s) against -O2 0.24 s.

**Deviations and ceilings.**
- `++` / `--`: the plan excludes a stepped local from ownership, so the fresh +1 a string step or a BIGINT result
  carries is never dropped (LLVM parity). int / float / null / bool / numeric-string steps own nothing and are flat.
- Typed `int` `+ - *`, `-x`, `++` / `--` and `abs` now throw LLVM's `ArithmeticError: Integer overflow` (see "Typed-int overflow" below); php's float promotion is still the front end's (#744, #745).
- Array union of different element shapes (a typed left, a differently typed right: the front end's cell result)
  is refused; arrays with object elements trap in compare (objects are not array elements yet).
- Object against int / float (`$o == 1`): php casts with a notice; native keeps answering "not equal" / "greater".
- A boundary TypeError raised through a multi-target dispatch names the FIRST candidate's method (the conversion
  runs at the call site); with one target it is php's text.
- Cell base: a BIGINT element read out of a typed int array boxes a fresh box nobody drops; a string base write, an
  `ArrayAccess` object, nested `$m[0][1] = v`, a write through a borrowed cell, a fresh cell temp as read base are
  refused or raise (`Error`). `foreach` over a cell is still refused. OOB string offsets report
  `Undefined array key N`, not php's `Uninitialized string offset N`.
- Typed `$a[$k] ?? d` with a `string` result and `??` over objects are still refused (only cell results are new).
- Static locals / `global` of cell type are module cells only; a frame box of a cell (by-ref param, `=&` between
  cell locals) is references step 7 / M6.

### Typed-int overflow (follow-up to M1)

Native matches the LLVM path (`emitCheckedInt`): int `+ - *`, unary minus, `++` / `--` (statement, expression, by-ref)
and `abs(PHP_INT_MIN)` raise `ArithmeticError: Integer overflow` (`intdiv` / `<<` already mirrored). New LIR terminator
`ovf` (sym add|sub|mul, dst = wrapped result, t1 overflow / t2 continue): `adds` / `subs` + `b.vs`, mul `smulh` against
`asr #63` of the low word; the raise block is cold. A float sink (`asF` of an int `+ - *`: float param / return / cast /
float arithmetic operand) recomputes in double on overflow, exact `scvtf` otherwise, as `emitNodeFloatSink`. A counting
loop `for (..; $i < N; $i++)` (`<=` a constant below PHP_INT_MAX, `$i > N; $i--`) whose body never stores `$i` keeps a
plain add step. In a destructor an overflow traps (the dtor bracket is exceptions step 8). Test `int_overflow_checked`
(expected = the LLVM binary's output). Cost on scalar loops, best of 4 under load 14-25: 300M × `s += (i*3-1) % 7`
0.23 → 0.27 s, collatz to 2M 0.53 → 0.57 s, fib(38) + sieve 20M 0.51 → 0.52 s. The `++` / `--` leak on a fresh string or
BIGINT is the shared plan excluding stepped locals (`OwnershipFlow`), filed as #747.
## M7 sink boxes: as built (2026-11-18, branch spike/native-m7)

Seven sink classes now carry an explicit `Box_`: return from a cell function, store into a declared cell property,
store into a cell static property, element store into a cell base / cell-element array, entry of a cell-element
literal, arm of a cell ternary, expression arm of a cell match.

- **Placement.** `MaterializeBoxes::sinks($fn, $classes)`, called by `OwnershipFlow::markBoxBack` once the flow is
  done (the numeric operand boxes stay in `MaterializeBoxes::run`, before InsertMemoryOps). A sink box changes no
  local's ownership, only how the sink takes the value, so it is placed after the flow: earlier, every producer
  test of the flow would have to look through it. Not boxed: literals (they box to a constant word), cell or
  erased values, closures, references (`ref_cell` / `ref_addr` / `ref_alias` / `ref_bind` rebind the slot).
- **Plan.** `Box_::$retain` (appended field): the rc flavor (`Ownership::storeRetainFlavor`) with which a sink that
  keeps the cell co-owns a borrowed payload, `''` for a fresh +1, a scalar, a local a return moves
  (`returnRetain` != `RET_CELL_PAYLOAD`), or an arm of a conditional that is no owned temp (`condOwnedTemp`).
  `Box_::$owned` (int → BIGINT mint) is unchanged. Dump: `box.own.retain=str %3`.
- **Native.** `cellReturn`, `cellElemWord` (property, static, element, literal slots) and `cellArmOf` / `cellArm`
  execute the planned retain (`retainFlavor`) instead of re-deriving it from `cellCoOwn` / `cellFresh`.
  `assignResult`, the typed static / property store arms and the element store's float result read the typed
  value under the box (`under`). An unboxed typed value (a callable return `eraseCallables` turns into a cell
  after the plan, a native-synthesized literal) still takes the old path.
- **LLVM.** Byte-identical: each sink boxes by its own representation (a `vec[int]` rebuilt into cells on return,
  a flat box in a property / static slot), so `visitReturn` / `visitStoreProperty` / `visitStoreStaticProp` /
  `visitStoreElement` / `visitArrayLit` / `visitTernary` / `visitMatch` unwrap the box for the emitter and restore
  it. Predicates that read a sink's value before it is visited look under the box: `CondOwn::arms`,
  `NothrowSummary::releasedType`, the `is_callable([$recv, 'm'])` fold. The LLVM sinks still decide their retain
  with emitter-only inputs (`isPreEvaluated`, `erasedCond`, `refLocals` / `globalBacked` for a moved local), so
  they do not read `$retain` yet; moving those inputs into the plan is the step that lets them.
- **Evidence.** `dump-llvm-mir` md5 of all 2896 `tests/aot` cases, base compiler (0c470e0df) vs each commit: 0
  differences. Test `tests/native` `leak_box_sinks` (borrowed / fresh string, array, object payloads through every
  class, 200k iterations flat).

Not done (each stays an emitter box, natively boxed by `boxNode` with the old rules): call argument into a cell
parameter (needs the callee's signature in MIR across function / static / method / constructor / closure calls,
and a third planned fact, the release of a fresh payload after a borrowing callee; the closure call paths are
M5b's files), local box-back (its ownership is already planned by `StoreLocal::$boxBack`; a box there changes the
value type both backends' local-slot scans read), by-ref / reference boxes (M6), generator / closure-ABI / hook
returns and static locals, the read-only helper operands.
