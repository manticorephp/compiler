# Native backend: compact IR

The backend's own data — LIR ops, the parked skeleton, machine instructions, live ranges — was one PHP object per
item, compiled by Manticore. This note says what each costs, what replaced it, and the plan for the layer still made
of objects (LIR ops). History and measurements: [stdlib.md §29](stdlib.md); memory model: §28.

## 1. What an object costs

Measured in the compiled compiler (a Manticore binary creating 1 M items, RSS delta; pool on, the default):

| item | bytes / item |
|---|---|
| `LirOp` (11 properties) + a 2-element `srcs` array | 220 |
| `Inst` (4 properties) + a 3-element `r` array | 186 |
| `Inst` with a label string, no registers | 154 |
| the same 4 fields as 4 typed lists (`list<string>`, `list<int>` ×2, `list<string>`) | 20–32 |
| the same packed into one string (`pack('qqqq')`) | 34 |

An object is a 24-byte header plus 8 bytes a property, rounded to the pool's 16-byte classes; every array is its own
block with a 56-byte header. A `list<int>` / `list<string>` stores the raw word (int unboxed, string a pointer to a
shared literal or an interned value), 8 bytes an element plus growth slack. Typed lists win on size and on access
cost (no unpack), so they are the representation; strings stay only where data is written once and read rarely
(parked text, the compile cache).

Two properties of the runtime shape the design:

- **The pool keeps its high-water mark.** Freed small blocks (≤ 512 B) go back to their size class's free list,
  never to the OS (memory-abi.md §7a). A transient burst of objects — one giant function's ops — stays committed
  for the rest of the compile. Big list buffers are plain `malloc` blocks and are returned when freed: per-function
  state that lives in a few large lists *does* die wholesale.
- **An array crossing a method parameter takes the element type of every call site** (`LirBlock::$ops`), so the
  lists travel inside an object (`InstList`, `Ranges`, `LirFunc::$skel`), never as bare array parameters.

## 2. Machine instructions: `InstList`

`Arm64\Isel` / `X64\Isel` append to an `InstList` (`src/Compile/Native/InstList.php`): parallel lists `op`
(string literal), `r` (registers packed: count in bits 0..3, register k in bits 4 + 8k, up to 7 of 0..255; a longer
or wider list sits whole in a side table, slot `-1 - index`), `imm`, `sym`. The encoders read the lists directly for
labels and branches and build one `Inst` for the instruction being encoded (`InstList::at`), garbage at once.
`Arm64\Encoder::relax` copies the list only when a branch is out of range. Relocations and marks leave the encoders
as parallel lists (`relocOff` / `relocSym` / `relocType`, `markOff` / `markIn`), which `CodePiece` and `Text` keep as
they are; `Reloc` holds the type constants only.

`Inst` stays the unit of hand-written code (`mainStub`, `FiberRuntime::code`, the encoder tests, `--emit-asm`'s
`Program::$functions`), turned into a list with `InstList::of`; the compile cache's text format is unchanged.

## 3. Live ranges: `Ranges`

`Ranges::compute` kept an array per vreg for its events (`occ`, `occB`, `up`, `defB`) and one for its segments —
four to five arrays a vreg, most of a big function's selection peak. Now: events counted per vreg, then filled into
two flat lists grouped by vreg (CSR: `gat[v] .. gat[v+1]`); live-on-entry and def blocks are derived from the
vreg's own events (a block whose first event is a use is live on entry; an op's uses precede its def); the segments
of every vreg sit in one list `seg` with `at[v]` / `to[v]`, and `start` / `end` are lists indexed by vreg (-1: no
range). `RangeScan` asks `vregs()` for the vregs that have a range.

## 4. The parked skeleton: `Skel`

A parked body (`Program::park`) kept its skeleton as `LirBlock`s: 8.1 M blocks, their op lists and 2 M unique
terminators, ≈ 1.4 GB of the self-compile, alive from lowering to the function's turn in the inline loop. Only the
whole-program passes at the start of `Program::link` read it — `EhVerify::leaves` / `check` / `tolerate` / `strip`,
`Program::raises`, `Lower::runtimeRoots`, the `Inline` constructor (call graph, sizes, hot functions) — and nothing
after the `Inline` constructor.

