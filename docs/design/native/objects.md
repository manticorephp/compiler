# Native backend: objects

Status: slices 1–3 + destructors, M11 pool and M4 (objects remainder) implemented (see "Implementation status" at the end). Scope: classes and objects in `src/Compile/Native`
(MIR -> LIR -> optimizer -> RangeScan -> Isel -> Mach-O). Companion docs:
`backend.md` (LIR, optimizer rules), `exceptions.md` (another
agent). Binding rule: **no LLVM, no LLVM-built objects, no fallback**. Runtime
= LIR helpers from `Native\Runtime` or prelude/stdlib PHP compiled by this
backend. A program using an unsupported object feature is refused, naming the
node (same as today). A `throw` still traps until the exceptions design lands.

Layout comes only from `MemoryAbi` / `ClassDef` (`propertyOffset`,
`propertyWidth`, `instanceSize`, `bagOffset`, `initMapOffset`). Nothing below
hard-codes a number; constants are written symbolically.

## 1. Inventory: what the LLVM path supports, and how

Whole picture: `EmitLlvmObjects.php` is 12.9k lines because it fuses (a) object
construction and layout, (b) typed property read/write, (c) cell/erased and
union property paths, (d) dynamic properties (`DynProp_`, bag), (e) method /
static dispatch including erased receivers, trampolines and `vdisp`
helpers, (f) reflection / `Closure::bind`, (g) enums, (h) clone. Native takes
(a), (b-typed), (e-static + CHA), (h) first; (c), (d), (f) are later or never.

