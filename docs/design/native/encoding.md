# Native backend: from `Inst` to bytes

Hand-writing guide, part 4 of 5 ([backend.md](backend.md) index). Cited `file:line` refer to `src/Compile/Native/`. The tables here are the
**complete** op sets of both encoders (the `Inst` table in `backend.md` predates most of them).

## 1. The path

```
LirFunc  --Isel (Arm64\Isel | X64\Isel)-->  InstList per function   Program::$functions : array<symbol, Inst[]>
                                               |
                +------------------------------+--------------------------------+
                v                                                               v
   Target::encoder()->encode(InstList) : bytes + reloc lists       Target::asm(...) : assembly text (AsmText)
   MachO\ObjectWriter | Elf\ObjectWriter  -> .o                      written to <out>.native.s, assembled by `cc`
                |                                                               (--emit-asm)
                v
   cc prog.o -o prog (system linker; libc only)
```

`Program::build` returns the `Program` (`Program.php:7-25`): `functions`, `data` (read-only blobs), `bss` (zero-filled, symbol to size), `ptrData` (pointer-bearing
read-only), `rwData` (initialised writable), `relocs` (data symbol -> byte offset -> symbol whose address is stored there). The driver
(`CompileCommand::runNative`, `src/Cli/Commands/CompileCommand.php:307-380`) picks the writer by `Target::$linux` and the encoder by `Target::$x64`.

### 1.1 `Inst` (`Inst.php:6-16`)

```php
new Inst(string $op, array $r = [], int $imm = 0, string $sym = '')
```

| field | meaning |
|---|---|
| `op` | the machine op; the tables below. Two pseudo-ops are zero-size and shared by both targets: `label` (`sym` = `.L<n>`) and `note` (`sym` = text; printed as a comment by `AsmText`, skipped by the encoders: `// inlined <callee>`) |
| `r` | physical registers. arm64: `x0..x30`, `31` = `sp` **or** `xzr` as the op's encoding dictates; float ops use the **d register number** in the same slot. x86_64: GPR numbers in hardware order (`rax 0 rcx 1 rdx 2 rbx 3 rsp 4 rbp 5 rsi 6 rdi 7 r8..r15 = 8..15`) and `xmm` numbers 0..15 |
| `imm` | immediate, memory offset, condition code, shift amount, or `imm16 \| (halfword << 16)` for `movz`/`movk`/`movn` |
| `sym` | a label (function-local, `.L<n>`) or a symbol name **without** the Mach-O `_` (`Target::sym` / the writer adds it) |

Labels are function-local. Block `b` is `.L<b->id>`; Isel mints extra ones counting up from `LirFunc::$nextBlock` (`div` / `shl` skip labels, the shared trap label,
`Arm64/Isel.php:44,183-190`). Data symbols are local `l_<name>` in object files and `.s` text; functions are global.

### 1.2 The encoder contract (`CodeEncoder.php`)

```php
interface CodeEncoder { public function encode(InstList $insts): string; relocOff(); relocSym(); relocType(); markOff(); markIn(); }  // of the last encode()
```

`encode` takes **one function's** instructions (an `InstList`: parallel lists, compact-ir.md §2) and returns its bytes; relocation offsets are relative to that function's start (the writers add the function's
text offset, `MachO\ObjectWriter.php:42-51`). It resolves every intra-function branch itself; only references to other symbols leave a relocation with a **zero** field.
Both encoders throw `LogicException` on an unknown op, an out-of-range immediate or an undefined label; the message ends with the op (`(arm64 op `x`)` / `(x64 op `x`)`) and the writer or Isel adds `(in function `f`)`, and `CompileCommand` reports it as an internal compiler error (exit 70). Isel materializes out-of-range immediates and offsets before they reach an encoder; what is left to throw is shifts, bit indices and displacements past 32 bits (x64).

## 2. arm64 (`Arm64\Encoder`, fixed 4 bytes per instruction)

