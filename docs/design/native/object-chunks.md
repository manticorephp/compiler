# Native backend: an object per chunk (roadmap row 4b)

Status: first part as built, 2026-11-25, branch `spike/native-objchunk` (off `spike/native-backend` ee666e893).
Related: [parallel.md](parallel.md) §8 (the chunks), [cache.md](cache.md) (the per-function cache),
[module-cache.md](module-cache.md) (#814), `gaps.md` "Build-speed roadmap" rows 2, 4, 4b.

Goal: each lowering chunk becomes an object of its own, cached on disk by content, so an unchanged chunk costs
nothing past its key and the parent only links; the end state is "front end + the changed chunk + link".

## 1. What one compile does now

```
front end → lowering (forked per chunk, parallel.md §8) → link start (leaves, tolerate + strip, inline graph)
  → chunk keys + chunk-cache lookup → inline loop over the functions of missed chunks and the program object
  → program object (parent) + chunk objects (forked writers, or the cache) → cc <program.o> <chunk objects…>
```

- **Chunks** are the lowering chunks of parallel.md §8 (source file; file-less bodies by class / namespace; past 256
  functions split by `crc32(name)`), named by their group (`<file>`, `#<class|ns>`, `…#<part>`). The names, not
  sizes or `-j`, decide membership, so a chunk is the same unit in every compile of the same program.
- **The program object** holds everything that is not a lowering chunk's: `__main`, static initialisers, dead-function
  traps, raise / late / class functions, trampolines, generator resume bodies, runtime helpers, the crash-trace
  functions, `main`, fiber code — and **all data**: literals, class tables, descriptors, `ptrData` / `rwData` and
  their relocations, bss, the crash table. Its contents follow from program-wide demand, so it is rebuilt every
  compile; its functions still go through the per-function cache (cache.md).
- **A chunk object** holds every function of its chunk, its code only: no data. Every function and data symbol of
  every object is a private external (Mach-O `N_PEXT`, ELF `STV_HIDDEN` global) under its mangled name, so objects
  reference each other by name and the binary exports nothing new; `main` stays the one public symbol. Literal data
  lives once, in the program object (no duplicates, no `linkonce`).
- **Link**: `cc` over the program object and the chunk objects in name order; on Linux `-fuse-ld=lld` when `ld.lld`
  is installed. A cross build (`--os` / `--arch` foreign) writes `<out>` (the program object) and `<out>.c<n>.o`,
  and lists the chunk objects by basename in `<out>.ldflags` before the libraries: link from the output's directory
  (`tests/native/run.sh --linux` does). `--keep-ir` keeps them beside the object, cached ones copied.
  `NBE_OBJ_CHUNKS=0` writes one object as before.

## 2. The design questions

### 2.1 Whole-program answers (EhVerify leaves, callers, `Inline::deps`, budgets)

Settled for this round: **computed once, in the parent, as today** (the link start over the skeletons), and shipped
to the workers with the jobs as before. The per-caller budget (parallel.md §2) already made each function's result a
function of its own LIR and its callees' final bodies, so no budget crosses a chunk boundary.

Per-chunk summaries in place of the link start were measured against what they must reproduce and deferred:

- `EhVerify::leaves` is a least fixpoint whose per-function transfer is not a disjunction of callee bits (a `chkexc`
  after a call that never leaves is stripped, which makes its pad unreachable, which removes the calls in the pad), so
  a summary is the skeleton itself; mixing cached bits with recomputed ones can settle on a larger, self-justifying
  fixpoint in a cycle that spans a cached and an edited chunk: correct (more checks kept) but not the cold output.
- Three inputs of `Inline::into` are *reverse* facts — `refs === 1` (the single tier), `hotFn` (reachability from
  `__main` through hot blocks: `takes`) and `maxArgs` (`inlinable`) — that depend on callers anywhere, so a summary
  must carry each chunk's contributions (call sites per callee with hot flags, argument counts) and the parent must
  sum them; cheap, but only worth it once lowering is skipped too (§2.4).

### 2.2 Cross-chunk inlining

**Program-wide, unchanged**: a function in one chunk inlines a callee in any other chunk or in the program object, as
before; codegen per function is the cold codegen. This is the ThinLTO-import shape already: a cache hit's bundle
exports, per function, the optimized body its callers copy (only for bodies some call site could inline,
`Inline::inlinable`), and a chunk's key holds each callee's key (Merkle), so a chunk misses exactly when a body it may
copy changed. Chunk-local inlining was not built: module-cache.md measured inlining off (its upper bound) at
dispatch +60 %, vec +43 %, concat +15 %, and `list` overflowing its stack.

One change: **every function is selected**. Before, a copyable function inlined at every call site was never
selected (`Program::live`); whether a function stays referenced is a whole-program fact, and an object that depends on
it would depend on the rest of the program. Now a chunk object holds every function of its chunk, so it is a function
of its own functions' keys alone. Cost, measured (§4): the extra selections of small bodies, and their bytes in the
binary.

### 2.3 Keys and the chunk cache

Function key (objects mode, computed in call-graph order before the loop, `Program::chunkHits`):
`sha1(LIR as lowered — the parked form, or the live body of a generated function — , 'T'|'N' (Inline::takes),
Inline::chunkState)`, where `chunkState` lists per callee, sorted: its key when `into` may copy it (in the program,
outside the SCC, not outlined), else `~` / `?`, and the one-reference, recursive and leaf bits. The parked form is
the lowering's output before strip / tolerate; both follow from the callee leaf bits in the state, so the key covers
the body the inliner receives. The front end's and lowering's program-wide tables reach a function only through its
lowered LIR (class ids, offsets, symbols are spelled out in it), so the key covers them.

Chunk key = `PartCache::key` (target, knobs, compiler identity) over the chunk's name, its functions' symbols and keys
in layout order, the Mach-O DWARF switch, `NBE_EH_ASSERT` and the program's unit (the DWARF compile unit name).

Store: `PartCache`'s directory (same identity rule, same keep-N pruning of other compiler identities): `c-<key>.o`
and `c-<key>` (format `ncb2`: per function its symbol, final size, function cache key, copyable body or empty, code
size, marks, debug scopes, instruction count, and in a self-compile its part of the backend id, cache.md §10). A hit makes its functions final without running `step` (the `-j`
scheduler never sees them; their bodies and keys travel to the workers with the jobs like any final dep), and the
link takes the cached object as it is. A bundle that lacks a body some call site of this program could now inline (a
caller with more arguments widened `inlinable`) is a miss.

### 2.4 Skipping the lowering (not built)

An unchanged chunk still lowers: the chunk key is a key over the lowered LIR. A key over the MIR instead needs every
input of `Lower` named, and lowering reads beyond the function's own MIR: other functions' signatures everywhere, and
other functions' **bodies** at least in `LowerClosures` (`storedType($byName[$from]->body, …)`: a closure's capture
type from its creator's body), the reachability walk, `cellReturns`, `trefScan`, `dynRefUsed`, `refForms`. A sound
MIR key = the chunk's MIR + a hash of all signatures, classes and those program-wide scan results + the bodies each
chunk's lowering read (recorded per chunk). Then a hit chunk also replays its lowering delta (`parDelta`, per chunk
instead of per worker) and its skeletons for the link start (§2.1), or a summary of them.

