# Native backend: compact IR

The backend's own data — LIR ops, the parked skeleton, machine instructions, live ranges — was one PHP object per
item, compiled by Manticore. This note says what each costs, what replaced it, and why the layer still made of
objects (LIR ops) stayed objects (§6). History and measurements: [stdlib.md §29](stdlib.md), §32; memory model: §28.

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
which answers the live blocks or builds the skeleton's as transient objects for one function; `tolerate` (cleanup
functions) runs over such a view and `Skel::park($f, false)` stores it back. `Skel::strip` strips every other parked
body on its list in place, and `Skel::ops` hands the inliner's call graph the shared ops without blocks (§6). `Skel::release` drops every skeleton and the shared
table right after the `Inline` constructor; a read after that throws.

## 5. Parked bodies, the codec, relocations

- **Parked bodies** are `PartCache::encodeLir`'s binary form (since 2026-11-24, §6): a short text header (counters,
  file, float / cell vregs, inline notes, scopes, the symbol table, the table of op names and conditions), then per
  block its id and op count, per op the name's index, a flag byte (source count, which fields follow; a second byte
  for cond / targets / scope) and those fields as LEB128 varints (an immediate zigzagged); an op's line and scope only
  when they change. 11.5 bytes an op, 257 MB for the self-compile (the deflated text it replaced was 222 MB, the text
  787 MB), no deflate. The same form crosses the `-j` pipe and sits in cache entries (`npc8`, cache.md §2).
- **The codec** encodes one string per block and joins them once; it decodes with `ord()` and an inline one-byte
  fast path per varint (no `explode`, no number parsing), and maps decoded op names back to their literals.
  `encodeInsts` grows one string.
- **Relocations**: a function decodes its own copy of every symbol it names, and its relocations kept those copies for
  the whole link (10 M relocations); `Text::piece` and `Program::references` intern them. A relocation's offset and
  type share one int (`off | type << Text::TYPE_SHIFT`).

## 6. LIR ops: measured first, then what shipped (2026-11-24, `spike/native-lirop`)

The plan this section held — every function's ops in a per-function arena of int lists (`code`, `dst`, `a`, `b`,
`imm`, `aux`, `pos`, `args`), blocks as lists of op indices, ~64 B an op instead of the 220–308 B of a `LirOp` with
its `srcs` — rested on the belief that the per-op object and its refcounting were the largest cost of the cold
backend. Measured before building it, they are not.

**Where the time was** (self-compile `-j 9`, base 6dd4c82bc; [stdlib.md](stdlib.md) §32 has the table): of 520 CPU
s, inline + optimize 138 s and range scan + selection 130 s ran in the workers; serially, lowering 59 s (of it parking
19 s) and the link start 27 s. Per op that is 7–8 µs through inline + opt and as much through ranges and selection —
thousands of cycles an op, far beyond any object cost. Sampled (`sample` on a worker; a frame-pointer build,
`MANTICORE_FRAME_POINTERS=1`, for call stacks) the top was hash-map work (`__mir_array_index_find`, `set_int`,
`index_build`), malloc / free and memmove, `strtod` / `explode` under the text codec, and deflate.

**What a `LirOp` costs against an arena**, a compiled program over 2 M ops (ns an op):

| | objects + `srcs` | arena (int lists) |
|---|---|---|
| build | 122 | 137 (seven list appends) |
| count uses into a map keyed by vreg | 148 | — |
| count uses into a list indexed by vreg | 41 | 28 |
| rewrite a third of the ops | 48 (a new object each) | 15 (in place) |

The map → list change is 3.6×; the arena adds 1.5× on top of it, and building one costs no less. So the round
changed what the passes keep per vreg / block, and the codec, and left `LirOp` as it is:

1. **Binary codec** (`PartCache::encodeLir` / `decodeLir`, §5): parking, the `-j` pipe and the cache read and write
   LEB128 varints, not text — no number formatting, no `explode`, no `strtod`, no deflate. 222 MB deflated text →
   257 MB binary for the self-compile's 22.3 M lowered ops (11.5 B an op); parking 19 → 12.8 s.
2. **Per-vreg / per-block state in lists** (`LirFunc::vregZeros`, lists over `nextBlock`): `Dce`, `Sink`,
   `Retarget`, `LocalOpt` (state stamped with the block's turn instead of a map per block), `Gcse` (pairs per vreg
   as linked lists; gen / kill / in / out as flat word lists updated in place), `CfgClean`, `EhVerify::strip`,
   `RangeScan` (`Alloc::$reg` / `$slot` lists, hint / partner / pool probed lazily, a counting sort by start),
   `Ranges` (stamped block sets; a one-def single-block vreg in one step), the selectors' float marks.
3. **This program's own traps**, each found by the profile: `sort` / `rsort` / `in_array` / `array_fill` are
   prelude PHP monomorphized to cell vectors here (`sort$mono$p0_vec_cell`), so a typed list through them pays
   cells — the passes use typed loops (`LirOp::reads`, a typed merge sort, `words()`); a list still referenced by a
   local is copied by the next append to it (the range scan's register lists: scan 3007 → 627 ns/op from that alone);
   a `switch` over strings compares loosely case by case (`LocalOpt` switches on small ints); decoded op names map
   back to their literals so `$op->op === 'add'` is a pointer compare; a one-element list literal popped with
   `array_pop` read its element back as null (repro `tests/aot/repro/wrong/array_pop_literal_int_local_null`) — the
   walks use an append-only queue.
4. **Link start without transient skeleton blocks**: `Skel::strip` strips a parked body on its int list,
   `Skel::ops` feeds the inliner's call graph from the shared skeleton ops.

`NBE_OPT_BENCH` over a corpus dumped by `NBE_DUMP_PRE` (debugging.md) measures each pass in ns per op, with a digest
of the selected code; every change above kept the digest, the ELF objects of every native case (arm64 + x86_64) and
the self-compile's sections byte-identical.

**What is left of the op layer.** Decoding a body is ~160 ns an op, nearly all of it `LirOp` + `srcs` construction;
the passes after this round run at 100–620 ns an op each (bench, single thread): `LocalOpt` 622 (CSE keys built as
strings), `Gcse` 555, selection 593, `Ranges` 995, the scan 447. An arena would take the decode and the rewrite cost
(and ~150 B an op of working set) but not these; the next steps by measured size are the string keys of
`LocalOpt` / `Gcse`, `Ranges`' per-vreg walk, selection's string dispatch on op names (an int op code in `LirOp`
would turn every `$op->op === '…'` into an int compare), and the serial lowering (~36 s outside parking), which is
not op-layer work at all. The arena stays a candidate for memory (a giant body's ~1 KB / op working set), not for
speed.
