# Native backend: ABI, registers, frames, memory layouts

Hand-writing guide, part 3 of 5 ([backend.md](backend.md) index). Op semantics: [lir.md](lir.md). Cited `file:line` refer to
`src/Compile/Native/`. Four targets share one LIR: **arm64 Darwin** (Mach-O), **arm64 Linux** (ELF), **x86_64 Darwin** (Mach-O,
Rosetta on an arm64 Mac), **x86_64 Linux** (ELF). `Native\Target` (`Target.php`) holds the per-OS and per-architecture switches
(`$linux`, `$x64`); the differences between the two OSes of one architecture are tiny (section 3.4).

Every memory layout below comes from `Compile\MemoryAbi`; **never hard-code an offset**, name the constant. The numbers quoted are
today's values, for orientation only.

## 1. Registers

### 1.1 arm64 (`Arm64\Isel`, `RangeScan`)

| register | role |
|---|---|
| `x0-x7` | argument registers; result in `x0`. Also the **last-resort** allocation pool (a value that is not live across a call may live in `x7..x0` after `x9-x15` are taken); `Isel` resolves argument / parameter shuffles as parallel moves |
| `x8` | Isel temporary: parallel-move cycle breaker, `smod2`, `msub`'s third operand, `div` / `ovf` sequences. Never allocated |
| `x9-x15` | caller-saved allocation pool, first choice for values **not** live across a call |
| `x16`, `x17` | Isel scratch: operand A / operand B of a spilled source, spilled result (x16); `x17` also holds a `calli` target (`Arm64/Isel.php:617-630`). Never allocated |
| `x18` | platform register on Darwin, free on Linux. **Never handed out and never used by Isel on either OS** (it is in no register set); `elf.md` says "adding it to `RangeScan::TMP`", but no such constant exists: the sets are `RangeScan::POOL` and `RangeScan::CALLEE` |
| `x19-x27` | callee-saved allocation pool: values live across a call (`RangeScan::CALLEE`, `RangeScan.php:21`) |
| `x28` | **the pending-exception register** `XEXC` (`Arm64/Isel.php:101`): callee-saved, never allocated, never scratch, never saved or restored by a function |
| `x29` | frame pointer (set only when the function makes a call) |
| `x30` | link register (saved with `x29` in the frame record) |
| `sp` | stack pointer; always 16-byte aligned |
| `d0-d7` | float arguments / result (`d0`); `d0`, `d1` operand scratch, `d2` spilled result. Never allocated |
| `d8-d15` | callee-saved (low 64 bits): floats live across a call (`RangeScan::CALLEE_F`) |
| `d16-d31` | caller-saved float pool for floats **not** live across a call |

Pools, in the order `RangeScan` tries them (`RangeScan.php:21-27`):

- X, not crossing a call: `x9 x10 x11 x12 x13 x14 x15 x7 x6 x5 x4 x3 x2 x1 x0 x19..x27`; crossing: `x19..x27`.
- D, not crossing: `d16..d31 d8..d15`; crossing: `d8..d15`.
- Allocation hints (X only, `phys`/`partner`): `param` to its argument register, `call` argument k to `x_k` (direct `call` only),
  call results and `ret` values to `x0`, `mov` partners to each other's register.
- No free register: evict the conflicting interval that ends last if it outlives this one, else spill this one whole. No splitting, no slot reuse
  (`ponytail:` in `RangeScan.php:17`).

`backend.md`'s pipeline sketch (`x19-x28 across calls`) predates the pending-exception register; the code is `x19-x27`.

### 1.2 x86_64 (`X64\Isel`)

