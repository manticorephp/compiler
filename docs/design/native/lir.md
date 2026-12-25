# Native backend: LIR reference

The hand-writing guide, part 1 of 5 ([backend.md](backend.md) index). Everything here is read off the code in
`src/Compile/Native/` (cited `file:line`); where an older design doc disagrees, the code wins and the guide says so.
Companions: [runtime-helpers.md](runtime-helpers.md) (writing helpers), [abi.md](abi.md) (registers, frames, layouts),
[encoding.md](encoding.md) (`Inst` to bytes), [debugging.md](debugging.md) (knobs and tools).

LIR is what `Native\Lower` and the `Native\*Runtime` helpers produce, what the optimizer rewrites, and what the two
instruction selectors (`Arm64\Isel`, `X64\Isel`) consume. Nothing after LIR knows PHP.

## 1. Data model

### 1.1 `LirFunc` (`LirFunc.php:6-41`)

| field | meaning |
|---|---|
| `name`, `symbol` | readonly. `symbol` is the object-file name without the Mach-O `_` (`Target::sym` adds it). PHP functions: `php_<mangled>` (`Lower::symbol`, `Lower.php:387`); helpers: `__nrt_*`; class functions `nrt_drop_<id>`, `nrt_new_<id>` |
| `blocks` | `LirBlock[]` in **layout order**. Position in this array is the final code order; `blocks[0]` is the entry |
| `nextVreg` | next free virtual register number (`newVreg()` / `newFvreg()` bump it) |
| `nextBlock` | next free block id (`newBlock()` bumps it; the block is **not** placed until it is appended to `blocks`) |
| `fpr` | `array<int,bool>`: the vregs of class float (d / xmm registers). Every other vreg is a general register |
| `frameSlots` | number of 8-byte frame slots addressed by `fslot` (a by-ref argument's copy-in/out cell) |
| `cellVregs` | `array<int,true>`: vregs that hold a cell word, marked by `Lower` at every def; checked by `CellVerify` |
| `inlined` | `array<int,string>`: block id to the callee symbol whose inlined body starts there; Isel prints it as a `note` (`// inlined <sym>`) |

### 1.2 `LirBlock` (`LirBlock.php:5-36`)

`id` (readonly label, unique per function; **not** the layout position), `ops` (`LirOp[]`). `terminated()` is true when the
last op is a terminator. `successors()` reads only the last op: `br` gives `[t1]`; `cbr`, `chkexc`, `ovf` give `[t1, t2]`;
`ret`, `trap` and anything else give `[]`.

### 1.3 `LirOp` (`LirOp.php:33-59`)

One constructor, all fields readonly, positional order:

```php
new LirOp(string $op, int $dst = -1, array $srcs = [], int $imm = 0, bool $hasImm = false,
          string $sym = '', string $cond = '', int $t1 = -1, int $t2 = -1)
```

| field | used for |
|---|---|
| `op` | the opcode string |
| `dst` | destination vreg, `-1` = none |
| `srcs` | source vregs, in the order the op's row gives |
| `imm` | immediate: constant, memory offset, shift amount, frame-slot index, `param` index, variadic start, IEEE bits (`fconst`), `div`/`mod`/`fdiv`/`shl`/`sar` "proven" flag |
| `hasImm` | `addi`/`subi`: set by convention (Isel ignores it); `cbr`/`cset`: the second operand is `imm`; `call`: args from index `imm` on are variadic |
| `sym` | `call` target, `calli` target list, `adr` data/function symbol, `ovf` kind (`add` / `sub` / `mul`) |
| `cond` | `cbr` / `cset` condition; `setexc` marker `'r'` |
| `t1`, `t2` | branch targets (block ids) |

`isTerminator()` is `br cbr ret trap chkexc ovf` (`LirOp.php:49-53`); `isCall()` is `call calli`.

### 1.4 Vregs, non-SSA, value classes

- A vreg is an integer. **There is no SSA and no phi**: a vreg may be defined many times (loop counters, join values);
  the builder expresses "assign" by passing the same vreg as the destination (`addi($i, 1, $i)`, `mov($into, $v)`).
  Passes that need single assignment count defs themselves (`$defs[$vreg] === 1` in `LocalOpt`, `Gcse`, `Licm`,
  `Retarget`, `Sink`, `Inline`).
- Two value classes: **gpr** (64-bit integer, pointers, bools as 0/1, cells) and **fpr** (a double). The class is a property
  of the *vreg* (`LirFunc::$fpr`), not of the op. Every op's row below says which operands are which class. Mixing
  classes in one op is not checked: `mov` between classes, an `fadd` on a gpr vreg, ... produce wrong code or a
  selector error, not a diagnostic.
- `param` ops carry the incoming argument: `imm` = index **within its class** (the first integer param is `imm 0`
  whatever its position among floats). `RangeScan::paramsFirst` moves entry-block `param`s to the front; Isel reads them
  as one parallel move (`Arm64\Isel::params`, `Arm64/Isel.php:684`).
- A vreg with exactly one def that is a `const` is a *global constant*: `LocalOpt` folds through it in every block
  (`LocalOpt.php:44-61`). A constant you later redefine (a counter initialised with `k(0)`) stops being one: correct, but
  not folded.
- `cellVregs` is bookkeeping for `CellVerify` (`CellVerify.php:12-33`): a cell vreg may only be defined by `param`,
  `const`, `call`, `calli`, `ld`, `orr`, `fbits`, or a `mov` from another cell vreg. It runs on `Lower`'s output only
  (`Program.php:37-41`), never on helpers.

## 2. Op reference

Conventions: `a`, `b`, `c` are `srcs[0..2]`; "X" = gpr vreg, "D" = fpr vreg. arm64 / x64 columns name what the selector emits
(`Arm64/Isel.php`, `X64/Isel.php`); "trap" is `brk #1` / `ud2` at the function's shared trap label (`Isel.php:92-96`).
Ranges that are "checked" raise a `LogicException` in the selector or encoder; "masked" would mean silently truncated: no op does that any more.

### 2.1 Constants and moves

| op | operands | semantics | notes |
|---|---|---|---|
| `param` | dst, `imm` = index in class | dst = incoming argument `imm` of dst's class | arm64: `x_imm` / `d_imm`, at most 8 per class (`Lower.php:470` rejects more). x64: integer `imm < 6` in `rdi rsi rdx rcx r8 r9`, 6 and 7 from the caller's stack (`X64\Isel::params`, `X64/Isel.php:836`) |
| `const` | dst X, `imm` | dst = imm (any 64-bit value) | arm64 `movz`/`movk`/`movn` (1-4 insns, `movImm` `Arm64/Isel.php:228`); x64 `movi` (zero: `xor r32, r32`, which **clobbers flags**) |
| `fconst` | dst D, `imm` = IEEE bits | dst = the double with those bits | `imm 0` is `fmov d, xzr` / `xorpd`; else via x16 / rax |
| `mov` | dst, a (same class) | copy | coalescing hint for RangeScan (`partner`) |
| `nop` | none | internal to `Retarget`, removed before Isel (`Retarget.php:45,57`) | never produce it; Isel has no case for it |

### 2.2 Integer arithmetic (wrapping, 64-bit)

| op | operands | semantics | arm64 / x64 |
|---|---|---|---|
| `add` `sub` `mul` | dst, a, b | a op b | `add/sub/mul`; x64 `mul` is `imul`, two-address with a copy |
| `and` `orr` `eor` | dst, a, b | bitwise | `and/orr/eor`; x64 `and/or/xor` |
| `addi` `subi` | dst, a, `imm` (+`hasImm`) | a +/- imm | any 64-bit imm. arm64: 0..4095 as one instruction, anything else (and a negative `imm`) via `x8` (`Arm64\Isel::addImm`); x64: `lea`, or `add` through r11 past 32 bits |
| `lsli` `lsri` `asri` | dst, a, `imm` | shift left / logical right / arithmetic right by `imm` | `imm` 0..63 on **both** targets; anything else is a `LogicException` "shift out of range" (arm64 `shift()`, x64 `Encoder`), reported as an internal compiler error |
| `andi` `orri` `eori` | dst, a, `imm` | bitwise with a constant | any 64-bit imm. arm64: one instruction when `imm` is a *logical immediate* (one rotated run of ones; not 0, not -1; `Arm64\Encoder::bitmask`), else `x8` + the register form (`and`/`orr`/`eor`). x64: imm32, else through r11. `LocalOpt` only forms these for encodable constants |
| `shl` `sar` | dst, a, b (b = amount) | a << b / a >> b (arithmetic), amount in a register | `imm 1`: amount proven 0..63, bare `lslv/asrv` (`shl/sar cl`). `imm 2`: proven >= 0; an amount > 63 gives 0 (`shl`) / the sign (`sar`). `imm 0`: additionally a negative amount **traps**. x64 puts the amount in `cl` (rcx is scratch) |
| `shr` | dst, a, b | logical right by register | the caller guarantees 0..63; no check on either target |
| `smulh` `umulh` | dst, a, b | high 64 bits of the signed / unsigned 128-bit product | arm64 one insn; x64 `mov rax,a; imul/mul b` result in rdx (rax, rdx, rcx scratch) |
| `msub` | dst, `[n, m, a]` | dst = a - n*m | arm64 `msub`; x64 `imul` + `sub` through r11 / rdx |
| `smod2` | dst, a, `imm` = k | signed `a mod 2^k` (result has a's sign) | `and`/`negs`/`csneg` (arm64, scratch x8, x17); `neg/and/neg/test/cmov` (x64). k is the exponent, mask = `(1<<k)-1` |
| `div` `mod` | dst, a, b | signed division / remainder, truncating | `imm 1`: divisor proven nonzero **and** (`div`) not -1 or dividend not `PHP_INT_MIN`: bare `sdiv` / `cqo; idiv`. `imm 0`: divisor 0 **traps**, and `div` traps on `PHP_INT_MIN / -1`. `mod` by -1 answers 0 on both targets (x64 branches around `idiv`, which would fault). PHP's DivisionByZeroError is raised by `Lower` *before* this op (`raiseIf`), the trap is only the safety net |
| `neg` `bnot` | dst, a | two's complement negate / bitwise not | `sub d, xzr, a` / `movn x8,#0; eor`; x64 `neg` / `not` |
| `sel` | dst X, cond, srcs [a, b, x, y] or [a, x, y] + imm | dst = x if the integer comparison of a and b holds else y; only `IfConvert` makes it | `cmp` + `csel`; x64 `cmp` + `cmov` |
| `cset` | dst X, cond, srcs (see 2.6) | dst = 1 if the comparison holds else 0 | `cmp` + `cset`; x64 `setcc` + `movzx` (float `==` / `!=` need two flag tests) |

### 2.3 Float (class D unless noted)

| op | operands | semantics | notes |
|---|---|---|---|
| `fadd` `fsub` `fmul` | dst D, a D, b D | IEEE double | x64 two-address (`addsd` ...) with `movaps` copy |
| `fdiv` | dst D, a D, b D | a / b | `imm 1`: divisor proven nonzero. `imm 0`: a divisor of 0.0 **traps** (arm64 `fcmp #0.0; b.eq`, x64 `ucomisd` vs xmm3 zero, `jp` skip, `je trap`) |
| `fneg` `fabs` | dst D, a D | negate / absolute value | arm64 one insn; x64 through rax (`btc` / `btr` bit 63) |
| `fsqrt` | dst D, a D | square root | `sqrtsd` |
| `frintm` `frintp` | dst D, a D | floor / ceil | arm64 `frintm/frintp`; x64 `roundsd` mode 9 / 10 (SSE4.1) |
| `i2f` | dst D, a X | int to double | `scvtf` / `cvtsi2sd` |
| `f2i` | dst X, a D | double to int toward zero, **saturating**, NaN to 0 | arm64 `fcvtzs` natively; x64 `cvttsd2si` then re-decides the `0x8000...` answer (NaN 0, positive `PHP_INT_MAX`, else stands) (`X64/Isel.php:377-398`) |
| `bitsf` | dst D, a X | reinterpret raw bits as a double | `fmov d, x` / `movq xmm, r` |
| `fbits` | dst X, a D | reinterpret a double as raw bits | `fmov x, d` / `movq r, xmm` |

Floats are never folded or reassociated by any pass (`LocalOpt.php:11`).

### 2.4 Memory and addresses

| op | operands | semantics | notes |
|---|---|---|---|
| `ld` | dst X, `[base]`, `imm` = byte offset | dst = 8 bytes at `base + imm` | any offset. arm64: a multiple of 8 in 0..32760 (`ldr`) or -256..255 (`ldur`), else the address is built in `x8` (`mem()`). x64: disp32, else built in rdx (`addr()`) |
| `ldh` | same as `ld` | `ld` of an **immutable header word** (an object's descriptor, a descriptor's class id) | encoded exactly like `ld`; the optimizer treats it as pure (CSE, DCE) |
| `st` | `[value, base]`, `imm` | 8 bytes at `base + imm` = value | same offset limits as `ld` |
| `ldf` | dst D, `[base]`, `imm` | double at `base + imm` | any offset. arm64 `ldrd` takes only a multiple of 8 in 0..32760; any other offset goes through `x8` (`fmem()`). x64: as `ld` |
| `stf` | `[value D, base]`, `imm` | store a double | same |
| `ldb` | dst X, `[base]` | zero-extended byte at `[base]` | **no offset** (Isel passes 0); add with `addi` / `add` |
| `stb` | `[value, base]` | low byte of value to `[base]` | no offset |
| `adr` | dst X, `sym`, `imm` | address of a data **or** function symbol, plus `imm` | `adrp` + `add :lo12:` (arm64), `lea [rip+sym]` (x64). `imm` may be negative or large (an extra `sub` / `add`, through `x8` / r11 when it does not fit); `0` adds nothing. A string literal's data pointer is `adr sym, STRING_HEADER_SIZE` |
| `fslot` | dst X, `imm` = slot index (< `LirFunc::$frameSlots`) | address of that 8-byte frame slot | `add xd, sp, #(outArea + 8*(nSlots+imm))` / `lea r, [rsp+...]`; pure |

### 2.5 Calls and returns

| op | operands | semantics |
|---|---|---|
| `call` | dst (`-1` = void), `srcs` = args, `sym` = callee, `hasImm` + `imm` = first variadic arg index | direct call. Argument registers are assigned **by class, in order**: integer-class vregs take `x0..x7` / `rdi rsi rdx rcx r8 r9`, float vregs `d0..d7` / `xmm0..xmm7`. More than 8 of a class: arm64 `RuntimeException` "more than 8 register args of one class"; x64: integer args past the sixth go on the stack (the caller's outgoing area), more than 8 floats refuse. The result is read from `x0` / `rax` or `d0` / `xmm0` according to the class of `dst`. See [abi.md](abi.md) §3 for variadics |
| `calli` | `srcs[0]` = function pointer, rest = args; `sym` = comma-separated list of possible targets (or `''`); dst as `call` | indirect call. With one target and that target in the program, `Inline::into` rewrites it to `call` (`Inline.php:346-349`). The target list is what `EhVerify` and the inliner's call graph see; an empty list means "unknown, treated as never leaving an exception" (`EhVerify::callLeaves`, `EhVerify.php:207-220`) |
| `ret` | `srcs` = `[]` or `[v]` | return v (x0 / d0, rax / xmm0); a void `ret` returns 0 in the integer register (callers never read it after a propagated exception) |

Calls are the **only** ops that may leave a pending exception (via the callee). The registers `x28` / `r15` survive every call.

### 2.6 Compare and branch

`cbr(cond, a, b|imm, t1, t2)`: `srcs [a, b]`, or `srcs [a]` with `imm` and `hasImm`. Jumps to `t1` when the condition holds, else `t2`.
`cset` has the same operand forms and condition vocabulary and yields 0/1.

- Integer conditions are arm64's names: `eq ne hs lo hi ls` (unsigned), `lt le gt ge` (signed), `mi pl vs vc` (rarely used on integers). x64 maps them through `ICOND` (`X64/Isel.php:44`). `hasImm`: any imm. arm64 `cmpi` for 0..4095, `cmni` for `-4095..-1`, else the constant in `x17` and `cmp`; x64 `test` for 0, else `cmp` (through r11 past 32 bits). `LocalOpt` only moves constants within `+-4095` into the immediate slot.
- `LirBuilder::cbr` with an immediate outside 0..4095 materializes it in a `const` vreg and compares registers (it used to throw).
- Float compares (`srcs[0]` is a D vreg, so both are): `hasImm` means "against 0.0" (`imm` is 0). **Use only conditions that are false on NaN**: `<` is `mi`, `<=` is `ls`, `>` is `gt`, `>=` is `ge`, `==` is `eq`; `!=` is `ne` (true on NaN); `vs` / `vc` test unordered / ordered. x64 supports exactly `mi ls gt ge eq ne vs vc` for floats and throws "float condition" for any other (`X64/Isel.php:733-757`); arm64 would accept `lt` / `le` and answer true on NaN, which is wrong for PHP.
- arm64 only: `cbr eq|ne` against imm 0 on an integer becomes `cbz` / `cbnz`.
- Both selectors flip the condition and drop the jump when `t1` is the next block in layout (`br`, `cbr`, `chkexc`, `ovf` all do this); order blocks so the likely successor falls through.

### 2.7 Terminators

| op | operands | semantics |
|---|---|---|
| `br` | `t1` | jump (a fall-through when `t1` is next) |
| `cbr` | see 2.6 | conditional |
| `ret` | see 2.5 | return |
| `trap` | none | `brk #1` / `ud2`; ends the block, no successors. Internal-invariant failures only (a user-visible error is a raise) |
| `ovf` | `dst`, `srcs [a, b]`, `sym` in `add\|sub\|mul`, `t1`, `t2` | `dst = a op b` (wrapped); `t1` when the **signed** result overflows, else `t2`. `dst` is valid on both edges. arm64: `adds` / `subs` + `b.vs`; `mul` via `smulh` against the sign of the low word (scratch x8, x17). x64: `add` / `sub` / `imul` + `jo`. `sym` must be one of the three: arm64 treats anything other than `add` / `mul` as `sub`, x64 has no default. Producers: `Lower::checkedInt` (`Lower.php:1549`, raise block cold) and the float-sink (`Lower.php:1530`) |
| `chkexc` | `t1` = landing, `t2` = continue | `t1` when the pending-exception register is nonzero, else `t2`. See 3.2 |

### 2.8 Exception state

| op | operands | semantics | arm64 / x64 |
|---|---|---|---|
| `setexc` | `srcs [v]` | pending = v (v owns +1) | `mov x28, v` / `mov r15, v` |
| `takeexc` | dst | dst = pending; pending = 0 | `mov d, x28; mov x28, xzr` / `mov d, r15; xor r15d, r15d` |

Both are side-effecting: never folded, moved, CSE'd or removed (not in any `PURE` list). `setexc` with `cond = 'r'`
("restore": puts back what an earlier `takeexc` saved) exists only in `ObjectRuntime::releaseSlow` (`ObjectRuntime.php:229`)
and both `EhVerify::exits` and `EhVerify::retStates` understand it: it leaves the state as it was (a function entered clear saved nothing).

## 3. How each pass sees each op

### 3.1 Pass matrix

"pure" below means: the op has no side effect and no trap, its result depends only on its operands, so it may be removed
when unused, numbered, or (for constants) hoisted.

| group | ops | Dce removes if unused (`Dce.php:11-16`) | LocalOpt folds / block-CSE (`LocalOpt.php:18-24`) | Gcse numbers (`Gcse.php:19-23`) | Sink moves (`Sink.php:14-19`) | Licm hoists (`Licm.php:80-86`) |
|---|---|---|---|---|---|---|
| integer pure | `add sub mul and orr eor addi subi lsli lsri asri smulh neg bnot cset msub andi orri eori smod2` | yes | yes (const fold, strength reduction) | yes | yes | no |
| float pure | `fadd fsub fmul fneg fabs fsqrt frintm frintp i2f f2i` | yes | CSE as exact repeats only, never folded | yes (no commutation) | yes | no |
| constants | `const` | yes | tracked; one-def consts are global constants | no | no | yes, nonzero, single-def |
| | `fconst` | yes | CSE only | no | no | yes, nonzero, single-def |
| addresses | `adr` | yes | CSE | no | no | yes |
| | `fslot` | yes | CSE | yes | no | yes |
| header load | `ldh` | yes | CSE | yes | no | **no** (a rotated `while` may run zero times; hoisted above it, the load would dereference a null receiver: `inliner.md` I5) |
| copies / params | `mov` | yes | becomes `const` when its source is a known constant | no (`Retarget` owns copies) | no | no |
| | `param` | yes | no | no | no | no |
| arithmetic, no result needed | `shr umulh fbits bitsf` | yes | no | no | no | no |
| division | `div mod fdiv` | only with `imm 1` | constants folded, strength-reduced to shifts / `smulh`, then `imm` set to 1 | no | no | no |
| memory | `ld ldf ldb st stf stb` | no (loads stay) | no | no | no | no |
| calls | `call calli` | no | no | no | no (a movable op never crosses one) | a loop containing any call is skipped |
| exception | `setexc takeexc chkexc` | no | no | no | no | no |
| terminators | `br cbr ret trap ovf` | n/a | `cbr` with two known operands folds to `br`; `br`/`cbr`/`chkexc`/`ovf` targets go through `CfgClean` jump threading | n/a | n/a | n/a |

`shl` and `sar` are removed when unused only with `imm` 1 or 2 (amount proven in range): with `imm` 0 a negative amount traps, so the op stays (`Dce.php`).

Commutative normalisation for CSE keys: `add mul and orr eor smulh` only (`LocalOpt.php:24`, `Gcse.php:24`).
`Gcse` is capped at `pairs * blocks <= 6000000` and skips larger functions (`Gcse.php:26,72`).
`Licm` hoists at most `MAX = 4` constants / addresses per loop, only out of call-free loops with a single outside
predecessor that ends in `br`, and never when the loop header is the entry block (`Licm.php:14,53-91`).

### 3.2 Per-pass behaviour that depends on the op

| pass | what it does with the op |
|---|---|
| `SlotPromote` (`SlotPromote.php`) | looks only at `fslot`, `mov` (copying a slot address), and `ld` / `st` / `ldf` / `stf` **at offset 0** whose base is such an address. Any other use of the address (stored, passed to a call, added to, used at a nonzero offset) disqualifies the slot. A qualifying slot becomes one vreg per value class: `st v,[a]` becomes `mov s,v`, `ld d,[a]` becomes `mov d,s` |
| `RangeScan` (`RangeScan.php`) | allocation hints: `param` (to its argument register), `call` args and result (`call` only: **`calli` args get no hint**), `ret` value (to `x0`/`rax`), `mov` partners. Any `call` **or** `calli` makes a vreg live across it "cross" and so callee-saved-class; a float across a call on x64 is spilled (no callee-saved xmm) |
| `Inline` (`Inline.php`) | copies every op with vreg / block / frame-slot renumbering (`fslot` offsets by the caller's current slot count); drops `param`s (renames to the argument vreg when the callee defines it once, else a `mov`); turns `ret` into `mov dst, v` + `br` to the continuation, the landing or the kept check by `EhVerify::retStates`; never inlines a `call` with `hasImm` (variadic), into a `__nrt_*` function, or a callee in a recursive SCC. Size counts all ops except `param` and terminators (`Inline::size`, `Inline.php:234`) |
| `EhVerify` (`EhVerify.php`) | `setexc` -> pending, `takeexc` -> clear, `call` / `calli` to a function that may leave one -> maybe, `chkexc` -> pending on the landing edge, clear on the continue edge, `ret` with pending possible -> the function "leaves". `check` demands a `chkexc` as the *very next op* after every call to a leaving function |
| `IfConvert` (`IfConvert.php`) | a two-way branch over at most one cheap effect-free op per arm (no load, store, call, division, overflow check) becomes `sel` (arm64 `csel`, x86_64 `cmov`). On a copy made for selection only: no other pass, and no caller that inlines the body, ever sees a `sel` |
| `Retarget` (`Retarget.php`) | `t = op; mov d,t` becomes `d = op`; across `t = call; chkexc L,C` with `mov d,t` in `C` only when `d` is not live into `L` (on the exceptional edge `d` would hold the call's garbage `x0`) |
| `CfgClean` (`CfgClean.php`) | threads jumps through blocks that only `br`, turns `cbr` with equal targets into `br`, prunes unreachable blocks, merges a block into its sole predecessor when that predecessor ends in `br` (the entry block is never swallowed) |

## 4. Invariants

1. **Every block ends in exactly one terminator, and terminators appear only last.** `successors()` reads only the last op.
   A block that "falls through" without a `br` is not a CFG edge: `CfgClean::prune` would call the next block unreachable.
   `LirBuilder::at()` and `Lower::start()` insert the `br` for you.
2. **The entry is `blocks[0]`; its `param`s come first.** Branch targets must name blocks that are placed in `blocks`;
   a block created with `block()` / `newBlock()` but never placed crashes `Ranges` (`$index[$sid]`).
3. **Layout is semantics for two passes.** A *layout back edge* is a branch whose target index is `<=` its own index.
   `Inline::depths` and `Licm` find loops that way, and both assume a loop's blocks are contiguous (`Licm.php:5-8`).
4. **Cold blocks go last.** `Lower` lays pads and raise blocks out after the body (`enterCold`, `LowerExceptions.php:422`);
   `Inline` appends inlined cold blocks after the caller (`Inline::$cold`). A block is *cold* to the inliner when it
   contains `setexc` / `takeexc` or is reachable only through a `chkexc` landing edge (`Inline::hotBlocks`,
   `Inline.php:252-286`); a function is *hot* when reachable from `__main` through hot-block calls or `adr`s (`hotFns`).
5. **`chkexc` placement.** Every call that may leave an exception pending is *immediately* followed by `chkexc landing, cont`
   as the block terminator (so the call is the last non-terminator op of its block). `Lower` emits it after every user /
   method / closure call (`checkExc` sites in `LowerBuiltins`, `LowerObjects`, `LowerRefs`) and, in `Lower::call`
   (`Lower.php:676-691`), after a `__nrt_*` helper whose own LIR may throw (`Runtime::mayThrow`); the program-wide
   fixpoint then **strips** the check after calls that provably
   never leave one (`EhVerify::strip`, a `chkexc` whose predecessor op is that call becomes `br cont`, the unreachable pads
   are pruned) and **fails the compile** when a leaving call has none (`EhVerify::check`:
   "native: EhVerify: F calls G, which can return with an exception pending, without a chkexc").
   `chkexc c, c` (both edges to the same block) is the sanctioned way to "ignore" a leaving call; it satisfies `check`
   and changes no fact (`EhVerify::tolerate`, `LowerExceptions::goOn`).
6. **Pads.** The landing block of a `chkexc` is entered with the Throwable pending in x28 / r15. It either `takeexc`s it
   (a catch), or releases what the frame owns and `ret`s with it still pending (a propagate pad, deduplicated by content,
   `LowerExceptions::pad`, `:247`). The destination of the faulting call is **undefined** on the exceptional edge: a pad never reads it.
7. **Raising.** `setexc e` then a branch to a pad (or, in a helper, `ret 0`); there is no `raise` or `throw` op
   (`exceptions.md` §3.1 lists one that was never built: Isel has no case for it). Details in [runtime-helpers.md](runtime-helpers.md) §6.
8. **`ovf`.** The overflow edge (`t1`) is the cold arm; `dst` holds the wrapped result on both edges (the float-sink arm
   recomputes in double and ignores it).
9. **The pending-exception register is not yours.** `x28` / `r15` is never allocated, never used as scratch, never saved by
   Isel; read and write it only through `chkexc` / `setexc` / `takeexc` ([abi.md](abi.md) §1).
10. **Limits the selectors enforce**: frames of any size (probed past one page, abi.md §2), conditional branches reach
    +-1 MiB (`bcond`, `cbz`, `cbnz`: 19-bit word offsets, `Arm64\Encoder::branch`), `b` +-128 MiB; x64 branches are all rel32.
11. **Helpers are optimized like user code** (`Optimize::run`) except that nothing is inlined *into* a `__nrt_*` function
    and `CellVerify` does not run on them.

## 5. Producers (who emits what)

`Lower*` (MIR to LIR) emits everything except `nop` and `umulh`; `LocalOpt` rewrites to `addi subi lsli lsri asri andi orri eori
smod2 msub smulh neg bnot` and sets the `div` / `mod` / `fdiv` `imm 1` flag; `umulh` is used only by `StdRuntime`
(`StdRuntime.php:578-606`); `msub`, `smod2` and the `*i` forms come from `LocalOpt` strength reduction as well as `Lower`;
`ovf` only from `Lower` (`Lower.php:1530,1554`); `stf` from `LowerRefs` / `LowerObjects`; `fsqrt frintm frintp fabs fneg` from builtin
lowering in `Lower`. The `*Runtime` helpers use `LirBuilder` plus a handful of raw `new LirOp` for the ops it has no method
for ([runtime-helpers.md](runtime-helpers.md) §2).

## 6. Testing LIR by hand

`tools/native_lir_test.php` (LocalOpt on hand-built LIR through a LIR interpreter), `tools/native_gcse_test.php` and
`tools/native_inline_test.php` (randomised differential tests of Gcse / Sink / Licm / Inline / SlotPromote over a model x28),
`tools/native_eh_test.php` (hand-built `setexc` / `takeexc` / `chkexc` programs through `Program::link`, both emitters).
See [debugging.md](debugging.md) §6.
