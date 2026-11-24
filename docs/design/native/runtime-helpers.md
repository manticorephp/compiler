# Native backend: writing a runtime helper with `LirBuilder`

Hand-writing guide, part 2 of 5 ([backend.md](backend.md) index). Op semantics: [lir.md](lir.md). Registers, frames and memory
layouts: [abi.md](abi.md). Cited `file:line` refer to `src/Compile/Native/`.

A *runtime helper* is a function the native backend generates **as LIR** (never as LLVM, never from a prebuilt object): string
alloc / refcount, array, cell, object, reference, float formatting, the stdout buffer, the uncaught handler. It is built once per
program, on demand, by a `Native\*Runtime` class, goes through the same `EhVerify` / `Inline` / `Optimize` / `RangeScan` / `Isel`
as user code, and is linked as an ordinary global symbol. Only libc is called out to (`malloc calloc realloc free memcpy memset
memcmp write dprintf snprintf exit getrusage`, plus FFI symbols from user code).

## 1. Where helpers live

| class | symbols it owns (`owns()`) | notes |
|---|---|---|
| `Runtime` (`Runtime.php`) | `__nrt_str_*`, `__nrt_concat*`, `__nrt_itoa*`, `__nrt_out*`, `__nrt_flush`, arena `__nrt_arena_*`, `__nrt_uncaught`, `__nrt_xh_*`, `__nrt_peak`, ... | the dispatcher: `Runtime::gen` (`Runtime.php:219`) |
| `FloatRuntime` | `__nrt_ftoa_buf`, `__nrt_dtoa14`, `__nrt_dtoa_slow`, `__nrt_big_*` | float to text, php's precision-14 |
| `CellRuntime` | `__nrt_cell_*`, `__nrt_box_*`, `__nrt_arith*`, `__nrt_str_num`, ... | `CellRuntime::owns`, `CellRuntime.php:96` |
| `ObjectRuntime` | `__nrt_obj_*`, `__nrt_onew<w>`, `__nrt_pool_*`, `__nrt_dtor_*`, `__nrt_exc_merge`, `__nrt_bt_capture`, `__nrt_cid_in`, `__nrt_find` | `ObjectRuntime.php:67` |
| `StdRuntime` | `__nrt_x_*` | std string / format helpers |
| `RefRuntime` | `__nrt_ref_*`, `__nrt_a_ref_slot*` | reference boxes |
| `ArrayRuntime` | everything else, the `else` branch of `Runtime::gen` | an unowned `__nrt_` name ends in `LogicException('native runtime: no array helper X')` (`ArrayRuntime.php:205`) |

Names: `__nrt_` is the helper namespace. `nrt_` (no leading underscores) names **data** (`nrt_obuf`, `nrt_oh`, `nrt_cl_<hex>` literals)
and functions the *lowerer* generates (`nrt_new_<id>`, `nrt_drop_<id>`, `nrt_cname`, `nrt_tostr`, `nrt_ocmp`). `php_<mangled>` is user code.
The prefix matters: reachability, the may-throw analysis, inlining and `EhVerify::tolerate` all test `str_starts_with(..., '__nrt_')`.

## 2. The `LirBuilder` API

`new LirBuilder($symbol)` creates the function and its entry block (`LirBuilder.php:13-18`); the result is `$b->f`. State: `$b->f`
(the `LirFunc`), `$b->cur` (the block being filled).

