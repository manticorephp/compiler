# `src/Compile/` — MIR pipeline (AST → LLVM IR)

Front end, MIR and both backends. Lowers the AST from `src/Parser/` into a flat,
typed, checked intermediate representation (MIR), runs analysis +
memory-management passes over it, then generates code: `Native/` (default, MIR → LIR →
arm64 / x86_64 object, no LLVM; [design](../../docs/design/native/backend.md)) or EmitLlvm
(`--backend=llvm` and every library).

```
PHP source --Parser--> AST
  --LowerFromAst--> MIR --[ analysis + memory passes ]--> MIR
  --Native--> .o --cc--> binary                  (default)
  --EmitLlvm--> LLVM IR --clang--> --cc--> binary  (--backend=llvm, libraries)
```

`src/Codegen/Llvm/` is the **low-level LLVM-IR text builder** (Module /
Block / Type / Value / FunctionDef) that `EmitLlvm` and the `Compile/Runtime`
hosts emit through. It carries no semantic logic — new emission belongs in
`Compile/Mir/Passes/EmitLlvm*`, not here. (The old AST `Compiler` backend was
removed; both backends consume MIR.)

## Public surface

### Core IR (`src/Compile/Mir/`)

| Symbol | Role |
|--------|------|
| `Module` | Whole-program unit: functions, classes, enums, globals, `passesApplied` ledger |
| `Node` (`Nodes.php`) | MIR node base, flat `kind` discriminant; 67 node subclasses, each carrying a `Type` |
| `Type` | HHIR-style type lattice: void/null/bool/int/float/string, `vec[T]`, `assoc[K,V]`, `obj[class]`, `closure`, `cell` (tagged union of atoms), `unknown` |
| `FunctionDef` / `Param` | Function record: params, `returnType`, FFI binding, extern/prelude flags, inferred `Effects` |
| `ClassDef` / `EnumDef` | Class/enum layout descriptor (object ABI: class-descriptor ptr@0, rc word@8, props@16+) |
| `AllocationKind` | Per-alloc verdict: RcHeap / NoRefcount / Arena / Borrowed / Static |
| `Effects` | Per-node + per-function memory-effect set (alloc/escape/throw/callUnknown/storeHeap…) |
| `MemoryMode` | rc / arena / hybrid reclaim strategy (default HYBRID) |
| `Pass` | Pass contract; `requires()` lists prerequisite pass names |
| `Walk` | Single source of truth for a node's value/control children |
| `Dump` | Diff-friendly MIR pretty-printer (`dump-mir`) |

