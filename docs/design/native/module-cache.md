# Native backend: incremental rebuilds (#814)

Status: 2026-11-24, branch `spike/native-cache` (off `spike/native-backend` 004b494d6). Issue: #814. Related:
[cache.md](cache.md) (the per-function compile cache this builds on), [parallel.md](parallel.md) (`-j N`),
[compact-ir.md](compact-ir.md), `gaps.md` "Build-speed roadmap" row 2.

Goal: rebuilding after a small edit re-runs the backend only for the code that changed, output byte-identical to a
cold build.

## 1. What a warm rebuild cost before this round (measured)

Self-compile (`compile --backend=native --no-analyze -j 9 src`, macOS arm64, cache on, base 004b494d6 + the trace
knob), same compiler binary for every run, so the part cache is valid across them:

| phase | cold | warm, no change |
|---|---|---|
| front end | 160 s (load ~260) | 73 s |
| lowering (of it parking) | 122 s (38 s) | 65 s (21 s) |
| link start (leaves, tolerate + strip, inline graph) | 17 s | 17 s |
| inline loop | 74 s | 11 s (all 41222 functions hit) |
| **after the loop until `native selected`** | 8 s | **121 s** |
| emit + link | 9 s | 8 s |
| wall | 401 s | 307 s |

Two findings decide the design:

1. **A warm build was slower than it should be because of the hits themselves.** Every hit's machine code was cached
   as `Inst` text and, after the loop, decoded back into instructions, relaxed and encoded again — serially in the
   parent (`cache=` 98 s of CPU). A cold build encodes those functions in the workers. The encoded form was already
   defined: `CodePiece::wire` (bytes, relocations, marks; offsets from the function start), the form a `-j` worker
   hands its parent.
2. **An edit invalidated far more than it touched.** String literal symbols were numbered by first use (`s0`, `s1`,
   …) across the whole lowering, and a function's LIR names them, so one new literal renumbered every literal lowered
   after it: every later function missed, and through the Merkle key (a caller's key holds its callees' keys) every
   caller of those. A one-literal edit in `__main` of `obj_enums` missed 45 of 234 functions, of `clo_stdlib` 177 of
   410, of `preg_callback` 98 of 293 (stdlib bodies among them: the program's literals come first).

## 2. Decisions

### Unit: the function, not the module

The issue proposed a PSR-4 module (namespace directory) as the cached unit, compiled to its own object. The function
is already the unit of [cache.md](cache.md) §2, and it is strictly finer:

- **Key** = the function's LIR as the inliner receives it + every callee's key (Merkle) + knobs + compiler identity.
  That is exactly "the final MIR after the front end plus the signatures and layouts it references": the LIR is the
  lowered final MIR, and everything lowering read from other functions and classes (signatures, layouts, slot
  offsets, class ids) is spelled out in it. A front-end change elsewhere that alters this function's code (a
  narrowed return type, a monomorphized callee) changes its LIR and misses; one that does not, hits.
- **Cross-unit inlining needs no policy.** The Merkle key makes a caller miss exactly when a callee it may copy
  changed, so inlining stays program-wide and the output is the cold output. A module boundary would either forbid
  inlining across it (runtime cost: every stdlib / runtime helper call in user code stays a call) or need exported
  bodies in its key — which is what the per-function key already is. No bench run is needed to choose: nothing is
  given up.
- **One object per program stays.** Module objects would add cross-object relocations, per-object DWARF / unwind /
  crash tables and duplicate-definition handling (cache.md §2 "No object parts"), to save what the per-function cache
  already saves. Emit + link is 8–9 s on the self-compile and is not where a warm build spends its time.

A module grouping is still the right unit for one thing this round does not do: caching the **lowering** (§4).

### Store

`PartCache`, unchanged location and identity rules; bounded by the existing keep-N policy (`PartCache::KEEP` = 3
other compiler identities, none older than a day, 8bebffb53). Format `npc7`: the machine-code field is now
`CodePiece::wire` instead of `Inst` text. Under `--emit-asm` (it keeps `Inst`s, no `Text`) the cache is off.

### What must be order-independent

For a cached function to be valid in a later compile, its key input must not depend on what else was lowered
before it. Audit of the program-wide numbering in `Lower*` (via `NBE_CACHE_TRACE`, below):

| state | order-dependent? | done |
|---|---|---|
| string literal symbols (`Lower::lit`, `litB`, enum name tables) | yes: `s<first-use index>` | **content-named**: `s` + 16 hex digits of sha1, the full sha1 on a 64-bit prefix collision (`Lower::litSym`) |
| temp local names (`__kf<n>`, `\0crecv<n>`, …) | counters, but local names become vregs, never text | — |
| exception pads (`LowerExceptions::$padIds`) | per function (reset in `pad` scope) | — |
| data symbols for classes, enums, tables (`nrt_cn_*`, `nrt_cs_<hex>`, …) | named by content / class | — |
| source lines in `loc` marks and debug scopes | an edit that adds or removes lines moves every later function of the same file | inherent (DWARF lines are absolute); a same-line-count edit keeps them |
| late functions, thunks, class functions | generated from program-wide demand; their own LIR is what is keyed | they miss when their content changes, as before |

After the fix the same one-literal edits miss **1** function each (`__main`).

## 3. Implementation

- `Lower::litSym` names every immortal literal by content (`lit`, `LowerObjects::litB`, `LowerEnums`).
- `Program::code($lf, $text)` = select + relax + encode into a `CodePiece`, and queue the cache entry with
  `$piece->wire()`. A hit is placed with `Text::fromWire` + `put`: no instruction decoding, no second encoding. The
  `-j` selection workers answer wire pieces too (`Wire::pack`, which carries any byte). `PartCache::encodeInsts` /
  `decodeInsts` are gone.
- `NBE_CACHE_TRACE=<dir>` (debugging.md) writes each miss's key input — the LIR text and the callee state — to
  `<dir>/<symbol>`; diffing two compiles' directories names what made a function miss.

## 4. What stays whole-program, and why the lowering is not cached yet

After this round a warm build after a one-class edit is: front end + lowering + link start + the misses + emit. The
first three do not shrink with the edit:

- **Front end** (~71 s): whole-program by design (type inference, monomorphization); out of scope (#815 is the
  vendor half).
- **Lowering** (~57–65 s, parking ~20 s of it): not a pure function of a function's MIR. `Lower` keeps program-wide
  state that later functions read: the thunk table (`LowerClosures::dynRefPos` answers per `count(self::$thunks)`
  at the time of the call, so a function's lowering depends on which functions were lowered before it), closure and
  enum use sets that drive late functions, the raise / class-function demand, refusals, `Lower::$dead`, data symbol
  insertion order (the data section layout). A cached lowered body would have to replay all of these side effects
  and be valid for any lowering order; neither holds today. The work is the same as for parallel lowering
  (parallel.md "Remains"): make every such table a function of the whole program computed before lowering (a
  pre-pass over the reachable MIR), and the data layout sorted rather than first-use ordered. Then the key of a
  lowered **module** (namespace directory, so ~700 entries instead of 38 k) = its functions' final MIR dumps + the
  hash of those program tables, and a hit skips lowering and parking for it.
- **Link start** (~17 s): `EhVerify::leaves` is a fixpoint over the whole call graph and the inliner's graph is
  built from every skeleton. With cached modules these could be summarized per module (leaf bits of exported
  functions), but only once lowering is skipped do they become the cost.

## 5. Measurements

See §6 (filled from the runs of this round).