| method | emits / returns | notes |
|---|---|---|
| `param()` / `fparam()` | `param` op; fresh gpr / fpr vreg | separate counters: the n-th `param()` is integer param n, the n-th `fparam()` is float param n (`LirBuilder.php:25-37`). Emit them first |
| `k($v)` | `const`; fresh vreg | any 64-bit value; **a new `const` per call**, so keep the vreg if you reuse it |
| `op($op, $a, $b, $into = -1)` | 3-address op over two gpr vregs; fresh gpr vreg, or `$into` | `add sub mul and orr eor div mod shl sar shr smulh umulh` ... **always allocates a gpr dst**: for a float result build the op yourself (below) |
| `addi($a, $k, $into = -1)` | `addi` for `$k >= 0`, `subi` for `$k < 0` | any `$k`: Isel materializes what one instruction cannot hold (arm64 through `x8`) |
| `mov($into, $v)` | `mov` | the way to assign a mutable vreg |
| `ld($base, $off)` / `st($v, $base, $off)` | `ld` / `st` | `ld` is **not** pure-marked: use `emit(new LirOp('ldh', ...))` for an immutable header word |
| `ldb($base)` / `stb($v, $base)` | byte load (zero-extended) / store | **no offset**: add it to the base first |
| `adr($sym, $add = 0)` | `adr` | data or function symbol; `$add` must be >= 0 (a negative addend is dropped) |
| `call($sym, $args, $result = true, $variadicFrom = -1)` | `call`; fresh vreg or -1 | `$variadicFrom >= 0` sets `imm` and `hasImm`. A float-returning callee needs a float dst: build the op yourself |
| `callInt32($sym, $args)` | `call` + `lsli 32` + `asri 32` | for C functions that return `int` (section 8) |
| `block()` | a fresh `LirBlock` (id allocated, **not placed**) | |
| `at($b)` | place `$b` next in layout and make it current; **if the current block is not terminated, a `br $b` is inserted** | a placed-twice or never-placed block is a bug (`lir.md` invariant 2) |
| `br($b)` | `br` | |
| `cbr($cond, $a, $b, $imm, $t, $f)` | `cbr` | `$imm` true: `$b` is a constant; outside 0..4095 the builder puts it in a `const` vreg itself |
| `ret($v = -1)` | `ret` | |
| `chkexc($landing, $cont)` | `chkexc` terminator | |
| `setexc($v)` / `takeexc()` | `setexc` / `takeexc` | |
| `trap()` | `trap` | |
| `emit(LirOp)` | append any op | for everything the builder has no method for |

Ops with no method, built with `emit(new LirOp(...))` (the helpers keep tiny private wrappers; `CellRuntime::un` is the model,
`CellRuntime.php:145-150`):

```php
// shift / and-immediate / compare-to-bool / div with proven divisor / calli / floats
$b->emit(new LirOp('lsli', $d, [$a], 48));                        // CellRuntime::un($b, 'lsli', $a, 48)
$b->emit(new LirOp('div', $t, [$t, $ten], 1));                    // Runtime.php:  divisor 10, imm 1 = proven nonzero
$b->emit(new LirOp('cset', $r, [$x], 0, true, '', 'eq'));         // CellRuntime.php:1736
$b->emit(new LirOp('calli', -1, [$fn, $p], 0, false, $targets));  // ObjectRuntime::releaseSlow
$d = $b->f->newFvreg();
$b->emit(new LirOp('bitsf', $d, [$bits]));                        // CellRuntime::bitsF, CellRuntime.php:211
```

### 2.1 Idioms

A loop with a mutable counter (`Runtime::upper`, `Runtime.php:695`): the vreg is assigned in place.

```php
$i = $b->k(0);
$loop = $b->block(); $body = $b->block(); $done = $b->block();
$b->at($loop);
$b->cbr('ge', $i, $l, false, $done, $body);      // signed: i >= l
$b->at($body);
$c = $b->ldb($b->op('add', $s, $i));
...
$b->addi($i, 1, $i);                              // i += 1 into the same vreg
$b->br($loop);
$b->at($done);
```

A conditional value (a phi is a `mov` into a pre-declared vreg), `Runtime::lenOrZero` (`Runtime.php:488`):

```php
$d = $b->k(0);                                    // the join value, defined once up front
$has = $b->block(); $join = $b->block();
$b->cbr('ne', $s, 0, true, $has, $join);
$b->at($has);
$b->mov($d, $b->ld($s, MemoryAbi::STRING_LEN_OFFSET));
$b->at($join);                                    // `at` closes $has with `br $join`
return $d;
```

An immortal string literal for a message (`CellRuntime::lit`, `CellRuntime.php:233`): the data goes into `$rt->data`, the helper takes the
address **plus the header size** (the data pointer of a headered string):

```php
$sym = 'nrt_cl_' . \bin2hex($s);
$this->rt->data[$sym] = Runtime::literal($s);     // header (hash, cap, len, rc = -1) + bytes + NUL
return $b->adr($sym, self::HDR);                  // HDR = MemoryAbi::STRING_HEADER_SIZE
```

Zero-initialised writable state: `$this->rt->bss['nrt_name'] = $bytes;` (16-aligned zero fill), then `$b->adr('nrt_name')`.
Pointer-bearing read-only data and initialised writable data are `Lower`'s (`ptrData`, `rwData`, `relocs`), not the runtime's.