Also in `Compile/Mir/`, supporting the above rather than being surface of their
own: `RuntimeLibrary` (the emitted runtime's IR bodies — by far the largest file
here), `PreludeDemand` (which prelude tiers a program actually pulls in),
`RuntimeFeatures`, `ControlFlow`, `CondOwn` (the shared `?:`/`??`/ternary/`match`
ownership predicate), `Ownership` (the one "is this value +1" classifier the pass
and the emitter both ask, plus the container-store and return conventions),
`Flow/Forward` + `Flow/OwnLattice` + `Flow/MixedSlots` (OwnershipFlow's dataflow), `ArenaContext`, `GeneratorContext`, `FunctionEmitFrame`,
`LocalSlots`, `MethodMeta`, `ParamMeta`, `PropertyMeta`, `StringPool`,
`SsaBuilder`, `NodeClone`, `FunctionSignatures`, and `NbufInline` (the one owner of
what counts as an in-place native-buffer / `Manticore\Ds` typed-array access, shared
by `SpillFreshBases` and the emitter).

### Memory ABI (`src/Compile/`)

| Symbol | Role |
|--------|------|
| `MemoryAbi` | One source of truth for object/array layout, rc encoding, tag magics, CC state bits. Versioned (`VERSION`; the `.sig` header carries it, no command prints it). Contract: `docs/design/memory-abi.md` |

### Runtime IR host (`src/Compile/Runtime/`)

| Symbol | Role |
|--------|------|
| `RuntimeHost` | Contract the standalone runtime emitters need from a backend: alloc + labels/instrumentation |
| `BareHost` | MIR's host: plain libc `malloc`/`realloc`, no arena/profile/verify, private label counter |
| `ExceptionRuntime` | Error-return exceptions: throw / catch / uncaught helpers around the slot `@__mc_exc` (lowered by `Mir/EhLowerIr`) |
| `UnifiedArrayRuntime` | The ONE PhpArray runtime (`docs/design/memory-abi.md` §4): 56-byte header, PACKED (vec fast path) ↔ HASHED (assoc map) modes, rc always at one offset |

### Type-hint parser (`src/Compile/TypeHint/`)

| Symbol | Role |
|--------|------|
| `GenericType` | Canonical parser for PHP type hints: `Foo[]`, `array<K,V>`, `?Foo`, `Foo\|null`, namespaced + union sugar |
| `GenericCursor` | Mutable scan cursor (class, not array tuple, for self-host stability) |

## Pipeline

Sequenced by `lower_module()` / `compile_via_mir()` in
`src/Manticore/Main.php` (driven by `CompileCommand`). Each pass takes a `Module`, returns a
`Module`, and stamps `passesApplied`:

```
LowerFromAst      AST → MIR; a bare `array` hint lowers to `unknown`
NarrowScalarGuards  `if (is_int($x))` reads an unboxed copy of a cell `$x`
ConstFold         fold literal arith/cmp/unary; collapse dead `if`
DeadStore         drop a pure StoreLocal whose name is never read
InferTypes        refine every node's Type from `unknown` (name→Type map)
VivifyRefArgs     auto-vivify a by-ref argument (`f($a['k'])`) before the call
ResolveMethodFcc  rebuild a `$r->m(...)` closure with the method's own params once the receiver class is known
NarrowReturns*    concrete param-independent `array` returns → vec[T] / assoc[K,V]
InferTypes        re-run on the narrowed returns
InlineClosures    inline captureless arrow closures; fuse map/filter/reduce to loops
ResolveOverloads  retarget a call to a concretely-typed overload when every argument matches exactly
InferTypes        re-run on the spliced / fused expressions
Monomorphize      specialize erased-array and callable params per call-site shape
FuseSplitJoin     implode(explode(…)) → one native str_replace
TypeCheck         array-REPR conflicts + the full checker, both fatal (MANTICORE_TYPECHECK=0 → repr only)
NarrowReturns     final return narrowing, post-specialization
CheckTypeDefs     the `#[TypeDef]` soundness gate
ReflectAnalysis   decide which classes carry reflection metadata
DemoteCharLocals  a compared / ord()'d `$s[$i]` becomes a byte read, not a fresh string
InferEffects      stamp intrinsic Effects per node; union per function
InferAllocKind    escape analysis → RcHeap (escapes) / NoRefcount (confined) / Arena
ApplyMemoryMode   overlay --memory: confined → Arena (hybrid) | NoRefcount (rc)
SpillFreshBases   spill a fresh temp that is an element / property base into a local
InsertMemoryOps   the frame's ARENA scope: arena_enter / arena_leave
OwnershipFlow     rc locals per program point (Empty | Own | Borrow): explicit drop /
                  own_retain ops, container moves, return drops and moves
Verify            assert structural invariants; throw before bad MIR reaches LLVM
EmitLlvm          MIR → LLVM IR text
```

`NarrowReturns*` is the pre-monomorphization run (`new NarrowReturns(true)`): it
narrows only returns Monomorphize will not re-shape. The interleaved `InferTypes`
re-runs are not redundant — each later pass needs the types the previous one made
concrete, which is also why `Monomorphize` sits this far down rather than right
after lowering.

`EmitLlvm` is one class assembled from 15 traits (`EmitLlvm.php`): `EmitLlvmVisit`,
`Expr`, `Control`, `Locals`, `Calls`, `Memory`, `Arrays`, `Generator`, `Module`,
`Runtime`, `Builtins`, `Exceptions`, `Objects`, `Fiber`, `CellGuard`. They share one `$this`, so
a "trait" here is a file-level split of one emitter, not an independent unit.

## Key invariants

- Every value-producing node carries a non-null `Type`. Lowering seeds
  `unknown`; later passes refine and assert on it. `Verify` rejects a
  structurally null type.
- No dangling locals: every `LoadLocal`/`IncDec` use names a local
  defined somewhere in the function (param, store, foreach/catch var,
  static-local, ref-alias). `Verify` catches optimiser drops.
- Memory ops are **only** emitted by the memory passes, never invented
  by `EmitLlvm` feature handlers — that was the AST backend's mistake.
  `InferEffects` never sets retain/release; `MemoryOps` owns them.
- Allocation reclaim is a per-allocation escape verdict, not a global
  flag: RcHeap (escapes the frame, reference-counted) vs NoRefcount
  (frame-confined, freed at scope exit). `--memory` overlays the mode.
- One array layout (`UnifiedArrayRuntime`): a buffer starts PACKED and
  is promoted HASHED lazily on the first string/sparse-int key. rc lives
  at one fixed offset regardless of mode (kills the vec/assoc-layout
  heisenbug).
- Memory layout is versioned through `MemoryAbi` — every GEP offset
  flows through one constant there; bump `VERSION` on any layout change.
- Object layout: class-descriptor ptr@0, rc word@8, props@16+; the class id is
  at descriptor offset 0. Single inheritance;
  virtual dispatch is a class-id chain collapsing to a direct call when
  one concrete class is reachable.
- Exceptions are error returns: a throw stores the Throwable in `@__mc_exc`, every call
  that may throw tests it (`Mir/EhLowerIr.php`, `Runtime/ExceptionRuntime.php`); no unwinder. Injected Throwable/Exception/Error hierarchy.
- Self-host constraints shape the code: kind-discriminant dispatch over
  `instanceof` (bare short-name collisions across namespaces), return-value
  accumulators over `string &$out`, type-map held on `$this` over
  `&$param` snapshots.

## Memory modes

`--memory=<rc|arena|hybrid>`; MIR default is **hybrid**.

- `hybrid` confined → Arena (bump-alloc, bulk-free at scope exit), escaping → RcHeap
- `rc` confined → NoRefcount (per-local free at scope exit), escaping → RcHeap
- `arena` everything → Arena; escaping gets a runtime bypass guard

Cycles: Bacon–Rajan cycle collector, manual-trigger only (zero overhead unless
`gc_collect_cycles()` is called; does not scan static/global roots). Refcount +
copy-on-write for arrays + objects.

## Usage

```sh
bin/manticore dump-mir <file.php>       # typed MIR after the analysis/memory passes
bin/manticore dump-mir --effects <file> # annotate each op with inferred effects
bin/manticore dump-mir --prelude <file> # include the built-in Throwable hierarchy
bin/manticore dump-llvm-mir <file.php>  # run the full MIR pipeline + EmitLlvm, print LLVM IR
bin/manticore compile -o out < file.php # link a native binary via the MIR pipeline
```
