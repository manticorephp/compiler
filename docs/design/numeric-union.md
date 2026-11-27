# The unboxed `int|float` (numeric union)

Status: implemented on both backends (spike/native-num, 2026-11-27). Results: `docs/design/native/stdlib.md` §50.
Code: `EmitLlvmNum` (LLVM), `Compile\Native\LowerNum` + `Thread` (native), `Compile\Mir\NumLocals` (shared),
`Type::isNumUnion` / `isNumPure`.

## Problem

php's `int / int` is an int when the quotient is exact, else a float (#828). The front end types it
`Type::numericCell(NUM_INT | NUM_FLOAT)` — the same type `abs`, `**` and every `+ - *` over such a value carry. Until
now that type meant a NaN-boxed **cell**: every result was boxed (`__manticore_box_int` / `box_float`, a counted
BIGINT heap box past 48 bits), every following operator went through the tagged helpers (`__manticore_tagged_add`,
`tagged_to_double`, CellRuntime `ARITH` / `TO_FLOAT`), and each fresh temp was dropped. A division loop ran ~12×
slower on LLVM and ~5× natively; spectralnorm's `1.0 / ($n*($n+1)/2 + $i + 1)` tripled.

## The type is not a cell

`int|float` is a well-understood type: two numeric atoms, no null, no string, no pointer, nothing counted. It does
not need a cell header or the cell tag space. Its value is

    payload : 64 bits   the int, or the double's bits
    subtype :  1 bit    0 = int, 1 = float

The MIR type stays `numericCell(NUM_INT|NUM_FLOAT)` (exactly those two atoms: `?int`, `int|bool` and the closure
`cell + cell` are NOT this type). The representation is the backends' choice; MIR, inference and the memory ABI do
not change.

## Narrow first, carry the bit only where paths join

Where the subtype is statically known, it is not carried at all. After `__mc_int_div`'s exactness branch, the exact
path continues as a plain int and the inexact path as a plain float; `+ $i` on the int path is a checked int add whose
overflow re-enters the float path. The bit materialises only at a join where both paths meet and the subtype is
genuinely unknown, as a phi of two constants.

- **LLVM**: a pair of SSA values (`i64` payload, `i1` bit), the join a pair of phis
  (`EmitLlvmNum`). The bit of a producer is `phi i1 [false, %int], [true, %float]` and the next operator branches on it,
  so LLVM's jump threading clones each predecessor path into the matching arm: the versioning falls out of the
  optimizer, no code duplication in the emitter. A constant bit (an `int` or `float` operand) folds the arm away at
  emission.
- **Native** (`LowerNum`): a numeric expression lowers to up to two ARMS — an int arm (a block entered with the int
  in a vreg) and a float arm (a block entered with the double in an fvreg). An operator continues each arm on its own
  (the int arm's overflow branches into the result's float arm), so no bit exists on a path that knows its subtype.
  Two arms meet in a (payload, bit) pair only where an operand must be read again from both (the left side of a
  binary operator before its right side runs, a local). A typed `int` / `float` operand is a single arm in the open
  current block, so a constant stays a constant (a `/ 2` strength-reduces). The LIR pass `Thread` (constant-condition
  jump threading: a predecessor that set the tested vreg by a `const` branches straight to the target) removes the
  re-test of a bit right after the join that set it — the native twin of LLVM's jump threading.

A float-only consumer (`$s += $q`, `1.0 / $q`, a `float` parameter) converts: the int arm `sitofp`s / `i2f`s, the
float arm reinterprets the bits — one select, no helper.

## Operators

Over two pairs `(lp, lb)`, `(rp, rb)`:

- `+ - *`: if `lb | rb` → float op on both converted; else the overflow-checked int op, the overflow edge into the
  float arm (php's promotion). Unary `-x` is `x * -1` (an int `PHP_INT_MIN` promotes; a float `0.0` becomes `-0.0`,
  which `0 - x` got wrong).
- `/`: a zero divisor (int 0, float ±0.0) throws `DivisionByZeroError`; two ints: `b == -1` negates
  (`PHP_INT_MIN / -1` goes to the float arm), else `sdiv` + exactness `q * b == a`, inexact into the float arm;
  anything else `fdiv`. So `($a / $b) / 2` is now `int(4)` for 16 / 2 / 2, as php.
- compare: both ints → integer compare; else both converted to double (php 8 compares int with float as doubles);
  `===` also wants the same subtype.
- `abs`: an int's absolute value (`abs(PHP_INT_MIN)` is the float 2^63), a float's sign bit cleared.
- front end: `int|float / int` (and the other mixes where both sides may be an int) is typed `int|float`, not float,
  so `(16 / 2) / 2` is `int(4)` as php; `abs(int|float)` is `int|float`. `MaterializeBoxes` no longer boxes the
  operands of an `int|float` operator whose operands are all int / float / int|float.

## Locals

`Compile\Mir\NumLocals` picks, per function, the locals both backends keep as a pair: every read is typed exactly
`int|float` and consumed by a numeric operator (`+ - * /`, unary `-`, `abs`, a compare) over int / float /
int|float operands; every store is a statement whose value is int, float or int|float; nothing else names the local
(`++`, `foreach`, `catch`, `static`, `global`, a by-ref, a closure capture, `compact` / `extract`, or an
argument all read it as a cell, and disqualify it; a by-value return from a cell-typed function boxes the pair, a fresh
value it hands over with no retain). A loop accumulator whose entry is an int (or float) and whose body makes it
`int|float` is typed `int|float` by the loop merge (`InferTypes::loopMerge`), not a plain cell. Parameters and generator
bodies keep their cells. The ownership
plan's ops on such a local (`own_local`, `drop`, `own_retain`) are skipped: a pair owns nothing.

- LLVM: two allocas (`i64` payload, `i1` bit) made on first use and hoisted to the entry; mem2reg makes them SSA.
- Native: local kind `'n'`: the int in the local's vreg, the double in an fvreg of its own, the bit in a third vreg,
  all zero at entry (a double never crosses to a general register on the loop-carried chain). A division tree under a
  float consumer is computed in doubles behind one leaf range test (`LowerNum::numFast`, stdlib.md §52).

## Where it boxes

A cell is built only when the value leaves for a slot that is genuinely a cell: a local that escapes (above), a
property, an array element of mixed type, a `mixed` / `int|float` parameter, a return of a cell-typed function,
`var_dump` and friends. Boxing branches on the bit (`box_int`, which may make a counted BIGINT, or `box_float`). The reverse
(a cell read where a pair is wanted) splits on the tag: a word at or below `CELL_TAGGED_MIN` is a double (denormal tag
decoded), anything else an int (inline or BIGINT); a fresh temp is released after the read.

No ownership: a pair holds no pointer. The BIGINT box exists only inside a cell.

## Calling convention

Internal functions keep their current ABI: an `int|float` parameter or return is a cell at the call boundary (box at
the call, split in the callee). Both backends could pass the pair in two registers, but that changes every signature
table (`.sig`, shared generics' part keys, the native ABI doc) for a gain only where a numeric-union value crosses a
call in a hot loop; the producers that matter (`/`, `**`, `abs`, `array_sum`) are inline. Revisit when a profile
shows a boundary.

## Not touched

Operator overloading (`ResolveOverloads`, `BcMath\Number`, `__operator` hooks) types its nodes as objects, never as
the numeric union, so it never takes this path. Strings, bools and null in arithmetic keep the tagged helpers — the
path is taken only when both operands are statically int, float or exactly `int|float`.