| Group | LLVM lowering (file:line) | Native verdict |
|---|---|---|
| Layout | header 24 B: desc@0, rc word@8, handle@16 (`MemoryAbi` OBJECT_HEADER_SIZE/HANDLE_OFFSET, MemoryAbi.php:434-470); props at `ClassDef::propertyOffset` (ClassDef.php:351), widths 8 except `#[TypeDef]`; bag slot (`bagOffset`, :211); init bitmap (`initMapOffset`, :408); `#[Struct]` has no header (EmitLlvmObjects.php:128-140) | slice 1: 8-byte slots only, no bag/bitmap-checked reads/struct; refuse the rest |
| Allocation | `__mir_alloc_tagged(size)` = pool alloc + RC_TAG_MAGIC at -8, returns base+8 (EmitLlvmRuntime.php:407); header + defaults from one constant template via memcpy (`objInitTemplate`, EmitLlvmObjects.php:206) else per-slot stores (:96-170); `__mir_obj_handle_alloc` (EmitLlvmRuntime.php:342) | port: `__nrt_obj_new`; handle word written 0 until a handle allocator is needed (var_dump `#N`, spl_object_id, shutdown dtor order) |
| Construction | `emitNewObj` (EmitLlvmObjects.php:762): unknown class -> Error; abstract -> Error; allocate; `Class____mc_defaults` call (:54); ctor `resolveMethodClass(C,'__construct')` + `____construct` call with `$this` as first arg (:463-525); `ctorCallIr` wraps may-throw ctors with a cleanup that releases the half-built object (:994) | slice 1: alloc + defaults inline + direct ctor call. Ctor-failure release comes with exceptions |
| Typed props | `emitPropertyAccess` (:1529), `emitFixedPropLoad` (:2156), `emitStoreProperty` (:3378): GEP at `propertyOffset`, float via bitcast; store retains rc payload unless fresh (`rcRetainByType`, :3700) and releases old value AFTER the store (:3745) | slice 1/2 (ownership rule is the emitter's, NOT a MIR op: see 3.3) |
| Untyped / cell props | `emitCellPropertyRead` (:1912), `emitCellStoreProperty` (:2448), boxed NULL default `-3659174697238528` (:146) | later, with cells |
| Uninitialized typed props | init bitmap, `emitInitMark` (:12695), `PropertyAccess_::initCheck`, `propertyMaybeUninit` | store sets bit; read of a maybe-uninit prop = `trap` until exceptions |
| Readonly | `propertyReadonly`, `emitReadonlyReinitGuard` (:3361), scope check `emitPropertyAccessAllowed` (:1543) | stores outside ctor scope are compile-time known: refuse until Error exists |
| Hooks | `propHooks` -> `<Decl>____hook_<prop>_get/set` methods; `hookPropHolders` (:2089) | hook = a method; read/write of a hooked prop lowers to a direct call. Later slice |
| Method dispatch | `emitMethodCall*` (:10575-11173); `MethodCall_::direct` resolved route; else candidates `methodHolders` (:10097) + `emitVirtualDispatch` (:9655): per-shape `__mir_vdisp_*` helper = class-id compare chain, binary tree for >4 (`emitAdaptiveClassIdBranch`, :12830) | native: CHA at lowering -> direct call when 1 target; shape table otherwise (3.4) |
| Interface / union | same `cands/targets`; `ifaceMethodHolders` (:3057); union receiver = `Type::union` object arms, dispatch on class_id | same mechanism as virtual (candidates are just the implementing classes) |
| Static calls / LSB | `emitStaticCall` (:8755); LSB resolved at COMPILE TIME: `lsbTarget` picks the monomorphised clone `Owner__method__lsb<Scope>` (:8391), `StaticCall_::staticClass/lateStatic` | no runtime "called class" parameter exists; native inherits it. Direct calls only |
| Static props | `StaticProp_::global` = external global symbol, `load i64` (:8217) / `StoreStaticProp_` | writable data symbol (2.4) |
| Magic | `__get/__set` via `emitMagicGetCell` (:3224) / `emitDynMagicSet` (:2949); `__call` `magicCallHelper` (:10836); `__invoke` -> `Invoke_`; `__toString` via Stringable class-ids (`classIsA`, EmitLlvm.php:3743); `__destruct` (4) | `__toString`/`__invoke` = plain method calls once resolved; `__get/__set/__call` need cells/arrays -> refuse |
| Destructors | `emitObjAllocInit` registers class with `__destruct` in `__mir_dtor_reg` (EmitLlvmObjects.php:66); drop fn runs dtor FIRST at rc held=1, DTOR_CALLED bit, resurrection check, then members (EmitLlvmRuntime.php:2579-2640); shutdown sweep `__mir_dtor_sweep` (:1839) | 3.6 |
| Clone | `emitClone` (:1165), `emitCloneOfClass` (:1357): alloc, word copy, per-slot retain/array value-copy, new handle, `__clone`, dtor reg; clone-with (`Clone_::withProps`) | slice 5 (scalar+string+obj slots) |
| instanceof | `emitInstanceof` (EmitLlvmExpr.php:3575): enum -> compile-time, Closure -> tag probe, else `instanceofMatchIds` (EmitLlvm.php:3728: ids of all classes that are-a target) + `emitClassIdTest` (:3739) | 3.5 |
| Enums | static enum type = bare ordinal (no object); erased use = case singletons carrying the enum class_id (`emitEnumCellSingletons`, EmitLlvm.php:1853; tables EmitLlvmModule.php:913) | static ordinal enums early (int); singletons later |
| Closures | `emitClosure` (EmitLlvmCalls.php:350): env = code ptr@0 + captures, CLOSURE_TAG_MAGIC at hash@-32; drop fns :577; `Invoke_` :2126 | out of scope here; needs indirect call (`calli`) which 3.4 adds |
| Reflection | `DESCRIPTOR_RMETA_OFFSET` null unless reflection reaches the class; `ReflectAnalysis` gate | native descriptor keeps the field 0; reflection refused |
| Dynamic props | `DynProp_`, bag at `bagOffset`, `emitDynPropDispatch` (:5063) | refuse |

Observations that shape the design:
- The compiler is closed-world: class table, hierarchy and all method bodies are
  in `Module`. Native needs no `linkonce_odr`, no per-module coalescing and no
  cross-object class-id stability, but **keeps `ClassDef::stableId` as class_id**
  (prelude PHP and `MemoryAbi` consumers read it; ids must not change meaning).
- `$this` is the first parameter of every method (`Class__method`, i64); a
  constructor is `Class____construct`; hooks and defaults are ordinary
  functions (`____mc_defaults`).
- Ownership of object-typed locals/args is already in MIR as `MemoryOp_` with
  flavor `obj`. Native must execute those literally; `Lower::ownSlot` today
  rejects flavor != `str` (Lower.php:503-512) and is the place to extend.

## 2. Data the native backend must emit

### 2.1 What exists, what is missing

`Program::$data` is `symbol -> bytes` in `__TEXT,__const`, local `l_<name>`, no
relocations (`ObjectWriter` header comment, MachO/ObjectWriter.php:9; sections
`__const`, `__bss` at :114-115). Class tables hold pointers (descriptor ->
functions, tables -> descriptors, descriptor -> name string), so the writer
needs **data relocations**.

### 2.2 Writer additions

1. `Program::$dataRelocs`: `array<string, list<array{int, string, int}>>` --
   data symbol -> (byte offset, target symbol, addend). Targets are text
   symbols (functions) or data symbols.
2. New section `__DATA,__const` (8-aligned) for pointer-bearing read-only data
   (dyld rebases it; it must not sit in `__TEXT`). Pointer-free blobs (string
   literals, id tables) stay in `__TEXT,__const`.
3. New section `__DATA,__data` for initialised writable data (static props).
   `__bss` already exists.
4. Relocation entries on the data sections: `ARM64_RELOC_UNSIGNED`, length 3
   (8 bytes), `pcrel=0`. Local target (data/text in this object): `extern=0`,
   `symbolnum` = target section ordinal, 8-byte content = target address within
   the object. Function targets are global symbols already: `extern=1`.
   (ELF later: `R_AARCH64_ABS64` + addend in `.data.rel.ro`.)
5. `adr` of a pointer-data symbol uses the existing `adrp`+`addpo`
   (`Isel`); no new relocation kinds for code.
6. Weak/coalesced definitions are NOT needed (single object per program). If
   per-module native objects ever appear (compile cache / shared generics),
   switch descriptors to `N_WEAK_DEF` in `__DATA,__const_coal`, keyed by name,
   exactly the `@__mir_cd_<id>` scheme; out of scope now.
7. `tools/native_probe_encoder_test.php`: add a case that writes a data
   pointer and checks it against `cc -c` output of the equivalent `.s`.

### 2.3 Class record

One per non-abstract-or-abstract class that can be instantiated or named:
symbol `nrt_cd_<classId>`, in `__DATA,__const`. It is the `MemoryAbi`
descriptor verbatim, so any prelude PHP / future helper reading it by
`MemoryAbi` offsets works:

```
+DESCRIPTOR_CLASS_ID_OFFSET (0)   i64  class_id (ClassDef::classId, never 0)
+DESCRIPTOR_DROP_FN_OFFSET  (8)   ptr  drop_fn  -> nrt_drop_<id> (LIR fn, see 3.6) or null if rc-free and no members
+DESCRIPTOR_RMETA_OFFSET    (16)  ptr  null
+DESCRIPTOR_DYN_METHODS_OFFSET (24)  null
+PROPS/CMP_VIEW/CMP_GROUP/JSON/VISIT (32..64)  null (refuse any program that needs them)
```

Total size is the MemoryAbi descriptor size; the emitter derives it from the
highest `DESCRIPTOR_*_OFFSET` (a `MemoryAbi::DESCRIPTOR_SIZE` constant should be
added, append-only, in step 0 below). The pointer carried in an object's header
is the address of this record (desc@0 of the object).

Optional vtable (slice 7): slots at NEGATIVE offsets from the record symbol
(`desc - 8*(k+1)`), so they never collide with fields other epics append
(table-dispatch appends at the end). One new constant
`MemoryAbi::DESCRIPTOR_VTABLE_BASE = -8` documents it.

### 2.4 Other tables

| Symbol | Section | Content |
|---|---|---|
| `nrt_cname_<id>` | `__TEXT,__const` | MemoryAbi-headered immortal string with the display name (`get_class`, uncaught message) |
| `nrt_tmpl_<id>` | `__TEXT,__const` | instance template: `instanceSize()` bytes, defaults at `propertyOffset`, header words zero (desc/rc/handle written by `__nrt_obj_new`). Only for word-wide layouts with >= 2 props, mirrors `objInitTemplate` (:206); else per-slot stores |
| `nrt_isa_<hash>` | `__TEXT,__const` | sorted `i64` class-id set for an instanceof/catch target (`instanceofMatchIds`), `n` known statically |
| `nrt_shape_<hash>` | `__DATA,__const` | dispatch shape table: `n` then sorted rows `{i64 cid, ptr fn}`; one per distinct (method, candidate set -> target set) (3.4) |
| `nrt_sp_<mangled>` | `__DATA,__data` (initialised const) else `__bss` | static property, 8 bytes (`StaticProp_::global` names it); non-constant initialisers via an init function called before `__main` |
| `nrt_enum_<id>` | `__DATA,__const` | enum case singletons (objects with header) for erased enums; later |

All symbols are local. Everything derives from `Module`; no state is shared
between programs (the shared-generics byte-stability rule only concerns
prelude generics, which the native backend does not split).

## 3. LIR ops and helpers

### 3.1 New LIR ops

Existing: `ld/st` (X, `srcs [value, base]`, `imm` offset), `ldb/stb`, `adr`,
`call`. Needed:

| op | form | notes |
|---|---|---|
| `ldf` / `stf` | float load/store `[base+imm]` into a d vreg | Isel `ldrd/strd` already exist (spills). Float props are stored as raw bits; no X round trip |
| `ldh` | `dst = ld [base+imm]` of an IMMUTABLE header word (desc@0, then class_id@0 of the record) | PURE for Gcse/Licm/Dce (5). The word never changes while the object is reachable |
| `calli` | `call` through a register: `srcs[0]` = fn pointer, rest = args; same AAPCS rules as `call` | Isel `blr`; new `Inst` op `blr` [n]; Encoder + AsmText + encoder test. Call-clobber rules identical to `call` |
| `adr` | extend: symbol may be a pointer-data symbol or a function symbol (function address) | Isel `adrp/addpo` on a text symbol already has reloc kinds PAGE21/PAGEOFF12 |

No special "alloc object" op: allocation is a `call` to a runtime helper
(opaque, may-throw-free until exceptions, side-effecting, like `str_alloc`).
Typed property access is `ld/st` at constant offsets, so Lower stays simple
and the optimizer sees plain memory ops.

### 3.2 Runtime helpers (`Native\Runtime`, generated as LIR, on demand)

```
__nrt_obj_new(size:i64, desc:ptr) -> ptr
    malloc(size+8); [base]=RC_TAG_MAGIC; p=base+8
    [p+OBJECT_DESCRIPTOR_OFFSET]=desc; [p+OBJECT_RC_WORD_OFFSET]=1; [p+OBJECT_HANDLE_OFFSET]=0
    zero [p+OBJECT_HEADER_SIZE, size) ; return p
__nrt_obj_new_t(size, desc, tmpl) -> ptr      (memcpy template, then the three header stores)
__nrt_obj_retain(p)    null-safe; rc word += 1 (low field; immortal skip not needed for objects)
__nrt_obj_release(p)   null-safe; port of __mir_rc_release minus the collector
                       (EmitLlvmRuntime.php:929): rc1 = word-1; store; sign-extend the low field
                       (shl/asr RC_SIGN_SHIFT); if <= 0: call drop_fn(p) from the descriptor
                       (indirect; null = nothing), then if rc word still <= 0 free(p-8)
                       (resurrection check), else keep.
__nrt_cid_in(cid:i64, tab:ptr, n:i64) -> i64   binary search over the sorted id table
__nrt_find(tab:ptr, cid:i64) -> ptr            binary search a shape table, fn or null
__nrt_dtor_reg(p) / __nrt_dtor_unreg(p) / __nrt_dtor_sweep()   slice 6
```

Heap: `malloc`/`free` only (as strings today). The pool allocator
(`POOL_*` constants) is a perf follow-up, written in LIR, same ABI (no block
header: free finds the class by masking to the span). `BUFFERED_MASK` / colour
bits are never set (no cycle collector); the release path therefore ignores
them but must not clear them (header stays collector-compatible when GC
arrives).

### 3.3 Construction, properties, ownership

`NewObj(class, args)`, class `C` known, non-abstract:

1. `p = call __nrt_obj_new_t(instanceSize, adr nrt_cd_<id>, adr nrt_tmpl_<id>)`
   (or `__nrt_obj_new` + per-slot `st` of defaults for layouts with no template).
2. If `C` has `____mc_defaults`, call it with `p` (it is an ordinary function).
3. If a constructor resolves (`resolveMethodClass(C,'__construct')`), direct
   `call <Decl>____construct(p, args...)`. Arg count/defaults: the MIR call
   already carries padded args when `srcArgc` is set; otherwise refuse.
4. Result is a fresh +1 reference (owned). A temp that is not stored is
   released by whatever MIR `MemoryOp_` follows; Lower must not invent drops.

Property read `PropertyAccess_(obj, p)` with `obj` of class type `C` and no
hook / enum / union: `ld`/`ldf` at `ClassDef::propertyOffset(p)` with the width
check `propertyWidth == 8`. Result is a BORROW (as in LLVM): never released
by the reader. `initCheck` or `propertyMaybeUninit` -> test the init-map bit
word (`initMapOffset`, `INIT_MAP_*`), `trap` on unset until exceptions.

Property store `StoreProperty(obj, p, v)`: mirrors `emitStoreProperty`
(EmitLlvmObjects.php:3700, 3745): retain the new rc payload unless `v` is a
fresh temp (the same predicate as `freshRcArgFlavor` / `Ownership`; port,
do not reinvent), `st`, then release the old payload AFTER the store (string:
`Runtime::RELEASE`; object: `__nrt_obj_release`). Set the init bit if the slot
is bitmap-tracked. Float: `stf`. This rule lives in the emitter in LLVM, not in
`OwnershipFlow`; the native `Lower` is its single home.

Object-typed locals and args: execute `MemoryOp_` (`own_local`, `own_retain`,
`drop`, `ownMove`, `ownDrops`, `returnRetain`) with flavor `obj` exactly like
flavor `str`; only the helper changes (`__nrt_obj_release` / `retain`).
`Lower::kind()` (Lower.php:283) gains kind `o` (X register, pointer). Calls
returning `obj` follow `Ownership::*` return rules unchanged.

### 3.4 Method dispatch

Decision per `MethodCall_(obj, m)`:

1. `mc->direct !== ''` (MIR already resolved a route): direct `call`.
2. **CHA at lowering** (closed world). Receiver static class `C` (type
   `KIND_OBJ`), candidates = `{C} U subclasses(C)` that are non-abstract, mapped
   through `resolveMethodClass` to a target symbol. One distinct target ->
   direct `call target(obj, args)`. This covers final classes, private/final
   methods and every non-overridden method; it is the dominant case.
3. More than one target: **shape table** `nrt_shape_<hash>`
   (cid -> fn rows, sorted by cid). Emit:
   `d = ldh obj,[OBJECT_DESCRIPTOR_OFFSET]; cid = ldh d,[DESCRIPTOR_CLASS_ID_OFFSET]`.
   <= 4 candidates: compare chain (`cmpi`/`cbr`), one `call` arm per distinct
   target (an arm per target keeps each arm a direct call, which the optimizer
   and branch predictor like). > 4: `fn = call __nrt_find(shape, cid)`;
   `calli fn(obj, args)`. This is `emitAdaptiveClassIdBranch` as data, exactly
   shape (B) of `docs/design/table-dispatch.md` (`[{i64 cid, ptr fn}]` sorted,
   header `{n, fallback}`), so the two designs agree and a later per-site
   inline cache (IC word keyed by descriptor pointer, as in that doc) plugs in
   without a layout change.
4. Interface receivers and union receivers (`Type::union` of object arms) use
   step 3 unchanged: the candidate set is the union of implementors / arms;
   the method name's targets come from `ifaceMethodHolders` /
   `methodHolders`. No itable is needed for correctness. Upgrade path (slice
   7): single-inheritance chains get real vtables at negative descriptor
   offsets (slot index inherited by overrides): `fn = ld [ld [obj]-8*(k+1)]`,
   `calli`.
5. Erased/cell receivers, `__call` fallback, `$o->$m()`, trampolines: refuse
   (need cells and name tables).

A candidate arm that reaches no body (abstract, interface-only) is
unreachable: `trap`. All arms take `$this` first; arg words follow the same
parameter types as direct calls (the callee set of one shape shares a
signature because they override one method; `Monomorphize` already erases
per-class differences in a shape, or the site is refused).

Static call `StaticCall_(class, m, staticClass)` / `parent::m()` / `self::`:
always one symbol: `lsbTarget` result (monomorphised clone `__lsb<Scope>` when
the MIR carries one), direct `call`. A static method has no `$this`; an
instance method called statically (`parent::m()`) passes the current `$this`.
No called-class runtime parameter is introduced; if Monomorphize ever stops
cloning for LSB, native must refuse rather than guess.

### 3.5 instanceof

`Instanceof_(x, T)`, `x` a typed object (non-null known) or nullable object:
- Folding: enum type -> constant (as LLVM, EmitLlvmExpr.php:3592); `x` static
  class `<:` T -> `x != null`; `ids == []` -> 0.
- `ids = instanceofMatchIds(T)` (EmitLlvm.php:3728; includes interface and
  `Stringable`-by-`__toString` rules; port the function into
  `Native\ClassTable::idsOf`, do not re-derive).
- null check, then `cid = ldh (ldh x)`. One id -> `cmp`; 2..4 -> compare chain;
  more -> `call __nrt_cid_in(cid, adr nrt_isa_<hash>, n)`.
- Cell/erased operands: refuse (LLVM guards tags here).
- `catch (T $e)` is the same test on the thrown object; exceptions use
  `ClassTable::idsOf(T)` directly.

### 3.6 Destructors and drop order

Per class `C` a drop function `nrt_drop_<id>(p)` (LIR, generated by
`Native\Classes`), pointed to by `DESCRIPTOR_DROP_FN_OFFSET`:

```
if C resolves __destruct (resolveMethodClass(C,'__destruct') = D):
    w = [p+8]
    if w & DTOR_CALLED_MASK: goto members        (second rc->0: skip)
    nrt_dtor_unreg(p)
    [p+8] = (w & ~RC_MASK) | DTOR_CALLED_MASK | 1  (hold: dtor runs at rc 1)
    call D____destruct(p)
    w1 = [p+8]; rc = signext(w1) - 1; [p+8] = (w1 & ~RC_MASK) | (rc & RC_MASK)
    if rc > 0: return                             (resurrected: caller must not free)
members:
    for each rc-managed property slot of C (declaration order = ClassDef::propertyNames):
        load slot; release by its type flavor (string / object / ...); 
return
```

This is EmitLlvmRuntime.php:2579-2640 minus the `__mir_dtor_only` sweep mode
(added with the registry) and the collector pre-pass. php order is: destructor
first, then properties in declaration order; keep it. The caller
(`__nrt_obj_release`) frees only if rc is still <= 0 after drop.
Parent properties are included (the layout is flat), the most-derived
destructor is the one resolved. A class with no rc members and no dtor gets a
null `drop_fn` (release just frees).

Shutdown (php `zend_call_destructors`): registry of live objects whose class
declares a destructor, swept at the end of `_main` for objects the script never
released (statics, cycles, `exit`). LLVM keys by (ptr, creation seq)
(EmitLlvmRuntime.php:1640-1700). Native slice 6 may start with an append-only
array + linear unregister (small programs) and move to the handle word once a
handle allocator exists; whichever is picked must be checked against php's
order with a test where handles are reused (open question 2).

## 4. Interface to exceptions (minimal early API)

The exceptions design needs three things from objects; define them first so it
can proceed in parallel:

1. `Native\ClassTable` (new, `src/Compile/Native/ClassTable.php`), built once
   from `Module`: `descSym(string $class): string`, `classId(string): int`,
   `idsOf(string $target): int[]` (sorted; the instanceof / catch set),
   `isFinal`, `instanceSize`, `dropSym`. Pure functions of `Module`.
2. Runtime: `__nrt_obj_new[_t]`, `__nrt_obj_retain/release`, `__nrt_cid_in`
   (3.2). A throw stores the object into a `__bss` slot `nrt_exc` (+1); a
   catch does `cid = ldh (ldh exc)` + the 3.5 test; a catch that does not
   match re-stores/propagates. Release of the exception object after the
   handler uses `__nrt_obj_release`. No object-side hook beyond that.
3. Constructing `new Exception($m)`: `Exception` is a PRELUDE class
   (`prelude/exceptions.php:35`) with string/int props, `?Throwable $previous`,
   AND array props (`traceNames`, `traceLines`, `traceFiles`, `trace`).
   Slice 1-3 of objects cannot compile it (arrays). Early options for the
   exceptions agent: (a) user classes `extends Exception` are refused until
   arrays exist; (b) objects slice 3 adds a native-only reduced `Throwable`
   family: when the program references no trace API, Lower treats the array
   props as zero-initialised pointer slots (value 0 = empty) and
   `getTrace/getTraceAsString` are refused. Recommendation: (b), gated by an
   explicit flag `Native\ClassTable::$lazyArrayProps`, because no test needs a
   trace before arrays land and the layout stays MemoryAbi-exact. Uncaught
   output (`PHP Fatal error: Uncaught ...`) needs `getMessage` string props
   only plus the class display name `nrt_cname_<id>`.

## 5. Optimizer impact

| op | Gcse/CSE | Dce | Licm | RangeScan/Ranges |
|---|---|---|---|---|
| `ldh` | PURE (key: op, imm, src); never killed by calls/stores | removable if unread | hoistable out of call-free loops if base is loop-invariant (extend LICM beyond constants: `ldh` of an invariant vreg) | normal X def |
| `ld`/`ldf` (fields) | NOT pure, barrier like today | kept | no | `ldf` d-class |
| `st`/`stf` | side-effecting | kept | no | |
| `calli` | side-effecting, may-throw (once exceptions: it is a call), clobbers caller-saved | kept | blocks call-free loop test | same as `call`; fn-ptr operand is a use that must survive to the call |
| `call __nrt_obj_*`, `nrt_drop_*` | opaque | kept | | |
| `adr` of class record / shape / tmpl | PURE (already) | removable | hoistable (const-like; allow `adr` in Licm's constant set) | |

Correctness notes: `ldh` purity is sound only because a header word changes
only on free + reuse, and a use of the pointer after that is already a bug in
the MIR ownership plan (Gcse replaces the second load by `mov dst, holder` only
where both loads read the same still-live vreg). Do not mark ordinary property
loads pure: any `call`, `st` or `__nrt_*` helper may write them. `readonly`
properties after construction could get an `ldro` later (needs construction
scope knowledge; not now).

Cheap devirtualization the LIR optimizer can add after Lower's CHA:
- `calli fn` where `fn` is defined by `adr`/`mov` from a function symbol ->
  `call sym` (post-LocalOpt const-prop; one rule).
- Shape arm chain: after `new C` the descriptor is known (`obj_new` result has
  `adr nrt_cd_<id>` stored); Lower can annotate the vreg with a known class
  (a side table, not an op) so a `MethodCall_` on it skips the table. Same for
  `$this` inside a `final` class and for receivers of `final` class type.
- `cid` already loaded: Gcse removes the repeated `ldh` pair when the same
  object is dispatched on several times in a block/loop.
- Inlining (not in this backend yet) would turn tiny getters into one load;
  the CHA direct call is the prerequisite.

## 6. Test plan

Native cases live in `tests/native/cases/<name>.php` with
`tests/native/expected/<name>.out` = php output (`php -d xdebug.mode=off`),
run by `bash tests/native/run.sh [--asm] [-k name]`. Leak cases use the
`memory_get_peak_usage` idiom of `leak_strings.php` (print `flat` under a
threshold). Cyclic object graphs are excluded until a cycle collector exists.

| Group | Cases |
|---|---|
| construct/props | `obj_basic` (final class, int/float/string props, ctor, getters), `obj_defaults` (property defaults, promoted ctor params), `obj_float_props` (float slots, NaN/-0.0 round trip), `obj_str_props` (string prop overwrite releases old: leak variant `leak_obj_str_prop`) |
| ownership | `obj_args_ret` (pass/return objects, temp objects `(new C)->m()`), `leak_obj_loop` (alloc/free 1M objects flat), `obj_in_prop` (object stored in an object prop, release chain), `leak_obj_chain` (linked list built then dropped) |
| dispatch | `obj_final_direct`, `obj_inherit_override` (CHA 2 targets, compare chain), `obj_many_classes` (>4 targets: `__nrt_find`), `obj_abstract_iface` (interface method call, union `A\|B` receiver), `obj_parent_call` (`parent::m()`), `obj_static_lsb` (`static::`/`new static`, one case per LSB clone) |
| static | `obj_static_props` (const initialisers, int/float/string), `obj_static_methods`, `obj_class_consts` |
| instanceof | `obj_instanceof` (class, parent, interface, final fold, null, > 4 ids), `obj_stringable` |
| magic | `obj_tostring` (echo `$o`, concat), `obj_invoke` |
| destructors | `obj_dtor_order` (dtor then props, nested), `obj_dtor_scope` (scope exit, reassign), `obj_dtor_shutdown` (leftover statics/globals, creation order, handle reuse), `obj_dtor_resurrect` (rc held), `leak_obj_dtor` |
| clone | `obj_clone` (scalar/string/object slots, `__clone`), `obj_clone_with` |
| enums | `obj_enum_pure` (ordinal enum, `cases()`, backed `from`) |
| negative | `bin/manticore compile --backend=native` refusal tests: dynamic prop, `__get`, reflection each name the node |

AOT corpus (`tests/aot/cases`, 275 files declare classes): drive via
`bash tests/aot/run.sh -k <substr>` with `--backend=native` where the runner
supports it. Start from `class_*`, `inherit*`, `interface*`, `static*`,
`dtor*`/`destruct*`, `clone*`, `enum*` names; keep an allow-list file
(`tests/native/aot_ok.txt`) of cases that must pass, grown per slice; every case
outside it must be refused with a message, never miscompiled (compile-fail OK,
wrong output not). Record a refusal histogram per run (node kind -> count) to
rank the next slice. Never run the whole suite without asking.

Encoder/unit: `native_probe_encoder_test.php` gains `blr`, data-pointer
relocations; `native_lir_test.php` and `native_gcse_test.php` gain `ldh`
(purity), `calli` and `ldf/stf`.

## 7. Implementation plan

Sizes are lines of PHP in `src/Compile/Native` plus tests, rough.

| # | Step | Adds | Size |
|---|---|---|---|
| 0 | `MemoryAbi` append-only constants: `DESCRIPTOR_SIZE`, `DESCRIPTOR_VTABLE_BASE` (no existing offset moves; no pin raise). Or keep native-private until agreed | none | 20 |
| 1 | **Slice 1: final classes, typed int/float/string props, ctor, non-virtual methods, `$this`**. `ClassTable` (desc symbols, ids, templates); `ObjectWriter` data relocs + `__DATA,__const`; `Lower::kind` `o`; ops `ldf/stf`; `Runtime`: `obj_new[_t]`, `obj_retain/release`; Lower: `NewObj`, `PropertyAccess_`, `StoreProperty`, `MethodCall_` (CHA -> single target), object `MemoryOp_` flavor `obj`; drop fn for classes with string/object members | `obj_basic`, `obj_defaults`, `obj_float_props`, `obj_str_props`, `obj_args_ret`, `leak_obj_*` | 600-800 |
| 2 | Inheritance + abstract + parent calls, static methods, `parent::`, `self::`, LSB clones, class consts, static props (`__DATA,__data`, init function) | `obj_inherit_*`, `obj_static_*` | 300 |
| 3 | `ldh`, `instanceof`, `ClassTable::idsOf`, `__nrt_cid_in`; the exceptions-facing API of section 4 (reduced Throwable family) | `obj_instanceof` | 250 |
| 4 | Virtual dispatch: shape tables, compare chain, `__nrt_find`, `calli` + `blr` in Isel/Encoder/AsmText; interface + union receivers | `obj_many_classes`, `obj_abstract_iface` | 400 |
| 5 | Optimizer: `ldh` pure in Gcse/Licm/Dce, `calli` -> `call` rule, known-class side table | measurable on dispatch bench; unit tests | 150 |
| 6 | Destructors: drop fn dtor path, registry + shutdown sweep, hold/resurrect; handle allocator if needed for order | `obj_dtor_*` | 350 |
| 7 | Clone (+ `__clone`, clone-with), `__toString`/`__invoke` calls, hooks as methods, readonly guards (after exceptions), init-bitmap reads | `obj_clone*`, `obj_tostring` | 350 |
| 8 | Erased enums/singletons, closures-as-objects (`Closure_`, `Invoke_`, needs `calli`), vtables for single chains, pool allocator | | 600+ |
| - | Never (until cells/arrays/GC): dynamic props, bag, `__get/__set/__call`, reflection, struct/TypeDef narrow slots, cycles | refused with a message | |

Gate per slice: new `tests/native` cases + a refusal check; run only
`-k obj` subsets; the user runs the heavy gates. Slice 1 is the minimum
that lets the exceptions agent write `class E extends Exception`-free
tests (own class hierarchy, step 2) and is independent of arrays.

## Open questions

1. Where do descriptor extensions go: negative-offset vtable (proposed) vs an
   appended `MemoryAbi` field the table-dispatch branch may also append?
   Needs the lead's choice before step 4/8.
2. Shutdown destructor order: php iterates the object store by handle; LLVM
   sweeps by creation sequence. Which is the oracle for reused handles? Needs
   a php check before step 6 picks a registry shape.
3. Static property initialisers: does MIR expose them as constants + an init
   function, or only inside `__main`? Determines `__data` vs init-fn (step 2).
4. Reduced `Throwable` (section 4): acceptable to gate array props to
   zero-init until arrays land, or should exceptions wait for arrays?
5. Property-store ownership is emitter-owned in LLVM (`rcRetainByType`); OK to
   port that predicate into `Native\Lower`, or should it first move into MIR
   (`StoreProperty` own ops) so both backends share it?
6. Is a per-program (non-coalesced) descriptor acceptable long-term, given a
   possible native compile cache (would need weak defs, 2.2 item 6)?

## Lead decisions on the open questions (2026-11-17)

1. **Descriptor extensions:** append-only fields at the end of the descriptor, every offset a `MemoryAbi` constant. No negative offsets. Coordinate the field order with `table-dispatch.md` when either lands first.
2. **Shutdown destructor order:** php is the oracle. Check php's order (including reused handles) before slice 6 picks the registry shape. If the LLVM path differs, that is an LLVM-path bug: repro + issue.
3. **Static property initialisers:** the slice that adds statics checks how MIR exposes them. If they exist only inside `__main`, emit zero-initialised `__bss` plus init code, never a guess at constants.
4. **Exception array props:** no zero-init flag. Exceptions land after arrays merge, so the real props are available.
5. **Property-store ownership:** move the predicate (`rcRetainByType`, `EmitLlvmObjects.php:3700`/`3745`) into MIR so both backends consume one decision (mir.md §6: emitters execute memory ops, never invent them). Done as its own step before slice 1. The LLVM path must stay byte-identical, checked with `tests/aot -k` on the object cases.
6. **Weak definitions for a native compile cache:** not needed. The native backend compiles whole programs in milliseconds, so it has no object cache. Closed world stays.

## Implementation status (2026-11-17, branch spike/native-objects)

Code: `Native\ClassTable` (class ids, descriptor symbols, `isA` / `idsOf`, `resolve`,
`methodFn` with late-static-binding clones, `concrete` / `concreteOf` for CHA),
`Native\ObjectRuntime` (LIR helpers `__nrt_obj_new` / `retain` / `release`, `__nrt_cid_in`,
`__nrt_find`, `__nrt_dtor_reg` / `unreg` / `sweep`), `Native\LowerObjects` (trait of
`Lower`). LIR ops `ldf` / `stf` / `ldh` (pure: Gcse, LocalOpt CSE, Dce) / `calli` (a call
everywhere: Ranges, Licm, Sink); `Inst` `blr`. `ObjectWriter` / `AsmText`: `__DATA,__const`
and `__DATA,__data` with `ARM64_RELOC_UNSIGNED` (extern, addend in the word).

| slice | status | tests |
|---|---|---|
| 1: final classes, typed int/float/string/bool/array props, ctor (promoted params, defaults via `____mc_defaults`), methods, `$this`, refcount, property store/drop by `Ownership::storeRetainFlavor` / `propSlotDropFlavor`, objects as params / returns / locals / property values, object ternaries (`condOwnedTemp` arms) | done | `obj_basic`, `obj_defaults`, `obj_args_ret`, `obj_chain`, `leak_obj` |
| 2: inheritance, `parent::` (args already carry `$this`), LSB clones (`lsbTarget`), static props (`__DATA,__data`, constant defaults from `Module::$globalDefaults`), class constants (folded by the front end), instanceof | done | `obj_inherit`, `obj_static`, `obj_instanceof` |
| 3: CHA direct call; ≤ 4 candidate classes → class-id compare chain with one direct-call arm per target; more → sorted `{cid, fn}` table + `__nrt_find` + `calli`; interface and all-object union receivers; abstract classes; instanceof > 4 ids → `__nrt_cid_in` | done | `obj_dispatch`, `obj_many_classes` |
| 6: destructors (drop fn: `__destruct` once via `DTOR_CALLED_MASK`, rc held +1, resurrection → no free; then members in declaration order), registry (creation order, tombstones compacted on growth) + shutdown sweep at `__main` exit in destructor-only mode | done | `obj_dtor`, `leak_obj_dtor` |
| clone, enums, `__toString`, `__get/__set`, hooks, readonly, iterators | done (M4, below) | `obj_*` |
| closures | not started (M5) | |

Deviations from the design, and why:
- Allocation is `calloc` + per-slot defaults through the class's `____mc_defaults` function
  (no instance template, no pool): simplest correct; the template / pool is a perf follow-up.
- Shape table has no `{n, fallback}` header: `n` is a compile-time constant passed to
  `__nrt_find`.
- Lead decision 5 (move the `…own` property-drop census into MIR) was not needed: native arrays
  retain and release SHALLOW (one count per buffer), so the `…own` deepening has no native
  meaning. Every other store / drop decision is the shared `Ownership` one; no shared code
  changed, so the LLVM IR is untouched (no byte-identity run was required).
- Shutdown sweep is called at the end of `__main` (not from `main`), to stay out of
  `Isel::mainStub`, which the exceptions work owns.
- Native `store` now takes `emitStoreLocal`'s alias co-owner retain (`AliasOwn::coOwns` /
  `strPropCoOwns`, `Ownership::propReadCoOwns`) for strings and objects. This also fixes a
  pre-existing native bug: `$t = $s; $s = …; echo $t;` freed `$t`'s string.

Ceilings (`ponytail:` in code where it applies):
- Refused: union-typed property / static slots (their shared drop flavor is `''`), bare
  `array` props (type `unknown`), cell / mixed props, hooks, readonly guards, uninitialized
  typed-property reads (read 0 instead of throwing), dynamic props / bag, `#[Struct]` /
  narrow slots, arrays of objects, union-typed parameters (the front end types them `cell`),
  `static::` in generic bodies, `match` producing objects, `$o?->`.
- ~~Retain / release are calls; objects come from `calloc`~~: pool and inline release, M11 below.
- The registry unregisters by a linear scan from the newest entry.

## As built, M11: pool allocator, inline release (2026-11-18, branch `spike/native-m11`)

**Size-class pool** (`ObjectRuntime`, LIR helpers, generated on demand):
- An instance of `size` bytes plus its tag word goes to pool class `(size + 8 + 15) / 16` when that is at most
  `MemoryAbi::POOL_MAX_SMALL` (512 B): one free-list head per class in bss `nrt_opool` (`POOL_CLASSES` words). A
  bigger instance keeps `calloc` / `free` (`__nrt_obj_new`).
- `new C` calls `__nrt_onew<w>(desc)` (`w` = instance words; `ObjectRuntime::newSym`), also from the raise helpers'
  `nrt_new_*`. Fast path, inlined at the site: load the head, `cbz` to the refill, unlink (load the next, store the
  head), then desc, rc 1, handle 0 and a zero store per property word. Empty list → `__nrt_pool_refill(idx)`
  (outlined): one 16 KB `malloc` chunk carved into blocks, each tagged `RC_TAG_MAGIC`, the first returned.
- A free block is linked through its descriptor word (`p + 0`), so the tag word keeps `RC_TAG_MAGIC` and `new`
  stores nothing below `p`.
- Free (`__nrt_obj_release_slow`, after the drop fn and the resurrection test) needs the class: one word appended
  to the native descriptor at `ClassTable::descriptorSize()` (append-only, lead decision 1; computed from the end of
  the shared record, so no `MemoryAbi` constant moves and the LLVM path is untouched). 0 = libc block.
- Every allocator of a pooled class allocates `16 · idx` bytes, so a block freed by one class of a size class is big
  enough for every other class of it.
- **Instance template: not built.** The fresh block needs a zero per word (a slot store releases the old value) and
  the defaults function is inlined already; a template copy is a load and a store per word where the zero is one
  store. Measured: dropping the zero stores altogether (unsound) moves vec 0.07 → 0.06 s, list not at all, so a
  template cannot win more than that.
- Handles (M2's `spl_object_id`, merged): the pooled fast path takes php's handle too (`takeHandle`: pop the
  free-handle stack, else mint the next), and the release slow path pushes it back before the block goes to its free
  list, so reuse stays LIFO across all classes as in php, independent of which block is reused. With the handle
  take the allocator is ~24 ops, past the loop tier: `Inline::fastPath` inlines `__nrt_onew*` at every hot site
  whatever its size.

**`NBE_POOL_POISON=1`** (compile-time switch): a freed block is filled with 0xDE (all but its tag word) and goes into
a 1024-entry quarantine ring (`__nrt_pool_quar`) instead of its free list. The block a new entry evicts is checked
word by word: any word that is no longer 0xDE… means a write through a dangling pointer, and the program writes
`NBE POOL POISON: write to a freed object` to fd 2 and traps. A read through a dangling pointer meets a 0xDE…
descriptor or count and faults. libc blocks get their header poisoned before `free`. The ring bounds the memory
held back (at most 512 KB), so the leak cases stay meaningful in this mode too. Checked by a mutation (a store
into the block after the free makes `leak_obj` print the message and trap).

**Leak cases with a pool.** `memory_get_peak_usage` is still `ru_maxrss`. A freed object goes back on its list and is
reused by the next `new` of its size class; a leaked object is never freed, so the pool refills and RSS grows exactly
as with libc. What a pool can hide is churn across size classes (memory held by one class is not reused by another,
and chunks are never returned): bounded by the peak live bytes per class. `leak_obj_pool` covers shared size
classes, a calloc-sized class, exceptions and objects freed while others of the class live.

**Inline release.** The obj (I4) and arr fast paths were written inlinable but never inlined in programs whose classes
have rc members: `release → release_slow → drop fn → release` is a cycle, and the inliner never inlines a recursive
function. `Inline::strong` now skips edges into outlined slow halves (`__nrt_obj_release_slow`, `__nrt_a_dtor`,
the pool refill / quarantine, `__nrt_ref_free*`): they are never inlined, so a cycle through them makes nothing
recursive. String retain / release have no slow half (`free` is libc) and already inlined whole. Immortal / static
encodings are untouched: the inlined bodies are the helpers' own (string `rc < 0` skip, array `ARRAY_TAG_MAGIC`
test, ref `REF_RC_STATIC`), and the throwing-destructor bracket stays in the slow half.
To keep cold code small, drop fns are hot only when a hot block takes their class's descriptor (`Inline::hotFns`):
before, every data relocation and the release slow path's drop-fn `calli` made all of them hot, and inlining the
releases into the Throwable drop fns grew `acc` by 16 KB.

Ceilings:
- Strings and arrays still use `malloc` / `realloc`: both grow in place through `realloc` (`reserve`, array growth),
  and the concat row is already ahead of -O2. ponytail: pool them when a profile shows malloc on a string row.
- Chunks are never returned to libc, and a size class's free blocks are not reused by another class.

## As built, M4: objects remainder (2026-11-18, branch `spike/native-m4`)

**Printers (slice 1).** var_dump / print_r / var_export take objects through the class-table arms the front end
generates (`__mir_dump_object`, `__mir_export_object`) plus native builtins: `__mir_object_class_id`,
`__mir_enum_name` (per-program `nrt_ename`), `__mir_prop_inited` (init bitmap), `__mir_obj_bag` (no native class has
a bag: empty), `get_class` / `spl_object_id` of a cell, `method_exists` (class-id set of the classes that have the
method, case-insensitive; a class-name literal folds). `(array)` of an object / enum / cell is `nrt_oview` (one arm
per instantiated class and boxed enum): declared slots in order, initialized ones only, keys `p` / `"\0*\0p"` /
`"\0Decl\0p"`, every value a counted cell; `nrt_carr` covers a cell (object, array +1, null → [], scalar → `[v]`).
The arms are routed (`Lower::ROUTES`, generic: a route target from `prelude/native` is demand-loaded by the next
front-end round) to `prelude/native/printers.php`, which adds php's recursion guard (`*RECURSION*` in var_dump,
`Class Object\n *RECURSION*` in print_r, a static set keyed by handle) and replaces print_r's arm (the generated one
calls `__debugInfo` on a `mixed`; a program declaring `__debugInfo` is refused for print_r). var_export of a cycle
throws `Error("var_export does not handle circular references")` where php warns and prints NULL. An untyped / mixed
slot starts as the null cell (it read as float 0 before). `switch` (int subjects / int cases, string locals /
non-numeric string literals) and multi-level `break N` / `continue N` came with it (the arms switch on class ids).
Arrays of objects: element hint `OBJ`, retained / released / copied by the array runtime, a null element boxes to
the null cell.