Cell predicates are the same compares: "is this word tagged" is an **unsigned** `hi` against `CELL_TAGGED_MIN` with the constant in a
register (`CellRuntime::isTagged`, `CellRuntime.php:188-191`); tag extraction is `lsri 48` + `and 15` (`CellRuntime::tag`).

## 3. Rules the passes impose on hand-written LIR

- Every block ends in one terminator; `at()` closes the previous block for you, `ret` / `trap` / `br` / `cbr` / `chkexc` close it for good
  (a block after a terminator is only reachable through a branch).
- Never branch to a block you did not place with `at()`.
- Keep a value that must survive a loop or a join in one vreg and assign it with `mov` / `$into`; pass it **through** blocks freely (no SSA).
- Immediates and offsets: any value is accepted for `addi`/`subi`, `andi`/`orri`/`eori`, compare immediates, `adr` addends and `ld`/`st`/`ldf`/`stf` offsets (Isel materializes what the instruction cannot encode); only shift amounts (`lsli`/`lsri`/`asri`, 0..63) are refused, on both targets, as an internal compiler error. Prefer the in-range forms in hot code: the fallback costs a temporary and an extra instruction. `ldb`/`stb` take no offset (add it to the base). Run a new helper through both targets (`--arch x86_64`).
- `andi`/`orri`/`eori` with a mask arm64 cannot encode fall back to a register; `and` with `k($mask)` is the usual form (`CellRuntime::payload`).
- Calls: at most 8 integer-class and 8 float-class register arguments (`lir.md` 2.5).
- A float vreg exists only from `newFvreg()` / `fparam()`; every op whose result is a double needs one as `dst` (use `emit`).
- Unsigned compares are `hi lo hs ls`; signed `gt lt ge le`. A float compare uses the NaN-false conditions only (`lir.md` 2.6).
- Nothing is inlined *into* a helper, but helpers are inlined into user code and into each other's callers: keep a small hot helper small
  (section 5) and never let a helper depend on being called out of line (it is also inlined into a `tools/native_*_test` program).
- The helper's state (`$rt->hasToString`, `dtorsThrow`, `raiseSyms`, `messageOffset`, `handlers`, `throwables`) is read when its body is
  **generated**, which happens the first time anyone asks: `Runtime::mayThrow` during lowering counts. State that is only set after
  lowering (`messageOffset`, `handlers`, `throwables`, set at `Program.php:77-79`) must not be read by a helper that lowering can reach.

## 4. Registration and reachability

A helper exists in a program only when something references it. There is no table to edit beyond the owning class:

1. In the owning `*Runtime`: add `public const NAME = '__nrt_...'`, make `owns()` answer true for it, and add the `gen()` branch that fills
   the `LirBuilder`. (For `Runtime` itself, add the branch in `Runtime::gen`, `Runtime.php:219`.)
2. Call it by name: `Lower::call($sym, $args, $kind)` (`Lower.php:676`) from lowering, or `$b->call(Name::CONST, ...)` from another helper.
3. `Lower::runtimeRoots` (`Lower.php:408`) collects every direct `call` op in the lowered functions whose `sym` starts with `__nrt_`, plus
   `Runtime::FLUSH`; `Runtime::functions` (`Runtime.php:111`) generates each root and walks **helper-to-helper** `call` ops with the same
   prefix, memoising in `Runtime::$made`. The result is appended to the program's LIR list in `Program::link` (`Program.php:97-100`).
   Consequences: a helper reached only through `adr`, a data relocation, or `calli` is **not** pulled in; and a helper that calls a
   non-`__nrt_` function does not pull that function in.
4. Three other routes exist for things that are not `__nrt_`:
   - lowerer-generated functions: `nrt_new_<id>` (when a helper sets `Runtime::$raisedClasses`, `LowerExceptions::raiseFunctions`,
     `LowerExceptions.php:498`), `nrt_drop_<id>` per class, and `nrt_cname` / `nrt_ocmp` / `nrt_tostr` behind `Runtime::$needsCname` /
     `$needsOcmp` / `$needsTostr` (`Program.php:50-68`);
   - `__nrt_uncaught` is added by `Program::link` only when some function contains `chkexc` / `setexc` or `NBE_EH_ASSERT=1`
     (`Program::raises`, `Program.php:249`);
   - data: whatever `gen()` writes to `$rt->data` / `$rt->bss` rides along (only when the helper is generated).
