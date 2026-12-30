<?php

namespace Compile\Native;

use Compile\MemoryAbi;
use Compile\Mir\ClassDef;
use Compile\Mir\Module;

/**
 * The closed-world class facts the native backend needs, all pure functions of the
 * {@see Module}: class ids (`ClassDef::$classId`), descriptor symbols, the is-a relation
 * (EmitLlvm's `classIsA` / `ancestorSetOf`), method resolution (`resolveMethodClass`)
 * and class-hierarchy analysis for dispatch. Also the interface the exceptions work
 * reads (docs/design/native/exceptions.md §3.5): `descSym`, `classId`, `idsOf`.
 */
final class ClassTable
{
    /** @var array<string, ClassDef> */
    public array $classes = [];
    /** @var array<string, true> declared interfaces (no ClassDef) */
    private array $ifaces = [];
    /** @var array<string, string[]> interface → every interface it extends */
    private array $ifaceAncestors = [];
    /** @var array<string, array<string, bool>> */
    private array $ancestors = [];
    /** @var array<string, string[]> {@see concrete}'s answers (the class table is closed once built) */
    private array $concreteOf = [];
    /** @var array<string, int[]> {@see idsOf}'s answers */
    private array $idsOf = [];
    /** @var array<string, bool> module function names (late-static-binding clones are looked up here) */
    private array $fns = [];
    /** @var array<string, array<string, string>> method → class → the class whose body it runs */
    private array $holders = [];
    /** Class id of every native closure object (`Closure`): past every class and enum id. */
    public int $closureId = 1;

    public function __construct(Module $m)
    {
        $this->classes = $m->classes;
        $this->ifaceAncestors = $m->interfaceAncestors;
        $this->ifaces = $m->interfaceNames;
        foreach ($m->functions as $fd) {
            $this->fns[$fd->name] = true;
        }
        foreach ($m->classes as $cd) {
            $this->closureId = \max($this->closureId, $cd->classId + 1);
        }
        foreach ($m->enums as $ed) {
            $this->closureId = \max($this->closureId, $ed->classId + 1);
        }
        if (NativeLib::general()) {
            $this->closureId = \Compile\MemoryAbi::CLASS_ID_LIMIT;
        }
        foreach ($this->classes as $cd) {
            /** @var array<string, bool> $seen */
            $seen = [];
            $c = $cd->name;
            while ($c !== '' && isset($this->classes[$c])) {
                $pc = $this->classes[$c];
                foreach ($pc->methodNames as $mn => $_) {
                    $mname = (string)$mn;
                    if (!isset($seen[$mname])) {
                        $seen[$mname] = true;
                        $this->holders[$mname][$cd->name] = $c;
                    }
                }
                $c = $pc->parent;
            }
        }
    }

    /**
     * `#[TypeDef(repr: 'u8')]` and other narrow property slots take a full word natively: the TypeDef constructor already
     * range-checks (and rounds an f32), so the word holds the same value. ponytail: no packed layout (LIR has byte loads
     * only, no 16 / 32-bit or binary32 ones); add sized ld / st + fcvt to keep the memory saving.
     */
    public static function widenNarrowSlots(Module $m): void
    {
        foreach ($m->classes as $cd) {
            $cd->propertyWidths = [];
            $cd->propertySigned = [];
            $cd->propertyFloat32 = [];
        }
    }

    /** @var array<string, bool> classes whose slot reads can meet a lazy ghost (a candidate and its ancestors) */
    public static array $lazyHolders = [];