### 2.5 Linking

`cc` over N objects; macOS `ld` links the self-compile's 1074 objects in 0.5–0.8 s (one object: 0.8–1.2 s). lld on
Linux when `ld.lld` is on the PATH (not installed in the measured VM; GNU ld: 3.0 s, §4).

## 3. Determinism

A chunk object's bytes follow from its functions' code pieces (each a function of its key, as before), their order
(layout order within the chunk) and the debug tables of those functions; the symbol table lists undefined symbols in
first-use order. So the same input gives the same bytes for every chunk object, for any `-j` and cold or warm; the
program object likewise. The final binary differs from the one-object layout (function order across objects, symbol
names); byte identity of the binary to the old layout is not a goal.

## 4. Measurements

[stdlib.md](stdlib.md) §36. Self-compile `-j 9`, base → new: cold 129.9 → 125.2 s, warm 104.0 → 97.3 s, warm after a
one-method edit 104.7 → 97.6 s (backend after the front end 35 → 28.5 s warm), parent peak 4.5 → 3.85 GB cold; runtime
of the benches equal; chunk objects byte-identical for any `-j`. Linux: the chunk objects link (3.0 s, GNU ld) where the
single 224 MB object no longer does (`R_AARCH64_CALL26` out of range).

## 5. What remains

1. Lowering skipped for an unchanged chunk (§2.4): the MIR key with recorded body reads, a per-chunk lowering delta.
2. The link start from per-chunk summaries (§2.1): skeletons or transfer summaries cached per chunk, reverse facts
   summed in the parent.
3. Then the parent's remaining work is the front end, the program object and `cc`.