5. After optimization `Program::live` (`Program.php:200`) drops every function not reachable from `__main`, `__nrt_flush`,
   `__nrt_uncaught` and the data relocations, so a helper that was fully inlined everywhere costs no code.

## 5. Fast path / slow path

A helper that is *usually* a handful of instructions and *rarely* a long one (a refcount decrement that hits zero, a pool pop that
finds the list empty) is written as **two functions**: a small fast half the inliner copies into callers, and an out-of-line slow half
that stays a call. The existing pairs:

| fast half | slow half | trigger |
|---|---|---|
| `__nrt_obj_release` (`ObjectRuntime::release`, `ObjectRuntime.php:191`) | `__nrt_obj_release_slow` (`:208`) | rc word <= 0: drop fn, members, free |
| `__nrt_ref_rel*` (`RefRuntime::release`, `RefRuntime.php:86`) | `__nrt_ref_free*` (`:102`) | box rc reached 0 |
| `__nrt_a_release*` (`ArrayRuntime.php:338`) | `__nrt_a_dtor` (`ArrayRuntime::DTOR`, `:77`) | array rc <= 0 |
| `__nrt_onew<w>` (`ObjectRuntime::allocPooled`, `:250`) | `__nrt_pool_refill` (`REFILL`), `__nrt_pool_quar` (`QUAR`, `NBE_POOL_POISON`) | free list empty / poisoning |

Shape (`ObjectRuntime::release`, `ObjectRuntime.php:191-206`):

```php
$p = $b->param();
$this->nullRet($b, $p);                                   // null: return at once
$w = $b->addi($b->ld($p, MemoryAbi::OBJECT_RC_WORD_OFFSET), -1);
$b->st($w, $p, MemoryAbi::OBJECT_RC_WORD_OFFSET);
$dead = $b->block(); $live = $b->block();
$b->cbr('gt', $this->rcOf($b, $w), 0, true, $live, $dead);
$b->at($live); $b->ret();
$b->at($dead); $b->call(self::RELEASE_SLOW, [$p], false); $b->ret();
```

**There is no `_slow` naming rule.** The suffix is a convention only; the inliner recognises slow halves by an explicit predicate,
`Inline::outlined` (`Inline.php:180-184`): exactly `ObjectRuntime::RELEASE_SLOW`, `ArrayRuntime::DTOR`, `ObjectRuntime::REFILL`,
`ObjectRuntime::QUAR`, and any symbol starting with `RefRuntime::FREE` (`__nrt_ref_free`). `FloatRuntime::DTOA_SLOW` is named `_slow` but is
**not** in that list (it is simply too big to inline). A new slow half must be added to `outlined()` by hand.

What the inliner relies on:

1. **The cycle check ignores outlined callees** (`Inline::strong`, `Inline.php:100-104`). The slow half reaches every class's drop function
   by `calli`, and a drop function calls `release` again, so `release` -> `release_slow` -> drop fn -> `release` is a cycle. With the
   exemption `release` is not part of a recursive SCC and its fast half inlines; without it nothing in the object model would inline
   (`isRecursive` is the gate, `Inline.php:371-372`).
2. **A call to an outlined symbol is never inlined** (the same line): the slow half stays a call however small it looks.
3. **Size rule for the fast half.** A site is a candidate when `size - (2 + nargs) <= Inline::$always` (default 8), where `size` counts
   the callee's ops except `param`s and terminators, measured *after* the callee is optimized (`Inline.php:377`); or in a loop within the
   loop tiers (`16 * depth`, at most 48; a single-call-site tier up to 120, loops only). `ObjectRuntime::release` is 6 such ops
   (`ld addi st lsli asri call`), `RefRuntime::RETAIN` is 3. Keep a fast half under `8 + 2 + nargs` ops to be always-inlined.
4. **`fastPath()` overrides size** (`Inline.php:175-178`): a symbol starting with `ObjectRuntime::NEW_POOLED` (`__nrt_onew`) is inlined at
   every hot site whatever its size. A new always-inline fast half must be added there too.
5. **Hot sites only.** Calls in cold blocks (raise sites, pads) are never inlined, and functions not reachable from `__main` through hot
   blocks are not touched (`Inline::hotFns`). Put the unusual case in a block that contains `setexc` / `takeexc` or behind a `chkexc`
   landing and it is cold for free.