Structure (`Arm64/Encoder.php:22-45`): pass 1 assigns every `label` its byte offset (4 per real instruction; `label` / `note` take 0), pass 2 builds each instruction's 32-bit
word (`word()`, a `switch` on `op`) and appends it little-endian (`pack('V')`). Branch fields are patched in `word()` from the label table (`branch()`: delta in words,
range-checked to the field width: **19 bits for `bcond` / `cbz` / `cbnz` = +-1 MiB, 26 bits for `b` = +-128 MiB**; "branch to L out of range" otherwise).

Complete op table (`r`: x registers unless noted; `s` = `xs` prints `sp` for 31, `x` prints `xzr`):

| op | `r` | imm / sym | assembles as | base word |
|---|---|---|---|---|
| `movz` `movk` `movn` | [d] | `imm16 \| hw << 16` (0..0x3FFFF) | `movz/movk/movn xd, #imm16, lsl #16*hw` | `D2800000` `F2800000` `92800000` |
| `mov` | [d, m] | | `mov xd, xm` (`orr xd, xzr, xm`) | `AA0003E0` |
| `movsp` | [d, n] | | `mov d, n` through sp (`add d, n, #0`) | `91000000` |
| `add` `sub` `adds` `subs` | [d, n, m] | | 3-register, shifted-register form, no shift | `8B000000` `CB000000` `AB000000` `EB000000` |
| `and` `orr` `eor` | [d, n, m] | | | `8A000000` `AA000000` `CA000000` |
| `mul` `sdiv` `umulh` `smulh` | [d, n, m] | | | `9B007C00` `9AC00C00` `9BC07C00` `9B407C00` |
| `lslv` `asrv` `lsrv` | [d, n, m] | | `lsl/asr/lsr xd, xn, xm` | `9AC02000` `9AC02800` `9AC02400` |
| `msub` | [d, n, m, a] | | `msub xd, xn, xm, xa` (a - n*m) | `9B008000` |
| `addi` `subi` | [d, n] | imm12 0..4095 | `add/sub d, n, #imm` (sp allowed) | `91000000` `D1000000` |
| `addi12` `subi12` | [d, n] | imm12 0..4095 | `add/sub d, n, #imm, lsl #12` (sp allowed; large frames) | `91400000` `D1400000` |
| `addx` | [d, n, m] | | `add d, n, xm, uxtx` (d, n may be sp: an sp-relative address past the `ldr` reach) | `8B206000` |
| `lsli` `lsri` `asri` | [d, n] | 0..63 | `lsl/lsr/asr xd, xn, #imm` (as `ubfm` / `sbfm`) | `D3400000` `D3400000` `93400000` |
| `andi` `orri` `eori` | [d, n] | logical immediate | `and/orr/eor xd, xn, #0x<imm>` | `92000000` `B2000000` `D2000000` |
| `negs` | [d, m] | | `negs xd, xm` | `EB0003E0` |
| `csneg` | [d, n, m] | cond | `csneg xd, xn, xm, cond` | `DA800400` |
| `cmp` | [n, m] | | `cmp xn, xm` (`subs xzr`) | `EB00001F` |
| `cmpi` `cmni` | [n] | imm12 | `cmp xn, #imm` / `cmn xn, #imm` | `F100001F` `B100001F` |
| `cset` | [d] | cond 0..13 | `cset xd, cond` (`csinc xd, xzr, xzr, !cond`) | `9A9F07E0` |
| `b` | | label | `b L` | `14000000` |
| `bcond` | | cond, label | `b.cond L` | `54000000` |
| `cbz` `cbnz` | [n] | label | | `B4000000` `B5000000` |
| `bl` | | symbol | `bl sym`; **Reloc `BRANCH26`** | `94000000` |
| `blr` | [n] | | `blr xn` | `D63F0000` |
| `ret` | | | | `D65F03C0` |
| `ldr` `str` | [t, n] | byte offset: multiple of 8, 0..32760 | `ldr/str xt, [xn, #imm]` (`n` = 31 is `sp`) | `F9400000` `F9000000` |
| `ldur` `stur` | [t, n] | -256..255 | unscaled | `F8400000` `F8000000` |
| `stp_pre` `ldp_post` | [t1, t2, n] | multiple of 8, -512..504 | `stp t1, t2, [n, #imm]!` / `ldp t1, t2, [n], #imm` | `A9800000` `A8C00000` |
| `stp` `ldp` | [t1, t2, n] | same | signed offset | `A9000000` `A9400000` |
| `adrp` | [d] | symbol | `adrp xd, sym@PAGE`; **Reloc `PAGE21`** | `90000000` |
| `addpo` | [d, n] | symbol | `add xd, xn, sym@PAGEOFF`; **Reloc `PAGEOFF12`** | `91000000` |
| `fadd` `fsub` `fmul` `fdiv` | [d, n, m] (d registers) | | double | `1E602800` `1E603800` `1E600800` `1E601800` |
| `fmovd` `fabs` `fneg` `fsqrt` `frintm` `frintp` | [d, n] (d) | | `fmov` (d,d) ... | `1E604000` `1E60C000` `1E614000` `1E61C000` `1E654000` `1E64C000` |
| `fmov_dx` | [d (d reg), n (x)] | | `fmov dd, xn` (bits to double; `n = 31` is +0.0) | `9E670000` |
| `fmov_xd` | [d (x), n (d reg)] | | `fmov xd, dn` | `9E660000` |
| `scvtf` / `fcvtzs` | [d, n] mixed | | int to double / double to int (toward zero, saturating) | `9E620000` `9E780000` |
| `fcmp` / `fcmpz` | [n, m] / [n] (d) | | `fcmp dn, dm` / `fcmp dn, #0.0` | `1E602000` `1E602008` |
| `ldrb` `strb` | [t, n] | imm12 | `ldrb/strb wt, [xn, #imm]` (byte, zero-extended) | `39400000` `39000000` |
| `ldrx` `strx` `ldrdx` `strdx` | [t, n, m] | shift 0 or 3 | `ldr/str xt, [xn, xm{, lsl #3}]`, `dt` for the `d` pair (`Fuse`) | `F8606800` `F8206800` `FC606800` `FC206800` |
| `addl` | [d, n, m] | shift | `add xd, xn, xm, lsl #imm` (`Fuse`) | `8B000000` |
| `ubfx` | [d, n] | lsb \| width << 8 | `ubfx xd, xn, #lsb, #width` (`Fuse`) | `D3400000` |
| `ldrd` `strd` | [t (d), n] | multiple of 8, 0..32760 | `ldr/str dt, [xn, #imm]` | `FD400000` `FD000000` |
| `brk` | | imm16 | `brk #imm` | `D4200000` |

