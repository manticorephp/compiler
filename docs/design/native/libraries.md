# Native libraries

`src/Compile/Native/NativeLib.php`, `LowerImports.php`, `LibSource.php`, `PrebuiltStdlib.php`; gates `tools/libfn_smoke.sh`
(functions), `tools/libopen_smoke.sh` (classes the program extends, names at run time, traces, two libraries),
`tools/libsplit.sh` (AOT cases with their declarations moved to a library, `tests/libs/split.txt`), `tools/libstd_smoke.sh` (the stdlib).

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
`dg dq ds dx du` the same of a property named at run time (`$o->$p`), `nd nds` `new $c(…)` and with a spread, `a` `(array)`.
What only the whole program can say of a name (`class_exists`, `method_exists`, `is_callable`, `get_object_vars`, … :
`LowerImports::PROGRAM_FNS`) is an `f` adapter, so the program answers it.
`@Scope` is the class whose private and protected members the adapter sees. By reference is `&`, `&!` when the callee
keeps the reference.

## Functions

A function is published as a class is, by its declaration: `function f(int $a = 1): int { return \__mclib_f_<hash>($a); }`. So
defaults, named arguments, reflection, `function_exists` and a call by name are the program's front end's work, as at home.
Top-level code of a library's files does not run, `define()` included.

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
- **Slots.** Offsets are fixed by the library: `slots` in the `.sig`, checked by `checkLayouts`. The program may take `&$o->p` of
  every typed property that is neither private nor readonly: such a slot is *bindable* ([objects.md](objects.md), "Bindable
  slots"), raw in an object until a reference is taken to it there. One whose own type is a cell (`?int`, `?array`, a union, an
  enum), an array of enums and a `__` name hold a cell always. A private property is as the library proved. The init bitmap and the
  bound bits (2 words each) precede the class's own first slot, so subclasses do not move them. A program's class that declares a
  library's property again has the same slot: its type must have the library's representation, or the build is refused.
- **Statics** belong to the program (`uses`: `static C::p`); the library binds their cells.
- **Late static binding.** `LibSource::rebind` rewrites `new static`, `static::m()`, `static::C` to a call of a
  `final protected` method `__mclsb_<n>` it adds, whose one expression is published with the declaration: only the program
  can name the called class. A static method gets it through `\__mc_lsb(static::class)`.
  `static::m(...)` and `static::$n()` are the callable `[called class, name]`, and `$x::m()` of any class expression is `[$x, 'm']`;
  `$x::C` is a method the class gets (its private constants), `constant()` outside a class; `$x::$p` is a property named `::p`
  the program answers, and `forward_static_call` a method added as `static::m()` is. `static::$p` reads `self::$p`; a
  program whose subclass redeclares `$p` is refused.
- **Names.** What the library's literals spell (`names`) stands in a function of the adapter unit, so a method or function
  the library calls by name gets its dynamic entry as if the program had written the name.
- **A name the library does not know** (`class_exists('App\\X')`, `defined`) is not folded to false: the program answers.

## Traces

The library's functions write their frames as the program's do; a declaration and an adapter have none. Exception traces
name files of the library's build. A library exports its crash table (`crash` in the `.sig`: `nrt_ct_lib_<hash>`), and the
program's crash handler asks each library for an address it does not know itself.

## A library that uses another

Its `"libraries"` in the manifest. The other's declarations stand beside its source as the stdlib's do: every use goes
through an adapter, so the program joins the two. `requires` in the `.sig` holds the hash of the `.sig` it was compiled
against; a program that lacks that library, or links another build of it, is refused.

## The stdlib

`compile --backend=native --emit-library --runtime src/Runtime -o X.o` builds it; `NBE_STDLIB=X.o` links it (off by default: a
program compiles the stdlib functions it reaches from source). prelude/ and prelude/native stay the program's own source.

- `units` in the `.sig` is one declaration per function and class; `StdlibSource` puts it where the body would stand. The
  functions count as php's internal ones, and one cell of every static lives in the program or the object, never both.
- `demand` says per function what its code calls of the program (`tags`: adapters, runtime and raise helpers, statics, C
  libraries, other functions of the object), collected before the runtime's helpers are inlined. The program compiles only
  what it reaches needs, and the linker must drop the rest of the object (`-dead_strip`; ELF: a section per function).
- No crash table: it would keep every function alive. A crash inside the stdlib shows the frames around it.

Measured 2026-12-29, macOS arm64, no object cache (source / prebuilt / `--backend=llvm`):

| | from source | prebuilt | LLVM |
|---|---|---|---|
| build the stdlib | – | 7.4 s, 518 MB, 7.4 MB object | 36.6 s, 671 MB, 9.7 MB object |
| `bench/cases/json.php`: compile, size | 1.85 s, 299 KB | 1.21 s, 650 KB | 0.69 s, 279 KB |
| `bench/cases/http_parse.php` | 2.63 s, 387 KB | 1.79 s, 1268 KB | 7.97 s, 8771 KB |
| `examples/symfony-console` | 18.0 s, 532 MB, 22.7 MB | 13.0 s, 486 MB, 22.5 MB | 29.3 s, 848 MB, 30.0 MB |

A small program grows by about 400 KB, the general configuration below. Run times are equal within the noise on 20 of
`bench/cases`, except `http_parse` (0.86 s / 0.92 s).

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
generators; return by reference; `func_get_args()`; globals other than the superglobals; more than 126 tracked properties in a
class. The program is refused when it overrides a method so that it keeps a by-reference argument the library does not, or
when a class of its own takes by reference what the library passes to a method of a mixed value. `libraryGate` is an
allow-list over the MIR: a new node kind is refused until it is listed.

## Known differences

A string callable passed to a library's `callable` parameter arrives as a Closure. A constructor's by-reference parameter
reached by `new $c($x)` in a library gets a copy. A library's closure is not reflectable, and `ReflectionConstant` knows none
of its constants. Classes the cycle collector could prove acyclic in a closed world are collected.