| register | role |
|---|---|
| `rdi rsi rdx rcx r8 r9` | integer arguments in this order (`Isel::ARGS = [7,6,2,1,8,9]`, `X64/Isel.php:32`); result `rax` |
| `rax` | Isel scratch: operand A, spilled result, parallel-move cycle breaker, `idiv` / `mul` dividend. Never allocated |
| `r11` | Isel scratch: operand B, `calli` target, wide-immediate temporary. Never allocated |
| `rcx` | shift count (`cl`), divisor / second operand scratch, `setcc` helper. Never allocated, so integer argument 4 is moved in at the call |
| `rdx` | `idiv` / `mul` high half, temporaries. Never allocated (so integer argument 3 is moved in at the call) |
| `r10 r9 r8 rsi rdi` | caller-saved allocation pool (`POOL = [10,9,8,6,7,3,12,13,14]`), first five, for values not live across a call |
| `rbx r12 r13 r14` | callee-saved pool (`CALLEE = [3,12,13,14]`): values live across a call |
| `rbp` | the frame pointer (M16): never allocated |
| `r15` | **the pending-exception register** `XEXC` (`X64/Isel.php:31`): callee-saved, never allocated, never scratch |
| `rsp` | stack pointer |
| `xmm0-xmm7` | float arguments / result (`xmm0`); `xmm0`, `xmm1` operand scratch, `xmm2` spilled result, `xmm3` temporary. Never allocated |
| `xmm8-xmm15` | float pool (`POOL_F`); SysV has **no callee-saved xmm**: `CALLEE_F = []`, a float live across a call is spilled (its whole interval lives in a frame slot, loaded at each use) |