**Clone (slice 2).** `nrt_clone(p)`: one arm per class a `clone` site may copy (the receiver's concrete classes):
pooled block, every slot copied with a count taken by its drop flavor (an array is shared copy-on-write, a cell's
payload retained), init bitmap copied, destructor registration; then `__clone` by class-hierarchy analysis. `clone`
of null raises php's Error; of an enum, "Trying to clone an uncloneable object of class E".

**Enums (slice 3).** A typed enum value is its ordinal (`Lower::kind` = `i`; `Ownership` already plans enums as
uncounted). In a cell it is an OBJ atom pointing at the case singleton in `nrt_enum_<id>` (__DATA,__data: the
`ENUM_TAG_MAGIC` tag word, descriptor `nrt_cd_<id>`, an rc word of 2^30 that balanced retains never take to 0,
handle, ordinal), so `instanceof`, `get_class`, `===` and the printers work unchanged. `cases()` (a vec of ordinals),
`from` (php's `"Z" is not a valid backing value for enum E` ValueError), `tryFrom` (singleton cell or null),
`->name` / `->value` (tables `nrt_en_<id>_*`, constants fold), `instanceof` the enum / its interfaces / `UnitEnum` /
`BackedEnum` (folded), enum methods (`$this` is the ordinal). php hands an enum case an object handle the first time it
is evaluated; when the program var_dumps objects, every evaluation of a case constant (and the enum defaults a `new`
evaluates before it allocates) mints the singleton's handle, so later `#N` agree with php. `match` lowers in general
(strict `===` per kind, a picked-arm index, the subject released before the body, rc results by the ternary rule;
`__mc_unhandled_match_msg` is routed to a `prelude/native` copy whose float arm needs no var_export runtime).

**Magic (slice 4).** `__get` / `__set` / `__isset` / `__unset` for undeclared properties, `__call` (the front end's
rewrite, plus a native fallback for an unresolved method), `__callStatic` (rewritten to `C::__callStatic(name,
[args])`), `__invoke` on an object value (class-hierarchy dispatch). A `__get` result is a borrow to its consumer
(the plan treats a property read so): the site holds it in a vreg, dropping the previous value when it runs again
and at every return. Omitted trailing arguments of method / constructor calls take their constant defaults.

**Readonly, uninitialized (slice 5).** Readonly slots get an init bit (`ClassTable::grantInitMaps`). A store raises
"Cannot modify readonly property C::$p" when the bit is set; from outside the class tree (readonly is protected(set))
"Cannot modify protected(set) readonly property C::$p from global scope" / "… from scope S"; `__clone` may
reinitialize. Uninitialized typed reads raise "Typed property C::$p must not be accessed before initialization"
(the M3 path).

**Hooks and the rest (slice 6).** 8.4 get / set hooks: a read / write outside the property's own hook calls the hook
function (a get hook's result is the reader's +1, `Ownership::hookFreshRead`; native now sets `Ownership::$fnName` per
function so a read inside the hook is the backing slot); virtual hooked slots stay out of the views. Union-typed
(`int|string`) props, `static` returns, `static::` / `static::class`, interface and class constants, abstract classes
compiled with no change.

**Iterators (slice 7).** `foreach` over an Iterator / IteratorAggregate (`Foreach_::$iterClass`): rewind / valid /
current / key / next by class-hierarchy dispatch (a `getIterator()` iterator is owned by the loop); loop variables take
the front end's class (a cell for an interface iterator: an arm boxes its result when the targets disagree,
`dispatchBoxed`). `count($countable)`, ArrayAccess `$o[$k]` (offsetGet, held per site), `isset` (offsetExists),
`$o[$k] = v` / `$o[] = v` (offsetSet), `unset` (offsetUnset). Stringable worked already (M1).

**Null receivers.** The front end types `?C` as `C`, so every member access whose receiver is not `$this` or a fresh
object tests it: "Call to a member function m() on null", "Attempt to assign property "p" on null", and
"Attempt to read property "p" on null" (a warning in php, an Error here). Fixed a SIGSEGV (`null_prop_read`).

Tests: `obj_printers`, `obj_printers_recursion`, `obj_enums`, `obj_clone`, `obj_magic`, `obj_readonly`,
`obj_hooks_lsb`, `obj_iterators`, `obj_null_receiver`, and the leak cases `leak_obj_printers`, `leak_enum`,
`leak_obj_clone`, `leak_obj_magic`, `leak_obj_hooks`, `leak_obj_iterators` (flat over 200-300k iterations;
`leak_obj_hooks` checked by mutation: without the held-value drop it fails).

Ceilings (refused unless noted):
- A typed enum array holds ordinals under an INT hint; boxing one into a cell (`var_dump(E::cases())`) is refused (a one-level array converts since "IO residue round 2").
  A receiver type that an enum and a class both implement is refused.
- Clone-with (8.5); a clone site whose classes disagree on having `__clone`.
- Magic and hooks redeclared differently in subclasses of the static receiver type; property reads / method calls
  on a cell receiver (narrow with `instanceof` first); dynamic property names; `__debugInfo` in print_r.
- A `__get` / `offsetGet` result held by a site leaks once when an exception leaves the frame; a `break N` past an
  aggregate foreach is refused; an iterator or held result is not released by an exception unwinding the frame.
- `switch` over other subject kinds, string cases that are numeric.
- The recursion guard tracks objects by handle; enum cases never recurse.

Refusal tally (`tools/native_refusals.sh --run`, merged tree): stdlib sample (583 cases) 108 → **157 pass**; object
sample (821 cases: class / obj / enum / clone / magic / iter / readonly / hook / interface / static / prop / method /
… names) 95 → **181 pass**. `__mir_obj_bag` (65 / 137 before) is gone. Top refusals now: closures (M5), property /
method on a cell receiver, `__mc_refl_*` (reflection), `__mc_errno`, generators (M8), `new stdClass` (bag). The
remaining "wrong" are pre-existing (`erased_arrayaccess_element_write`, `foreach_erased_aggregate_iterator_released`,
`static_prop_global_const`, `array_lit_adopts_param_cell_channel`) or LLVM diagnostics / compile-error cases with no
php output (`deprecated_method`, `nodiscard_no_propagate`, `magic_get_unresolved_method`, `parent_missing_method`).
Found on the way (native, fixed): an empty foreach whose body takes an arena mark restored uninitialized marks
(fixed in parallel on `spike/native-backend`, merged); typed field reads over cell buffers returned raw cell words;
array ternaries skipped the conditional-ownership rule; a `__get`-less object element stored into a local was not
co-owned; property-read arguments / receivers / foreach subjects freed under the call by a write to the slot.

## M5 (2026-11-18)

Closures are objects of the synthetic class `Closure` and member access on a cell receiver dispatches on the class id:
see `closures.md` (as built, ceilings) and `LowerCellObjects`.

## As built: dynamic properties, reflection, cell ArrayAccess (2026-11-19, branch `spike/native-objx`)

**Dynamic properties (`LowerBags`).** The LLVM bag layout as is: one word at `ClassDef::bagOffset()` holding a
cell-hinted, string-keyed array (NULL until the first dynamic store). `stdClass`, `#[AllowDynamicProperties]` classes
(and their subclasses) and every class a typed `store_property` writes an undeclared, non-magic name into (php 8.2
deprecates it but creates it; the grant is now shared: `Compile\Mir\DynPropBags::grant`, called by EmitLlvm and by
`Program::build`, LLVM IR unchanged) carry it. The offset differs between a bag class and its subclasses, so every
access goes through `nrt_bagslot(p)` (class id → the word's address, one arm per instantiated bag class);
`nrt_bag_get` (borrowed cell or 0), `nrt_bag_set` (COW, owned cell in, replaced cell dropped after the store),
`nrt_bag_unset`. A class drop releases the bag; `clone` shares it (retain, copy-on-write on the next store); the
`(array)` view (`nrt_oview`) is the declared slots then the bag (`ArrayRuntime::UNION`), so `get_object_vars`,
`json_encode`, `foreach`, `var_dump` / `print_r` / `var_export` (`__mir_obj_bag`) see it. `(object)$array` is a fresh
stdClass whose bag is the array (`nrt_tobag`: shared when cell-hinted, `CELLIFY` otherwise), which is what
`json_decode` builds. `$o->$name` reads / writes (`DynProp_` / `StoreDynProp_`) branch on the runtime class (the cell
receiver arms) and then on the name over the class's declared properties (each the typed path: coercion, hooks,
readonly), else the bag. Cell receivers take bag classes as arms. php's warnings are Errors: reading an undefined
property ("Undefined property: C::$p"), a dynamic store through a cell receiver on a class without a bag. Under `??`
(the left of a coalesce) a property read is php's isset: undefined / null receiver / non-object read as null.
`foreach` over a plain (non-Traversable) object walks the `(array)` view; refused statically when a candidate class has
non-public or hooked properties (the view's keys are mangled, php's walk is scope-filtered); through a cell the view
is walked as is.

**Reflection (`ReflData`, `LowerRefl`).** The LLVM records (`MemoryAbi::RMETA_*`: class record, method / property /
constant rows, parameter and attribute tables, property extras) with the same bytes, written as pointer data with
relocations; the descriptor's `DESCRIPTOR_RMETA_OFFSET` points at the class record. Demand-gated: nothing is emitted
unless a reachable function calls a `__mc_refl_*` builtin (or `class_exists` & co. / `is_a` of a runtime name); then
the functions the records name (trampolines, property accessors, attribute / default / constant / interface / file /
doc factories) become roots of the walk, for the program's classes (`ReflectAnalysis`'s set) and for internal ones only
when the program names them. Differences, all behind the builtins: the registry is a static table `nrt_refl_tab` of
`{record, lower-cased name}` (no startup constructors; `__mc_refl_find` & co. are routed to
prelude/native/reflection.php, linear scans); free functions sit in `nrt_refl_fns`. A record names a function whose
native result is not a cell through a boxing wrapper `nrt_rbox_*` (the builtins call through an i64-returning pointer
expecting the LLVM ABI's cell). An untyped function returning a value no inference reached returns a cell natively.
`class_exists` / `enum_exists` / `interface_exists` / `trait_exists` fold for a literal name, else ask the registry;
ReflectionFunction's `__mir_fn_exists` asks the free-function registry (a user-code `function_exists` of a runtime name stays refused: no table of every function). `$o->$m(args)` is the callable array `[$o, $m]` (MirFixups). Fixed on the way (native): prelude `__toString` (only the Throwables' stay
uncompiled), a cell stored into an object / array / string slot or a typed static (the reflection setters), borrowed
cell conditionals, `?int` operands of bitwise operators, `new` of an abstract class raising php's Error, a
declared cell-element array returned from a typed buffer (boxed per element), `__mir_throw_type_error`.