6. **Never inlined**: `php___main`, `__nrt_uncaught` (`Inline::NEVER`, `Inline.php:138`), self calls, recursive SCCs, variadic calls (`hasImm`),
   and any call in a caller whose growth would pass `min(3000, max(2*orig, orig+300))` or its own budget `orig + 0.4 * orig + 100` (a program-wide budget until the parallel inline loop, parallel.md §2).
7. **No inlining into `__nrt_*` callers** (`Inline.php:340`): a helper that calls another helper keeps a `call`.

A slow half should be callable with the *same registers' worth of state* the fast half has: it gets only the arguments you pass, so pass
what it needs (`release_slow` re-reads the descriptor from the object).

## 6. Raising and propagating exceptions

The pending Throwable lives in `x28` / `r15`. In helper code:

- **Raise** (`CellRuntime::raise`, `CellRuntime.php:278-292`):

  ```php
  $sym = $this->rt->raiseSyms[$class] ?? '';
  if ($sym === '') { $b->trap(); return; }                // program has no such class: internal invariant
  $this->rt->raisedClasses[$class] = true;                // makes LowerExceptions::raiseFunctions emit nrt_new_<id>
  $e = $b->call($sym, [$msg]);                            // nrt_new_<id>(msg) -> Throwable object, +1
  if ($fresh) { $b->call(Runtime::RELEASE, [$msg], false); }   // the constructor took its own count
  $b->setexc($e);
  $b->ret($b->k(0));                                       // propagate exit: result is never read by the caller
  ```

  The message must be a headered string: a literal (`lit`, section 2.1) or a fresh `+1` string you then release. `nrt_new_<id>` is
  `LowerExceptions::raiseSym` = `'nrt_new_' . classId` (`LowerExceptions.php:430`); `Runtime::$raiseSyms` is filled for exactly `TypeError`,
  `DivisionByZeroError` and `Error` (`LowerExceptions::useExceptions`, `LowerExceptions.php:93-97`): to raise another class from a helper,
  add it to that loop.
- **Propagate** a callee's exception: after the call, `chkexc $prop, $cont`; the landing `$prop` is `ret`/`ret 0` (nothing to drop) or
  releases what the helper owns then returns. Pattern (`CellRuntime.php:1390-1400`):

  ```php
  $s = $b->call(self::TOSTR, [$p]);
  $prop = $b->block(); $cont = $b->block();
  $b->chkexc($prop, $cont);
  $b->at($prop);
  $echo ? $b->ret() : $b->ret($b->k(0));
  $b->at($cont);
  ```

- **Catch and re-raise** (`ObjectRuntime::releaseSlow`, `ObjectRuntime.php:208-232`): `$save = $b->takeexc()` clears the register, the
  protected call runs, `chkexc`, on the exceptional edge `setexc(call(MERGE, [takeexc(), $save]))`, on the clean edge
  `emit(new LirOp('setexc', -1, [$save], 0, false, '', 'r'))` (cond `'r'` = restore, so `EhVerify::exits` does not count it as a fresh raise).
- **Leave it pending on purpose**: a cleanup helper that goes on after a callee left an exception pending needs no hand-written check:
  `Program::cleanup` (`Program.php:187-190`) names `__nrt_*`, `nrt_drop_*` and `nrt_new_*` as *tolerant* and
  `EhVerify::tolerate` inserts `chkexc c, c` after each unchecked call to a leaving function. Anything else must check explicitly or the
  compile fails (`lir.md` invariant 5).
- **How callers learn a helper can throw**: `Runtime::mayThrow($sym)` (`Runtime.php:169-200`) reads the generated LIR: true iff the helper or a
  `__nrt_` helper it calls contains `setexc` / `chkexc`, or calls `CellRuntime::TOSTR`. `Lower::call` then follows every call to it with `chkexc`
  (`Lower.php:683-689`); the post-link fixpoint (`EhVerify::leaves`) strips checks after helpers that cannot actually leave one. So adding a
  `setexc` to a helper changes the code of **every** call site, and `__nrt_obj_release` becomes may-throw exactly when the program has
  throwing destructors (`$rt->dtorsThrow`).
- **A raise from a helper never builds a trace itself**; `LowerExceptions::captureSite` runs only at lowered raise sites.
  `NBE_EH_ASSERT=1` ([debugging.md](debugging.md)) finds a call you judged nothrow that threw.