    private static function lazyCandidate(string $name): bool
    {
        if (\Compile\Debug::$lazyPrefixes === []) {
            return true;
        }
        foreach (\Compile\Debug::$lazyPrefixes as $p) {
            if (\str_starts_with($name, (string)$p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Give every class tree that has typed properties a constructor may leave unset its init bitmap
     * (`ClassDef::$initMapOffset` / `$initMapWords` / `$initMapProps`), as `EmitLlvm::grantInitMaps`
     * does: past the largest instance of the tree, one bit per word slot. Once per module.
     * Readonly slots get a bit as well (their reinit guard). A program that makes lazy ghosts (`Debug::$lazyObjects`)
     * tracks every typed property of the candidate classes (`Debug::$lazyPrefixes`, empty = every user class): a ghost
     * starts with its bits clear and the read of a clear one runs its initializer ({@see $lazyHolders}).
     * ponytail: an untyped slot of a ghost reads null without starting the initializer (it has no bit).
     */
    public static function grantInitMaps(Module $m): void
    {
        $classes = $m->classes;
        foreach ($classes as $cd) {
            if ($cd->initMapOffset >= 0) {
                return;
            }
        }
        self::$lazyHolders = [];
        if (\Compile\Debug::$lazyObjects) {
            foreach ($classes as $name => $cd) {
                if ($cd->isPreludeClass || $cd->isExternClass || $cd->isStruct || !self::lazyCandidate((string)$name)) {
                    continue;
                }
                foreach ($cd->propertyMeta as $pn => $pm) {
                    if (!$pm->isStatic && $pm->typeHint !== '' && $cd->propertyOffset((string)$pn) >= 0) {
                        $cd->propertyMaybeUninit[(string)$pn] = true;
                    }
                }
                // a method of an ancestor reads a ghost's slots through the ancestor's type
                for ($h = (string)$name; $h !== '' && isset($classes[$h]) && !isset(self::$lazyHolders[$h]); $h = $classes[$h]->parent) {
                    self::$lazyHolders[$h] = true;
                }
            }
        }
        // a typed property some `unset($o->p)` names is uninitialized again after it: tracked like one a constructor may
        // leave unset (by name, every class declaring it)
        [$unset, $dynamic] = self::unsetProps($m);
        self::$unsetNames = $unset;
        self::$dynUnset = $dynamic;
        foreach ($classes as $cd) {
            // A runtime name can select any declared slot of a possible receiver.
            $props = $dynamic === null || isset($dynamic[$cd->name]) ? $cd->propertyMeta : $unset;
            foreach ($props as $pn => $_) {
                if (($cd->propertyMeta[$pn]->typeHint ?? '') !== '' && $cd->propertyOffset($pn) >= 0 && !$cd->isPreludeClass && !$cd->isExternClass) {
                    $cd->propertyMaybeUninit[$pn] = true;
                }
            }
        }
        foreach (NativeLib::$published as $name => $_) {
            // what a program does to a library's object (`unset`, an allocation without the constructor) the library never sees:
            // every typed slot is tracked, on both sides
            $cd = $classes[(string)$name] ?? null;
            foreach ($cd === null ? [] : $cd->propertyMeta as $pn => $pm) {
                if (!$pm->isStatic && $pm->typeHint !== '' && $cd->propertyOffset((string)$pn) >= 0) {
                    $cd->propertyMaybeUninit[(string)$pn] = true;
                }
            }
        }
        foreach ($classes as $cd) {
            foreach ($cd->propertyMaybeUninit as $pn => $_) {
                $cur = $cd->parent;
                while ($cur !== '' && isset($classes[$cur]) && $classes[$cur]->propertyOffset((string)$pn) >= 0) {
                    $classes[$cur]->propertyMaybeUninit[(string)$pn] = true;
                    $cur = $classes[$cur]->parent;
                }
            }
        }
        /** @var array<string, string> $rootOf */
        $rootOf = [];
        foreach ($classes as $name => $cd) {
            $cur = (string)$name;
            $lib = isset(NativeLib::$published[$cur]) ? $cur : '';
            while ($classes[$cur]->parent !== '' && isset($classes[$classes[$cur]->parent])) {
                $cur = $classes[$cur]->parent;
                $lib = isset(NativeLib::$published[$cur]) ? $cur : $lib;
            }
            $rootOf[(string)$name] = $lib !== '' ? $lib : $cur;
        }
        /** @var array<string, array<string, bool>> $props */
        $props = [];
        foreach ($classes as $name => $cd) {
            if ($cd->isStruct || $cd->isExternClass || $cd->typeDefRepr !== '') {
                continue;
            }
            // a readonly slot takes a bit too: its second write is php's "Cannot modify readonly property"
            foreach ($cd->propertyMaybeUninit + $cd->propertyReadonly as $pn => $_) {
                $p = (string)$pn;
                $pm = $cd->propertyMeta[$p] ?? null;
                if ($cd->propertyOffset($p) < 0 || $cd->propertyWidth($p) !== 8 || \str_starts_with($p, '__')
                    || $pm === null || $pm->isStatic) {
                    continue;
                }
                $dc = $pm->declaringClass;
                if ($dc !== '' && isset($classes[$dc]) && ($classes[$dc]->isPreludeClass || $classes[$dc]->isExternClass)) {
                    continue;
                }
                $props[$rootOf[(string)$name]][$p] = true;
            }
        }
        // (the slot of a private property a subclass declares again: tracked under its name there too)
        foreach ($classes as $name => $cd) {
            foreach ($cd->propertyNames as $pn) {
                if ($cd->isShadowSlot($pn) && isset($props[$rootOf[(string)$name]][$cd->propDisplayName($pn)])) {
                    $props[$rootOf[(string)$name]][$pn] = true;
                }
            }
        }
        foreach (NativeLib::$published as $root => $_) {
            $root = (string)$root;
            if (($rootOf[$root] ?? '') !== $root) {
                continue;
            }
            // the library was compiled before the program's subclasses exist: the map precedes its first own property
            $parent = $classes[$root]->parent;
            $at = isset($classes[$parent]) ? \count($classes[$parent]->propertyNames) : 0;
            $set = $props[$root] ?? [];
            unset($props[$root]);
            foreach ($classes as $name => $cd) {
                if ($rootOf[(string)$name] !== $root) {
                    continue;
                }
                $cd->placeInitMap($at, self::LIB_MAP_WORDS, self::LIB_MAP_WORDS);
                // (each class numbers its own slots, its parent's first: two libraries may both extend a class of a third)
                $cd->initMapProps = [];
                foreach ($cd->propertyNames as $pn) {
                    if (isset($set[$pn])) {
                        $cd->initMapProps[$pn] = true;
                    }
                }
                foreach ($set as $pn => $_) {
                    if ($cd->initMapBit((string)$pn) >= self::LIB_MAP_WORDS * MemoryAbi::INIT_MAP_WORD_BITS) {
                        throw new \RuntimeException('class ' . \ltrim((string)$name, '\\') . ' has more than '
                            . (string)(self::LIB_MAP_WORDS * (MemoryAbi::INIT_MAP_WORD_BITS - 1)) . ' properties, too many for a class of a native library or a subclass of one');
                    }
                }
            }
        }
        foreach ($props as $root => $set) {
            $off = 0;
            $maxBit = -1;
            foreach ($classes as $name => $cd) {
                if ($rootOf[(string)$name] !== $root) {
                    continue;
                }
                $off = \max($off, $cd->instanceSize());
                foreach ($set as $pn => $_) {
                    $po = $cd->propertyOffset((string)$pn);
                    if ($po >= 0) {
                        $maxBit = \max($maxBit, \intdiv($po - $cd->headerSize(), MemoryAbi::INIT_MAP_SLOT_BYTES));
                    }
                }
            }
            if ($maxBit < 0) {
                continue;
            }
            foreach ($classes as $name => $cd) {
                if ($rootOf[(string)$name] !== $root || $cd->isStruct || $cd->isExternClass || $cd->isPreludeClass) {
                    continue;
                }
                $cd->initMapOffset = $off;
                $cd->initMapWords = \intdiv($maxBit, MemoryAbi::INIT_MAP_WORD_BITS) + 1;
                $cd->initMapProps = $set;
            }
        }
    }

    /** Words of the init bitmap (and of the bound bits after it) of a library's class: fixed, for the subclasses its library does not know. */
    private const LIB_MAP_WORDS = 2;

    /** @var array<string, bool> property names some `unset()` names */
    private static array $unsetNames = [];
    /** @var ?array<string, bool> classes with an `unset()` of a runtime name; null: any class */
    private static ?array $dynUnset = [];

    /** Can `$prop` of a `$class` instance be unset (then `__get` answers its read)? */
    public static function mayUnset(string $class, string $prop): bool
    {
        return self::$dynUnset === null || isset(self::$dynUnset[$class]) || isset(self::$unsetNames[$prop]);
    }

    /** @return array{array<string, bool>, ?array<string, bool>} named properties and classes with a dynamic unset (null for any class) */
    private static function unsetProps(Module $m): array
    {
        $out = [];
        $dynamic = [];
        $ct = null;
        foreach ($m->functions as $fd) {
            /** @var \Compile\Mir\Node[] $stack */
            $stack = [$fd->body];
            while ($stack !== []) {
                $n = \array_pop($stack);
                if ($n instanceof \Compile\Mir\Unset_) {
                    foreach ($n->targets as $t) {
                        if ($t instanceof \Compile\Mir\DynProp_) {
                            if ($t->name instanceof \Compile\Mir\StringConst) {
                                $out[$t->name->value] = true;
                                continue;
                            }
                            // A closure's $this may be rebound to a different class.
                            $obj = $t->object;
                            if ($obj instanceof \Compile\Mir\LoadLocal && $obj->name === 'this' && \str_starts_with($fd->name, '__closure_')) {
                                return [[], null];
                            }
                            $receivers = ($ct ??= new ClassTable($m))->concreteOf($obj->type);
                            if ($receivers === null) {
                                return [[], null];
                            }
                            foreach ($receivers as $class) {
                                $dynamic[$class] = true;
                            }
                        }
                        if ($t instanceof \Compile\Mir\PropertyAccess_) {
                            $out[$t->property] = true;
                        }
                    }
                }
                foreach (\Compile\Mir\Walk::children($n) as $c) {
                    $stack[] = $c;
                }
            }
        }
        return [$out, $dynamic];
    }

    public function has(string $c): bool
    {
        return isset($this->classes[$c]);
    }

    public function isInterface(string $c): bool
    {
        return isset($this->ifaces[$c]);
    }

    public function classId(string $c): int
    {
        return $this->classes[$c]->classId;
    }

    public function descSym(string $c): string
    {
        return 'nrt_cd_' . (string)$this->classId($c);
    }

    public function dropSym(string $c): string
    {
        return 'nrt_drop_' . (string)$this->classId($c);
    }

    /** Interface `$i` extends `$target` (transitively). */
    public function ifaceExtends(string $i, string $target): bool
    {
        foreach ($this->ifaceAncestors[$i] ?? [] as $a) {
            if (\strcasecmp(\ltrim($a, '\\'), $target) === 0) {
                return true;
            }
        }
        return false;
    }

    public function isFinal(string $c): bool
    {
        return $this->classes[$c]->isFinal;
    }

    public function instanceSize(string $c): int
    {
        return $this->classes[$c]->instanceSize();
    }

    /** Descriptor bytes: the {@see MemoryAbi} record, every field past the class id and drop fn zero. */
    public static function descriptorSize(): int
    {
        return MemoryAbi::DESCRIPTOR_VISIT_FN_OFFSET + 8;
    }

    /**
     * Byte offset of the cycle collector's edge-table word in a native descriptor (after the pool, thunk, closure view
     * and rebind words): 0 = no edges and no destructor ({@see CycleRuntime}). Every descriptor is this long + 8.
     */
    public static function ccAt(): int
    {
        return self::descriptorSize() + 32;
    }

    /** The class whose `$method` body `$class` runs ('' = none): `resolveMethodClass`. */
    /**
     * The classes answering method `$method` (each → the class whose body it runs).
     * @return array<string, string>
     */
    public function holdersOf(string $method): array
    {
        self::closed('the classes with a method ' . $method, '');
        return $this->holders[$method] ?? [];
    }

    /** A library's own function is being lowered: what follows asks about a program the library does not know. */
    public static bool $open = false;
    /** Its name. */
    public static string $in = '';

    /**
     * The gate every question about the whole program's classes goes through: in a library's body only a final class of the
     * library is known to its last subclass. Anything else must be asked of the program linking the library
     * ({@see LowerImports}); a caller that forgot fails the build here, it never answers for the library alone.
     */
    public static function closed(string $what, string $class): void
    {
        if (self::$open && !($class !== '' && isset(NativeLib::$finals[$class]))) {
            throw new \RuntimeException('function ' . self::$in . ': a native library cannot know ' . $what);
        }
    }

    public function resolve(string $class, string $method): string
    {
        return $this->holders[$method][$class] ?? '';
    }

    /**
     * Module function name of `$class`'s `$method`, '' when it resolves to none: the
     * late-static-binding clone `<holder>__<m>__lsb<scope>` when Monomorphize made one for
     * the called class `$scope` (default `$class`), else `<holder>__<m>` (`lsbTarget`).
     */
    /** The `__toString` function of `$class` ('' when none: the prelude Throwables' stay uncompiled). */
    /** The program converts a Throwable-typed value to a string ({@see MirFixups}): the prelude Throwables' `__toString` is compiled. */
    public static bool $throwableStr = false;

    public function userToString(string $class): string
    {
        $h = $this->resolve($class, '__toString');
        if ($h === '' || !isset($this->classes[$h]) || ($this->classes[$h]->isPreludeClass && !self::$throwableStr && $this->isA($h, 'Throwable'))) {
            return '';
        }
        return $this->methodFn($class, '__toString');
    }

    public function methodFn(string $class, string $method, string $scope = ''): string
    {
        $h = $this->resolve($class, $method);
        if ($h === '') {
            return '';
        }
        $base = $h . '__' . $method;
        $scope = $scope === '' ? $class : $scope;
        if ($scope !== $h && isset($this->fns[$base . '__lsb' . $scope])) {
            return $base . '__lsb' . $scope;
        }
        return $base;
    }

    /**
     * Every name `$name` is-a: its parent chain, their interfaces and those interfaces'
     * ancestors, and the origin classes of reified specializations.
     * @return array<string, bool>
     */
    private function ancestorSet(string $name): array
    {
        if (isset($this->ancestors[$name])) {
            return $this->ancestors[$name];
        }
        /** @var array<string, bool> $set */
        $set = [];
        if (isset($this->ifaces[$name]) && !isset($this->classes[$name])) {
            $set[$name] = true;
            foreach ($this->ifaceAncestors[$name] ?? [] as $ia) {
                $set[$ia] = true;
            }
        }
        $c = $name;
        while ($c !== '' && isset($this->classes[$c])) {
            $cd = $this->classes[$c];
            $set[$c] = true;
            foreach ($cd->interfaces as $i) {
                $set[$i] = true;
                foreach ($this->ifaceAncestors[$i] ?? [] as $ia) {
                    $set[$ia] = true;
                }
            }
            if ($cd->originClass !== '') {
                foreach ($this->ancestorSet($cd->originClass) as $k => $_) {
                    $set[$k] = true;
                }
            }
            $c = $cd->parent;
        }
        $this->ancestors[$name] = $set;
        return $set;
    }

    /** `classIsA`: `Stringable` is every class with `__toString`. */
    public function isA(string $name, string $target): bool
    {
        if ($target === 'Stringable') {
            return $this->resolve($name, '__toString') !== '';
        }
        $set = $this->ancestorSet($name);
        return isset($set[$target]);
    }

    /**
     * Sorted class ids of every class that is-a `$target`: the instanceof / catch set
     * (`instanceofMatchIds`, enums aside).
     * @return int[]
     */
    public function idsOf(string $target): array
    {
        self::closed('the classes that are a ' . $target, $target);
        if (isset($this->idsOf[$target])) {
            return $this->idsOf[$target];
        }
        /** @var int[] $ids */
        $ids = [];
        foreach ($this->classes as $name => $cd) {
            if ($this->isA($name, $target)) {
                $ids[] = $cd->classId;
            }
        }
        \sort($ids);
        $this->idsOf[$target] = $ids;
        return $ids;
    }

    /**
     * The classes a value of type `$t` can be at run time: {@see concrete} of its class or
     * interface, or of every arm of an all-object union; null when `$t` names none.
     * @return ?string[]
     */
    public function concreteOf(\Compile\Mir\Type $t): ?array
    {
        /** @var string[] $names */
        $names = [];
        if ($t->kind === \Compile\Mir\Type::KIND_OBJ) {
            $names[] = $t->class ?? '';
        } elseif ($t->kind === \Compile\Mir\Type::KIND_UNION) {
            foreach ($t->atoms as $a) {
                $names[] = $a->class ?? '';
            }
        } else {
            return null;
        }
        /** @var array<string, bool> $set */
        $set = [];
        foreach ($names as $c) {
            if (!$this->has($c) && !$this->isInterface($c)) {
                return null;
            }
            foreach ($this->concrete($c) as $k) {
                $set[$k] = true;
            }
        }
        return \array_keys($set);
    }

    /**
     * The classes a receiver of static type `$c` can be at run time (closed world):
     * every non-abstract class that is-a `$c`, in class-table order.
     * @return string[]
     */
    public function concrete(string $c): array
    {
        self::closed('the classes a ' . $c . ' can be', $c);
        if (isset($this->concreteOf[$c])) {
            return $this->concreteOf[$c];
        }
        /** @var string[] $out */
        $out = [];
        foreach ($this->classes as $name => $cd) {
            if (!$cd->isAbstract && $this->isA($name, $c)) {
                $out[] = $name;
            }
        }
        $this->concreteOf[$c] = $out;
        return $out;
    }
}