**Cells holding ArrayAccess / Countable objects.** `count($cell)` calls `count()` of a Countable object; `unset($c[$k])`
calls `offsetUnset` (reads, writes and isset were already there).

Ceilings:
- Closure reflection: closed in the second round (below).
- A prelude / stdlib class reached only through a computed name has records without accessors or method trampolines
  (invoke / getValue answer "not invokable"; its constructor trampoline is rooted when user code spells the name,
  second round); a constructor-less allocation of a class only the stdlib `.sig` declares traps (`__mc_uninit_*`).
- By-ref parameters through a trampoline (`invokeArgs($o, [&$x])`) are refused (the trampoline's by-ref argument of
  a borrowed array element).
- `isset` / `unset` of a dynamic name and a dynamic name as an element-write base (`$o->$n[] = v`) are refused
  (`__get` / `__set` with a dynamic name and bind to another class: second round).

## As built: second object round (2026-11-19, branch `spike/native-obj2`)

**json_decode.** The stdlib body's parser (`Runtime\Json\Parser`, which native compiles; the LLVM path inlines its IR
decoder) is php's scanner exactly: RFC grammar (no leading zeros, no `1.` / `1e`, lower-case literals), strict UTF-8
(an invalid byte fails with JSON_ERROR_UTF8, is dropped with JSON_INVALID_UTF8_IGNORE, becomes U+FFFD with
JSON_INVALID_UTF8_SUBSTITUTE; outside a string a valid sequence is a syntax error, an invalid one a UTF-8 error), `\u`
surrogate pairs (a lone one: JSON_ERROR_UTF16), control characters (in a string, outside one, and the end of input
inside one: JSON_ERROR_CTRL_CHAR, php's quirk), `]` closing an object / `}` an array (JSON_ERROR_STATE_MISMATCH), a NUL-
led property name in object mode (JSON_ERROR_INVALID_PROPERTY_NAME), php's 19-digit big-integer test (a float, or the
digits with JSON_BIGINT_AS_STRING), `$depth`. Checked against php over a mutation fuzz of ~6M documents in five flag / depth modes (0 differences);
LLVM output changes only where the stdlib body is called (a non-literal `$associative`), now correct there.