## 7. Refcount rules

Counts live in the object, not the vreg. The convention (`inliner.md` §0, `LowerObjects::releaseArgs`, `LowerObjects.php:459`):
**arguments are borrowed by the callee**; the *caller* releases fresh temporaries it passed; a helper's **returned** string / array / object /
cell payload is a fresh `+1` the caller owns (a helper that returns an existing value retains it first: `CellRuntime::show` does
`call(Runtime::RETAIN, [$p]); ret($p)`). Exceptions are documented in the helper's comment: `reserve(s, extra)` **consumes** `s`
(`Runtime::reserve`, `Runtime.php:518`), `exc_merge(new, old)` consumes `old`'s count (`ObjectRuntime::MERGE`), `setexc v` takes `v`'s `+1` into the register.

| kind | where the count is | retain | release | skip rule |
|---|---|---|---|---|
| string | `data - 8` (`STRING_RC_OFFSET`) | `rc + 1` | `rc - 1`, at 0 `free(data - STRING_HEADER_SIZE)` (`Runtime::rc`, `Runtime.php:459`) | null pointer skipped; **`rc < 0` is immortal** (`STRING_RC_IMMORTAL = -1`: literals, arena strings, `nrt_nullstr`) |
| object | rc word at `+8` (`OBJECT_RC_WORD_OFFSET`); the count is the **signed low 32 bits** (`RC_SIGN_SHIFT`: `lsli 32; asri 32`), the other bits are collector flags the native runtime never sets | `word + 1` (the whole word) | `word - 1`; `rc(word) > 0` returns; else `__nrt_obj_release_slow` (drop fn through the descriptor, then free unless the drop resurrected it: rc > 0 again) | null skipped; `RETAIN` / `RELEASE` do **not** test the tag word: pass only counted objects |
| array | `+24` (`ARRAY_RC_OFFSET`), tag word at `-8` | `rc + 1` only if the tag is `ARRAY_TAG_MAGIC` | `rc - 1`; `<= 0` calls `__nrt_a_dtor(a, walk)` | null (empty) skipped; a tag other than the heap magic (arena arrays, `ARRAY_TAG_ARENA`) is never counted or freed (`ArrayRuntime.php:324-355`) |
| reference box | `data + 8` (`REF_RC_OFFSET`); value at `+0`, magic at `-8` | `rc + 1` | `rc - 1`, at 0 `__nrt_ref_free<k>`: release the value by kind `k`, `free(data - 8)` | null skipped; **`rc < 0` is a static box** (`REF_RC_STATIC = -1`, a module cell in `__DATA,__data`) (`RefRuntime::counted`, `RefRuntime.php:71`) |
| cell | the payload's own | tag dispatch (`CellRuntime::rc`, `CellRuntime.php:1426`): tag `PTR` -> string, `ARRAY` -> array, `OBJ` with `payload > CELL_OBJ_MIN_PAYLOAD` -> object, `BIGINT` -> box count at `payload - 8` (free `payload - 8` at 0); `INT BOOL NULL` and raw doubles are no-ops | same | `REF` cells never reach a consumer |
| arena twins | `__nrt_str_alloc_a`, `__nrt_concat_a`, `__nrt_itoa_a`, `__nrt_ftoa_a` (strings); `__nrt_a_alloc_a` (arrays: tag `ARRAY_TAG_ARENA`, rc stored as 1 but never touched) | strings: immortal result (`rc = -1`); arrays: skipped by the tag test. Reclaimed by the arena mark / restore | none | callers do not release them; `Lower` picks the arena twin for arena-kind nodes (backend.md "arena") |

An element read from an array is a **borrow**; a value *copy* into a container must retain (the LLVM-path `__mir_array_adopt*` rule,
`AGENTS.md`; native retains through `ArrayRuntime::ELEM_RETAIN` / `CellRuntime::RETAIN`). A helper that stores a value it was only lent must
retain it; drop-before-or-after-store ordering for an overwritten slot is the one the neighbouring helper in the same class uses.

## 8. libc calls, `int` results, variadics