Condition numbers: `eq 0 ne 1 hs 2 lo 3 mi 4 pl 5 vs 6 vc 7 hi 8 ls 9 ge 10 lt 11 gt 12 le 13` (`Arm64\Isel::COND`, `AsmText::CONDS`). Checks that throw:
`imm12 out of range`, `ldr/str offset out of range`, `ldur/stur offset out of range`, `ldp/stp offset out of range`, `shift out of range`, `wide-move imm out of range`,
`not a logical immediate`, `bad condition`, `bad register operand`, `undefined label`, `branch to L out of range`, `unknown arm64 op` (`Arm64/Encoder.php:205-335`).
`Arm64\Encoder::bitmask($v)` (`:250`) is the logical-immediate test (a single rotated run of ones, 64-bit element only); `LocalOpt` calls it on **both** targets, which is why
x86_64 never sees an `andi` with a mask arm64 could not encode (a missed fold on x86, no correctness effect).

## 3. x86_64 (`X64\Encoder`, variable length)

Structure (`X64/Encoder.php:39-84`): **one pass** appending bytes; a `label` records the current byte length; `jmp` (`E9`) and `jcc` (`0F 80+cc`) always emit a **rel32** placeholder and
remember `byte offset -> label`; after the last instruction every placeholder is patched with `target - (field + 4)` (no rel8 relaxation, functions are not padded to 16, so code is
larger than an assembler's). `call` is `E8` + zero rel32 + **Reloc `X64_BRANCH`** at the field; `learip` is `REX.W 8D /r` with ModRM `rip`-relative (`mod=00 rm=101`), zero disp32, **Reloc
`X64_PCREL`** at the disp32. Everything else goes through `inst()` and the helper `e($prefix, $w, $opcode, $reg, $rm, $mem, $disp, $byte)` which builds *prefix + REX + opcode + ModRM
[+ SIB] [+ disp]*: REX is omitted when it would be `0x40`, **forced** for byte registers 4-7 (`spl bpl sil dil`) via `$byte`, a base of `rsp` / `r12` gets SIB `0x24`, a base of `rbp` / `r13` with
`disp 0` still takes a disp8, displacements pick disp8 / disp32.

Complete op table (`r` GPRs unless noted; `imm` condition codes are x86's: `o 0 no 1 b 2 ae 3 e 4 ne 5 be 6 a 7 s 8 ns 9 p 10 np 11 l 12 ge 13 le 14 g 15`, `X64\Isel::CC`):

| op | `r` | imm / sym | assembles as (Intel) | bytes |
|---|---|---|---|---|
| `mov` | [d, s] | | `mov d, s` | `REX.W 89 /r` |
| `movi` | [d] | imm64 | `mov d, imm` | `imm` in `0..0xFFFFFFFF`: `B8+r imm32` (zero-extends); else `-2^31..2^31-1`: `REX.W C7 /0 imm32`; else `REX.W B8+r imm64` |
| `zero` | [d] | | `xor d32, d32` | `31 /r` (**clobbers flags**) |
| `add` `or` `and` `sub` `xor` `cmp` `test` | [d, s] | | `op d, s` | `REX.W 01 09 21 29 31 39 85 /r` |
| `imul` | [d, s] | | `imul d, s` | `REX.W 0F AF /r` |
| `addi` `ori` `andi` `subi` `xori` `cmpi` | [d] | imm32 | `op d, imm` | `83 /n ib` for imm8; `d = rax`: `REX.W (n<<3\|5) id`; else `81 /n id` (n = 0 1 4 5 6 7) |
| `shli` `shri` `sari` | [d] | 0..63 (checked, "shift out of range") | `shl/shr/sar d, imm` | `REX.W C1 /4 /5 /7 ib` |
| `shl` `shr` `sar` | [d] | | `... d, cl` | `REX.W D3 /4 /5 /7` |
| `not` `neg` `mul1` `imul1` `idiv` | [d] | | one-operand (`mul1` / `imul1` = `rdx:rax = rax * d`) | `REX.W F7 /2 /3 /4 /5 /7` |
| `cqo` | | | | `48 99` |
| `setcc` | [d] | cc | `setcc d8` | `0F 90+cc /r` (REX forced for `spl..dil`) |
| `movzxb` | [d, s] | | `movzx d32, s8` | `0F B6 /r` |
| `cmov` | [d, s] | cc | `cmovcc d, s` | `REX.W 0F 40+cc /r` |
| `btc` `btr` | [d] | bit | `btc/btr d, imm` | `REX.W 0F BA /7 /6 ib` |
| `push` `pop` | [r] | | | `(41) 50+r` / `(41) 58+r` |
| `ret` `ud2` | | | | `C3` / `0F 0B` |
| `calli` | [r] | | `call r` | `FF /2` |
| `call` | | symbol | `call sym` | `E8 rel32`; **Reloc `X64_BRANCH`** |
| `jmp` `jcc` | | cc, label | `jmp L` / `jcc L` | `E9 rel32` / `0F 80+cc rel32` |
| `learip` | [d] | symbol | `lea d, [rip + sym]` | `REX.W 8D /r` rip form; **Reloc `X64_PCREL`** |
| `ld` `st` | [d, base] | disp | `mov d, [base + disp]` / `mov [base + disp], d` | `REX.W 8B / 89 /r` |
| `lea` | [d, base] | disp | `lea d, [base + disp]` | `REX.W 8D /r` |
| `ldb` `stb` | [d, base] | disp | `movzx d32, byte [..]` / `mov byte [..], d8` | `0F B6 /r` / `88 /r` |
| `ldsd` `stsd` | [x, base] | disp | `movsd` load / store | `F2 0F 10 / 11` |
| `addsd` `mulsd` `subsd` `divsd` `sqrtsd` | [x, y] (xmm) | | `op x, y` | `F2 0F 58 59 5C 5E 51` |
| `ucomisd` `xorpd` | [x, y] | | | `66 0F 2E` / `66 0F 57` |
| `movaps` | [x, y] | | register copy | `0F 28` |
| `cvtsi2sd` `cvttsd2si` | [x, d] / [d, x] | | | `F2 REX.W 0F 2A` / `F2 REX.W 0F 2C` |
| `movq_xr` `movq_rx` | [x, r] / [r, x] | | bits GPR to xmm / xmm to GPR | `66 REX.W 0F 6E` / `66 REX.W 0F 7E` |
| `roundsd` | [x, y] | mode (9 floor, 10 ceil) | `roundsd x, y, mode` | `66 0F 3A 0B /r ib` (SSE4.1) |

`unknown op` is a `LogicException('x64 encoder: unknown op ...')`; an unbound label is `'x64 encoder: unbound label ...'`.

## 4. `AsmText`: the text spelling (both targets)

`Arm64\AsmText::render` and `X64\AsmText::render` (same signature, `Target::asm` dispatches) print the same `Inst[]` as assembly for `cc -c`: Apple syntax or GNU as by
`Target::$linux`; x86_64 uses `.intel_syntax noprefix` for both OSes. Per function: `.globl`, alignment, (ELF) `.type` / `.size`, then one line per `Inst`; labels become
`L<k>_<n>` (Apple) / `.L<k>_<n>` (ELF) with `k` the function's index, so labels never collide across functions. Data comes from the shared `AsmData`: `data` blobs `.p2align 3` +
`.byte` rows, `ptrData` / `rwData` as `.quad` words with `.quad <symbol>+<addend>` for a relocated word (the word's own value is the addend), `bss` as `.zerofill` / `.bss`+`.zero`.
Symbols: `AsmData::sym` answers `l_<name>` for data and `Target::sym(name)` for functions and libc. **An op `AsmText` cannot spell throws `asm: unknown op X`** (`x64 asm: ...`).

Two spellings are *not* literally the encoder's choice: the system assembler may pick its own form for x86 `mov r64, imm` and relaxes branches to rel8 (the encoder never does), so `.s`
and `.o` of one program differ in size, not in behaviour.

## 5. Relocations

A relocation is (offset, sym, type), kept as three parallel lists; the types are `Reloc`'s constants (`Reloc.php`): `BRANCH26 = 2`, `PAGE21 = 3`, `PAGEOFF12 = 4` (arm64), `X64_BRANCH = 10`, `X64_PCREL = 11`. The writers map the encoder's type through `Target`.

### 5.1 Text relocations

| `Reloc` | emitted by | Mach-O (`Target::machoReloc`, `Target.php:90-98`) | ELF (`Target::elfReloc`, `:106-112`; RELA, addend in the entry, patched word zero) |
|---|---|---|---|
| `BRANCH26` | arm64 `bl` | `ARM64_RELOC_BRANCH26` (type 2), pc-rel, length 2 | `R_AARCH64_CALL26` (283) |
| `PAGE21` | arm64 `adrp` | `ARM64_RELOC_PAGE21` (3), pc-rel, length 2 | `R_AARCH64_ADR_PREL_PG_HI21` (275) |
| `PAGEOFF12` | arm64 `addpo` | `ARM64_RELOC_PAGEOFF12` (4), **not** pc-rel, length 2 | `R_AARCH64_ADD_ABS_LO12_NC` (277) |
| `X64_BRANCH` | x64 `call` | `X86_64_RELOC_BRANCH` (2), pc-rel, length 2 | `R_X86_64_PLT32` (4), addend -4 |
| `X64_PCREL` | x64 `learip` | `X86_64_RELOC_SIGNED` (1), pc-rel, length 2 | `R_X86_64_PC32` (2), addend -4 |

Mach-O `relocation_info` is `{ r_address, r_symbolnum:24 | r_pcrel:1 | r_length:2 | r_extern:1 | r_type:4 }`; the writer ORs `symbolnum | (1 << 27)` (extern) with `machoReloc($type)`
= `(pcrel << 24) | (2 << 25) | (type << 28)`; x86_64: always pc-rel, type 2 (branch) or 1 (signed). The Mach-O implicit addend is 0 (the field holds 0). ELF x86_64 pc-relative fields
are relative to the **end of the 4-byte field**, hence `Target::elfAddend()` = -4 (arm64: 0).

### 5.2 Data relocations (a pointer stored in data)

A word in `ptrData` / `rwData` that holds an address (class descriptors' drop functions, dispatch tables, shape tables) is listed in `Program::$relocs` as `data symbol -> offset -> target symbol`.

| | Mach-O | ELF |
|---|---|---|
| entry | `ARM64_RELOC_UNSIGNED` / `X86_64_RELOC_UNSIGNED` (type 0), length 3 (8 bytes), extern; the word's own bytes are the addend (`pack('VV', base + at, symIdx \| (3 << 25) \| (1 << 27))`) | `R_AARCH64_ABS64` (257) / `R_X86_64_64` (1) (`Target::elfAbs64`), the word's value moved into the RELA addend and the word zeroed |
| section | `__DATA,__const` / `__DATA,__data` | `.rela.data.rel.ro` / `.rela.data` |

## 6. Object writers

Same signature: `writeObject($path, $functions, $data, $bss, $ptrData, $rwData, $relocs)` (`MachO\ObjectWriter.php:29`, `Elf\ObjectWriter.php:32`). Function order is the
`Program::$functions` order; each function's code is appended to one `.text` blob, its symbol is global, its offset = running length.

### 6.1 Mach-O MH_OBJECT (`MachO/ObjectWriter.php`)

| piece | content |
|---|---|
| header (32 B) | `0xFEEDFACF`, cputype `0x0100000C` (arm64) / `0x01000007` (x86_64), subtype 0 / 3, filetype 1 (`MH_OBJECT`), 4 load commands, 600 bytes, flags `0x2000` (`MH_SUBSECTIONS_VIA_SYMBOLS`) |
| load commands (fixed 600 B) | `LC_SEGMENT_64` (472 B: 5 sections), `LC_BUILD_VERSION` (platform macOS, min 11.0), `LC_SYMTAB`, `LC_DYSYMTAB` |
| sections, in address order | `__TEXT,__text` at 0 (align 2^2 arm64 / 2^4 x86_64, `Target::machoTextAlign`, flags `0x80000400`), padded to 8; `__TEXT,__const` (`data`, 8-aligned blobs); `__DATA,__const` (`ptrData`, 8-aligned, relocated); `__DATA,__data` (`rwData`); `__DATA,__bss` (16-aligned zerofill, flag `0x1`, no file bytes) |
| file order | header, load commands, text, const, `ptrData`, `rwData`, relocations (text, `ptrData`, `rwData`), `nlist_64` symbols (16 B each), string table |
| symbols | local: `l_<name>` data symbols (`N_SECT`, `0x0E`; sections 2/3/4/5); defined external: `_<fn>` (`0x0F`, section 1); undefined external: `_<callee>` (`0x01`). `LC_DYSYMTAB` ranges: locals, extdef, undef |

### 6.2 ELF64 ET_REL (`Elf/ObjectWriter.php`)

Sections in order: `.text` (align 4 arm64 / 16 x86_64, `Target::elfTextAlign`), `.rodata` (8-aligned blobs), `.data.rel.ro` (`aw`), `.data`, `.bss` (NOBITS, 16-aligned), `.rela.text`, `.rela.data.rel.ro`,
`.rela.data`, `.symtab` (`sh_info` = first global), `.strtab`, `.shstrtab`, `.note.GNU-stack` (non-executable stack). Symbols: null, locals `l_<name>` (`STB_LOCAL|STT_OBJECT`, with size), then globals:
functions (`STB_GLOBAL|STT_FUNC`, with size), then undefined globals for every callee not defined here (libc). `e_machine` = 183 (arm64) / 62 (x86_64). No `.eh_frame`, no debug sections.
The runtime references no libc data symbol, so no GOT relocation is ever written; the day one appears the writer needs `R_AARCH64_ADR_GOT_PAGE` / `LD64_GOT_LO12_NC` (`elf.md`).

## 7. Adding a new instruction

Worked pattern: an op that already exists for another reason, `cmov` on x86_64, which `smod2` uses (`X64/Isel.php:479-493`). Do the same four things for a new one:

1. **Encoder.** `X64/Encoder.php`: a `case 'cmov': return self::e('', true, "\x0F" . \chr(0x40 | $imm), $r[0], $r[1]);` in `inst()` (table-driven ops go in `ALU`, `ALUI`, `SHI`, `SHCL`, `F7` or `SSE`).
   arm64: a `case` in `word()` returning the base word | register fields via `alu()` / `unary()` / `reg()` (and a range check for an immediate: copy `imm12()` / `scaled()`).
2. **AsmText.** The spelling of the same op in `X64/AsmText.php` (`RR` / `RI` / `R1` / `XX` tables or a `case`), `Arm64/AsmText.php` likewise. Without it `--emit-asm` and the encoder test throw.
3. **Isel.** Emit it from `X64\Isel::op` / `Arm64\Isel::op` with `$this->i('cmov', [$d, $s], self::CC['g'])`. Use only scratch registers ([abi.md](abi.md) §4); remember the
   other target needs its own sequence for the LIR op.
4. **Encoder test.** Add the op to the cross-check list in `tools/native_x64_encoder_test.php` (the `$cross` loops: registers x immediates / displacements) or
   `tools/native_probe_encoder_test.php` (`$cross`, plus its hand-written program for integer ops), and run it (section 8). A byte-for-byte match with the system assembler is the proof; an
   op that only a *running* program exercises (`movi`, `learip`, `jmp`, `jcc`, `call`: their targets are labels / relocations) goes into the hand-written program in the same file.
5. Document the op in the table above and, if it is a LIR-level construct, in [lir.md](lir.md).

## 8. Cross-checks

| check | what it proves | how |
|---|---|---|
| `--emit-asm` | the Isel output is right, independent of the encoder | `compile --backend=native --emit-asm`: `Target::asm` text to `<out>.native.s`, assembled and linked by `cc`; `bash tests/native/run.sh --asm` runs every case through it. If `run.sh` passes and `run.sh --asm` fails (or the reverse), the bug is in the encoder or `AsmText` |
| `tools/native_probe_encoder_test.php` (arm64, macOS) | (1) a hand-written program linked through `MachO\ObjectWriter` **and** through `AsmText`, both must print the expected 24 lines; (2) every float / byte / memory op's `Encoder` bytes equal `cc -c` + `otool -t` of its `AsmText` spelling; (3) the encoder throws on out-of-range immediates, bad labels, unknown ops | `php -d xdebug.mode=off tools/native_probe_encoder_test.php` (needs `cc`, `otool`) |
| `tools/native_x64_encoder_test.php` (macOS) | ~4000 x86_64 instructions (every fixed-size op over a spread of registers, base registers `rsp rbp r12 r13`, disp0 / 8 / 32, imm8 / imm32) byte-compared with `cc -arch x86_64 -c` of the `AsmText` spelling read back with `otool`; plus a hand-written program with calls, branches, rip-relative data, data relocations and `movi` widths, linked through the writer and through `AsmText`, run under Rosetta | `php -d xdebug.mode=off tools/native_x64_encoder_test.php`; prints `cross-checked N instructions` |
| `tests/native/run.sh --arch x86_64 [--linux] [--asm]` | the whole case suite on the other encoder / OS | [debugging.md](debugging.md) §7 |

Not byte-compared (their bytes depend on a relocation or label): arm64 `bl`, `adrp`, `addpo`, `b`, `bcond`, `cbz`, `cbnz`; x64 `movi`, `learip`, `jmp`, `jcc`, `call`. They are covered by running the
hand-written programs, and by the whole suite.

**Both encoder test tools write to a hard-coded scratch directory**: `/private/tmp/claude-501/-Users-taras-var-projects-manticore/bdae6896-1269-438c-b6e2-c2942776d8b6/scratchpad/enc` and `.../encx`
(`tools/native_probe_encoder_test.php:172`, `tools/native_x64_encoder_test.php:90`; `@mkdir` creates it recursively). On another account the directory is created under `/private/tmp`
and left behind; edit `$dir` (e.g. to `sys_get_temp_dir()`) before relying on them in CI.

## 9. Debugging an encoding mismatch

1. **Which side is wrong?** Run the case both ways: `bash tests/native/run.sh -k <case>` (our encoder) and `... --asm` (the system assembler over `AsmText`). Same output = Isel is at fault or the
   program is. Different = encoder or `AsmText`.
2. **Find the instruction.** The encoder tests print the first differing instruction (`FAIL: encoder vs assembler at <op> [regs] <imm>` with both byte strings, x64) or both whole hex blobs (arm64).
   For a real program: `--emit-asm --keep-ir` keeps `<out>.native.s` (`CompileCommand.php:371-374`: the `.s` is kept only with **both** flags).
3. **Read both objects.** Assemble the kept `.s` (`cc -c x.s -o a.o`) and disassemble: `otool -tv a.o` (Mach-O), `objdump -d` / `llvm-objdump -d` (ELF); relocations with `otool -rv` / `objdump -dr`.
   For *our* object: a native Mach-O `.o` is deleted after the link, so use `tools/native_dev.php <file.php> <out> --keep-o` (it keeps `<out>.native.o`), or cross-write an ELF one
   with `--os linux` (the object is written at `-o` and **not** linked, `CompileCommand.php:344,365-367`). Compare instruction by instruction.
4. **Common causes**: an immediate the assembler widened or relaxed differently (x86 `mov r64, imm`, rel8 branches: size differs, behaviour does not); a missing REX for `spl..dil` (`$byte` flag in `e()`);
   `rsp` / `r12` base without SIB, `rbp` / `r13` base with disp 0 (the `e()` special cases); an arm64 offset that is not a multiple of 8 reaching `ldr` (use `ldur`, `mem()` does); a shift or `andi` immediate
   outside what arm64 encodes (both targets throw, "shift out of range"); a condition code table off by one (`Arm64\Isel::COND` vs `Arm64\AsmText::CONDS`); a label in the wrong function (`AsmText` renames per function).
5. **A wrong reloc type** shows up at link time as `relocation ... out of range` or as an unresolved symbol: check `Target::machoReloc` / `Target::elfReloc` and that the writer lists the symbol
   (`undefined external` for every callee not defined, `MachO/ObjectWriter.php:115-122`).