`xmm4-xmm7` are not in the pool (mirrors arm64's `d0-d7`; a one-line change, `amd64.md`). SSE4.1 (`roundsd`) is assumed.

### 1.3 The pending-exception register

One word, `x28` (arm64) / `r15` (x86_64), holds the in-flight Throwable (object pointer, owning +1) or 0. Callee-saved on every target,
so **libc returns it unchanged** and a C call needs no check. Why a register: `chkexc` after a call is one `cbnz` / `test + jnz`
(`exceptions.md` §1).

| where | what |
|---|---|
| `chkexc` | arm64 `cbnz x28, landing` (or `cbz x28, cont` when the landing is next); x64 `test r15, r15; jne` (`Arm64/Isel.php:533-543`, `X64/Isel.php:578-582`) |
| `setexc v` / `takeexc` | `mov x28, v` / `mov d, x28; mov x28, xzr` (x64 `mov r15, v` / `mov d, r15; xor r15d, r15d`) |
| `main` stub (`mainStub`, `Arm64/Isel.php:108-137`, `X64/Isel.php:126-157`) | when the program can raise (`Program::raises`): save the C caller's register, zero it, call `php___main`, test it; nonzero: `mov x0, x28; bl __nrt_uncaught` (never returns), else flush stdout, restore, return 0. Without `chkexc` / `setexc` anywhere, the stub does none of this |
| allocation | never in a pool, never an Isel scratch, never in `usedCallee` (so never saved by a prologue). A function that raises just leaves the value there and returns |
| callbacks / fibers | the design (`exceptions.md` §1) mentions a `__nrt_exc` spill word and trampolines; neither exists (no FFI callbacks natively). Fibers (`fibers.md`): `nrt_fiber_jump` zeroes the register on every switch (it is zero at every switch) instead of restoring it; a fiber's base frame `nrt_fiber_start` hands an exception its entry let through to `__nrt_uncaught` |

## 2. Frames

### 2.1 arm64 (`Arm64\Isel::select`, `prologue`, `epilogue`)

`sp`-relative, after the prologue, lowest address first:

```
[sp + 0 ..................... outArea)          outgoing variadic args (Darwin only), 16-aligned
[sp + outArea ..... 8*nSlots)                   spill slots: slotOff(v) = outArea + 8*slot[v]
[........ 8*frameSlots)                         frame slots (fslot i = outArea + 8*(nSlots + i))
[padding to 16]
[x29 - 16*pairs .. x29)                         callee-saved pairs, compact-unwind order: x19 at x29-8, x20 at x29-16, x21 at x29-24, … then d8/d9 …
------------ frame size: ((outArea + 8*(nSlots+frameSlots) + 15) & ~15) + 16*pairs
[x29 -> frame record: x29, x30]                 every function that calls, saves a register, or has a frame > 4095 bytes
```

| step | code |
|---|---|
| frame record (a call — or `NBE_OFF=leaf` —, a saved pair, or a frame > 4095) | `stp x29, x30, [sp, #-16]!`; `mov x29, sp`; the frame (below); `stp x20, x19, [x29, #-16]`, `stp x22, x21, [x29, #-32]`, …, `stpd d9, d8, …` — a pair whenever either half is used; x28 (the pending-exception register) is stored with x27 and never reloaded |
| epilogue (`ret`) with a record | `ldp` the pairs back (`ldur x27` alone), `mov sp, x29; ldp x29, x30, [sp], #16; ret` |
| **leaf** without a record | `sub sp, sp, #frame` (≤ 4095) if any, `add sp, sp, #frame; ret` |

The pairs and the leaf rule make every frame expressible as Mach-O compact unwind (`UNWIND_ARM64_MODE_FRAME` with pair bits, or
`MODE_FRAMELESS` with the stack size) and as `.eh_frame` CFI; Isel describes each step with `cfi` marks ([debuginfo.md](debuginfo.md) §4).

Frame size: any. Past 4095 bytes `sp` moves by `sub sp, sp, #1, lsl #12` steps, and a frame over one page (4096, the smallest guard of
any target) stores `xzr` at each new page (`str xzr, [sp]`; more than four pages in a loop counted in `x16`), so a big frame cannot step over
the guard page (`Arm64\Isel::spDown`; x86_64: `X64\Isel::rspDown`, `sub rsp, 4096` + a store, `r11` as the counter). Slot offsets past the
scaled `ldr`/`str` reach (32760) are built in a scratch register (`movz/movk` + `add xS, sp, xS, uxtx`: the loaded register itself for an X
load, `x8` for a float load, `x17` for a store; `Isel::spMem`). Variadic area on
**Darwin arm64 only**: `outArea = max over variadic calls of (8 * (nargs - variadicFrom) + 15) & ~15`. No red zone is used. Unwind tables
exist for debuggers and profilers only (nothing unwinds: exceptions are values).

A spilled value is loaded into a scratch register for each use and stored back after each def (`src()` / `dstReg()` / `writeBack()`):
`x16` / `x17` for operands, `x16` for a result, `d0` / `d1` / `d2` for floats.

### 2.2 x86_64 (`X64\Isel::select`, `prologue`, `epilogue`)

`rsp`-relative for slots; `rbp` is the frame pointer:

```
[rsp + 0 ................ outArea)              outgoing stack args (integer args past the sixth), 8 bytes each
[rsp + outArea ......... 8*nSlots)              spill slots
[........ 8*frameSlots)                         frame slots
[padding to 16 when the function calls]
[pushed callee-saved registers]                 push in usedCallee order (the first at rbp-8), pop in reverse
[saved rbp]  <- rbp
[return address]
[caller's stack args]  (param index >= 6 is at rsp + frame + 8*pushed + 16 + 8*(index-6))
```

Every function except an **empty leaf** (no call, no callee-saved register, no slot) has the rbp frame: `push rbp; mov rbp, rsp`, the pushes,
`sub rsp, frame` (probed past a page); epilogue `add rsp, frame`, the pops, `pop rbp`, `ret`. `frame = outArea + 8*(nSlots + frameSlots)`
plus padding so that **`rsp` is 16-aligned at every call**: `frame += (16 - ((8 + 8*pushed + frame) & 15)) & 15` (pushed counts rbp) when the
function calls. No red zone. rbp is not allocatable (`CALLEE = [rbx, r12, r13, r14]`). Mach-O compact unwind: `UNWIND_X86_64_MODE_RBP_FRAME`
(the empty leaf: `MODE_STACK_IMMD` of one word); the decision and its cost: [debuginfo.md](debuginfo.md) §4, §7.

## 3. Calling convention as the backend uses it

Native PHP functions only call native PHP functions, the native runtime and libc, so **every call is a plain C call**; there is no i64 float
ABI and no separate PHP convention.

### 3.1 Arguments and results

| | arm64 (AAPCS64) | x86_64 (SysV) |
|---|---|---|
| integer / pointer / cell / bool args | `x0..x7`, in order among the integer-class vregs | `rdi rsi rdx rcx r8 r9`, then the **stack** in argument order |
| float args | `d0..d7`, in order among the float vregs | `xmm0..xmm7` |
| more than 8 of a class | `RuntimeException` ("more than 8 register args of one class") | integer: stack; float: `RuntimeException` ("more than 8 float args") |
| result | `x0` / `d0` by the class of `dst` | `rax` / `xmm0` |
| void `ret` | `mov x0, xzr` | `xor eax, eax` |
| `Lower` limit | rejects more than 8 `param`s of one class (`Lower.php:470`) | same, so x64 uses the stack for integer params 7 and 8 |

The class of an argument is the class of its vreg; an `int` and a `float` interleaved in the argument list land in `x_i` and `d_j` independently.
Cell words, string / array / object pointers and bools are integer-class. Stack alignment: both targets keep `sp` / `rsp` 16-byte aligned at every call
(sections 2.1 / 2.2).

An argument shuffle is one **parallel move** (`parallelMove`, `Arm64/Isel.php:704`, `X64/Isel.php:875`): destination register to source register, all
at once, a cycle broken through `x8` / `rax`; spilled arguments are loaded last, directly into their argument register.
`calli`'s pointer is moved to `x17` / `r11` **before** the shuffle.

### 3.2 Parameters

`param` ops are read in one parallel move at function entry (`RangeScan::paramsFirst` guarantees they are the first ops). arm64: from `x_imm` / `d_imm`.
x86_64: `imm < 6` from `ARGS[imm]`, `imm >= 6` loaded from the caller's stack at `rsp + frame + 8*pushed + 8 + 8*(imm - 6)`.

### 3.3 Variadic calls

`call` with `hasImm`: args from index `imm` are variadic.

| target | where variadic args go |
|---|---|
| **Darwin arm64** | the **stack**: stored at `[sp + 8*(k - fixed)]`, 8 bytes each (`strd` for a float), before the register shuffle. Only this target (`Target::variadicOnStack()`, `Target.php:32-35`) |
| Linux arm64 | registers, like any argument (a variadic double in a `d` register) |
| x86_64 (both OSes) | registers, like any argument, **and `al` = the number of float args** (`movi rax, nf`, `X64/Isel.php:818`) |

Variadic libc calls the backend makes: `dprintf` (uncaught handler), `snprintf` (float / int to text, `StdRuntime::fmt`). `elf.md` says `dprintf` is "the only
variadic libc call"; `StdRuntime::fmt` is another. Variadic *user* FFI calls are refused by `Lower`.

### 3.4 What differs between the OSes of one architecture

| | Darwin | Linux |
|---|---|---|
| object format | Mach-O (`MachO\ObjectWriter`) | ELF64 ET_REL (`Elf\ObjectWriter`) |
| global symbol | `_name` | `name` |
| variadic args on arm64 | stack | registers |
| `getrusage` `ru_maxrss` | bytes | KiB (`Runtime::PEAK` multiplies by `Target::maxrssScale()` = 1024) |
| `int` results of libc | upper half of `x0` happens to be sign-extended | upper half zero: every `int` result goes through `callInt32` (sign-extends on both) |
| `.s` syntax | Apple (`L` labels, `@PAGE`) | GNU as (`.L` labels, `:lo12:`) |

## 4. Scratch registers and what a hand-written sequence may assume

- Between two LIR ops **nothing but allocated vregs, `sp` / `rsp`, and the pending-exception register is live**. Isel scratch registers (`x8 x16 x17 d0 d1 d2` /
  `rax r11 rcx rdx xmm0-xmm3`) are dead across ops and are freely clobbered inside one op's expansion.
- A `call` clobbers every caller-saved register: `RangeScan` therefore never keeps a value in one across a call (`Ranges::crosses`).
  A value live across a call lives in `x19-x27`, `d8-d15`, `rbx r12-r14 rbp`, or a spill slot.
- On x86_64 several ops clobber **flags** as part of their expansion (`const 0` is `xor`, `fneg`, shifts): a compare's result is consumed by the branch
  or `setcc` Isel emits for it, never by a later LIR op, so this is invisible at LIR level.
- `Inst`-level code (the arrays `mainStub` returns, hand-built `Inst` lists in `tools/native_probe_encoder_test.php` / `native_x64_encoder_test.php`) must
  follow the table above itself; Isel's invariants (alignment, callee-saves) are not enforced there.

## 5. Memory layouts the backend relies on

All fields are 8-byte words unless stated; offsets are relative to the **data pointer** the vreg holds. Constants cite `MemoryAbi.php`.

### 5.1 String

A string vreg is the **data pointer**; the header precedes it (`MemoryAbi.php:353-389`):

| field | offset from data | constant | notes |
|---|---|---|---|
| hash | -32 | `STRING_HASH_OFFSET` | FNV-1a cache, 0 = not computed; literals bake it in |
| cap | -24 | `STRING_CAP_OFFSET` | bytes of data region (content + NUL) |
| len | -16 | `STRING_LEN_OFFSET` | content length, binary-safe, the source of truth |
| rc | -8 | `STRING_RC_OFFSET` | count; **`< 0` is immortal** (`STRING_RC_IMMORTAL = -1`) |
| bytes | 0 | | followed by a NUL for libc interop |

`malloc` base = `data - STRING_HEADER_SIZE` (32). The `*_AT` constants (`STRING_RC_AT` ...) are the same offsets relative to the base, for code that writes
the header off the `malloc` result (`Runtime::alloc`). A literal is a data blob with a full header (`Runtime::literal`, `Runtime.php:143`); its data pointer is
`adr sym, STRING_HEADER_SIZE`. `nrt_nullstr` (`Runtime::NULL_STR`) is an immortal empty string at its own address: a `?string` holding null is the **null
pointer**, and consumers read it as `""` (`Runtime::lenOrZero`).

### 5.2 Unified array

A vec / assoc / sparse int-keyed array is one layout (`MemoryAbi.php:944-1127`); NULL is the empty array, every helper accepts it.

| field | offset from header ptr | constant |
|---|---|---|
| tag word | -8 | `RC_TAG_OFFSET`: `ARRAY_TAG_MAGIC` (heap) or `ARRAY_TAG_ARENA` (bump-allocated, never counted or freed) |
| length (live) | 0 | `ARRAY_LENGTH_OFFSET` |
| capacity | 8 | `ARRAY_CAPACITY_OFFSET` |
| next int key | 16 | `ARRAY_NEXT_INT_OFFSET` |
| rc | 24 | `ARRAY_RC_OFFSET` |
| flags | 32 | `ARRAY_FLAGS_OFFSET`: bit 0 `ARRAY_FLAG_HASHED`, element representation / hint nibbles, tombstone and pointer-delta fields |
| nbuckets | 40 | `ARRAY_NBUCKETS_OFFSET` |
| buckets ptr (hashed) / head gap (packed) | 48 | `ARRAY_BUCKETS_PTR_OFFSET` = `ARRAY_HEAD_GAP_OFFSET` |

Header `ARRAY_HEADER_SIZE` = 56 bytes, then the payload: packed mode = contiguous i64 slots (`ARRAY_PACKED_ELEMENT_SIZE` = 8, implicit int keys); hashed
mode = 24-byte entries `[kind @0, key @8, value @16]` (`ARRAY_ENTRY_SIZE`, kinds `ARRAY_KIND_STRING` 0, `ARRAY_KIND_INT` 1, `ARRAY_KIND_DELETED` -1). The malloc base is
`ptr - 8` (`ArrayRuntime::alloc`, `ArrayRuntime.php:272-290`: `bytes = cap * esz + ARRAY_HEADER_SIZE + 8`). `ARRAY_REPR_*` / `ARRAY_ELEM_HINT_*` say what
release / retain must do to each element (raw scalars, strings, objects, nested arrays, cells).

### 5.3 Object

A pointer to an instance is the address of its **descriptor word**; the tag word is the word before it (`MemoryAbi.php:98-105,457-499,811`):

| field | offset | constant |
|---|---|---|
| tag word | -8 | `RC_TAG_OFFSET`, value `RC_TAG_MAGIC` |
| descriptor pointer | 0 | `OBJECT_DESCRIPTOR_OFFSET` |
| rc word | 8 | `OBJECT_RC_WORD_OFFSET`: low 32 bits signed count (`RC_MASK`, `RC_SIGN_SHIFT`); the upper bits are the collector's (colour, buffered, dtor-called) which the native runtime never sets or reads |
| handle | 16 | `OBJECT_HANDLE_OFFSET`: php's `spl_object_id` (1, 2, 3, ...; reused LIFO after a free; 0 = none) |
| properties | 24 ... | `OBJECT_HEADER_SIZE` = 24; a property's offset is `ClassDef::propertyOffset` |

The allocation is `instanceSize` bytes plus the 8-byte tag word. Allocators (`ObjectRuntime`): `__nrt_obj_new(size, desc)` = `calloc(1, size + 8)`, tag,
descriptor, rc 1, handle; **`__nrt_onew<w>(desc)`** = the pooled fast path for an instance of `w` 8-byte words (`ObjectRuntime::newSym`).

**Size-class pool (M11).** Instances of at most `POOL_MAX_SMALL` (512) bytes *including* the tag word go to class `idx = ceil((size + 8) / POOL_GRAIN)`
(`ObjectRuntime::poolClass`, `ObjectRuntime.php:76`; `POOL_GRAIN` = 16; 0 = too big, `calloc` / `free`). One free-list head per class in the bss
symbol `nrt_opool` (`POOL_CLASSES` = 33 words, slot 0 unused). A free block is linked **through its descriptor word** (offset 0 of the object); its tag
word keeps `RC_TAG_MAGIC`. Every allocator of a class allocates `16 * idx` bytes, so a block freed by one class is big enough for any other of its size class.
Refill: one `malloc`'d chunk of 16 KiB carved into blocks (`__nrt_pool_refill`). Chunks are never returned to libc.

### 5.4 Class descriptor and its pool-class word

One read-only record per class (`ptrData`, symbol `ClassTable::descSym`; `LowerObjects.php:1188-1194`). The `MemoryAbi` fields (`MemoryAbi.php:493-606`):

| offset | field | constant | native fills |
|---|---|---|---|
| 0 | class id (never 0) | `DESCRIPTOR_CLASS_ID_OFFSET` | yes |
| 8 | drop function (`nrt_drop_<id>`), or null | `DESCRIPTOR_DROP_FN_OFFSET` | a data relocation (`$relocs[$sym][8] = dropSym`) |
| 16 .. 64 | `rmeta`, dynamic methods, props fn, compare view / group, json fn, visit fn (`DESCRIPTOR_RMETA_OFFSET` ... `DESCRIPTOR_VISIT_FN_OFFSET`) | | zero |
| **72** | **pool class word** | `ObjectRuntime::poolClassAt()` = `ClassTable::descriptorSize()` = `DESCRIPTOR_VISIT_FN_OFFSET + 8` | `ObjectRuntime::poolClass(instanceSize)` (0 = libc) |

So a native descriptor is **80 bytes**: the 72-byte `MemoryAbi` record (every field past the class id and drop function zero) plus one native-only word. `__nrt_obj_release_slow`
reads it back (`ld [desc + poolClassAt()]`) to decide between the pool and `free` (`ObjectRuntime.php:241`). The word is **native-specific**: prelude PHP that reads
descriptors by `MemoryAbi` offsets never sees it.

### 5.5 Cell (NaN-boxed word)

One 64-bit word. Everything from `MemoryAbi.php:144-330`; the full discussion is `cells.md` §2.1.

| word (unsigned compare) | meaning |
|---|---|
| `<= CELL_TAGGED_MIN` (`0xFFF0...0`) | a raw **double** (its own bits; the canonical NaN is `0x7FF8...`); a double whose bits are `0x7FF0 << 48 \| low48` with `low48 > FLOAT_DENORM_MIN_BITS` is the boxed risky denormal (`FLOAT_DENORM_TAG`), value = low 48 bits |
| `> CELL_TAGGED_MIN` | tagged: tag = `(w >> CELL_TAG_SHIFT) & CELL_TAG_MASK` (shift 48, mask 15), payload = `w & CELL_PAYLOAD_MASK` (48 bits) |

Tags: `1` INT (signed 48-bit payload; wider ints are BIGINT), `2` BOOL (payload 0/1), `3` NULL (the single word `CELL_NULL`), `4` PTR (headered string data pointer), `5` BIGINT
(payload points at the **value** word of a 16-byte box `[rc @-8, value @0]`, `BIGINT_BOX_SIZE`; counted), `6` FLOAT (synthetic: a tag query answers it for raw doubles, never stored),
`7` ARRAY (array header pointer, `CELL_ARRAY_TAG_BITS`), `8` OBJ (object pointer; payload `<= CELL_OBJ_MIN_PAYLOAD` = 65535 is a boxed enum ordinal, not a heap object), `9` REF (a reference box).
The header word of tag `t` is `MemoryAbi::cellHeader(t)` = `CELL_TAGGED_MIN | (t << 48)`; a tagged cell is `payload | header`. Build and test cells with
`CellRuntime::payload` / `tagged` / `tag` / `isTagged` / `sext48` (`CellRuntime.php:145-191`).

`LirFunc::$cellVregs` + `CellVerify` enforce that a `c` vreg carries a truthful tag (`lir.md` 1.4). `Type::cell(atoms)` is compile-time narrowing only; no atom set exists at run time.

### 5.6 Reference box

`[magic @-8 | value @0 | rc @8]`, 24 bytes (`REF_BOX_BYTES`); the pointer every holder keeps is the **data** pointer (`malloc` base + 8), so it doubles as the address of the value slot
(`MemoryAbi.php:249-261`; `RefRuntime::gen NEW`, `RefRuntime.php:46-55`).

| field | offset | constant |
|---|---|---|
| magic | -8 | `REF_MAGIC_OFFSET`, value `REF_TAG_MAGIC` |
| value | 0 | `REF_VALUE_OFFSET` |
| rc | 8 | `REF_RC_OFFSET`; `REF_RC_STATIC` = -1 for a module cell laid out as a static box in `__DATA,__data` (immortal: retain / release skip it) |

A cell-typed holder keeps a `REF` cell (tag 9) whose payload is the box pointer. Release by value kind: `__nrt_ref_rel` (scalar), `_s`, `_o`, `_a`, `_ab`, slow halves `__nrt_ref_free*`.

### 5.7 Frame slot (by-ref argument cell)

Not heap: a by-ref argument's copy-in / copy-out cell is an 8-byte slot in the caller's frame (`fslot i`). `SlotPromote` turns it back into a register when nothing
but `ld` / `st` at offset 0 touches it; otherwise its address crosses the call ([references.md](references.md) §2.3).