- `callInt32($sym, $args)` (`LirBuilder.php:110-118`): for a C function declared `int`. AAPCS64 and SysV both leave the **upper 32 bits of the
  result register unspecified** (Darwin arm64 happens to sign-extend, Linux arm64 zero-extends), so it appends `lsli 32` / `asri 32`.
  Used for `memcmp` (`ArrayRuntime.php:1441`, `CellRuntime.php:1736,2049`). Lower does the same for FFI results narrower than 64 bits with a shift
  pair sized by the C type (`LowerBuiltins::ffiCall`, `LowerBuiltins.php:1143-1146`; `i8`/`i16`/`i32`, unsigned variants zero-extend). `write`,
  `snprintf` and `dprintf` results are `int` / `ssize_t`: sign-extend an `int` one (`StdRuntime::fmt` does it by hand, `StdRuntime.php:274-276`).
- **Variadic calls**: `$b->call($sym, $args, $result, $variadicFrom)`; `args` are the full list, `variadicFrom` is the index of the first variadic one.
  - Darwin arm64: variadic args are stored to the **outgoing stack area**, 8 bytes each, in order (`strd` for a float); the area is sized
    `(8 * (count - variadicFrom) + 15) & ~15` (`Arm64/Isel.php:44-47`). `Target::variadicOnStack()` is `!linux && !x64` (`Target.php:32-35`).
  - Linux arm64 (AAPCS64) and both x86_64 targets: registers like any other argument (a double in `d0..` / `xmm0..`). **x86_64 additionally
    loads `al` with the number of float args** (`movi rax, nf`) for any call with `hasImm` (`X64/Isel.php:818`); the callee reads it only
    for `%al`-guarded vector saves, so setting it on a non-variadic call would be harmless but is not done.
  - Examples: `dprintf(2, fmt, name, len, msg)` with `variadicFrom = 2` (`Runtime.php:765`); `snprintf(buf, n, fmt, v)` with `variadicFrom = 3`
    and a float `v` (`StdRuntime::fmt`, `StdRuntime.php:273-278`; its comment about "revisit with the ELF target" is stale: the table in
    [abi.md](abi.md) §3 is what the selectors do today).
  - FFI variadic *user* calls are refused by `Lower` (`ffiVariadicFixed >= 0`, `LowerBuiltins.php:1110`).
  - `Inline` never inlines a `call` with `hasImm`.
- Libc symbols are called by bare name; the Mach-O writer adds `_` (`Target::sym`). A libc function the program does not define becomes an undefined
  global in the object. No libc **data** symbol (`stdout`, `errno`) is used anywhere: output goes through `write(2)`.
- The pending-exception register survives every libc call (callee-saved), so a C call needs no `chkexc`; a libc function that calls back into
  PHP (FFI callbacks) is not supported natively.

## 9. Worked example: `__nrt_ref_retain`, end to end

The smallest complete helper with a branch: bump a reference box's count unless it is null or static.

### 9.1 Registration

```php
// RefRuntime.php:16
public const RETAIN = '__nrt_ref_retain';
// RefRuntime.php:23-26: the class claims every '__nrt_ref_*' name
public static function owns(string $name): bool
{ return \str_starts_with($name, '__nrt_ref_') || \str_starts_with($name, self::SLOT); }
// Runtime::gen (Runtime.php:219) tries ..., ObjectRuntime::owns, StdRuntime::owns, RefRuntime::owns, else ArrayRuntime
```

A lowered function that retains a box emits `call __nrt_ref_retain [box]`; `Lower::runtimeRoots` sees the `__nrt_` prefix, `Runtime::functions`
generates the body (and walks its calls: none), `Program::link` adds it to the program.

### 9.2 The builder code (`RefRuntime.php:46-52`, `71-84`)

```php
} elseif ($name === self::RETAIN) {
    $d = $b->param();
    $rc = $this->counted($b, $d);                        // returns the rc word, in the "live" block
    $b->st($b->addi($rc, 1), $d, MemoryAbi::REF_RC_OFFSET);
    $b->ret();
}

private function counted(LirBuilder $b, int $d): int     // null or static box -> return; else the rc word
{
    $out = $b->block(); $go = $b->block(); $live = $b->block();
    $b->cbr('eq', $d, 0, true, $out, $go);               // null?
    $b->at($out); $b->ret();
    $b->at($go);
    $rc = $b->ld($d, MemoryAbi::REF_RC_OFFSET);          // REF_RC_OFFSET = 8
    $b->cbr('lt', $rc, 0, true, $out, $live);            // rc < 0: static box (REF_RC_STATIC = -1), immortal
    $b->at($live);
    return $rc;
}
```

