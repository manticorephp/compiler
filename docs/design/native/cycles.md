# Native backend: cycle collector

Status: design + build (branch `spike/native-cyc`, 2026-11-21). Code: `Native\CycleRuntime` (LIR helpers), the
per-class edge rows in `Native\LowerObjects` / `LowerClosures`, the release hooks in `Native\ObjectRuntime`.
Issue #669 and the `gc_*` / `cc_*` / `*_cycle_*` cases of `tests/aot`. Layouts: `MemoryAbi` only (object rc word §3.1,
array header §4.1, REF box, cells).

## 1. What php does and what the cases ask

- A refcount decrement that leaves a value alive makes it a POSSIBLE ROOT (purple, buffered). `gc_collect_cycles()`
  (and an automatic run once the buffer holds 10 000 roots, threshold adaptive) runs synchronous trial deletion
  (Bacon–Rajan): MarkGray subtracts every internal edge, Scan keeps what an external count still reaches,
  CollectWhite gathers the rest. Destructors of the garbage run first (once, in discovery order), then it is freed.
  The return value counts freed objects (closures included; arrays and strings are not counted by the cases).
- `gc_disable()` stops only the automatic run; roots are still buffered and an explicit call still collects.
- `gc_status()['roots']` is the live buffer (superset: acyclic objects are never buffered).

## 2. Design

**Nodes are objects** (classes, closures — natively a closure is an object) **and shared arrays**. Every object carries
the `MemoryAbi` rc word (rc low 32 bits signed, colour bits 56–60, buffered bit 63, root slot bits 32–55), so the
collector's state lives where the LLVM path keeps it and no layout changes.

**A container held once is a transparent edge.** When the collector meets an array buffer or a REF box (a by-ref
capture or a REF cell) from a node's slot and its count is exactly 1 — the slot is its only holder — its counted
elements are that node's children. A REF box with a count above 1 is not entered, so whatever it reaches keeps an
external count and survives (a leak, never a premature free).

**A shared array (COW, count above 1) is a node**, as in php: a collection's elements and its snapshot are one buffer
two slots hold (Doctrine's `PersistentCollection`), and an entity its elements point back to was never freed while the
buffer was not entered. Its trial count and colour live in its own rc word, the colour in the bits an object's word
keeps it in, for the length of one pass: `nrt_cc_sh` lists the coloured buffers, and the pass clears them before it
returns, so no destructor, drop or COW test sees one. It is never garbage itself: the drops of its dead holders free
it. A buffer of scalars or strings has no edges and is skipped by its hint. Arena arrays, the immortal
empty array and static boxes are never entered. An object reached through a cell is a node only when its tag word is
`RC_TAG_MAGIC` (enum singletons and markers are skipped).

**The walk is the drop.** What the collector subtracts must be exactly what the drop releases, or a count goes wrong
and a live object is freed. Each class / closure descriptor gets one word, `ClassTable::ccAt()`, pointing at an edge
table `[n, (offset, code)…]` built from the same slot flavours the drop fn uses (`dropFlavorOf`, the closure capture
kinds): obj, cell, array (by its element hint, as `__nrt_a_dtor` walks it), and boxes of an obj / cell / array value.
One generic walker (`__nrt_cc_kids`) interprets the table, so there is no per-class collector code.

**Acyclic classes.** The edge table exists only for a class that can lie on a cycle of the class graph (nodes: classes
and closure literals; an obj slot of type X reaches every instantiated subclass of X; a cell, array, box or `object`
slot reaches everything). A class off every cycle gets no table: its objects are never buffered (coloured GREEN on
their first decrement) and are walked as leaves — a garbage leaf is still freed, its own members by its ordinary drop.

**Freeing restores counts, then drops normally.** CollectWhite colours each white node DEAD and adds every edge's
count back (white and black children alike), so after it every count is real again. The destructors run (DTOR_ONLY
mode, as the shutdown sweep). If any ran, the garbage set is re-validated by a second trial deletion rooted at it —
a destructor may have stored a garbage object somewhere live (resurrection); what turns black leaves the set. Then
every garbage node's ordinary drop fn runs (members released: strings, arrays, boxes, Ds buffers — no separate
"drop the non-object members" code), and a release that brings a DEAD object to 0 returns at once: the collector
frees it. Last, each garbage block goes back to the pool and its handle is freed.

**Iterative.** MarkGray / Scan / ScanBlack / CollectWhite use two explicit malloc'd stacks; a 100 000-node list in a
cycle does not recurse.

**Roots.** `__nrt_obj_release`'s fast path, after the decrement left rc > 0, tests the colour field: only a BLACK (0)
object calls `__nrt_cc_root` — PURPLE (already buffered), GREEN (acyclic) and DEAD skip on one `tst`. The root
records its buffer slot; an object that reaches rc 0 while buffered is swap-removed in O(1) (`__nrt_cc_dying`, from
the release slow path). A collection swaps the root buffer for an empty one first, so a root added while it runs
(by a destructor) lands in the next collection's buffer.