`Skel` (`src/Compile/Native/Skel.php`) keeps it as one `list<int>` per function, `LirFunc::$skel`, with `blocks`
empty: per block `[id | w << 32, n, op × n]`, an op either a terminator packed whole (op, cond, two 26-bit targets)
or `-1 - k`, the k-th op of a per-link table of shared call / `adr` / `setexc` shapes. Readers call `Skel::view($f)`,
which answers the live blocks or builds the skeleton's as transient objects for one function; `tolerate` / `strip`
run over such a view and `Skel::park($f, false)` stores it back. `Skel::release` drops every skeleton and the shared
table right after the `Inline` constructor; a read after that throws.

## 5. Text that stays: parked bodies, the codec, relocations

- **Parked bodies** are `PartCache::encodeLir` text deflated with zlib level 1 (`gzdeflate`, FFI libz): the
  self-compile's 787 MB of parked text is 214 MB; inflate + decode at the body's turn costs nothing visible in the wall.
- **The codec** decodes block by block and line by line (`strpos` walks, not one `explode` of the whole text — that
  was the giant body's text a second time, in small strings the pool keeps), shares op names and conditions (an
  exploded field is its own string per op), and `encodeInsts` grows one string.
- **Relocations**: a function decodes its own copy of every symbol it names, and its relocations kept those copies for
  the whole link (10 M relocations); `Text::piece` and `Program::references` intern them. A relocation's offset and
  type share one int (`off | type << Text::TYPE_SHIFT`).

## 6. LIR ops: the plan (not done)

`LirOp` (220–308 B with its `srcs`, ≈ 1 KB / op of working set through decode, the passes, ranges and selection) is
the remaining large consumer: a giant function's body (~1.1 M ops in the self-compile) at its unpark, and every
function's body while it is lowered. The conversion waits until the lowering's current rework (`Lower*.php`) has
merged: every producer there writes `new LirOp(...)` into `$block->ops`.

Target representation — a per-function op arena, LLVM-like, in `LirFunc`:

| list | content |
|---|---|
| `code` | op id (a small table: `const` = 1, `add` = 2, …) \| `hasImm` \| cond (4 bits) |
| `dst`, `a`, `b` | dst vreg, first two sources (-1 none) |
| `imm` | immediate |
| `aux` | symbol index into the function's symbol table (`sym`), or terminator targets `t1 \| t2 << 32` |
| `more` | index into `args` of sources past the second (calls), with the count |
| `pos` | `line \| scope << 32` |
| `args` | overflow sources, flat |

Blocks become `LirBlock { id, list<int> ops }`: op indices into the arena. Removing an op drops its index;
inserting one appends to the arena and splices the index; the arena is compacted (renumbered in layout order) after
`Optimize::run` and before `RangeScan`, and released wholesale after selection. ~8 ints (64 B) an op plus its index,
against 220–308 B and an allocation each.

Steps, each byte-identical on tests/native and the self-compile object:

1. **Arena + accessors.** `LirFunc` gains the lists and `op(i)` / `srcs(i)` / setters; `LirOp` stays as the
   *builder value* producers create, absorbed into the arena by `LirBlock::add(LirOp)` (the only change to producers:
   `$b->ops[] = new LirOp(...)` → `$b->add(new LirOp(...))`, mechanical, done after m16 merges).
2. **Codec.** `PartCache::decodeLir` / `encodeLir` read and write the arena directly — the unpark spike (≈ 300 B / op
   on syn1's 772 k-op body) goes first, with no pass changed (passes read through `op(i)` materialising a `LirOp`
   until converted).
3. **Passes**, hottest first: `Ranges` / `RangeScan` (read only), `Isel` (read only), `Dce`, `Gcse`, `LocalOpt`,
   `Sink`, `Retarget`, `CfgClean`, `SlotPromote`, `Licm`, `Inline::inlineAt` (copies a callee's arena with vreg and
   block offsets — a list copy instead of an object per op), `EhVerify`. Each converted pass reads fields from the
   lists; the `LirOp` materialisation path is deleted when the last reader is gone.
4. **Producers** (`Lower*`, `*Runtime`, `LirBuilder`): `$b->add(...)` then direct `LirBuilder` emitters that write the
   lists without the transient `LirOp`.
