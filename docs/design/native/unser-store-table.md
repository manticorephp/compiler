# Native backend: unserialize's property store as data

Status: implemented (native only; the LLVM backend keeps the generated PHP unchanged).

## Problem

`LowerPrelude::unserSrc` writes `__mc_unser_set($o, $k, $v)`: shadow-slot arms, demangle, `static $ids[name]`, a
bucket tree `__mc_unser_set_named_b*` with one leaf `$o->name = $v` per property name, and a dynamic-store tail
`$o->$k = $v`. LLVM calls a shared per-name writer there. Native lowered every leaf into an inline switch over every
class declaring the name, with php's type check per arm, and the tail into the full names x classes dynamic store:
`bench/cases/unserialize.php` 450 KB of `__mc_unser*` text (LLVM 20 KB), ~110 MB of the symfony demo's 827 MB.

## Design

One data table per program, one generic store, emitted once inside `__mc_unser_set` (the builtin
`__nat_unser_store($o, $k, $drop, $v): int`, PHP twin in the generated prelude):

```
nrt_unser_cls     {cid, class record}*         sorted by class id      ObjectRuntime::FIND
class record      [flags, n, {hash, row}*n]    sorted by name hash     ObjectRuntime::FIND (hash = MemoryAbi::stringHash)
row               [name, code|flags, slot offset, init word offset, init mask, suffix, aux]
class ids         [n, id*]                     sorted                  ObjectRuntime::CID_IN
```

- Strings are immortal literals (`Runtime::literal`); every pointer is a relocation in `__DATA,__const` /
  `.data.rel.ro` (`AsmData`, `Reloc`), so Mach-O and ELF, arm64 and x86_64 share the emitter.
- Offsets, the init bitmap word and bit, tags and refcount words come from `ClassDef` / `MemoryAbi` only.
- Rows are deduplicated by content (an inherited slot shares its row with the parent), class records likewise.
- Row codes: `CELL` (untyped / `mixed` / `?array` slot natively a cell; flag: php's `?array` check), `INT`, `BOOL`,
  `FLOAT`, `STR` (flag: nullable), `ARR` (flags: typed elements `T[]` — one hint `TYPED` or a hint string `DEEP` —
  or an enum array `ENUMS`, converted into a +1 copy by `__nrt_a_typed*` / `__nrt_a_enum_ords` as `typedConv` does),
  `OBJ` (class ids from `instanceIds`; flag: nullable), `ENUM` (the enum's class id; stores the case ordinal), `CODE`.
  The row's last word is the aux operand: class ids (OBJ), enum class id (ENUM, ENUMS), hint (TYPED), hint string (DEEP).
  A row's checks and conversions are the ones `cellStoreArm` / `coercedStore` / `storeProperty` lower for the same
  slot: the same `ARG_*` helpers with the row's `" to property C::$p of type T"` suffix, the same TypeError text,
  no readonly guard (php's unserialize restores a readonly slot, a repeated key included), the init bit set, the old
  value released after the store with the slot's drop flavor (`Ownership::propSlotDropFlavor`).
- A class without the name: class flags `BAG` (the bag store, `BAG_SET`), `RO` (the readonly-class wording) or
  none (php's dynamic-property Error, as the old leaf arm); `$drop` (the name is declared nowhere and the class is in
  the prelude's `$nobag` list) drops it, as before. `__set` is never called there (php's rule).

The builtin answers 0 (done: stored, dropped or raised) or 1 (not in the table). On 1 the generated PHP runs the old
path unchanged (`__mc_unser_set_named($o, $id, $v)`, then the `$nobag` / `$o->$k = $v` tail). Natively those paths
lower only the classes the builtin can answer 1 for (`unserCode`): the class switches of the leaves and of the tail
filter on it, so a name whose every class is in the table keeps an empty leaf (a trap: unreachable by construction).
The tail runs only for a name the `$ids` map lacks, i.e. a name no class declares, so only classes without a record
keep arms there.

## What stays code (`CODE` rows or no class record) and why

| case | why |
|---|---|
| shadowed private slot (`\0Parent\0p` under a child that redeclares `p`) | already a per-class arm before the demangle; untouched |
| typed-reference slot (`Program::$tref`) | the store goes through the reference's typed sources (`__nat_tref_*`) |
| hooked property, virtual property (whole class) | hook frames and virtual slots are rare; the lowering's own rules |
| lazy-ghost holder class | the lazy initializer protocol (`ClassTable::$lazyHolders`) |
| `Ffi\Ptr`, narrow `#[TypeDef]` slot (width != 8), a union, `object` / `Generator` slot | their conversion is not one of the generic row codes |
| a slot whose retain / drop flavor is not the plain one of its kind (library module, closures) | refcount rules differ |
| enum, class with two names of one hash | per-class behavior |
| a typed slot natively a cell (`?int`, `?E`, a union) | php's strict hint check is the generated PHP's |
| a cell slot holding a REF cell when the program has typed references but no `__nat_tref_assign` | the check needs it |

## Strictness

php's unserialize stores a typed property strictly (only int widens to float). The table's `INT` / `BOOL` / `FLOAT` /
`STR` arms take only their own tag (`unserStrict`, int and bigint into `FLOAT`) and raise php's TypeError otherwise; a
typed cell slot (`?int`, `?E`, a union) is no `CELL` row, so it stays code. The generated `__mc_unser_set` checks what
reaches code (LLVM: every store) before the store: `static $ck` maps the name id to `LowerPrelude::unserHintCode`'s
bits (`-1`: the classes declaring the name differ, then `$cv[cid][id]`), `__mc_unser_bad` tests them and
`__mc_unser_fix` widens or raises the TypeError (`__mc_unser_msg` names the declaring class). A shadowed private slot's
arm checks inline.

Still different from php: a class without a bag drops a name php creates as a dynamic property (#931); a promoted
property the payload leaves out reads its zero instead of raising (#930).
`tests/native/cases/unserialize_store_table.php` covers the table.

## Reuse

The table is keyed by (class id, property name) and holds what a store needs; a read needs the same offset, the init
bit and the kind. A later `$o->$name` read / write helper (`ndyn`, `cellp_R`) can take the same records with a
visibility word per row (the prelude store sees every member, user code does not), and the same builtin shape.
Not done here.