**Automatic runs.** Reaching the threshold sets a flag; the collection runs at the next pool chunk refill
(`__nrt_pool_refill`) or large-object `calloc` — an allocation is the safe point (nothing half-released), and it
costs nothing on the inlined allocation fast path. Garbage piles up as memory, so a refill follows it. php's
threshold adaptation: a run freeing < 100 raises it by 10 000, a productive one lowers it toward the default.
`gc_disable()` clears only this trigger. A destructor exception during an automatic run is kept and raised by the
next `gc_collect_cycles()` (the allocation helpers stay nothrow; php raises it at the allocation). An explicit
`gc_collect_cycles()` raises what its destructors threw (the first, later ones chained as its previous) after it.

**Not traversed** (their cycles leak, as before): generators (no edge table), `Manticore\Ds` / `SplFixedArray`
buffers (natively a handle into a static PHP registry, so the elements are held by a root), shared REF boxes.

## 3. Cost

Off the cycle path: one `and` + branch on every object decrement that leaves rc > 0; one load + branch per pool
refill. Measured 2026-11-21 (Apple M-series, load average 40–60, best of 7, base = `spike/native-backend` 810af9c38):

| bench | base | collector | note |
|---|---|---|---|
| `share` (1e8 calls passing objects of an ACYCLIC class) | 0.56 s | 0.57 s | GREEN after the first decrement: noise |
| `graph` (live cyclic-class graph walked through arrays) | 0.23 s | 0.24 s | |
| `vec`, `dispatch` (tests/native/bench) | 0.07 / 0.08 s | 0.07 / 0.09 s | noise |
| `list` (tests/native/bench ×5: 25M nodes of a self-typed class) | 0.54 s | 0.62 s | +15%: every node is rooted once (rc 2 → 1) and unrooted at its free |
| `tree` (binary trees, 21M nodes, a recursive walk retains each node) | 0.35 s | 0.42 s | +20%, same cause; peak RSS 31 → 38 MB (root buffer) |

The cost of the last two is the Bacon–Rajan root buffering php pays too (`gc_possible_root` on a decrement to non-zero,
`GC_REMOVE_FROM_BUFFER` on the free), ≈3.5 ns per rooted object; with `gc_disable()` it is the same (no collection
runs there). Generations (LLVM's old/young buffers) are not ported.

## 4. Limits

- **A cycle whose last external reference was an array or a shared buffer** is found only once one of its objects is
  decremented again: an array decrement roots nothing (a REF box decrement roots its
  object value). php buffers arrays as roots too.
- `Manticore\Ds` / `SplFixedArray` cycles (`ds_vec_cycle_leak`, `ds_map_cycle_leak`, `splfixed_cycle_leak`): natively
  the elements live in a static PHP registry (`Buf.php`, `HMap.php` twins), which is an external holder. The path is
  native buffer builtins over the `MemoryAbi` `BUF_*` / `HMAP_*` blocks, then edge codes walking them as LLVM's
  `__cc_nbuf_walk` / `__cc_hmap_walk` do.
- `gc_collect_cycles()` counts freed objects (closures included); php also counts the arrays it frees.
- `gc_status()` keeps the stdlib's static counters except `roots`.

## 5. Result (2026-11-22)

- **Cases**: 15 of the 18 collector cases now pass (`gc_cycles`, `gc_cycles_flat`, `gc_disable_enable`,
  `gc_generations_old_cycle`, `gc_acyclic_class_*`, `gc_buffered_root_freed`, `gc_root_dies_mid_collection`,
  `gc_cycle_through_untyped_props`, `gc_cycle_cell_prop_free_order`, `cc_collected_cycle_skips_destruct`,
  `cc_cycle_typed_array_buffer_leaks`, `closure_capture_cycle_collected`, `closure_cycle_collect_modes`,
  `closure_cycle_union_prop`); the three Ds / SplFixedArray ones are §4. All 67 gc / destructor / cycle cases are clean under
  `NBE_CHECK=1 NBE_POOL_POISON=1`. Native tests `nat_cc_basic`, `nat_cc_closure` (a closure capturing itself by reference,
  #669's shape), `nat_cc_array`, `nat_cc_dtor` (order, resurrection, a throwing destructor), `nat_cc_auto`.
- **Tally** (all `tests/aot`, macOS arm64, `--run`): 2963 cases, pass 2553, wrong 48. Every one of the 48 is wrong
  with the base compiler too.
- **Gates**: `tests/native/run.sh` 442/442 plain, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`, `--linux`; `--arch x86_64` 408 + 34
  OpenSSL skips; `bin/build` twice byte-identical; `xfail.sh` 91 XFAIL, 0 XPASS.
- **LLVM impact**: none — only `src/Compile/Native`, native docs and native tests change.
