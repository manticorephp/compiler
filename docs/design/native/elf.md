# Native backend: ELF arm64 / Linux (M10)

Status: landed on `spike/native-elf`. `compile --backend=native --os linux` writes a Linux aarch64
relocatable object (or GNU as text with `--emit-asm`); `cc` on Linux links it. Mach-O output is unchanged
(byte-identical objects and binaries against the base compiler).

## Target selection

`--os linux|darwin` (native backend only, `CompileArgs::$targetOs`). Empty = the host, as in the LLVM path
(`target_os_family()`; there is no `--target` option on the LLVM path). When the target OS differs from the
host the compiler cross-compiles: it writes the object (or `.s`) to the `-o` path and does not link. The
choice is stored once in `Compile\Native\Target::$linux`; `Target` is the single per-OS table.

## Pieces

| File | Role |
|---|---|
| `Native/Target.php` | the ABI table below |
| `Native/Elf/ObjectWriter.php` | ELF64 ET_REL writer, same `writeObject` signature as the Mach-O one |
| `Native/Arm64/AsmText.php` | `Target::$linux` switches to GNU as syntax (`renderElf`) |
| `Native/Arm64/Isel.php` | variadic calls follow `Target::variadicOnStack()` |
| `Native/Runtime.php`, `CellRuntime.php` | `ru_maxrss` unit, `memcmp` int result |
| `tests/native/run.sh --linux [--asm]` | cross-compile on the host, link and run the batch in the lima VM |

## ELF object layout

Sections: `.text` (align 4), `.rodata` (8-aligned blobs), `.data.rel.ro` (`aw`, pointer-bearing read-only
data), `.data`, `.bss` (16-aligned), `.rela.text`, `.rela.data.rel.ro`, `.rela.data`, `.symtab`, `.strtab`,
`.shstrtab`, `.note.GNU-stack` (non-executable stack). Data symbols are local `l_<name>` (STT_OBJECT with
size), functions global STT_FUNC with size, every callee not defined here is an undefined global (libc).

Relocations (RELA; the addend is in the entry and the patched word is zero):

| Encoder reloc | ELF type |
|---|---|
| `bl` (`BRANCH26`) | `R_AARCH64_CALL26` (283) |
| `adrp` (`PAGE21`) | `R_AARCH64_ADR_PREL_PG_HI21` (275) |
| `addpo` (`PAGEOFF12`) | `R_AARCH64_ADD_ABS_LO12_NC` (277) |
| pointer word in `.data.rel.ro` / `.data` | `R_AARCH64_ABS64` (257), addend = the word's value |

Only `ADD_ABS_LO12_NC` is needed for the page offset: the backend materialises every data address with
`adrp` + `add` and never folds an offset into a load or store, so no `LDST*_ABS_LO12_NC` is emitted. The
runtime references no libc data symbol (`stdout`, `errno`...: output goes through `write(2)`), so no GOT
relocation is emitted either; the writer would need `ADR_GOT_PAGE` / `LD64_GOT_LO12_NC` the day one appears.

## ABI table (`Target`)

| Difference | Darwin | Linux | Handled |
|---|---|---|---|
| global symbol name | `_name` | `name` | `Target::sym()`; the Mach-O writer keeps its own `_` |
| data symbol in `.s` | `adrp x, s@PAGE` / `add x, x, s@PAGEOFF` | `adrp x, s` / `add x, x, :lo12:s` | `AsmText` |
| `.s` directives | `.section __TEXT,__text`, `.zerofill`, `.subsections_via_symbols` | `.text`, `.section .rodata`, `.data.rel.ro,"aw"`, `.bss` + `.zero`, `.type f,%function`, `.size`, `.note.GNU-stack` | `AsmText::renderElf` |
| local labels | `L0_5` | `.L0_5` | `AsmText` |
| variadic args (`dprintf`, the only variadic libc call) | on the stack | registers (AAPCS64) | `Target::variadicOnStack()` in `Isel::call` |
| `getrusage` `ru_maxrss` | bytes | KiB | `Runtime::PEAK` multiplies by 1024 |
| `int` result of libc (`memcmp`) | w0 happens to arrive sign-extended | upper half of x0 is zero | `CellRuntime::strOrder` sign-extends on Linux only |
| errno | not used by the runtime | not used | none (`__error` vs `__errno_location` never appears) |

libc calls the runtime makes: `malloc calloc realloc free memcpy memset memcmp write dprintf exit getrusage`.
No Darwin-only call exists.

`x18` is the platform register on Darwin and free on Linux; the allocator never hands it out on either (it is
in no register set), so it stays reserved for simplicity; Linux could gain a register by adding it to
`RangeScan::TMP`.

## Testing

`bash tests/native/run.sh --linux` (ELF writer) and `--linux --asm` (GNU as) compile all cases on the Mac,
copy the objects into a VM-local temp dir (the lima mount is read-only), `cc` and run them in one
`limactl shell docker` call, tar the results back and diff against `expected/`. VM: Ubuntu aarch64 with
`gcc` + `libc6-dev` installed through apt. `NBE_EH_ASSERT=1` passes through the compile step as on the Mac.

## Deviations and open items

- `Target::$linux` is process-global static state (like `Isel::$noLeaf`); fine for one compile per process.
- The `memcmp` sign extension is Linux-only so the Mach-O output stays byte-identical; Apple's memcmp
  returns a sign-extended value in practice, but the ABI does not promise it. Making it unconditional would
  add two instructions on Darwin.
- Dynamically linked glibc only. Not done: static linking, musl / alpine (the LLVM path has it). The writer
  emits plain symbols and no `.eh_frame`, so musl needs nothing new except a musl `cc` in the test VM and
  re-checking the int-result and `dprintf` assumptions against it.
- `--emit-asm` text is assembled by `cc`, so it also cross-checks the encoder against GNU as.
- Still Linux gaps beyond M10: the full `tests/aot` corpus natively (M9/M13), x86_64 (M14, reuses this
  writer with different relocation numbers), the cache / weak symbols (M12 needs STB_WEAK in `Elf\ObjectWriter`).