### 9.3 The LIR it builds

Deterministic by construction (block ids and vreg numbers follow the builder calls; layout is the order of `at()`):

```
b0:  v0 = param #0
     cbr eq v0, #0 ? b1 : b2
b1:  ret
b2:  v1 = ld [v0 + 8]
     cbr lt v1, #0 ? b1 : b3
b3:  v2 = addi v1, #1
     st v2 -> [v0 + 8]
     ret
```

### 9.4 What the pipeline does to it

- `Runtime::mayThrow` = false (no `setexc` / `chkexc`), so callers emit no `chkexc`; `EhVerify::leaves` = false.
- `Optimize::run`: nothing to fold (no constants flow); `CfgClean` finds nothing to thread or merge (no `br`-terminated blocks): all four blocks stay.
- `Inline`: size = `ld`, `addi`, `st` = 3 ops, `3 - (2 + 1) = 0 <= 8`, so every hot call site gets a copy (the `ld` / `cbr` / `st` appear in the caller; the
  null / static guard is the reason this helper is a function at all).
- `RangeScan` (arm64): `v0` is hinted to `x0` (the first param), `v1` takes `x9` (first of the non-call pool), `v2` reuses `x9` (its range starts
  where `v1` ends, `Ranges` uses at `2i`, defs at `2i+1`). The function makes no call, so it is a **leaf**: no frame record, no `sp` adjustment.

### 9.5 Machine code

Selected by hand from `Arm64\Isel` / `X64\Isel` (the worktree has no compiler binary; confirm with `--emit-asm`, [debugging.md](debugging.md)). Block
labels are `.L<id>` at the `Inst` level; `AsmText` renames them per function.

```
arm64                              x86_64 (SysV)
.L0: cbnz x0, .L2                  .L0: test rdi, rdi
.L1: mov  x0, xzr                       jne  .L2
     ret                           .L1: xor  eax, eax
.L2: ldr  x9, [x0, #8]                  ret
     cmp  x9, #0                   .L2: mov  r10, [rdi + 8]
     b.lt .L1                           test r10, r10
.L3: add  x9, x9, #1                    jl   .L1
     str  x9, [x0, #8]             .L3: add  r10, 1
     mov  x0, xzr                       mov  [rdi + 8], r10
     ret                                xor  eax, eax
                                        ret
```

How each line comes out: `cbr eq v0,#0` with `t1` = next block and a zero immediate is `cbnz` to `t2` on arm64 (`Arm64/Isel.php:565-573`), and
`test` + inverted `jcc` on x64 (`branch`, `X64/Isel.php:674`); a void `ret` zeroes the integer result register (`mov x0, xzr` / `xor eax, eax`);
`cbr lt v1,#0` is `cmp #0; b.lt` / `test; jl` (the `t1` target is not next, so the conditional jumps there and falls into `b3`).

### 9.6 Testing it

`bash tests/native/run.sh -k ref_` compiles and runs the reference cases (`ref_lazy_box`, `ref_param_*`, `ref_static_global`, `ref_exc`,
`leak_refs`), diffed against php's output. `--asm` (text through `cc`) and `--arch x86_64` / `--linux` repeat the run on the other emitters
([debugging.md](debugging.md) §7).

## 10. Checklist for a new helper

1. Constant + `owns()` + `gen()` branch in the right `*Runtime`; only `__nrt_` names are discovered by calls.
2. `param()`s first, in order, integer and float counters separate.
3. Every block terminated; no unplaced block; loops keep their vregs in place.
4. Shift amounts 0..63; test on both targets.
5. Decide ownership: borrowed args, fresh `+1` result, immortal sentinels skipped on every retain / release.
6. A raise is `nrt_new_<id>` + `setexc` + `ret 0`; a propagated call is followed by `chkexc`; do not guess may-throw, it is computed.
7. If the fast case is small and the rest is big, split it and register the slow half in `Inline::outlined()` (and a pooled-allocator-like fast half in
   `Inline::fastPath()`).
8. Data goes through `$rt->data` / `$rt->bss`; message strings are `Runtime::literal` blobs addressed at `+STRING_HEADER_SIZE`.
9. Add a `tests/native/cases/<name>.php` + `expected/<name>.out` that reaches it (and a `leak_*` twin if it allocates), then run it in the four modes
   (default, `--asm`, `NBE_EH_ASSERT=1`, `--arch x86_64`).