**`new $cls(args)`** (`NewDynObj`): `__nat_new_dyn($cls, [args], scope)` (prelude/native/reflection.php) over the
reflection registry: php's Errors (`Class "X" not found`, interface / trait / enum / abstract class, a private or
protected constructor from the site's scope, a non-string non-object name), an object operand instantiates its
class, then the class's constructor trampoline with the argument array (spreads by the spread helper). A program with
a dynamic `new` turns on reflection in the front end (native only: `Main.php`, `dynClassLookup`) and makes every class
reflectable (`MirFixups`: `reflectAll`); a prelude / stdlib class user code spells as a string gets its constructor
trampoline rooted (`ReflData::roots`) and its unit demanded (`StdlibSource`: `k:` keys), which also fixed
`newInstanceArgs` of prelude classes reached by a computed name.

**`Closure::bind` / `bindTo` / `call` to an unrelated class.** `LowerClosures::reboundScan` marks, per bind site, the
closures it may rebind outside their `$this` class tree (the one the closure operand's type names, else every closure
with a `$this`; a `null` / in-tree new `$this` marks nothing). In a marked closure every `$this->p` read / write and
`$this->m()` call goes through the cell-receiver arms (the bound object's run-time class) and converts back to the
front end's type of the site; its rebind fn takes any object. A top-level closure's untyped late-bound `$this` is a cell
(`MirFixups`: the parameter, the null capture and the body's untyped nodes), the rebind fn boxing the new object.
Done natively without the shared-MIR retyping pass the gaps.md design proposed: the arms already exist, and the front
end's member types survive as the conversion target.

**Smaller.** `function_exists` of a runtime name: a binary search of `nrt_fn_names` (`Module::$knownFnNames`,
lower-cased, sorted; emitted with the reflection records), ReflectionFunction's internal-function test too.
`$x instanceof $t` / `is_a` / `is_subclass_of` of a run-time class (a name or an object): `__nat_is_a_any` over the
registry. `foreach` over a plain object with non-public properties: the `(array)` view filtered to the loop's scope,
keys unmangled (`__nat_obj_scope_view`). `$o->$name` on classes with `__get` / `__set`: an undeclared (or inaccessible)
name calls the magic with the run-time name. Closure reflection: a reflected closure's descriptor record word points
at its row (`{closure}`, parameters, the capture table with native capture codes), `getClosureThis` /
`getClosureUsedVariables` read the captures (`LowerClosures::cloCap`; an unset object capture is null). `is_object` of a
typed enum value (an ordinal, 0 for the first case) is true. From the tally: a cell into an enum slot (a case of that
enum, else php's TypeError), `get_class` of a non-final object, a local that only ever holds null (a cell), a
`$c ? $o : throw …` object arm, an untyped `new $c`, null into a `mixed` method parameter, a raw reflection setter's
cell into a bare `array` / string / object slot (it bypasses the hook, not the type), prelude code's member access
(php's internal functions see every member and may initialize readonly properties: unserialize), a typed
receiver's private / protected member from a function, the top level or an unrelated class raises php's Error (it was
checked only in unscoped closures; `__call` / `__get` classes keep the direct access), a closure some bind site may hand
a scope is not checked, nested borrowed cell
conditionals, a closure parameter's default and attribute factories. The crash handler resets SIGTRAP / SIGILL to the default
before re-raising (SA_RESETHAND does not on macOS): a `brk` trap looped printing its trace forever.

Ceilings (second round):
- A rebound closure does not check visibility (php's scope is the bind's run-time scope argument; a scope word in the
  closure object if a program needs the Errors), converts each `$this` member back to the front end's type of the
  site (a same-named member of another type converts or raises TypeError), and hands `$this` itself to other code
  under its static class type.
- `new $cls`: a prelude / stdlib class only when user code spells its name as a string; named arguments through a
  string-keyed spread and by-ref constructor parameters go through the trampoline's rules (refused / Error).
- `foreach` over an object: hooked properties and candidates the scope sees protected members of differently are
  refused; a closure's scope is the global one (its class is not tracked).
- `(object)` / `json_decode` objects keep integer property names as integers (both backends: foreach yields int keys,
  var_export prints them unquoted; native var_export of such a bag traps): #770.
- Open from the tally: a prelude constructor trampoline passing null into a `?C` parameter (DateTimeImmutable's
  `$timezone`), SPL classes fully rooted in reflection programs (`hasChildren` dispatch over differing signatures),
  `func_get_args` past the declared parameters (`__mir_fa_takex`), `get_object_vars` of virtual hooked properties,
  `get_defined_functions()` missing codegen builtins, a `?string` slot's null boxed as a string in the object view
  (json_encode of objects), dynamic calls through `__call` with a spread.

Refusal tally (`tools/native_refusals.sh --run`): object sample (296 cases: stdclass / dynamic / reflection / object /
json) 150 → **185 pass**, wrong 21 → 11 (no pass lost); bind sample (176: bind / _call / access_) 88 → **97 pass**,
wrong 10 → 7. LLVM IR of the touched constructs byte-identical (10 cases, `dump-llvm-mir` md5 against the base).

## As built: third object round (2026-11-20, branch `spike/native-obj3`)

**Object views.** A `?string` slot's null (`Runtime::NULL_STR` or a never-written 0) boxes to the null cell in
`nrt_oview` (the slot's `?C` 0 already did): `get_object_vars` / `(array)` / `json_encode` / `foreach` of such an
object read null instead of a string with a null payload. **Integer property names (#770, both backends):** php's
property table keys are strings; its `(array)` view and `get_object_vars` turn a numeric one into an int key, but
`foreach` over the object hands out the string and `var_export` quotes it. The bag (dynamic properties, `(object)`,
`json_decode`) keeps the array's canonical int keys, so the fix is at the walk: a plain object's `foreach` view goes
through a name-keys helper (`__nrt_a_name_keys` natively, `__mir_array_name_keys` on LLVM, the same algorithm: an
array holding an int key is separated, promoted, and each INT entry becomes a STRING entry keyed by the int's decimal
text, owned by the array; the bucket index is dropped and rebuilt from the new keys). Natively on the typed walk
(`objPropsView`), the cell walk's object arm and a cell's plain-object arm (`propWalkView`); on LLVM on the typed
rewrite (`__mir_name_keys` around get_object_vars) and the erased arm after `__mir_object_vars`. `var_export` of a
stdClass quotes every name (`__mir_export_object`, shared prelude source). `Codegen\Llvm\FunctionDef::$linkage` now
prints after `define` (it was never used before and printed `linkonce_odr define`).

**Nullable class parameters from a cell.** `unboxTo` passes a null cell into a `?C` slot as 0 (it raised php's
TypeError naming `?C`): the prelude constructor trampoline's default factory (`DateTimeImmutable` through
`ReflectionClass::newInstance(Args)`), and every mixed null into a `?C` parameter, return or property.

**Dispatch over trailing optional parameters.** A virtual call whose targets differ only in trailing optional
parameters (`RecursiveDirectoryIterator::hasChildren(bool $allowLinks = false)` beside `hasChildren()`, which every
reflection program that roots the SPL met) evaluates the arguments against the longest list and each arm passes its
own prefix; an omitted argument is a constant default every target that has it agrees on (else refused, as is a
by-ref extra). The indirect (table) call passes the longest list (extra argument registers are ignored).
The SPL reflection programs it unblocked next met `$a[$k] ?? null` over an object element (AppendIterator):
`coalesceObj` probes once, a present non-null element is borrowed (null default) or retained (an owned default, the
front end's CondOwn); they now stop at the refs track's raw-channel element reference (`__mc_nbuf_op`).

**func_get_args channel.** The LLVM layout: two words, `nrt_fa_argc` (-1 = nothing pushed) and `nrt_fa_argx` (0 or a
vec of cells), stored right before a call to a func-args callee (`FunctionDef::$usesFuncArgs`) after its arguments are
evaluated; the callee's prologue (`__mir_fa_take` / `__mir_fa_takex`, native builtins) takes and clears both. Pushed by
free calls, methods (direct and dispatched), static calls, constructors, `__invoke`, known closures (the surplus past
the parameters goes to argx instead of being evaluated and dropped) and thunks (dynamic calls, spreads,
trampolines: `__nat_fa_push` stores the run-time argc and packs argv past the parameters). A first-class-callable
shim whose target reads func-args is armed (LLVM's `armFccShims`): the count passes the hop, cleared after the call.
Shared fix on the way: a
variadic parameter is the tail of `func_get_args()` (it was one array element; both backends).

**get_defined_functions.** The stdlib bodies native compiles from source were counted as the program's functions
(`user`) and so left out of `internal`: the front end now skips the names the stdlib unit declares
(`LowerFromAst::$internalFns`, set by `StdlibSource` per round; empty on the LLVM path).

**Hooked properties in object views.** `nrt_hview` is `nrt_oview` read through each property's get hook (a virtual
property with a get hook included, one without left out; the hook's fresh result moved into the cell; an exception
gives back the view being built and propagates, its callers check). It is the view of `get_object_vars`
(`__mc_public_object_vars` / `__mc_scoped_object_vars`, whose `(array)` of an object natively means it) and of a
plain object's `foreach` (`objPropsView` no longer refuses hooked classes); `(array)` stays raw. The walk roots every
get hook when those are reached. Shared fix on the way: the stdlib `json_encode` body (`__mc_json_enc`, which native
compiles; LLVM inlines its own encoder) encoded `(array)$v`, mangled non-public keys included; it encodes
`__mc_public_object_vars($v)`.

Ceilings (third round):
- `get_object_vars($this)` inside a class (`__mc_scoped_object_vars`) is still refused natively: its `is_a($scope,
  get_class($o), true)` of a run-time class needs the reflection registry routes.
- A rebound closure still does not check visibility (item 7 not taken: the bind's run-time scope would need a word in
  the closure object and a check at every member access of a marked closure).
- func_get_args: a dispatched call whose targets read func-args with arguments past the longest parameter list is
  refused; a reflection trampoline / `__call` relay pushes nothing (the callee answers its declared count, as on LLVM).
- Dispatch over targets whose omitted trailing defaults differ is refused (php gives each target its own default).
- A free function's reflection trampoline of an untyped function returning nothing is refused
  (`unsupported call : unknown`).
- `json_encode` of an enum-typed property (native): the view boxes the case as an object and the stdlib body encodes
  `{"name":…,"value":…}` (`json_encode_objects_walk`, `json_encode_flags_matrix`); `json_encode` of DateTime &
  co. (their state is private; LLVM's visit fn asks `__mcJson`).
- Calls through a cell receiver with a computed argument past the target's parameters
  (`call_overflow_arg_evaluated_once`); SPL reflection programs now stop at the refs track's raw-channel element
  reference (`__mc_nbuf_op`, 10 cases); `SplFileObject::openFile` dispatch over differing defaults.

Refusal tally (`tools/native_refusals.sh --run`, merged with `spike/native-backend` @ 505b1b9b): object sample
(297 cases) 185 → **193 pass**, wrong 12 → 9 (no pass lost); bind sample (176) 97 pass, wrong 7 (unchanged: three cases moved past their refusal to the refs track's). LLVM IR: the shared
changes alter the IR of 39 of 46 inspected cases (var_export of objects, plain-object foreach, func-args, hooks:
`dump-llvm-mir` md5 against the base); every one passes on LLVM.

## As built: fourth object round (2026-11-20, branch `spike/native-obj4`)

**json_encode of enums and dates.** The native object hook `__mc_json_ser` (`prelude/native/types.php`, a codegen
builtin on LLVM) answers a backed enum case with its value (read off the case's `(array)` view: a case held in a
cell has no slot to name), a pure enum with JSON_ERROR_NON_BACKED_ENUM (0 in its place, php's partial output), and
DateTime / DateTimeImmutable / DateTimeZone / DateInterval with their `__mcJson()` public state. Root cause on the way:
a cell `instanceof UnitEnum` / `BackedEnum` / an interface the enum implements was false natively (`instanceOfCell`
now takes every enum `enumIsA` accepts). Shared: `DateInterval::__mcJson` (y..invert, `days`, `from_string`), and
LLVM's descriptor json fn covers every class that declares `__mcJson` (it took only DateTimeInterface: DateTimeZone
encoded `{}` there too). The stdlib encoder (native's) reports JSON_ERROR_RECURSION for an object already open further
up (a static open-set by `spl_object_id`).

**get_object_vars inside a class.** `__mc_scoped_object_vars($o, $scope, $related)`: the front end passes the classes
whose objects show protected members (the scope, its parents and the classes below it, from the class table), so the
helper is an `in_array(get_class($o), …)` with no run-time `is_a` (both backends; LLVM drops its `__mir_isa_*` tables
from every program, the only run-time-class `is_a` the prelude had). Old front ends pass two arguments: protected
members then hide (no such use in `src/`).

**func_get_args gaps.** A dispatched call with arguments past the longest list pushes them to the channel when the
readers take that list (refused when a reader's arity differs), else evaluates and drops them; a dispatch with mixed
reader / non-reader targets clears the channel after the call (`faDrop`: a surplus vec left is released). A call
through a cell receiver keeps its surplus arguments: the arm's call pushes them to a reader, and `callMethod` evaluates
and drops them for any other target (`surplusSplit` / `dropSurplus`, after the bound arguments). Reflection
trampolines and free-function trampolines of a callee that counts its arguments (`MethodDecl::$countsArgs`, and now
`FunctionDecl::$countsArgs`) take the pack as one spread, so the call pushes the run-time count and surplus on both
backends (fixes #713 on LLVM: a `new` default evaluated twice). Natively that spread met the method-table rule that
read a literal naming a class as a class only: a class's name is also kept as a method name (`$o->m(...)` beside class
`M`). A `__call` relay already pushed through its spread.

**Dispatch over differing omitted defaults.** An omitted trailing argument whose constant default differs between
targets is passed per arm: the arm's own `argVals` from the first differing position (forces the compare chain; the
table call cannot vary its arguments).

**Untyped trampolines returning nothing.** A call to an untyped function whose body returns no value, boxed for a
cell (a trampoline's `return f(...)`), is the call then null.

**#772 (both backends).** `$o->{'3'} = v` on a plain class stays a dynamic-name store (the name is not an
identifier); `DynPropBags` now grants the bag for a literal-named `StoreDynProp_` as for a `StoreProperty`, so php's
creation (with its deprecation, which neither backend prints) happens on both; LLVM dropped the store, native raised
the deprecation as an Error.

Ceilings (fourth round):
- A spread into a method whose signature no thunk takes (a non-constant default, e.g. `new Box()`) is refused natively
  (`spread into C::m (no thunk for its signature)`); the reflection trampoline of such a method that counts its
  arguments hits it (`tramp_arm_new_default_twice`).
- get_object_vars from a scope that is a sibling of the object's class under the property's declaring class still
  hides protected members (php shows them); the related set is lineage + descendants of the scope.
- A dispatched func-args reader whose arity differs from the longest target's, with surplus arguments, is refused.
- Stdlib json_encode does not reject invalid UTF-8 (UTF-8-encoded surrogates: `json_encode_flags_matrix`).

Refusal tally (`tools/native_refusals.sh --run`): object sample (300 cases) 193 → **201 pass**, wrong 11 → 8 (no pass
lost); bind sample (176) 100 pass, wrong 6 (unchanged). LLVM IR: `dump-llvm-mir` md5 against a base build of
00a7fe19f differs in 492 of 494 inspected cases (json / refl / object / enum / func_ / dynamic / date / _call /
stdclass): the prelude's `__mc_scoped_object_vars` lost its run-time `is_a`, which drops the `__mir_isa_*` tables and
shifts string ids in every program; every inspected group passes on LLVM.

## As built: fifth object round (2026-11-20, branch `spike/native-obj5`)

**Reflection doc tables.** `__mc_cdoc_<C>()` decodes its serialized blob with `__mc_unser_native`, a codegen builtin
on LLVM whose stdlib twin answers null: natively every doc table (trait names, start / end lines, doc comments) was
empty or a TypeError. `prelude/native/strings.php` now has the builtin's contract in PHP (null / bool / int / float /
string and arrays of them, `__mc_unser_ok` 1; anything else 0, the caller's PHP parser takes it), which also gives
native `unserialize()` its fast path.

**Callables naming undeclared methods.** `[$o, 'm']` / `$o->$m(...$xs)` / `call_user_func` on a class with `__call`
reach it with `(m, args)` (named arguments keyed); `is_callable` says yes (merged with the same fix from
`spike/native-sbug`, whose `__callStatic` half is kept).

**Trace frames through hops.** A thunk, `__nat_call_dyn` / `_arr` / `_arr_ref`, the generator resume steps
(`__nat_gen_*`, `Generator::*`) and a fiber's entry steps (`Fiber::enter` / `natRun` / `natCall`) take no shadow-stack
entry of their own: the target's name goes into the caller's entry, which keeps the call-site line, and the depth word
is reset before every call (an indirect one too). A resumed generator body writes its own name over the resuming
frame's entry: php's `gen` frame at the `foreach` line.

**get_object_vars from a sibling.** The front end adds `C::p` to the related list for every protected member a class
off the scope's lineage inherits from its nearest lineage ancestor (php checks against the property's declaring
class); the helper tests `get_class($o) . '::' . $p` for such a class (both backends).

**func-args dispatch with a shorter reader.** Each reader arm pushes its own surplus: the arguments past its list that
the longer targets bind (boxed from the evaluated values) followed by the arguments past every list (one vec,
evaluated once, borrowed per arm).

**Thunks of non-constant defaults.** A default over no variable (`new Box()`, `[1, 2]`) is evaluated in the thunk when
the argument is not passed (once, callee side), held in a cell the thunk drops on every exit (`thunkOwn`, released by
`refExit`). `tramp_arm_new_default_twice` passes.

**Smaller roots.** A list of callables naming stdlib functions (`['strrev', 'ucfirst']`) thunks them (array elements
count as literal positions on both scans); `call_user_func_array($cb, [literal])` passes string keys as named
arguments (shared front end: both backends dropped them); nested typed `??` probes (`$t[2]['f'] ?? d`) no longer raise
on an absent outer level; stdlib json_encode validates UTF-8 like `php_next_utf8_char` (fail / IGNORE / SUBSTITUTE,
partial output `null`, keys `""`), escapes U+2028/9 under UNESCAPED_UNICODE, keeps a NUMERIC_CHECK value past the
float range a string and rejects resources.

Ceilings (fifth round):
- json_encode of an array that contains a reference to itself reports depth (1), not recursion (6): the stdlib walker
  has no array identity.
- `ReflectionClass::getEndLine()` is missing on both backends (issue #774; the class span carries no end line).
- `call_user_func_array` with a positional after a named key raises the spread message ("… during unpacking").
- A program with a dynamic call now thunks (and pulls from the stdlib) every function an array-literal string spells, as it
  did for argument positions: `['banana', 'date']` reaches `date()` and with it OpenSSL (`clo_stdlib` is marked
  `@nbe-openssl`). ponytail: token-level; a flow test of which literals reach a callee would trim it.
- A thunk is not built for a method returning an enum array (ordinals, no cell form): a dynamic call to it finds no
  method.

Tests: native `json_invalid_utf8`, `dyn_callable_magic_call`, `object_vars_sibling_scope`,
`dispatch_func_args_short_reader`, `spread_method_new_default`, `trace_dynamic_call_line`, `refl_doc_lines_traits`,
`dyn_call_stdlib_name_list`; AOT `object_vars_sibling_scope`, `call_user_func_array_literal_named`. The six wrong cases
of the round-4 object sample (`conditional_trait_reflection`, `dynamic_method_erased_magic`,
`dynamic_method_redis_like_probe`, `erased_invoke_name_and_object`, `reflection_method_end_line`,
`trace_line_through_magic_and_dynamic_calls`), `json_encode_flags_matrix` (but the self-reference line) and
`tramp_arm_new_default_twice` pass natively.

LLVM IR: `dump-llvm-mir` md5 against the round-4 base differs in 464 of 466 inspected cases (json / refl / object /
trait / trace / call_user / dynamic / _call / func_): the prelude's `__mc_scoped_object_vars` gained a `"::"` literal,
which shifts string ids in every program; every inspected group passes on LLVM (json 36, refl 87, object 124, trait
25, trace 16, dynamic 79, _call 127, func_ 9, unserial 4).

## As built: IO residue round 2 (2026-11-20, branch `spike/native-io2`)

**Which array-literal strings are callables** (`Native\CallableFlow`). Round 5 thunked every function an array-literal
string spells once a program had a dynamic call; `['banana', 'date']` pulled `date()` and OpenSSL. Now the reachable
walk records, per user function, where values flow (locals, `foreach` value variables, element stores, property
stores by name, returns, call sites by callee / method name) and the places that call a value: the callee of a dynamic
call, the callback argument of the internal callback takers (`CallableFlow::CB_ARGS`: `array_map` 0, `usort` 1,
`call_user_func*` 0, `is_callable` 0, `preg_replace_callback` 1, the `array_u*` family's last, ...) and
`Closure::fromCallable`. A backward walk from those places, at an element depth (0 the value itself, 1 its elements,
...; an `$a[$i]` read adds one, a `foreach` value or a literal's element takes one), names the array-literal strings
that can reach a call; only those join the thunked literals. A value the walk cannot follow answers every array-literal
string (the old rule): a closure's parameter or capture, a parameter of a function or method a string literal names
(any dynamic call may pass anything), a static property, `yield`, a dynamic property, a call result of a dynamic call,
a depth past 4. A thunk's body is not walked: its arguments come from dynamic calls, which reach a function only when
a literal names it (the rule above). An internal function's result is taken to be made of its arguments (`array_merge`,
`current`), a literal argument also one level deeper (the front end packs a variadic tail into one literal).
The stdlib demand scan (token level, before the front end) keeps a superset: an array element's string counts only
when the source has a construct that calls a computed value (`$f(`, `](`, `)(`, a callback taker's name before `(`);
an argument-position string counts as before. Sizes (macOS arm64): `clo_stdlib` 1 030 544 → 591 072 bytes, no
OpenSSL (the `@nbe-openssl` mark is gone); a hello world with a dynamic call and `['banana', 'date']` 679 352 →
189 088 bytes, no OpenSSL.

**Enum arrays into cells.** A typed enum array (`E::cases()`, a method's `Suit[]` result) boxes into a cell through
`__nrt_a_enum_cells` (a copy with the case singletons' OBJ cells in place of the ordinals, the source consumed; a
borrowed source is retained first and the copy held by the site like a magic `__get` result), so `var_dump(E::cases())`
and a dynamic call of a method returning an enum array (its thunk) work; `name` / `value` read on a cell receiver
test the enums first (an enum without methods is no class of the table): the singleton's class id selects the enum,
its ordinal the table word (`cellEnumProp`), the class switch follows. ponytail: a nested enum array stays refused. A
cell local bound by one loop and a typed loop elsewhere (`foreach ($enumList as $s)` beside `foreach ($cells as $s)`)
boxes the typed element into it.

**Shared front end.**
- A nested write into a property or static property with a computed key (`$this->d['L:' . $k][] = $v`) vivifies the
  outer level with that key: `InferAllocKind` let the key live on the arena, so the array kept a dangling key (LLVM:
  every write landed under the last key; native: garbage keys). The keys of the outer `ArrayAccess_` levels of a
  `StoreElement` now escape (#775). Found because `CallableFlow` wrote `self::$defs['L:' . $fn . ':' . $v][]`: the
  self-built compiler only computes its flow right from the second generation on.
- A `yield` in an `if` arm the lowering folds away (`if (false) { yield 1; }`) still makes the function a generator
  (`LowerStmts::deadArmYields`): `generators_method` passes natively (the function was typed `unknown`).
- `ReflectionClass::getEndLine()` (#774): `ClassDecl::$endLine` (appended), the doc factory's class row carries it.
- `call_user_func_array($cb, ['b' => 1, 5])` raises php's "Cannot use positional argument after named argument"
  (a literal array; LowerExprs). ponytail: the literal's elements are not evaluated first; a runtime array still
  raises the unpacking message (the spread loses the call_user_func_array origin).
- json_encode of an array holding a reference to itself reports recursion (6): `__mc_array_id($v)`, a codegen
  builtin on both backends (the buffer address of an array, 0 otherwise; stdlib twin answers 0), keys the walker's
  open set as `spl_object_id` does for objects. A by-value copy shares the buffer, and a cycle needs a reference, so
  an ancestor's buffer met again is a cycle.

**Native.**
- `foreach` over a value typed `Traversable` takes the cell walk's class switch (Iterator / IteratorAggregate /
  plain object at run time), the LLVM path's erased loop: `ownflow_join_generator_in_iterator_slot` passes. ponytail:
  an interface that only extends Traversable, a fresh subject.
- `debug_backtrace()` (prelude/native/printers.php): an exception's trace minus its own frame, `$limit` honoured.
  ponytail: no `object` / `args` entries. `generator_try_backtrace_slot` passes.
- The reflection doc trigger names (`getEndLine` among them) demand `__mc_unser_native` before the first round
  (stdlib.md §13).

Ceilings:
- `fiber_backtrace_depth`: a fiber resumed from a deeper caller than it started under keeps its frames at the ring
  indices of its start (each frame holds its entry's address), so the trace inside it misses the resumer's extra
  frames. Rebasing needs frame-relative entry indices.
- `call_user_func_array` with a runtime array: the unpacking message (above).

Tests: native `dyn_call_array_literal_flow`, `dyn_call_array_literal_closure`, `dyn_call_enum_array_method`,
`enum_props_through_cell`, `foreach_cell_local_typed_loops`, `foreach_traversable_aggregate`, `debug_backtrace_frames`,
`gen_dead_arm_yield`, `json_self_reference`, `refl_class_end_line`, `call_user_func_array_positional_after_named`,
`static_prop_nested_dim_append`; `clo_stdlib` drops `@nbe-openssl` (it runs under `--arch x86_64` again). AOT
`json_self_reference`, `gen_dead_arm_yield`, `call_user_func_array_positional_after_named`, and the promoted repros
`reflection_class_end_line` (#774) and `static_prop_nested_dim_append` (#775, with an instance-property variant).

LLVM IR: `dump-llvm-mir` md5 over every AOT case (2942) against the base compiler (e4ba4923b) differs in 122: 76
`refl*` (ReflectionClass gained `getEndLine`, and a program naming it now gets the doc factories), the new / promoted
cases, and programs with a nested write under a computed key, a folded `yield`, a literal `call_user_func_array`, or
the reflection prelude. All 122 pass on LLVM (the `refl` group 88, the other 46 one by one), as do the subsets
`callable` 46, `clo` 142, `generator` 55, `fiber` 14, `json` 37, `enum` 44, `async` 73, `stream` 28; `xfail.sh` 79
XFAIL, 0 XPASS, 3 skip.

Gates (tree 99fad8a7d, spike/native-backend e4ba4923b has nothing newer): `bin/build` to a generation byte-identical to
the one before it; `tests/native` 353 / 353 plain, `--linux`, `NBE_EH_ASSERT=1`, `NBE_CHECK=1`, 334 / 334
`--arch x86_64` (OpenSSL cases skipped); `tests/parser` 123 / 123.

## Bindable slots (2026-12-30, libraries and programs linking one)

A library cannot know which of its properties a program takes a reference to, and a slot kept as a cell for it costs 2 to 10
times a raw one. So a typed slot of a library's class (`Program::$bindable`: int, float, bool, string, array, object, `?string`, `?C`)
decides per object. Two bits of one number (`ClassDef::initMapBit`), the init words first, the bound words after them (`boundMapAt`):

| init | bound | the slot holds |
|---|---|---|
| 1 | 0 | the raw value |
| 0 | 1 | a cell, as a rule a REF cell: the slot of any property a reference is taken to (`Program::$tref`) |
| 0 | 0 | no value: uninitialized, unset, or a pending lazy ghost's |

**Invariant: bound implies the init bit is clear.** The hot path is the init test an access makes anyway, and a reader that
forgot the bound bit sees "uninitialized", not a pointer as an int. Whoever asks whether the slot has a value tests both
(`initedWord`).

- `slotArms` (`readArms` for an access that reads first) emits the arms: raw, bound, no value. Call it after all user code, which
  may bind the slot. `bindSlot` moves the raw value into a cell and swaps the bits; nothing swaps them back except `unset`, which
  clears both.
- The raw arm falls through, the others are laid out cold. `$o->n += $i` on an int / float slot (`slotStep`: the right side is a
  constant or a local) tests the init bit once for the read and the write. ponytail: the test itself stays in the loop.
- In the lowering `slotType` / `slotOf` of a bindable slot need a mode (`inSlotMode`: `set`, `raw`, `box`); without one they throw
  "accessed outside a slot mode", so a new access path fails the build. `plainType` / `plainOf` are for a site that has its own arms.
  `propertyOffset` bypasses this.
- `NBE_CHECK=1` traps on a set bound bit in a raw arm.
- Drop, clone, the cycle collector's rows, the `(array)` views and the object compare test the bit per slot. The class tables
  that data-driven helpers read (`__nat_unser_store`, the property table, the inline caches, json's fast rows) leave
  bindable slots to code. ponytail: so `json_encode` of a library's object takes the general path.
- A by-reference argument binds the slot, `sort($o->xs)` too (ponytail: nothing unbinds it after the call); `array_push`
  writes in place (`LowerRefs::IN_PLACE`).
