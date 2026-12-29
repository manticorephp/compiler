# Native libraries

`src/Compile/Native/NativeLib.php`, `LowerImports.php`, `LibSource.php`; gates `tools/libfn_smoke.sh` (functions),
`tools/libopen_smoke.sh` (classes the program extends).

A library is `<out>.o` + `<out>.sig`. The object holds the library's own functions, their literals and static
variables, nothing else. Everything other than that is an undefined symbol the program linking it defines:

| the library needs | symbol | the program |
|---|---|---|
| a runtime helper | `__nrt_*` | generates it (`rt` in the `.sig` adds it to the roots) |
| a raise helper | `nrt_raise…` / `nrt_new_…` | generates it (`raises`) |
| a per-program function (class name of an object, string conversion, …) | `nrt_*` | generates it (`needs`) |
| the null string, the exit marker (told by address) | `nrt_nullstr`, `nrt_exit_obj` | holds the one copy |
| a stdlib / prelude function, `new`, a method, `instanceof`, a catch's class test | `php___mcimp_<hash>` | compiles an adapter (`imports`) |

## Adapters

The two sides compile the stdlib from source apart, and inference may give one function two signatures. So a library
never calls a stdlib function by its symbol. It calls an adapter, named by a hash of what it does and of the exact types
passed: `function __mcimp_…(?string $a0): ?string { return \trim($a0); }`. The program gets these as one more PHP
source unit, and after the front end `NativeLib::check` compares each adapter's types, and each exported function's
(`signatures`), with what the library was compiled for. A difference is a refusal, never a wrong call.

An adapter also answers what only the whole program knows: `instanceof` and `catch` over the program's classes.

A record is `[kind@Scope, target, result, parameters…]`. The kinds are in `NativeLib::adapter`: `f` a function, `n` new,
`m` a method, `s` a static one, `p` a parent's body, `i` instanceof, `pg pq ps px pu pe` a property (read, under `??`,
store, isset, unset, element write), `g x o u c` an offset / count, `it` what `foreach` drives, `k` clone, `ob` `(object)`.
`@Scope` is the class whose private and protected members the adapter sees. By reference is `&`, `&!` when the callee
keeps the reference.

## Classes

The library does not know the program's subclasses, nor the program the library's bodies. So the class itself is the
program's: the `.sig` carries every class, interface and enum as a PHP declaration (`declarations`) whose methods only
forward, `public function sum(): int { return \__mclib_Acme_Point__sum_<hash>($this); }`, and the program compiles it with
its own classes. Descriptor, method tables, `instanceof`, reflection, `__destruct` and the cycle collector then know one
closed world, as in a program without libraries. The library's object holds the bodies.

- **A call in the library.** `private` and `final` methods and those of a `final` class call the body directly. Any other
  goes through an `m` adapter: the program's own class dispatch, one call more than at home.
- **The gate.** `ClassTable::closed` stands before every question about the whole program's classes (`concrete`, `idsOf`,
  `holdersOf`, whether a class is made). While a library's body is lowered it throws for a class that is not final, so a
  site nobody taught about libraries fails the build.
- **What the front end may believe.** `LibSource::world` adds a subclass of every open class, whose overrides return and
  store anything (`__mcopen_…`), to the library's front end only. Nothing inferred of a published type then rests on the
  library being all there is.
- **Slots.** Offsets are fixed by the library: `slots` in the `.sig`, checked by `checkLayouts`. Every property that is not
  private, not readonly and typed holds a cell and may become a reference (the program may take `&$o->p`); a private one is
  as the library proved. The init bitmap (2 words) precedes the class's own first slot, so subclasses do not move it.
- **Statics** belong to the program (`uses`: `static C::p`); the library binds their cells.
- **Late static binding.** `LibSource::rebind` rewrites `new static`, `static::m()`, `static::C` to a call of a
  `final protected` method `__mclsb_<n>` it adds, whose one expression is published with the declaration: only the program
  can name the called class. A static method gets it through `\__mc_lsb(static::class)`. `static::$p` reads `self::$p`; a
  program whose subclass redeclares `$p` is refused.
- **Names.** What the library's literals spell (`names`) stands in a function of the adapter unit, so a method or function
  the library calls by name gets its dynamic entry as if the program had written the name.

## General configuration

What a program otherwise chooses for itself takes its general form in a library and in a program linking one
(`NativeLib::general`): reference cells on, 32-byte typed reference boxes, wide trace entries, the exit marker present,
`__toString` and throwing destructors assumed, closure and marker class ids at `MemoryAbi::CLASS_ID_LIMIT`. A program
without libraries is unchanged, byte for byte.

The library inlines small runtime helpers, so `.sig` carries a hash of the runtime's generated code (`native[1]`): a
library of a compiler with another runtime is refused.

## Symbols

Exported functions are hidden / private-extern globals, the rest is local, so two libraries may both have a
`helper$mono$…` or a literal of the same name.

## Refused in a library

Traits and classes using one, generic classes, `#[TypeDef]`, classes declared conditionally; property hooks;
generators; return by reference; `func_get_args()`; `new $c`, `$x::m()`, `$x::C`, `$o->$m()`, `$o->$p` and every lookup of a class, function or
member by a run-time name; `static::m(...)`; globals other than the superglobals; more than 126 tracked properties in a
class. The program is refused when it overrides a method so that it keeps a by-reference argument the library does not, or
when a class of its own takes by reference what the library passes to a method of a mixed value. `libraryGate` is an
allow-list over the MIR: a new node kind is refused until it is listed. The library's frames are missing from exception
traces and crash traces.
