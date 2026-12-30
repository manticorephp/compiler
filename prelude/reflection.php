<?php

/**
 * ReflectionClass — the Zend-shaped surface over the compiler's rtype metadata.
 *
 * This file lives OUTSIDE `src/` on purpose (like `spl_arrays.php`): `src/` is
 * compiled into the compiler binary and `src/Runtime` into stdlib.o, so a class
 * here would be double-defined. The compiler READS this at compile time and
 * parses it as guest source. It is also why reflection can be a CLASS at all —
 * the `.sig` has no schema for one, so a stdlib class is invisible to user code.
 *
 * Injected only when a program MENTIONS a Reflection* name (see Main.php's
 * PreludeDemand gate), the same way ArrayIterator is: a program that never
 * reflects must not carry any of this.
 *
 * ── Why this is generic, data-walking code ──
 * Every method here reads a metadata BLOCK the compiler emitted; none of them
 * enumerates a class table. That is not a style choice. A prelude body is
 * emitted `linkonce_odr` and coalesced to ONE copy across every separately
 * linked object, so a body built from the module-local class table would be a
 * different body in each object under a single symbol — the linker keeps one,
 * and it is wrong for the other. (`__mir_dump_object` on main is exactly that
 * bug, latent only because one module emits it.) So: the compiler emits DATA
 * per class, and this walks it — Go's split, where `reflect` is ordinary code
 * and `rtype` is compiler-emitted data.
 *
 * ── ODR discipline ──
 * Params and returns are `string` / `int` / `bool` / `object` only — never an
 * element-typed array. InferScans still refines prelude BY-VALUE params
 * (InferScans.php:576-583, an acknowledged hazard), so an element-typed
 * `array` param or return would let two modules compile two different bodies
 * under one symbol. Keep it that way until that is fixed at the root.
 *
 * The handle is a raw rmeta address held as an int — the `Ffi\Ptr::$address`
 * idiom. It points at immortal rodata, so nothing retains, releases or drops it.
 */

/**
 * A leading `\` is not part of the recorded name. Hand-rolled because the
 * PRELUDE MUST NOT CALL THE STDLIB: this file is compiled into every module,
 * including ones built with no lib/ beside them, and there `\ltrim` does not
 * error — it silently degrades to whatever global `ltrim` is in scope, or to an
 * undefined symbol that stops the compile of ANY program. `substr`/`strlen` are
 * codegen builtins and always present; `ltrim`/`strrpos` are stdlib and are not.
 * See the prelude/resource.php fix (eec7e94) — the suite, the fixpoint and
 * difftest all stay GREEN through this; only selfhost_stability catches it.
 */
function __mc_refl_unqualify(string $s): string
{
    if ($s === "") { return $s; }
    if (\substr($s, 0, 1) !== "\\") { return $s; }
    return \substr($s, 1);
}

/** Index of the last `\`, or -1. The stdlib's strrpos is unavailable here. */
function __mc_refl_last_sep(string $s): int
{
    $i = \strlen($s) - 1;
    while ($i >= 0) {
        if ($s[$i] === "\\") { return $i; }
        $i = $i - 1;
    }
    return -1;
}

/**
 * Every registered name whose flags match `$want` under `$mask`.
 *
 * Walks the index table's slots (empty ones read 0). The registry is the runtime
 * CLASS TABLE, so this is where get_declared_* get their answer — there is no
 * other source: an interface has no ClassDef to enumerate at compile time.
 *
 * SORTED, unlike php. Two divergences are unavoidable and one is worth
 * controlling:
 *  - php's list also carries ~200 INTERNAL classes; ours carries the prelude's
 *    plus the program's. The sets simply differ, so exact parity is unreachable
 *    (the same conclusion the resource epic reached about resource ids).
 *  - our order is the index's hash order, and global_ctors order across
 *    separately-linked objects is unspecified anyway. php's is declaration
 *    order. Since we cannot match it, sorting at least makes OUR answer
 *    deterministic instead of arbitrary — a caller can diff two runs.
 * A test must therefore filter to its own classes and sort; it must never print
 * this list raw.
 *
 * @return string[]
 */
function __mc_declared(int $mask, int $want): array
{
    // The class table is built once and never changes, so one answer per (mask, want) serves every call
    // (a trace renderer asks for the list once per frame).
    static $memo = [];
    $mk = ($mask << 8) | $want;
    if (isset($memo[$mk])) {
        return $memo[$mk];
    }
    /** @var string[] $out */
    $out = [];
    $cap = __mc_refl_cap();
    for ($i = 0; $i < $cap; $i = $i + 1) {
        $h = __mc_refl_slot($i);
        if ($h === 0) { continue; }
        if ((__mc_refl_flags($h) & $mask) !== $want) { continue; }
        $out[] = __mc_refl_name($h);
    }
    // A merge sort, rather than calling \sort(). A prelude file must not
    // depend on another INDEPENDENTLY GATED one: array_fns.php (which defines
    // sort) is included only when the USER program calls one of its functions,
    // but this file is lowered wholesale the moment anything mentions
    // ReflectionClass — so `\sort()` here emitted a call to a symbol that was
    // not there, and an undefined symbol does not fail this link, it stubs to
    // `return 0`. Forcing array_fns in would drag all of it into every
    // reflecting program instead. n log n, not n²: a Symfony app declares 1 200+
    // classes and its trace renderer asks for the list once per frame.
    $n = \count($out);
    $buf = $out;
    for ($w = 1; $w < $n; $w = $w * 2) {
        for ($lo = 0; $lo < $n; $lo = $lo + 2 * $w) {
            $mid = \min($lo + $w, $n);
            $hi = \min($lo + 2 * $w, $n);
            $i = $lo;
            $j = $mid;
            $k = $lo;
            while ($i < $mid && $j < $hi) {
                if (\strcmp($out[$i], $out[$j]) <= 0) {
                    $buf[$k] = $out[$i];
                    $i = $i + 1;
                } else {
                    $buf[$k] = $out[$j];
                    $j = $j + 1;
                }
                $k = $k + 1;
            }
            while ($i < $mid) {
                $buf[$k] = $out[$i];
                $i = $i + 1;
                $k = $k + 1;
            }
            while ($j < $hi) {
                $buf[$k] = $out[$j];
                $j = $j + 1;
                $k = $k + 1;
            }
        }
        $t = $out;
        $out = $buf;
        $buf = $t;
    }
    $memo[$mk] = $out;
    return $out;
}

/**
 * `get_class_vars($class)` — LowerExprs rewrites the call to pass the calling class (`''` outside
 * any): instance defaults first, then statics (current values), each only if visible from that
 * scope. A typed property without a default answers null, as php does.
 *
 * @return array<string, mixed>
 */
function __mc_get_class_vars(string $class, string $scope): array
{
    if (!\class_exists($class) && !\interface_exists($class) && !\enum_exists($class)) {
        return [];
    }
    $rc = new ReflectionClass($class);
    $out = [];
    $all = $rc->__props(null, true);
    $name = $rc->getName();
    foreach ([[false, true], [false, false], [true, true], [true, false]] as $pass) {
        // php lists the class's own properties before the inherited ones.
        foreach ($all as $p) {
            if ($p->isStatic() !== $pass[0] || ($p->class === $name) !== $pass[1]) { continue; }
            $static = $pass[0];
            $decl = $p->class;
            $visible = $p->isPublic()
                || ($p->isProtected() && $scope !== '' && (\is_a($scope, $decl, true) || \is_a($decl, $scope, true)))
                || ($p->isPrivate() && $scope === $decl);
            if (!$visible) { continue; }
            if ($static) {
                $out[$p->getName()] = $p->getValue();
            } else {
                $out[$p->getName()] = $p->hasDefaultValue() ? $p->getDefaultValue() : null;
            }
        }
    }
    return $out;
}

/**
 * Pending lazy ghosts: object => its initializer and the init bitmap of its defaults. A ghost's
 * bitmap is empty, and the read of an unset slot calls {@see __mc_lazy_init}.
 * ponytail: `(array)`, get_object_vars, var_dump, foreach, isset and `??` do not start the
 * initializer, they see only what was set raw. Hook the walkers when a program relies on it.
 */
final class __McLazy
{
    public static ?\WeakMap $m = null;
}

function __mc_lazy_make(object $o, mixed $init): object
{
    $n = \__mir_init_map_words($o) & 255;
    if ($n === 0) {
        throw new ReflectionException("Class " . \get_class($o) . " is not lazy in this build: add it to the manifest's \"lazy\"");
    }
    $p = \int_to_ptr(\__mir_init_map_ptr($o));
    $saved = [];
    for ($i = 0; $i < $n; $i = $i + 1) {
        $saved[] = \peek_i64($p, $i * 8);
        \poke_i64($p, $i * 8, 0);
    }
    $m = __mc_lazy_map();
    $m[$o] = ['init' => $init, 'map' => $saved, 'run' => false];
    return $o;
}

/** The pending lazy objects (a local handle: the map is written through it, never through the static) */
function __mc_lazy_map(): \WeakMap
{
    return __McLazy::$m ??= new \WeakMap();
}

function __mc_lazy_pending(object $o): bool
{
    return __McLazy::$m !== null && isset(__McLazy::$m[$o]);
}

/** The defaults count as set again; what was set raw stays, and a slot a reference is bound to has no init bit. */
function __mc_lazy_restore(object $o, array $saved): void
{
    $p = \int_to_ptr(\__mir_init_map_ptr($o));
    $words = \__mir_init_map_words($o);
    $n = $words & 255;
    $bound = $words >> 8;
    foreach ($saved as $i => $w) {
        if ($i < $bound) { $w = $w & ~\peek_i64($p, ($n + $i) * 8); }
        \poke_i64($p, $i * 8, \peek_i64($p, $i * 8) | $w);
    }
}

/** What pending `$o` holds now it was given: a later `unset` or reference of it stands, its default does not come back. */
function __mc_lazy_keep(object $o): void
{
    if (!__mc_lazy_pending($o)) { return; }
    $m = __mc_lazy_map();
    /** @var array<string, mixed> $e */
    $e = $m[$o];
    $p = \int_to_ptr(\__mir_init_map_ptr($o));
    $map = [];
    foreach ($e['map'] as $i => $w) { $map[] = $w & ~\peek_i64($p, $i * 8); }
    $e['map'] = $map;
    $m[$o] = $e;
}

function __mc_lazy_init(object $o): void
{
    if (!__mc_lazy_pending($o)) { return; }
    $m = __mc_lazy_map();
    /** @var array<string, mixed> $e */
    $e = $m[$o];
    if ($e['run']) { return; }
    $e['run'] = true;
    $m[$o] = $e;
    __mc_lazy_restore($o, $e['map']);
    $init = $e['init'];
    try {
        $init($o);
    } catch (\Throwable $t) {
        if (__mc_lazy_pending($o)) {
            $e['run'] = false;
            $m[$o] = $e;
        }
        throw $t;
    }
    unset($m[$o]);
}

function __mc_lazy_mark(object $o): void
{
    if (!__mc_lazy_pending($o)) { return; }
    $m = __mc_lazy_map();
    /** @var array<string, mixed> $e */
    $e = $m[$o];
    if (!$e['run']) { __mc_lazy_restore($o, $e['map']); }
    unset($m[$o]);
}

/** @return string[] */
function get_declared_classes(): array
{
    // A class is anything registered that is neither an interface nor a trait —
    // enums included, exactly as php has it (class_exists('E') is true).
    return __mc_declared(4 | 16, 0);
}

/** @return string[] */
function get_declared_interfaces(): array
{
    return __mc_declared(4, 4);
}

/** @return string[] */
function get_declared_traits(): array
{
    return __mc_declared(16, 16);
}

/**
 * `get_defined_constants($categorize)` — the constants this build defines,
 * grouped by extension when `$categorize` is true.
 *
 * Only the `pcre` group is real: those are the constants a program can actually
 * reach here, and the one caller that matters reads exactly that group —
 * symfony/string maps `preg_last_error()` back to its constant NAME through it.
 * The uncategorized form returns the same names flat. This is deliberately not
 * the whole constant table: a whole-program build folds constants at compile
 * time, so there is no runtime registry to enumerate.
 *
 * @return array<string, mixed>
 */
function get_defined_constants(bool $categorize = false): array
{
    $pcre = [
        'PREG_NO_ERROR' => 0,
        'PREG_INTERNAL_ERROR' => 1,
        'PREG_BACKTRACK_LIMIT_ERROR' => 2,
        'PREG_RECURSION_LIMIT_ERROR' => 3,
        'PREG_BAD_UTF8_ERROR' => 4,
        'PREG_BAD_UTF8_OFFSET_ERROR' => 5,
        'PREG_JIT_STACKLIMIT_ERROR' => 6,
    ];
    if (!$categorize) { return $pcre; }
    $out = [];
    $out['pcre'] = $pcre;

    return $out;
}

/**
 * `class_implements($objectOrClass)` — every interface the class implements,
 * transitively, as a `name => name` map (php's own shape). False when the class
 * is unknown; the `$autoload` flag is accepted and ignored, there being nothing
 * to autoload in a whole-program build.
 *
 * @return array<string, string>|false
 */
function class_implements(object|string $objectOrClass, bool $autoload = true): array|false
{
    $name = \is_object($objectOrClass) ? \get_class($objectOrClass) : $objectOrClass;
    // the class set is fixed, so a found name keeps its answer
    /** @var array<string, array<string, string>> $memo */
    static $memo = [];
    if (isset($memo[$name])) { return $memo[$name]; }
    if (!\class_exists($name) && !\interface_exists($name) && !\trait_exists($name)) { return false; }
    $names = (new \ReflectionClass($name))->getInterfaceNames();
    $out = [];
    foreach ($names as $iface) { $out[$iface] = $iface; }

    $memo[$name] = $out;

    return $out;
}

/**
 * `get_mangled_object_vars($object)` — every property of the instance under its
 * MANGLED key (`"\0*\0p"` protected, `"\0Class\0p"` private), declared slots
 * first in the property table's order, then the dynamic ones. An uninitialized
 * typed slot is absent, as in php.
 *
 * @return array<mixed>
 */
function get_mangled_object_vars(object $object): array
{
    $out = [];
    $declared = [];
    foreach ((new \ReflectionClass($object))->__props(null, true) as $p) {
        if ($p->isStatic()) { continue; }
        $n = $p->getName();
        $declared[$n] = true;
        if (!$p->isInitialized($object)) { continue; }
        $key = $n;
        if ($p->isProtected()) {
            $key = "\0*\0" . $n;
        } elseif ($p->isPrivate()) {
            $key = "\0" . $p->getDeclaringClass()->getName() . "\0" . $n;
        }
        $out[$key] = $p->getValue($object);
    }
    foreach (\get_object_vars($object) as $k => $v) {
        if (!isset($declared[$k])) { $out[$k] = $v; }
    }

    return $out;
}

/**
 * `class_parents($objectOrClass)` — every ancestor as a `name => name` map,
 * nearest first, php's own shape. False when the class is unknown; $autoload is
 * accepted and ignored, there being nothing to autoload in a whole-program build.
 *
 * @return array<string, string>|false
 */
function class_parents(object|string $objectOrClass, bool $autoload = true): array|false
{
    $name = \is_object($objectOrClass) ? \get_class($objectOrClass) : $objectOrClass;
    // the class set is fixed, so a found name keeps its answer
    /** @var array<string, array<string, string>> $memo */
    static $memo = [];
    if (isset($memo[$name])) { return $memo[$name]; }
    if (!\class_exists($name) && !\interface_exists($name) && !\trait_exists($name)) { return false; }
    $out = [];
    $rc = new \ReflectionClass($name);
    $p = $rc->getParentClass();
    while ($p !== false) {
        $pn = $p->getName();
        $out[$pn] = $pn;
        $p = $p->getParentClass();
    }

    $memo[$name] = $out;

    return $out;
}

/**
 * Build ReflectionAttribute[] off an attribute table (`$base` = its first entry,
 * `$n` = the count), optionally filtered to `$filter`. Shared by every
 * getAttributes(). A leading `\` on the filter is not part of the name.
 *
 * @return ReflectionAttribute[]
 */
function __mc_refl_attrs_of(int $base, int $n, ?string $filter, int $flags = 0): array
{
    /** @var ReflectionAttribute[] $out */
    $out = [];
    $want = $filter === null ? "" : __mc_refl_unqualify($filter);
    // ReflectionAttribute::IS_INSTANCEOF — match a SUBCLASS of the filter, not
    // just the exact name. The flag was accepted and ignored, so filtering by a
    // base attribute class answered 0 where php answers 1; doctrine and symfony
    // both read attributes that way. `is_a` with allow_string resolves the two
    // class-name strings.
    $sub = ($flags & 2) !== 0;
    $i = 0;
    while ($i < $n) {
        $nm = __mc_refl_attr_name($base, $i);
        if ($want === "" || $nm === $want || ($sub && \is_a($nm, $want, true))) {
            // Every argument passed explicitly: emitNewObj does NOT pad defaults.
            $out[] = new ReflectionAttribute(
                $nm, __mc_refl_attr_args($base, $i), __mc_refl_attr_new($base, $i),
                __mc_refl_attr_target($base, $i), __mc_refl_attr_repeated($base, $i),
                __mc_refl_attr_err($base, $i));
        }
        $i = $i + 1;
    }
    return $out;
}

class ReflectionException extends Exception {}

/** Reflection stand-in for the compiler-internal Closure type (no user-visible class record). */
final class __MC_ClosureShape {}

class ReflectionClass
{
    public const IS_IMPLICIT_ABSTRACT = 16;
    public const IS_EXPLICIT_ABSTRACT = 64;
    public const IS_FINAL = 32;
    public const IS_READONLY = 65536;
    public const SKIP_INITIALIZATION_ON_SERIALIZE = 8;
    public const SKIP_DESTRUCTOR = 16;

    /** PHP exposes the class name as a public property, not just getName(). */
    public string $name = "";

    /** rmeta address. 0 is unreachable: the constructor throws instead. */
    private int $h = 0;

    /**
     * `new ReflectionClass('Foo')` or `new ReflectionClass($obj)`.
     *
     * A string goes through the runtime registry; an object reads its own
     * descriptor, which needs no lookup at all.
     */
    /** Internal: the class handle a caller already holds (getParentClass); consumed by the next constructor call. */
    public static int $__h = 0;

    public function __construct(object|string $objectOrClass)
    {
        $hintH = self::$__h;
        self::$__h = 0;
        if ($hintH !== 0 && \is_string($objectOrClass)) {
            $this->h = $hintH;
            $this->name = $objectOrClass;
            return;
        }
        $closure = false;
        if (\is_string($objectOrClass)) {
            // A leading `\` is not part of the name the compiler recorded.
            $n = __mc_refl_unqualify($objectOrClass);
            $h = __mc_refl_find($n);
            if ($h === 0 && \strtolower($n) === 'closure') {
                $h = __mc_refl_find('__MC_ClosureShape');
                $closure = true;
            }
            if ($h === 0) {
                throw new ReflectionException("Class \"" . $n . "\" does not exist");
            }
        } else {
            if ($objectOrClass instanceof \Closure) {
                $h = __mc_refl_find('__MC_ClosureShape');
                $closure = true;
            } else {
                $h = __mc_refl_of($objectOrClass);
            }
            if ($h === 0) {
                throw new ReflectionException("Class does not exist");
            }
        }
        $this->h = $h;
        $this->name = $closure ? 'Closure' : __mc_refl_name($h);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** The name without its namespace. */
    public function getShortName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        if ($p < 0) { return $this->name; }
        return \substr($this->name, $p + 1);
    }

    /** The namespace, or "" for a global class. */
    public function getNamespaceName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        if ($p < 0) { return ""; }
        return \substr($this->name, 0, $p);
    }

    public function inNamespace(): bool
    {
        return __mc_refl_last_sep($this->name) >= 0;
    }

    public function isFinal(): bool
    {
        return (__mc_refl_flags($this->h) & 1) !== 0;
    }

    public function isAbstract(): bool
    {
        return (__mc_refl_flags($this->h) & 2) !== 0;
    }

    public function isInterface(): bool
    {
        return (__mc_refl_flags($this->h) & 4) !== 0;
    }

    public function isEnum(): bool
    {
        return (__mc_refl_flags($this->h) & 8) !== 0;
    }

    /** php's own class: declared by the prelude or the runtime library, where
     *  Zend's would be declared in C ({@see \Compile\MemoryAbi::RMETA_FLAG_INTERNAL}). */
    public function isInternal(): bool
    {
        return (__mc_refl_flags($this->h) & 32) !== 0;
    }

    public function isUserDefined(): bool
    {
        return (__mc_refl_flags($this->h) & 32) === 0;
    }

    /** Instantiable = a concrete class. Interfaces and abstracts are not. */
    public function isInstantiable(): bool
    {
        $f = __mc_refl_flags($this->h);
        return ($f & 2) === 0 && ($f & 4) === 0;
    }

    public function hasMethod(string $name): bool
    {
        return __mc_refl_member($this->h, $name, 1) !== 0;
    }

    public function hasProperty(string $name): bool
    {
        return __mc_refl_member($this->h, $name, 0) !== 0;
    }

    /**
     * The parent as a ReflectionClass, or false at the root — php's return
     * shape, which is why this is not `?ReflectionClass`.
     */
    public function getParentClass(): ReflectionClass|false
    {
        $p = __mc_refl_parent($this->h);
        if ($p === 0) { return false; }
        self::$__h = $p;
        return new ReflectionClass(__mc_refl_name($p));
    }

    /** Does this class extend, or implement, `$name` at any depth? (Not the class itself.) */
    public function isSubclassOf(string $name): bool
    {
        $want = __mc_refl_unqualify($name);
        $p = __mc_refl_parent($this->h);
        while ($p !== 0) {
            if (__mc_refl_name($p) === $want) { return true; }
            $p = __mc_refl_parent($p);
        }
        if (__mc_refl_unqualify($this->name) === $want) { return false; }
        return $this->implementsInterface($name);
    }

    /**
     * A new instance, constructor arguments forwarded. Uses the class's
     * constructor trampoline (works even with no user `__construct`); throws for
     * an abstract class / interface, matching php.
     */
    public function newInstance(mixed ...$args): object
    {
        $t = __mc_refl_ctor($this->h);
        if ($t === 0) {
            throw new ReflectionException("Cannot instantiate " . $this->name);
        }
        if ($args !== [] && !\array_is_list($args)) {
            $args = $this->bindNamedCtorArgs($args);
        }
        return __mc_refl_invoke($t, 0, $args);
    }

    /**
     * An instance whose declared slots are initialized but whose CONSTRUCTOR
     * never runs — how every hydrator builds an object (doctrine, symfony's
     * var-exporter and serializer). The allocator is compiler-generated per
     * module ({@see \Compile\Mir\Passes\LowerPrelude::reflAllocSrc}), because
     * naming every class is exactly what a prelude body may not do.
     */
    public function newInstanceWithoutConstructor(): object
    {
        $o = __mc_refl_alloc($this->name);
        if ($o === null) {
            throw new ReflectionException("Cannot instantiate " . $this->name);
        }
        return $o;
    }

    /**
     * PHP 8.4 lazy objects: ghosts. newLazyProxy / resetAsLazy* are not supported.
     */
    public function isUninitializedLazyObject(object $object): bool
    {
        return __mc_lazy_pending($object);
    }

    public function initializeLazyObject(object $object): object
    {
        __mc_lazy_init($object);
        return $object;
    }

    public function markLazyObjectAsInitialized(object $object): object
    {
        __mc_lazy_mark($object);
        return $object;
    }

    public function newLazyGhost(callable $initializer, int $options = 0): object
    {
        return __mc_lazy_make($this->newInstanceWithoutConstructor(), $initializer);
    }

    public function newLazyProxy(callable $factory, int $options = 0): object
    {
        throw new ReflectionException("Lazy objects are not supported");
    }

    /**
     * A new instance, constructor arguments from an array. The `mixed[]` hint
     * boxes a concrete-element array to the `vec[cell]` the ctor trampoline
     * expects.
     *
     * @param mixed[] $args
     */
    public function newInstanceArgs(array $args = []): object
    {
        $t = __mc_refl_ctor($this->h);
        if ($t === 0) {
            throw new ReflectionException("Cannot instantiate " . $this->name);
        }
        if ($args !== [] && !\array_is_list($args)) {
            $args = $this->bindNamedCtorArgs($args);
        }
        return __mc_refl_invoke($t, 0, $args);
    }

    /**
     * php binds a string key of `newInstanceArgs`' array to the constructor parameter of that name; the trampoline
     * takes a positional pack, so the keys are bound here: the int-keyed run first, then each parameter by name or its
     * default, up to the last one given. (A string key a variadic would collect is refused as unknown.)
     *
     * @param mixed[] $args
     * @return mixed[]
     */
    private function bindNamedCtorArgs(array $args): array
    {
        $pos = [];
        foreach ($args as $k => $v) {
            if (\is_int($k)) { $pos[] = $v; }
        }
        $ctor = $this->getConstructor();
        $params = $ctor === null ? [] : $ctor->getParameters();
        $out = [];
        $seen = [];
        $last = \count($pos) - 1;
        foreach ($params as $i => $p) {
            if ($p->isVariadic()) { break; }
            $n = $p->getName();
            if ($i < \count($pos)) { $out[] = $pos[$i]; continue; }
            if (\array_key_exists($n, $args)) { $out[] = $args[$n]; $seen[$n] = true; $last = $i; continue; }
            $out[] = $p->isDefaultValueAvailable() ? $p->getDefaultValue() : null;
        }
        foreach ($args as $k => $_) {
            if (\is_string($k) && !isset($seen[$k])) { throw new Error('Unknown named parameter $' . $k); }
        }
        foreach ($params as $i => $p) {
            if ($i <= $last && $i >= \count($pos) && !$p->isVariadic() && !isset($seen[$p->getName()]) && !$p->isDefaultValueAvailable()) {
                throw new ArgumentCountError($this->name . '::__construct(): Argument #' . ($i + 1) . ' ($' . $p->getName() . ') not passed');
            }
        }
        return \array_slice($out, 0, $last + 1);
    }

    /** The constructor as a ReflectionMethod, or null when none is declared. */
    public function getConstructor(): ReflectionMethod|null
    {
        $row = __mc_refl_mrow($this->h, "__construct");
        if ($row === 0) { return null; }
        ReflectionMethod::$__row = $row;
        ReflectionMethod::$__h = $this->h;
        return new ReflectionMethod($this->name, "__construct");
    }

    /** A method by name; throws when the class has no such method. */
    public function getMethod(string $name): ReflectionMethod
    {
        $row = __mc_refl_mrow($this->h, $name);
        if ($row === 0) {
            throw new ReflectionException("Method " . $this->name . "::" . $name . "() does not exist");
        }
        ReflectionMethod::$__row = $row;
        ReflectionMethod::$__h = $this->h;
        return new ReflectionMethod($this->name, $name);
    }

    /**
     * Every method as a ReflectionMethod, in the method table's order (own →
     * trait → inherited — what php's getMethods() reports).
     * @return ReflectionMethod[]
     */
    public function getMethods(?int $filter = null): array
    {
        $n = __mc_refl_nmethods($this->h);
        $base = __mc_refl_methods_base($this->h);
        $out = [];
        $i = 0;
        while ($i < $n) {
            ReflectionMethod::$__row = __mc_refl_row_at($base, $i);
            ReflectionMethod::$__h = $this->h;
            $m = new ReflectionMethod($this->name, __mc_refl_row_name($base, $i));
            // The prelude's own helpers are not part of an internal class.
            if (\str_starts_with($m->name, '__mc') && $m->isInternal()) {
                $i = $i + 1;
                continue;
            }
            // php lists a parent's PRIVATE methods nowhere but on the parent.
            if ($m->isPrivate() && \strtolower($m->class) !== \strtolower($this->name)) {
                $i = $i + 1;
                continue;
            }
            if ($filter === null || ($m->getModifiers() & $filter) !== 0) {
                $out[] = $m;
            }
            $i = $i + 1;
        }
        return $out;
    }

    /**
     * Every declared property as a ReflectionProperty, in the property table's
     * order (inherited first, then own — what the metadata carries).
     * @return ReflectionProperty[]
     */
    public function getProperties(?int $filter = null): array
    {
        return $this->__props($filter, false);
    }

    /** getProperties(), optionally keeping a parent's private slots (instance layout walkers). @return ReflectionProperty[] */
    public function __props(?int $filter, bool $parentPrivate): array
    {
        $n = __mc_refl_nprops($this->h);
        $base = __mc_refl_props_base($this->h);
        $out = [];
        $i = 0;
        while ($i < $n) {
            ReflectionProperty::$__row = __mc_refl_row_at($base, $i);
            ReflectionProperty::$__h = $this->h;
            $p = new ReflectionProperty($this->name, __mc_refl_row_name($base, $i));
            // …and a parent's PRIVATE properties likewise.
            if (!$parentPrivate && $p->isPrivate() && \strtolower($p->class) !== \strtolower($this->name)) {
                $i = $i + 1;
                continue;
            }
            if ($filter === null || ($p->getModifiers() & $filter) !== 0) {
                $out[] = $p;
            }
            $i = $i + 1;
        }
        return $out;
    }

    /** A property by name; throws when the class has no such property. */
    public function getProperty(string $name): ReflectionProperty
    {
        $row = __mc_refl_prow($this->h, $name);
        if ($row === 0) {
            throw new ReflectionException("Property " . $this->name . "::$" . $name . " does not exist");
        }
        ReflectionProperty::$__row = $row;
        ReflectionProperty::$__h = $this->h;
        return new ReflectionProperty($this->name, $name);
    }

    /**
     * The class's attributes, optionally filtered to `$name`.
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return __mc_refl_attrs_of(
            __mc_refl_class_attrs($this->h),
            __mc_refl_class_nattrs($this->h), $name, $flags);
    }

    /**
     * Every constant as `name => value`, including inherited ones. Built by the
     * compiler-synthesized factory, which references each constant by its
     * qualified name so the value resolves exactly as user code would see it.
     * @return array<string, mixed>
     */
    public function getConstants(): array
    {
        $fn = __mc_refl_consts_fn($this->h);
        if ($fn === 0) { return []; }
        return __mc_refl_call0($fn);
    }

    /**
     * The path of the file the class was declared in, as the compiler saw it, or
     * false for a class with none (an internal one). Read from a synthesized
     * factory so the rmeta row holds a pointer, not a string.
     */
    public function getFileName(): string|false
    {
        $fn = __mc_refl_file_fn($this->h);
        if ($fn === 0) { return false; }
        return (string)__mc_refl_call0($fn);
    }

    /** One constant's value, or false when there is no such constant. */
    public function getConstant(string $name): mixed
    {
        $c = $this->getConstants();
        return $c[$name] ?? false;
    }

    public function hasConstant(string $name): bool
    {
        $c = $this->getConstants();
        return isset($c[$name]);
    }

    /**
     * Every constant as a ReflectionClassConstant.
     * @return ReflectionClassConstant[]
     */
    public function getReflectionConstants(): array
    {
        $out = [];
        foreach ($this->getConstants() as $name => $v) {
            $out[] = new ReflectionClassConstant($this->name, $name);
        }
        return $out;
    }

    public function getReflectionConstant(string $name): ReflectionClassConstant|false
    {
        if (!$this->hasConstant($name)) { return false; }
        return new ReflectionClassConstant($this->name, $name);
    }

    /**
     * The transitive names of every interface the class implements.
     * @return string[]
     */
    public function getInterfaceNames(): array
    {
        $fn = __mc_refl_ifaces_fn($this->h);
        if ($fn === 0) { return []; }
        return __mc_refl_call0($fn);
    }

    public function implementsInterface(string $name): bool
    {
        $want = __mc_refl_unqualify($name);
        foreach ($this->getInterfaceNames() as $i) {
            if (__mc_refl_unqualify($i) === $want) { return true; }
        }
        return false;
    }

    /** Whether `$object` is an instance of this class (or of a subclass / implementer). */
    public function isInstance(object $object): bool
    {
        return \is_a($object, $this->name);
    }

    /** A concrete class whose `__clone`, when it has one, is public. */
    public function isCloneable(): bool
    {
        $f = __mc_refl_flags($this->h);
        if (($f & (2 | 4 | 8 | 16)) !== 0) { return false; }
        if ($this->hasMethod('__clone')) {
            return (new ReflectionMethod($this->name, '__clone'))->isPublic();
        }
        return true;
    }

    public function isAnonymous(): bool
    {
        return \str_contains($this->name, '@anonymous') || \str_starts_with($this->name, '__anon_class_');
    }

    public function isTrait(): bool
    {
        return (__mc_refl_flags($this->h) & 16) !== 0;
    }

    /** php's modifier bitmask: IS_FINAL (32), IS_EXPLICIT_ABSTRACT (64). */
    public function getModifiers(): int
    {
        $f = __mc_refl_flags($this->h);
        $m = 0;
        if (($f & 1) !== 0) { $m = $m | 32; }
        if (($f & 2) !== 0) { $m = $m | 64; }
        return $m;
    }

    /**
     * Every interface the class implements, keyed by name.
     * @return array<string, ReflectionClass>
     */
    public function getInterfaces(): array
    {
        $out = [];
        foreach ($this->getInterfaceNames() as $n) {
            $out[$n] = new ReflectionClass($n);
        }
        return $out;
    }

    /** A concrete class that can be iterated with `foreach`. */
    public function isIterable(): bool
    {
        if (!$this->isInstantiable()) { return false; }
        return $this->implementsInterface('Traversable')
            || $this->implementsInterface('Iterator')
            || $this->implementsInterface('IteratorAggregate');
    }

    public function isIterateable(): bool
    {
        return $this->isIterable();
    }

    /** No extension objects here: every class is reported as extension-less. */
    public function getExtension(): ?object
    {
        return null;
    }

    public function getExtensionName(): string|false
    {
        return false;
    }

    /**
     * The static properties (own first, then inherited) and their current values.
     * @return array<string, mixed>
     */
    public function getStaticProperties(): array
    {
        $out = [];
        $all = $this->getProperties();
        foreach ($all as $p) {
            if ($p->isStatic() && $p->class === $this->name) { $out[$p->getName()] = $p->getValue(); }
        }
        foreach ($all as $p) {
            if ($p->isStatic() && $p->class !== $this->name) { $out[$p->getName()] = $p->getValue(); }
        }
        return $out;
    }

    /**
     * The declared defaults, `name => value`: static properties first (their current values, as php
     * reads them), then instance properties. A typed property with no default has none and is left out.
     * @return array<string, mixed>
     */
    public function getDefaultProperties(): array
    {
        $out = [];
        $all = $this->getProperties();
        foreach ($all as $p) {
            if ($p->isStatic() && $p->hasDefaultValue()) { $out[$p->getName()] = $p->getDefaultValue(); }
        }
        foreach ($all as $p) {
            if (!$p->isStatic() && $p->hasDefaultValue()) { $out[$p->getName()] = $p->getDefaultValue(); }
        }
        return $out;
    }

    /** One static property's value; `$default` (when given) answers a missing one. */
    public function getStaticPropertyValue(string $name, mixed $default = null): mixed
    {
        if ($this->hasProperty($name)) {
            $p = $this->getProperty($name);
            if ($p->isStatic()) { return $p->getValue(); }
        }
        if (\func_num_args() > 1) { return $default; }
        throw new ReflectionException("Property " . $this->name . "::$" . $name . " does not exist");
    }

    public function setStaticPropertyValue(string $name, mixed $value): void
    {
        if ($this->hasProperty($name)) {
            $p = $this->getProperty($name);
            if ($p->isStatic()) { $p->setValue(null, $value); return; }
        }
        throw new ReflectionException("Class " . $this->name . " does not have a property named " . $name);
    }

    /**
     * The docblock / start-line table the compiler synthesized for this class
     * (`['c' => [doc, line], 'm' => [method => [doc, line]], 'p' => [prop => [doc]]]`),
     * or [] when the program never asked for one. Internal.
     * @return array<string, mixed>
     */
    public function __docInfo(): array
    {
        return self::__docByHandle($this->h);
    }

    /** The doc/line/trait table of the class with rmeta handle `$h`. Internal. */
    public static function __docByHandle(int $h): array
    {
        // The generated function builds the table of the WHOLE class on every call; it is
        // immutable, so build it once per class.
        if (isset(self::$__docCache[$h])) { return self::$__docCache[$h]; }
        $fn = __mc_refl_doc_fn($h);
        $info = $fn === 0 ? [] : __mc_refl_call0($fn);
        self::$__docCache[$h] = $info;
        return $info;
    }

    /** @var array<int, array> class handle => its doc table ({@see __docInfo}). Internal. */
    private static array $__docCache = [];

    /**
     * The traits the class uses directly, in declaration order.
     * @return string[]
     */
    public function getTraitNames(): array
    {
        $i = $this->__docInfo();
        return $i['u'] ?? [];
    }

    /**
     * @return array<string, ReflectionClass>
     */
    public function getTraits(): array
    {
        $out = [];
        foreach ($this->getTraitNames() as $n) {
            $out[$n] = new ReflectionClass($n);
        }
        return $out;
    }

    public function isReadOnly(): bool
    {
        $i = $this->__docInfo();
        return $i['r'] ?? false;
    }

    /** The raw `/** … *\/` block above the class, or false. */
    public function getDocComment(): string|false
    {
        $i = $this->__docInfo();
        return $i['c'][0] ?? false;
    }

    public function getStartLine(): int|false
    {
        $i = $this->__docInfo();
        return $i['c'][1] ?? false;
    }

    /** The line of the class's closing `}`. */
    public function getEndLine(): int|false
    {
        $i = $this->__docInfo();
        return $i['c'][2] ?? ($i['c'][1] ?? false);
    }

    /** The rmeta address. Internal — the id of a class, for identity checks. */
    public function __handle(): int
    {
        return $this->h;
    }
}

/**
 * ReflectionObject — a ReflectionClass over an INSTANCE. Every query is
 * inherited. Declared AFTER ReflectionClass on purpose: property inheritance is
 * resolved at lowering only when the parent is already in the class table, so a
 * subclass must follow its parent in the file (else it inherits NO slots, its
 * instance is under-allocated, and the ctor writes overflow the heap). php's
 * constructor is object-only; this inherits object|string — harmlessly wider.
 */
class ReflectionObject extends ReflectionClass
{
}

/**
 * Common base of ReflectionFunction and ReflectionMethod (php's
 * ReflectionFunctionAbstract). Abstract members are exactly the intersection
 * both subclasses implement.
 */
abstract class ReflectionFunctionAbstract
{
    public string $name = "";

    abstract public function getName(): string;
    abstract public function getShortName(): string;
    abstract public function getNamespaceName(): string;
    abstract public function inNamespace(): bool;
    abstract public function getParameters(): array;
    abstract public function getNumberOfParameters(): int;
    abstract public function getNumberOfRequiredParameters(): int;
    abstract public function hasReturnType(): bool;
    abstract public function getReturnType(): ReflectionType|null;
    abstract public function getAttributes(?string $name = null, int $flags = 0): array;
    abstract public function isInternal(): bool;
    abstract public function isUserDefined(): bool;
    abstract public function isVariadic(): bool;
    abstract public function isDeprecated(): bool;
    abstract public function returnsReference(): bool;
    abstract public function hasTentativeReturnType(): bool;
    abstract public function getTentativeReturnType(): ReflectionType|null;
    abstract public function getExtension(): ?object;
    abstract public function getExtensionName(): string|false;
}

/**
 * A method handle. Ф2: `invoke()` calls the method's uniform trampoline
 * indirectly. The `mixed ...$args` form packs a `vec[cell]` the trampoline
 * unboxes per parameter; `invokeArgs(array)` (an already-built array) waits on
 * call-site element boxing (Ф2b).
 */
class ReflectionMethod extends ReflectionFunctionAbstract
{
    public const IS_STATIC = 16;
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;
    public const IS_ABSTRACT = 64;
    public const IS_FINAL = 32;

    public string $name = "";
    public string $class = "";

    /** No-op since PHP 8.1: every member is accessible to reflection. */
    public function setAccessible(bool $accessible): void
    {
    }

    /** The owning class's rmeta handle and its method-row address (the parameter table; the trampoline, read
     *  only by invoke: a program that never invokes compiles none). Raw addresses carried as ints — nothing
     *  retains them. */
    private int $h = 0;
    private int $row = 0;

    /** Internal: the method row a caller already holds (getMethods), so the constructor
     *  need not find it by name. Consumed and cleared by the next constructor call. */
    public static int $__row = 0;

    /** Internal: the class handle that goes with {@see $__row}. */
    public static int $__h = 0;

    /** `new ReflectionMethod('Class', 'method')` or `(…, $obj, 'method')`. */
    public function __construct(object|string $objectOrClass, string $method)
    {
        $hint = self::$__row;
        $hintH = self::$__h;
        self::$__row = 0;
        self::$__h = 0;
        if ($hint !== 0 && $hintH !== 0 && \is_string($objectOrClass)) {
            // getMethods: the class is the one that was just reflected.
            $cls = $objectOrClass;
            $h = $hintH;
        } elseif (\is_string($objectOrClass)) {
            $cls = __mc_refl_unqualify($objectOrClass);
            $h = __mc_refl_find($cls);
        } else {
            $h = __mc_refl_of($objectOrClass);
            $cls = __mc_refl_name($h);
        }
        if ($h === 0) {
            throw new ReflectionException("Class \"" . (\is_string($objectOrClass) ? $objectOrClass : "") . "\" does not exist");
        }
        $row = $hint !== 0 ? $hint : __mc_refl_mrow($h, $method);
        if ($row === 0) {
            throw new ReflectionException("Method " . __mc_refl_name($h) . "::" . $method . "() does not exist");
        }
        $this->row = $row;
        $this->h = $h;
        $this->class = $cls;
        $this->name = $method;
        $d = __mc_refl_row_declclass($this->row);
        if ($d !== "") { $this->class = $d; }
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The method's parameters, in declaration order.
     * @return ReflectionParameter[]
     */
    public function getParameters(): array
    {
        $base = __mc_refl_row_params($this->row);
        $n = __mc_refl_row_nparams($this->row);
        $out = [];
        $i = 0;
        while ($i < $n) {
            $out[] = new ReflectionParameter($base, $i, $this->class, $this->name);
            $i = $i + 1;
        }
        return $out;
    }

    /** php's dump of a method: its modifiers, parameters and return type. */
    public function __toString(): string
    {
        $mods = '';
        if ($this->isAbstract()) { $mods .= 'abstract '; }
        if ($this->isFinal()) { $mods .= 'final '; }
        if ($this->isStatic()) { $mods .= 'static '; }
        $mods .= $this->isPublic() ? 'public' : ($this->isProtected() ? 'protected' : 'private');
        $decl = $this->getDeclaringClass()->getName();
        $info = '<user' . ($this->isConstructor() ? ', ctor' : '') . ($decl !== $this->class ? ', inherits ' . $decl : '') . '>';
        $out = 'Method [ ' . $info . ' ' . $mods . ' method ' . $this->name . " ] {\n";
        $file = $this->getFileName();
        if ($file !== false && $file !== '') {
            $out .= '  @@ ' . $file . ' ' . (string) $this->getStartLine() . ' - ' . (string) $this->getStartLine() . "\n";
        }
        $params = $this->getParameters();
        if (\count($params) > 0) {
            $out .= "\n  - Parameters [" . (string) \count($params) . "] {\n";
            foreach ($params as $p) { $out .= '    ' . (string) $p . "\n"; }
            $out .= "  }\n";
        }
        if ($this->hasReturnType()) { $out .= '  - Return [ ' . (string) $this->getReturnType() . " ]\n"; }
        return $out . "}\n";
    }

    public function getNumberOfParameters(): int
    {
        return __mc_refl_row_nparams($this->row);
    }

    /** Required = the low byte of the packed arity word. */
    public function getNumberOfRequiredParameters(): int
    {
        return __mc_refl_row_arity($this->row) & 255;
    }

    /**
     * Call the method. `$object` is the receiver for an instance method and is
     * ignored for a static one (php passes null there). A non-invokable method
     * (abstract / by-ref / variadic parameter — no trampoline) throws.
     */
    public function invoke(?object $object, mixed ...$args): mixed
    {
        $t = __mc_refl_row_tramp($this->row);
        if ($t === 0) {
            throw new ReflectionException("Method " . $this->name . " is not invokable");
        }
        return __mc_refl_invoke($t, $object, $args);
    }

    /**
     * Like invoke(), but the arguments arrive as an array. The `mixed[]` hint
     * makes the caller box a concrete-element array to `vec[cell]` (the repr the
     * trampoline's args param requires) — a plain `array` would pass raw slots.
     *
     * @param mixed[] $args
     */
    public function invokeArgs(?object $object, array $args): mixed
    {
        $t = __mc_refl_row_tramp($this->row);
        if ($t === 0) {
            throw new ReflectionException("Method " . $this->name . " is not invokable");
        }
        return __mc_refl_invoke($t, $object, $args);
    }

    private function flags(): int
    {
        return __mc_refl_row_flags($this->row);
    }

    public function isStatic(): bool
    {
        return ($this->flags() & 4) !== 0;
    }

    public function isAbstract(): bool
    {
        return ($this->flags() & 8) !== 0;
    }

    public function isFinal(): bool
    {
        return ($this->flags() & 16) !== 0;
    }

    /** Whether the method carries `#[\Deprecated]`. */
    public function isDeprecated(): bool
    {
        return ($this->flags() & 64) !== 0;
    }

    public function isPublic(): bool
    {
        return ($this->flags() & 3) === 0;
    }

    public function isPrivate(): bool
    {
        return ($this->flags() & 3) === 2;
    }

    public function isProtected(): bool
    {
        return ($this->flags() & 3) === 1;
    }

    /** php's modifier bitmask (IS_PUBLIC / … / IS_STATIC / IS_ABSTRACT / IS_FINAL)
     *  — a different encoding from the internal member-flags word. */
    public function getModifiers(): int
    {
        $f = $this->flags();
        $m = 0;
        $v = $f & 3;
        if ($v === 0) { $m = $m | 1; }
        if ($v === 1) { $m = $m | 2; }
        if ($v === 2) { $m = $m | 4; }
        if (($f & 4) !== 0)  { $m = $m | 16; }
        if (($f & 8) !== 0)  { $m = $m | 64; }
        if (($f & 16) !== 0) { $m = $m | 32; }
        return $m;
    }

    /** The class this method was reached through. */
    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    /** An internal method's return type is tentative, not real, unless it is final / static / magic. */
    private function tentativeRet(): bool
    {
        if (__mc_refl_row_rettype($this->row) === "" || !$this->isInternal()) { return false; }
        // Time\Duration (8.6) declares real types, not tentative ones.
        if (\str_starts_with($this->class, 'Time\\')) { return false; }
        // ext/date's static and magic methods are tentative too (not the 8.3+ ones).
        if ($this->class === 'DateTime' || $this->class === 'DateTimeImmutable') {
            $lc = \strtolower($this->name);
            return $lc !== 'setmicrosecond' && $lc !== 'getmicrosecond' && $lc !== '__serialize' && $lc !== '__unserialize';
        }
        return !$this->isFinal() && !$this->isStatic() && \substr($this->name, 0, 2) !== "__";
    }

    public function hasReturnType(): bool
    {
        return __mc_refl_row_rettype($this->row) !== "" && !$this->tentativeRet();
    }

    /**
     * The declared return type as a ReflectionNamedType, or null when none. A
     * leading `?` is nullability; `self`/`static` resolve to the reached class
     * (best-effort — `parent` is left as written).
     */
    public function getReturnType(): ReflectionType|null
    {
        return $this->tentativeRet() ? null : $this->declaredRet();
    }

    private function declaredRet(): ReflectionType|null
    {
        $t = __mc_refl_row_rettype($this->row);
        if ($t === "") { return null; }
        $nullable = false;
        if (\substr($t, 0, 1) === "?") { $nullable = true; $t = \substr($t, 1); }
        $lc = \strtolower($t);
        if ($lc === "self") { $t = $this->class; }
        return __mc_refl_type_of($t, $nullable);
    }

    /**
     * The `[doc, line]` entry of this method, found in the class it was reached
     * through or the nearest ancestor that declares it.
     * @return array<int, mixed>
     */
    private function docEntry(): array
    {
        // From the class the method was asked of, up: the first one that declares it owns the entry.
        $h = $this->h;
        $key = \strtolower($this->name);
        while ($h !== 0) {
            $i = ReflectionClass::__docByHandle($h);
            if (isset($i['m'][$key])) { return $i['m'][$key]; }
            $h = __mc_refl_parent($h);
        }
        return [];
    }

    public function getDocComment(): string|false
    {
        $e = $this->docEntry();
        return $e[0] ?? false;
    }

    public function getStartLine(): int|false
    {
        $e = $this->docEntry();
        return $e[1] ?? false;
    }

    /** The line of the method's closing `}` (`;` for an abstract one). */
    public function getEndLine(): int|false
    {
        $e = $this->docEntry();
        return $e[2] ?? ($e[1] ?? false);
    }

    public function isConstructor(): bool
    {
        return \strtolower($this->name) === '__construct';
    }

    public function isDestructor(): bool
    {
        return \strtolower($this->name) === '__destruct';
    }

    /**
     * Prototypes (the overridden ancestor or implemented interface method) are not resolved: a method row
     * does not record where it was DECLARED (an inherited method reports the subclass) and an interface's
     * methods are not reflectable, so no method reports a prototype.
     */
    public function hasPrototype(): bool
    {
        return false;
    }

    public function getPrototype(): ReflectionMethod
    {
        throw new ReflectionException("Method " . $this->class . "::" . $this->name . " does not have a prototype");
    }

    public function getShortName(): string
    {
        return $this->name;
    }

    public function getNamespaceName(): string
    {
        return '';
    }

    public function inNamespace(): bool
    {
        return false;
    }

    public function isInternal(): bool
    {
        return (new ReflectionClass($this->class))->isInternal();
    }

    public function isUserDefined(): bool
    {
        return !$this->isInternal();
    }

    public function isVariadic(): bool
    {
        foreach ($this->getParameters() as $p) {
            if ($p->isVariadic()) { return true; }
        }
        return false;
    }

    public function returnsReference(): bool
    {
        return false;
    }

    public function hasTentativeReturnType(): bool
    {
        return $this->tentativeRet();
    }

    public function getTentativeReturnType(): ReflectionType|null
    {
        return $this->tentativeRet() ? $this->declaredRet() : null;
    }

    public function getExtension(): ?object
    {
        return null;
    }

    public function getExtensionName(): string|false
    {
        return false;
    }

    /** The file the method's class was declared in, or false for an internal one. */
    public function getFileName(): string|false
    {
        return (new ReflectionClass($this->class))->getFileName();
    }

    /**
     * A closure over the method: bound to `$object` for an instance method,
     * unbound for a static one. Goes through invokeArgs, so a private method is
     * reachable exactly as it is through invoke().
     */
    public function getClosure(?object $object = null): \Closure
    {
        $m = $this;
        return function (mixed ...$args) use ($m, $object) {
            return $m->invokeArgs($object, $args);
        };
    }

    /**
     * The method's attributes, optionally filtered to `$name`.
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return __mc_refl_attrs_of(
            __mc_refl_row_attrs($this->row),
            __mc_refl_row_nattrs($this->row), $name, $flags);
    }
}

/**
 * A property handle. Tier-3: metadata (visibility / static / readonly / type)
 * off the class's property table, plus live getValue/setValue through the
 * synthesized `__mc_pget_/pset_` accessors (an object read/write lowered
 * normally, so a typed slot boxes/unboxes correctly — the same indirect-call
 * shape as ReflectionMethod::invoke).
 */
enum PropertyHookType: string
{
    case Get = 'get';
    case Set = 'set';
}

class ReflectionProperty
{
    public const IS_STATIC = 16;
    public const IS_READONLY = 128;
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;
    public const IS_ABSTRACT = 64;
    public const IS_FINAL = 32;
    public const IS_VIRTUAL = 512;
    public const IS_PROTECTED_SET = 2048;
    public const IS_PRIVATE_SET = 4096;

    public string $name = "";
    public string $class = "";

    /** No-op since PHP 8.1: every member is accessible to reflection. */
    public function setAccessible(bool $accessible): void
    {
    }

    /** Owning class rmeta handle; the property row; the `{type,getter,setter}`
     *  extra base; the member flags; the accessor pointers. Raw addresses as
     *  ints — immortal rodata / code, nothing retains them. */
    private int $h = 0;
    private int $row = 0;
    private int $extra = 0;
    private int $flags = 0;
    private int $getter = 0;
    private int $setter = 0;

    /** Internal: the property row a caller already holds (getProperties). See ReflectionMethod::$__row. */
    public static int $__row = 0;

    /** Internal: the class handle that goes with {@see $__row}. */
    public static int $__h = 0;

    /** `new ReflectionProperty('Class', 'prop')` or `(…, $obj, 'prop')`. */
    public function __construct(object|string $objectOrClass, string $property)
    {
        $hint = self::$__row;
        $hintH = self::$__h;
        self::$__row = 0;
        self::$__h = 0;
        if ($hint !== 0 && $hintH !== 0 && \is_string($objectOrClass)) {
            $h = $hintH;
        } elseif (\is_string($objectOrClass)) {
            $h = __mc_refl_find(__mc_refl_unqualify($objectOrClass));
        } else {
            $h = __mc_refl_of($objectOrClass);
        }
        if ($h === 0) {
            throw new ReflectionException("Class does not exist");
        }
        // php reports the class that DECLARES the property in `->class`, not the
        // one asked about. symfony's Command::getDefaultName() keys off exactly
        // that difference — `$class !== $r->class` means "the static was
        // inherited, so it is not this command's name". A subclass's rmeta
        // already carries its inherited rows, so the lookup succeeds right away
        // and it is the CLIMB that finds the declaring class: keep going while
        // the parent still has the member.
        // Whether a subclass's rmeta repeats its inherited rows is not
        // guaranteed — it does for a plain declared property, it does NOT for an
        // untyped `protected static` like symfony's Command::$defaultName — so
        // search UP first, then climb.
        $owner = $h;
        $row = $hint !== 0 ? $hint : __mc_refl_prow($owner, $property);
        while ($row === 0) {
            $owner = __mc_refl_parent($owner);
            if ($owner === 0) {
                throw new ReflectionException(
                    "Property " . __mc_refl_name($h) . "::$" . $property . " does not exist");
            }
            $row = __mc_refl_prow($owner, $property);
        }
        // The flags are those of the first row found; the row (and the class) are the declaring ones.
        $fl = __mc_refl_row_flags($row);
        $p = __mc_refl_parent($owner);
        // A class that declares the name itself is the declarer, whatever its ancestors call a property (RMETA_MEM_DECLARED_HERE).
        while ($p !== 0 && (__mc_refl_row_flags($row) & 256) === 0) {
            $pr = __mc_refl_prow($p, $property);
            if ($pr === 0) { break; }
            $owner = $p;
            $row = $pr;
            $p = __mc_refl_parent($p);
        }
        $h = $owner;
        $this->h = $h;
        $this->class = __mc_refl_name($h);
        $this->name = $property;
        $this->flags = $fl;
        $this->row = $row;
        $this->extra = __mc_refl_row_params($this->row);
        $this->getter = __mc_refl_prop_getter($this->extra);
        $this->setter = __mc_refl_prop_setter($this->extra);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** php's dump of a property: modifiers, type, name and default. */
    public function __toString(): string
    {
        $out = 'Property [ ' . ($this->isPublic() ? 'public' : ($this->isProtected() ? 'protected' : 'private'));
        if ($this->isStatic()) { $out .= ' static'; }
        if ($this->isReadOnly()) { $out .= ' readonly'; }
        if ($this->hasType()) { $out .= ' ' . (string) $this->getType(); }
        $out .= ' $' . $this->name;
        if ($this->hasDefaultValue() && !$this->isPromoted()) {
            $out .= ' = ' . __mc_refl_param_default_text($this->getDefaultValue());
        }
        return $out . " ]\n";
    }

    public function hasType(): bool
    {
        return __mc_refl_prow_type($this->extra) !== "";
    }

    /** The declared type as a ReflectionNamedType, or null when untyped. A
     *  leading `?` is nullability, not part of the name. */
    public function getType(): ReflectionType|null
    {
        $t = __mc_refl_prow_type($this->extra);
        if ($t === "") { return null; }
        $nullable = false;
        if (\substr($t, 0, 1) === "?") { $nullable = true; $t = \substr($t, 1); }
        return __mc_refl_type_of($t, $nullable);
    }

    public function isPublic(): bool
    {
        return ($this->flags & 3) === 0;
    }

    public function isProtected(): bool
    {
        return ($this->flags & 3) === 1;
    }

    public function isPrivate(): bool
    {
        return ($this->flags & 3) === 2;
    }

    public function isStatic(): bool
    {
        return ($this->flags & 4) !== 0;
    }

    public function isReadOnly(): bool
    {
        return ($this->flags & 32) !== 0;
    }

    /** php's modifier bitmask (IS_PUBLIC / … / IS_STATIC / IS_READONLY) — a
     *  different encoding from the internal member-flags word. */
    public function getModifiers(): int
    {
        $m = 0;
        $v = $this->flags & 3;
        if ($v === 0) { $m = $m | 1; }
        if ($v === 1) { $m = $m | 2; }
        if ($v === 2) { $m = $m | 4; }
        if (($this->flags & 4) !== 0) { $m = $m | 16; }
        if (($this->flags & 32) !== 0) { $m = $m | 128; }
        if (($this->flags & 512) !== 0) { $m = $m | 2048; }
        // private(set) is implicitly final.
        if (($this->flags & 1024) !== 0) { $m = $m | 4096 | 32; }
        if (($this->flags & 2048) !== 0) { $m = $m | 512; }
        return $m;
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    /**
     * The property's value on `$object` (null / omitted for a static property,
     * whose accessor ignores the receiver). Reads through the synthesized
     * getter, so a typed slot comes back boxed.
     */
    public function getValue(?object $object = null): mixed
    {
        if ($this->getter === 0) {
            throw new ReflectionException("Cannot read property " . $this->name);
        }
        return __mc_refl_call1($this->getter, $object);
    }

    /**
     * Set the property on `$object`. For a static property the receiver is
     * ignored — pass null. A readonly property outside its declaring scope is a
     * fatal error, as php's own setValue reports.
     */
    public function setValue(?object $object, mixed $value): void
    {
        if ($this->setter === 0) {
            if (($this->flags & 32) !== 0) {
                throw new Error("Cannot modify readonly property " . $this->class . "::$" . $this->name);
            }
            throw new ReflectionException("Cannot write property " . $this->name);
        }
        __mc_refl_prop_set($this->setter, $object, $value);
    }

    /**
     * Set the property on `$object` WITHOUT running its set hook (php 8.4). The
     * row's 4th accessor word, read through the setter builtin from `extra + 8`.
     */
    public function setRawValue(object $object, mixed $value): void
    {
        $raw = $this->extra === 0 ? 0 : __mc_refl_prop_setter($this->extra + 8);
        if ($raw === 0) {
            throw new ReflectionException("Cannot write property " . $this->name);
        }
        __mc_refl_prop_set($raw, $object, $value);
    }

    /**
     * The property's attributes, optionally filtered to `$name`.
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return __mc_refl_attrs_of(
            __mc_refl_row_attrs($this->row),
            __mc_refl_row_nattrs($this->row), $name, $flags);
    }

    /** A constructor-promoted property: the declaring class's `__construct` has a promoted parameter of this name. */
    public function isPromoted(): bool
    {
        if (!(new ReflectionClass($this->class))->hasMethod('__construct')) { return false; }
        foreach ((new ReflectionMethod($this->class, '__construct'))->getParameters() as $p) {
            if ($p->getName() === $this->name) { return $p->isPromoted(); }
        }
        return false;
    }

    /** A default is written (`= expr`), or the property is untyped (implicitly null). A promoted one has none. */
    public function hasDefaultValue(): bool
    {
        if ($this->isPromoted()) { return false; }
        if (($this->flags & 128) !== 0) { return true; }
        return !$this->hasType();
    }

    /**
     * The declared default: read off an instance made without its constructor (a
     * static property reads its current value). Null when there is none.
     */
    public function getDefaultValue(): mixed
    {
        if (!$this->hasDefaultValue()) { return null; }
        if ($this->isStatic()) { return $this->getValue(null); }
        $rc = new ReflectionClass($this->class);
        if (!$rc->isInstantiable()) { return null; }
        return $this->getValue($rc->newInstanceWithoutConstructor());
    }

    public function getDocComment(): string|false
    {
        $i = ReflectionClass::__docByHandle($this->h);
        return $i['p'][$this->name][0] ?? false;
    }

    /** A declared property — a dynamic one has no row to reflect. */
    public function isDefault(): bool
    {
        return true;
    }

    public function isDynamic(): bool
    {
        return false;
    }

    public function isAbstract(): bool
    {
        return false;
    }

    public function isFinal(): bool
    {
        return ($this->flags & 1024) !== 0;
    }

    /** PHP 8.4 asymmetric visibility; a hook is not exposed as a ReflectionMethod. */
    public function isProtectedSet(): bool
    {
        return ($this->flags & 512) !== 0;
    }

    public function isPrivateSet(): bool
    {
        return ($this->flags & 1024) !== 0;
    }

    public function isVirtual(): bool
    {
        return ($this->flags & 2048) !== 0;
    }

    /** PHP 8.6: would a read of the property from `$scope` (null: global) succeed? */
    public function isReadable(?string $scope, ?object $object = null): bool
    {
        $s = $this->accessScope($scope, $object);
        if (!$this->visibleFrom($s, $this->flags & 3)) {
            $on = $object ?? $this->class;
            if ($this->isStatic() || !\method_exists($on, '__get')) { return false; }
            if ($object === null || !\method_exists($on, '__isset')) { return true; }
            return (bool) $object->__isset($this->name);
        }
        if ($this->isStatic()) { return $this->isInitialized(); }
        if ($this->isVirtual()) { return $this->hasHook(PropertyHookType::Get); }
        // A hooked read is never probed: that would run the hook.
        if ($object === null || $this->hasHooks()) { return true; }
        return $this->isInitialized($object);
    }

    /** PHP 8.6: would a write of the property from `$scope` (null: global) succeed? */
    public function isWritable(?string $scope, ?object $object = null): bool
    {
        $s = $this->accessScope($scope, $object);
        if (!$this->visibleFrom($s, $this->flags & 3)) {
            return !$this->isStatic() && \method_exists($object ?? $this->class, '__set');
        }
        $set = $this->flags & 3;
        if (($this->flags & 512) !== 0) { $set = 1; }
        if (($this->flags & 1024) !== 0) { $set = 2; }
        if (!$this->visibleFrom($s, $set)) { return false; }
        if ($this->isVirtual()) { return $this->hasHook(PropertyHookType::Set); }
        return !($this->isReadOnly() && $object !== null && $this->isInitialized($object));
    }

    /** The argument checks of isReadable()/isWritable(); the scope class handle, 0 for global. */
    private function accessScope(?string $scope, ?object $object): int
    {
        if ($object !== null) {
            if ($this->isStatic()) {
                throw new ReflectionException("null is expected as object argument for static properties");
            }
            if (!self::inherits(__mc_refl_of($object), $this->h)) {
                throw new ReflectionException("Given object is not an instance of the class this property was declared in");
            }
        }
        if ($scope === null) { return 0; }
        $h = __mc_refl_find(__mc_refl_unqualify($scope));
        if ($h === 0) { throw new Error('Class "' . $scope . '" not found'); }
        return $h;
    }

    /** Visibility `$vis` (0 public, 1 protected, 2 private) of this property seen from class handle `$s`. */
    private function visibleFrom(int $s, int $vis): bool
    {
        if ($vis === 0) { return true; }
        if ($s === 0) { return false; }
        if ($vis === 2) { return $s === $this->h; }
        return self::inherits($s, $this->h) || self::inherits($this->h, $s);
    }

    private static function inherits(int $h, int $ancestor): bool
    {
        while ($h !== 0) {
            if ($h === $ancestor) { return true; }
            $h = __mc_refl_parent($h);
        }
        return false;
    }

    /** @return array<string, ReflectionMethod> */
    public function getHooks(): array
    {
        return [];
    }

    public function hasHooks(): bool
    {
        return $this->hasHook(PropertyHookType::Get) || $this->hasHook(PropertyHookType::Set);
    }

    public function hasHook(PropertyHookType $type): bool
    {
        return \method_exists($this->class, '__hook_' . $this->name . '_' . $type->value);
    }

    /** Lazy objects are not supported, so nothing is ever lazy. */
    public function isLazy(object $object): bool
    {
        return __mc_lazy_pending($object) && !$this->isInitialized($object);
    }

    /** The key php uses for the property in an `(array)` cast: `\0Class\0name` / `\0*\0name` / `name`. */
    public function getMangledName(): string
    {
        if ($this->isPrivate()) { return "\0" . $this->class . "\0" . $this->name; }
        if ($this->isProtected()) { return "\0*\0" . $this->name; }
        return $this->name;
    }

    /** No lazy initialization to skip: same as setRawValue. */
    /** ponytail: reads through a get hook; bypass it when a hooked lazy class needs that. */
    public function getRawValue(object $object): mixed
    {
        return $this->getValue($object);
    }

    public function setRawValueWithoutLazyInitialization(object $object, mixed $value): void
    {
        $this->setRawValue($object, $value);
        __mc_lazy_keep($object);
    }

    /** A typed property php starts uninitialized reads through the getter only
     *  once written ({@see getValue}); the getter's Error is the answer. */
    public function isInitialized(?object $object = null): bool
    {
        if ($this->getter === 0) { return true; }
        try {
            __mc_refl_call1($this->getter, $object);
        } catch (\Error $e) {
            return false;
        }
        return true;
    }
}

/**
 * One parameter of a method. Reads a `{ name, type, flags }` entry off the
 * method's parameter table by index — the raw base address + position carried
 * as ints. Ф2d: the shape a DI container walks to autowire a constructor.
 */
/** A parameter default as php's ReflectionParameter::__toString() prints it. */
function __mc_refl_param_default_text(mixed $v): string
{
    if ($v === null) { return "NULL"; }
    if ($v === true) { return "true"; }
    if ($v === false) { return "false"; }
    if (\is_int($v)) { return (string) $v; }
    // var_export's float form (prelude/var_export.php), without demanding the var_export walk
    if (\is_float($v)) { return __mc_dtoa_core(__float_bits($v), 1, 1); }
    if (\is_string($v)) { return "'" . $v . "'"; }
    if (\is_array($v)) {
        $parts = [];
        $list = \array_is_list($v);
        foreach ($v as $k => $x) {
            $parts[] = ($list ? "" : (\is_int($k) ? (string) $k : "'" . $k . "'") . " => ") . __mc_refl_param_default_text($x);
        }
        return "[" . \implode(", ", $parts) . "]";
    }
    return "Object";
}

class ReflectionParameter
{
    public string $name = "";

    private int $base = 0;
    private int $pos = 0;
    private int $flags = 0;

    /** The declaring class + function, carried from the site that built this —
     *  the row itself has no back-pointer, and the caller always knows. */
    private string $declClass = "";
    private string $declFn = "";

    public function __construct(int $base, int $pos, string $declClass = "", string $declFn = "")
    {
        $this->base = $base;
        $this->pos = $pos;
        $this->name = __mc_refl_param_name($base, $pos);
        $this->flags = __mc_refl_param_flags($base, $pos);
        $this->declClass = $declClass;
        $this->declFn = $declFn;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** PHP 8.6: the doc comment written on the parameter. */
    public function getDocComment(): string|false
    {
        // the name reader, shifted to the row's doc field (MemoryAbi::RMETA_PARAM_DOC_OFFSET)
        $doc = __mc_refl_param_name($this->base + 48, $this->pos);
        return $doc === '' ? false : $doc;
    }

    /**
     * php's textual form: `Parameter #1 [ <optional> ?Foo $name = NULL ]`. Symfony parses the tail after
     * `$name = ` to learn whether a default is NULL. A default written as a constant expression
     * (`PHP_INT_MAX`, `self::X`) is printed as its VALUE: the expression is not kept after evaluation.
     */
    public function __toString(): string
    {
        $out = "Parameter #" . (string) $this->getPosition() . " [ <" . ($this->isOptional() ? "optional" : "required") . "> ";
        if ($this->hasType()) {
            $out .= (string) $this->getType() . " ";
        }
        if ($this->isPassedByReference()) {
            $out .= "&";
        }
        if ($this->isVariadic()) {
            $out .= "...";
        }
        $out .= "$" . $this->name;
        if ($this->isDefaultValueAvailable()) {
            $out .= " = " . __mc_refl_param_default_text($this->getDefaultValue());
        }
        return $out . " ]";
    }

    public function getPosition(): int
    {
        return $this->pos;
    }

    public function hasType(): bool
    {
        return ($this->flags & 16) !== 0;
    }

    /** The declared type as a ReflectionNamedType, or null when untyped. */
    public function getType(): ReflectionType|null
    {
        if (($this->flags & 16) === 0) { return null; }
        $t = __mc_refl_param_type($this->base, $this->pos);
        return __mc_refl_type_of($t, ($this->flags & 2) !== 0);
    }

    public function isOptional(): bool
    {
        return ($this->flags & 1) !== 0 || $this->isVariadic();
    }

    public function isDefaultValueAvailable(): bool
    {
        return ($this->flags & 1) !== 0;
    }

    /** Always false: the default's expression is not kept, only its value ({@see getDefaultValue}). */
    public function isDefaultValueConstant(): bool
    {
        if (($this->flags & 1) === 0) {
            throw new ReflectionException("Internal error: Failed to retrieve the default value");
        }
        return false;
    }

    /** Always null: the default's expression is not kept, only its value ({@see getDefaultValue}). */
    public function getDefaultValueConstantName(): ?string
    {
        if (($this->flags & 1) === 0) {
            throw new ReflectionException("Internal error: Failed to retrieve the default value");
        }
        return null;
    }

    public function isVariadic(): bool
    {
        return ($this->flags & 4) !== 0;
    }

    public function isPromoted(): bool
    {
        return ($this->flags & 8) !== 0;
    }

    public function allowsNull(): bool
    {
        return ($this->flags & 2) !== 0;
    }

    public function isPassedByReference(): bool
    {
        return ($this->flags & 32) !== 0;
    }

    public function canBePassedByValue(): bool
    {
        return ($this->flags & 32) === 0;
    }

    /**
     * The attributes written ON THIS PARAMETER. Same rows, same reader as a
     * class or method site — the parameter row simply had nowhere to point
     * until now. DI autowiring resolves `#[Autowire]`, `#[Target]` and
     * `#[TaggedIterator]` through exactly this call, and controller argument
     * resolution `#[MapRequestPayload]` / `#[MapQueryParameter]`.
     *
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return __mc_refl_attrs_of(
            __mc_refl_param_attrs($this->base, $this->pos),
            __mc_refl_param_nattrs($this->base, $this->pos), $name, $flags);
    }

    /**
     * The declared default, evaluated. A default is an EXPRESSION — `[]`,
     * `self::MODE`, `new Foo` — so the metadata row holds a synthesized nullary
     * FACTORY rather than a value, and this calls it. php raises when the
     * parameter has none; symfony's DefaultValueResolver and AutowirePass both
     * ask `isDefaultValueAvailable()` first.
     */
    public function getDefaultValue(): mixed
    {
        $fn = __mc_refl_param_deffn($this->base, $this->pos);
        if ($fn === 0) {
            throw new ReflectionException(
                "Internal error: Failed to retrieve the default value");
        }
        return __mc_refl_call0($fn);
    }

    /** The class that declares the function this parameter belongs to, or null
     *  for a plain function. AutowirePass reports it in every failure message. */
    public function getDeclaringClass(): ReflectionClass|null
    {
        if ($this->declClass === "") { return null; }
        return new ReflectionClass($this->declClass);
    }

    /** The method (or function) this parameter belongs to. */
    public function getDeclaringFunction(): ReflectionMethod|null
    {
        if ($this->declClass === "" || $this->declFn === "") { return null; }
        return new ReflectionMethod($this->declClass, $this->declFn);
    }
}

/**
 * A single named type (`int`, `?App\Foo`). Unions/intersections are Ф3. The
 * name is stored WITHOUT a leading `?`; nullability is a separate flag.
 */
/**
 * The base php gives all three type shapes. It exists here for a REPRESENTATION
 * reason, not for tidiness: a getter declared `object|null` makes `(string)$t`
 * print the POINTER — the cast has no class in its static type to find
 * `__toString` on. Declaring the getters `ReflectionType|null` is what routes
 * the cast, and it is also what php declares.
 */
class ReflectionType
{
    public function allowsNull(): bool
    {
        return false;
    }

    public function __toString(): string
    {
        return "";
    }
}

class ReflectionNamedType extends ReflectionType
{
    private string $name = "";
    private bool $nullable = false;

    public function __construct(string $name, bool $nullable)
    {
        $this->name = $name;
        $this->nullable = $nullable;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function allowsNull(): bool
    {
        // `mixed` and `null` admit null by definition, whether or not the
        // declaration was spelled with a `?` — php reports allowsNull() true for
        // both, and a `?mixed` is a syntax error precisely because the `?` would
        // be redundant.
        $n = \strtolower($this->name);
        if ($n === "mixed" || $n === "null") { return true; }
        return $this->nullable;
    }

    /** A built-in (scalar / pseudo) type rather than a class name. */
    public function isBuiltin(): bool
    {
        $n = \strtolower($this->name);
        if ($n === "int" || $n === "float" || $n === "string" || $n === "bool") { return true; }
        if ($n === "array" || $n === "object" || $n === "callable" || $n === "iterable") { return true; }
        if ($n === "mixed" || $n === "void" || $n === "null" || $n === "never") { return true; }
        if ($n === "false" || $n === "true" || $n === "self" || $n === "static" || $n === "parent") { return true; }
        return false;
    }

    public function __toString(): string
    {
        $n = \strtolower($this->name);
        if ($this->nullable && $n !== "mixed" && $n !== "null") {
            return "?" . $this->name;
        }
        return $this->name;
    }
}

/**
 * One enum case. `getValue()` is the CASE OBJECT (php's own contract — the
 * singleton, not the scalar); the scalar is `getBackingValue()`, and only a
 * backed enum has one.
 */
class ReflectionEnumUnitCase
{
    public string $name = "";
    public string $class = "";

    private mixed $case = null;

    /**
     * `new ReflectionEnumUnitCase(Suit::class, 'Hearts')`; ReflectionEnum::getCases()
     * passes the case singleton it already holds as `$case`.
     */
    public function __construct(object|string $class, string $name, mixed $case = null)
    {
        $this->class = (new ReflectionClass($class))->getName();
        $this->name = $name;
        if ($case === null) {
            foreach ((new ReflectionEnum($this->class))->getCases() as $c) {
                if ($c->getName() === $name) { $case = $c->getValue(); break; }
            }
            if ($case === null) {
                throw new ReflectionException("Constant " . $this->class . "::" . $name . " is not a case");
            }
        }
        $this->case = $case;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** The case SINGLETON. */
    public function getValue(): mixed
    {
        return $this->case;
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    public function getEnum(): ReflectionEnum
    {
        return new ReflectionEnum($this->class);
    }

    public function isPublic(): bool
    {
        return true;
    }

    public function isPrivate(): bool
    {
        return false;
    }

    public function isProtected(): bool
    {
        return false;
    }

    public function isFinal(): bool
    {
        return false;
    }

    public function getModifiers(): int
    {
        return 1;
    }

    public function isEnumCase(): bool
    {
        return true;
    }

    public function isDeprecated(): bool
    {
        return false;
    }
}

/** A case of a BACKED enum: it also carries the scalar behind it. */
class ReflectionEnumBackedCase extends ReflectionEnumUnitCase
{
    public function getBackingValue(): int|string
    {
        return $this->getValue()->value;
    }
}

/**
 * `new ReflectionEnum(Status::class)` — the enum-shaped view php adds on top of
 * ReflectionClass. The two facts it adds, the backing type and the case list,
 * come from a compiler-generated dispatcher ({@see
 * \Compile\Mir\Passes\LowerPrelude::reflEnumMetaSrc}): the backing type exists
 * only on the AST declaration, and `cases()` can only be named per class —
 * neither is reachable from a prelude body, which may not enumerate a module's
 * classes.
 */
class ReflectionEnum extends ReflectionClass
{
    public function isBacked(): bool
    {
        $m = __mc_enum_meta($this->name);
        if ($m === null) { return false; }
        return $m['backing'] !== "";
    }

    public function getBackingType(): ReflectionType|null
    {
        $m = __mc_enum_meta($this->name);
        if ($m === null) { return null; }
        $b = $m['backing'];
        if ($b === "") { return null; }
        return new ReflectionNamedType($b, false);
    }

    /** @return ReflectionEnumUnitCase[] */
    public function getCases(): array
    {
        $m = __mc_enum_meta($this->name);
        $out = [];
        if ($m === null) { return $out; }
        $backed = $m['backing'] !== "";
        foreach ($m['cases'] as $c) {
            $out[] = $backed
                ? new ReflectionEnumBackedCase($this->name, $c->name, $c)
                : new ReflectionEnumUnitCase($this->name, $c->name, $c);
        }
        return $out;
    }

    /** One case by NAME, or an exception — php's own shape. */
    public function getCase(string $name): ReflectionEnumUnitCase
    {
        foreach ($this->getCases() as $c) {
            if ($c->getName() === $name) { return $c; }
        }
        throw new ReflectionException("Case " . $name . " does not exist");
    }

    public function hasCase(string $name): bool
    {
        foreach ($this->getCases() as $c) {
            if ($c->getName() === $name) { return true; }
        }
        return false;
    }
}

/**
 * `A|B` and `A&B`. The metadata stores the declaration as ONE string, so the
 * two composite kinds are recovered by splitting it — the parts are named types
 * by construction, php forbids nesting a union inside a union.
 *
 * Built by {@see __mc_refl_type_of}, which is what every getType() goes
 * through: returning a plain ReflectionNamedType for `string|int` reported
 * `getName() === "string|int"` and `$t instanceof ReflectionUnionType` false,
 * which is how a consumer decides whether it may call getName() at all.
 *
 * ⚠ The ORDER is the compiler's normalized one, not the source spelling —
 * `string|int` comes back as `int|string`. Recorded rather than papered over:
 * the normalization happens where the type is built, long before this.
 */
class ReflectionUnionType extends ReflectionType
{
    /** @var ReflectionNamedType[] */
    private array $types = [];
    private bool $nullable = false;

    /** @param ReflectionNamedType[] $types */
    public function __construct(array $types, bool $nullable)
    {
        $this->types = $types;
        $this->nullable = $nullable;
    }

    /** @return ReflectionNamedType[] */
    public function getTypes(): array
    {
        return $this->types;
    }

    public function allowsNull(): bool
    {
        if ($this->nullable) { return true; }
        foreach ($this->types as $t) {
            if ($t->allowsNull()) { return true; }
        }
        return false;
    }

    public function __toString(): string
    {
        $out = "";
        foreach ($this->types as $t) {
            if ($out !== "") { $out = $out . "|"; }
            $out = $out . $t->getName();
        }
        if ($this->nullable) { $out = $out . "|null"; }
        return $out;
    }
}

/** `A&B`. Same recovery as {@see ReflectionUnionType}; an intersection never
 *  admits null (php rejects `?A&B`). */
class ReflectionIntersectionType extends ReflectionType
{
    /** @var ReflectionNamedType[] */
    private array $types = [];

    /** @param ReflectionNamedType[] $types */
    public function __construct(array $types)
    {
        $this->types = $types;
    }

    /** @return ReflectionNamedType[] */
    public function getTypes(): array
    {
        return $this->types;
    }

    public function allowsNull(): bool
    {
        return false;
    }

    public function __toString(): string
    {
        $out = "";
        foreach ($this->types as $t) {
            if ($out !== "") { $out = $out . "&"; }
            $out = $out . $t->getName();
        }
        return $out;
    }
}

/**
 * The right Reflection*Type for a recorded declaration string. ONE owner for
 * the composite question, so a parameter, a property and a return type cannot
 * answer it differently.
 */
function __mc_refl_type_of(string $decl, bool $nullable): object
{
    $parts = [];
    $sep = "";
    if (\strpos($decl, "|") !== false) { $sep = "|"; }
    elseif (\strpos($decl, "&") !== false) { $sep = "&"; }
    if ($sep === "") { return new ReflectionNamedType($decl, $nullable); }
    $cur = "";
    $i = 0;
    $n = \strlen($decl);
    while ($i < $n) {
        $ch = \substr($decl, $i, 1);
        if ($ch === $sep) {
            if ($cur !== "") { $parts[] = new ReflectionNamedType($cur, false); }
            $cur = "";
        } else {
            $cur = $cur . $ch;
        }
        $i = $i + 1;
    }
    if ($cur !== "") { $parts[] = new ReflectionNamedType($cur, false); }
    if ($sep === "&") { return new ReflectionIntersectionType($parts); }
    // `T|null` is php's nullable named type `?T`; `A|B|null` keeps null out of the member list (it prints last).
    $members = [];
    foreach ($parts as $p) {
        if (\strtolower($p->getName()) === "null") { $nullable = true; } else { $members[] = $p; }
    }
    if (\count($members) === 1) { return new ReflectionNamedType($members[0]->getName(), true); }
    return new ReflectionUnionType($members, $nullable);
}

/**
 * One attribute occurrence (Ф4). getName is the attribute-class name;
 * getArguments and newInstance call the compiler-synthesized factories that
 * reconstruct the argument array / a fresh instance — the arguments were lowered
 * as ordinary expressions, so arrays / enum cases / constants all come back.
 */
interface Reflector extends Stringable {}

class ReflectionAttribute implements Reflector
{
    /** Match the filter by exact class name only — is-a matching is not
     *  implemented, so a filter naming a PARENT of the attribute class does not
     *  match. Declared so code passing the flag compiles. */
    const IS_INSTANCEOF = 2;

    private string $name = "";
    private int $argsFn = 0;
    private int $newFn = 0;
    private int $target = 0;
    private int $repeated = 0;
    private string $err = "";

    public function __construct(string $name, int $argsFn, int $newFn,
                                int $target = 0, int $repeated = 0, string $err = "")
    {
        $this->name = $name;
        $this->argsFn = $argsFn;
        $this->newFn = $newFn;
        $this->target = $target;
        $this->repeated = $repeated;
        $this->err = $err;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        return $p < 0 ? $this->name : \substr($this->name, $p + 1);
    }

    public function getNamespaceName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        return $p < 0 ? "" : \substr($this->name, 0, $p);
    }

    public function inNamespace(): bool
    {
        return __mc_refl_last_sep($this->name) >= 0;
    }

    /** The `Attribute::TARGET_*` bit of the declaration this attribute is on. */
    public function getTarget(): int
    {
        return $this->target;
    }

    /** Whether the same attribute class appears more than once on that
     *  declaration. */
    public function isRepeated(): bool
    {
        return $this->repeated !== 0;
    }

    /** The attribute's arguments: positional (int keys) then named (string keys).
     *  @return array */
    public function getArguments(): array
    {
        if ($this->argsFn === 0) { return []; }
        return __mc_refl_call0($this->argsFn);
    }

    /** php's `Attribute [ Name ] { - Arguments [n] { Argument #i [ ... ] } }`. */
    public function __toString(): string
    {
        $args = $this->getArguments();
        $out = "Attribute [ " . $this->name . " ]";
        if (\count($args) === 0) { return $out . "\n"; }
        $out .= " {\n  - Arguments [" . \count($args) . "] {\n";
        $i = 0;
        foreach ($args as $k => $v) {
            $out .= "    Argument #" . $i . " [ " . (\is_string($k) ? $k . " = " : "") . self::fmtArg($v) . " ]\n";
            $i = $i + 1;
        }
        return $out . "  }\n}\n";
    }

    private static function fmtArg(mixed $v): string
    {
        if ($v === null) { return "NULL"; }
        if ($v === true) { return "true"; }
        if ($v === false) { return "false"; }
        if (\is_string($v)) { return "'" . $v . "'"; }
        if (\is_array($v)) {
            $parts = [];
            $list = \array_is_list($v);
            foreach ($v as $k => $e) {
                $parts[] = ($list ? "" : (\is_string($k) ? "'" . $k . "' => " : $k . " => ")) . self::fmtArg($e);
            }
            return "[" . \implode(", ", $parts) . "]";
        }
        if (\is_object($v)) { return "Object"; }
        return (string)$v;
    }
    /** A fresh instance of the attribute class, its arguments applied. */
    public function newInstance(): object
    {
        // php validates a userland attribute's TARGET and repeatability here,
        // not at compile time. The verdict was computed while the attribute
        // class's own #[Attribute(flags)] was still readable and baked into the
        // metadata row.
        if ($this->err !== "") {
            throw new Error($this->err);
        }
        if ($this->newFn === 0) {
            throw new ReflectionException("Attribute " . $this->name . " is not instantiable");
        }
        return __mc_refl_call0($this->newFn);
    }
}

/**
 * A free function (Ф5). Reads a metadata ROW the compiler emitted per function a
 * `new ReflectionFunction('f')` names literally, resolved through a name→row
 * registry (the function twin of the class registry). invoke() calls the
 * function's uniform trampoline — the static-method invoke shape with the
 * receiver ignored.
 */
class ReflectionFunction extends ReflectionFunctionAbstract
{
    public string $name = "";

    private int $row = 0;

    private bool $internal = false;

    private ?\Closure $closure = null;

    public function __construct(mixed $name)
    {
        if ($name instanceof \Closure) {
            $h = __mc_refl_clo_find($name);
            if ($h === 0) {
                throw new ReflectionException("Closure is not reflectable");
            }
            $this->row = $h;
            $this->name = "{closure}";
            $this->closure = $name;
            return;
        }
        $n = __mc_refl_unqualify($name);
        $h = __mc_refl_fn_find($n);
        if ($h === 0) {
            // No row: not a user function this program reflects. A name the
            // runtime still resolves is one of php's own (a builtin or the
            // stdlib standing in for one) — that is what isInternal() reports.
            if (!\function_exists($n)) {
                throw new ReflectionException("Function " . $n . "() does not exist");
            }
            $this->internal = true;
            $this->name = $n;
            return;
        }
        $this->row = $h;
        $this->name = $n;
    }

    public function isInternal(): bool
    {
        return $this->internal;
    }

    public function isUserDefined(): bool
    {
        return !$this->internal;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getShortName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        if ($p < 0) { return $this->name; }
        return \substr($this->name, $p + 1);
    }

    public function getNamespaceName(): string
    {
        $p = __mc_refl_last_sep($this->name);
        if ($p < 0) { return ""; }
        return \substr($this->name, 0, $p);
    }

    public function inNamespace(): bool
    {
        return __mc_refl_last_sep($this->name) >= 0;
    }

    /** @return ReflectionParameter[] */
    public function getParameters(): array
    {
        $base = __mc_refl_row_params($this->row);
        $n = __mc_refl_row_nparams($this->row);
        $out = [];
        $i = 0;
        while ($i < $n) {
            $out[] = new ReflectionParameter($base, $i);
            $i = $i + 1;
        }
        return $out;
    }

    public function getNumberOfParameters(): int
    {
        return __mc_refl_row_nparams($this->row);
    }

    public function getNumberOfRequiredParameters(): int
    {
        return __mc_refl_row_arity($this->row) & 255;
    }

    /** Whether the function carries `#[\Deprecated]`. */
    public function isDeprecated(): bool
    {
        return (__mc_refl_row_flags($this->row) & 64) !== 0;
    }

    public function hasReturnType(): bool
    {
        return __mc_refl_row_rettype($this->row) !== "";
    }

    public function getReturnType(): ReflectionType|null
    {
        $t = __mc_refl_row_rettype($this->row);
        if ($t === "") { return null; }
        $nullable = false;
        if (\substr($t, 0, 1) === "?") { $nullable = true; $t = \substr($t, 1); }
        return __mc_refl_type_of($t, $nullable);
    }

    public function invoke(mixed ...$args): mixed
    {
        if ($this->closure !== null) {
            return ($this->closure)(...$args);
        }
        $t = $this->row === 0 ? 0 : __mc_refl_row_tramp($this->row);
        if ($t === 0) {
            throw new ReflectionException("Function " . $this->name . " is not invokable");
        }
        return __mc_refl_invoke($t, 0, $args);
    }

    /** @param mixed[] $args */
    public function invokeArgs(array $args): mixed
    {
        if ($this->closure !== null) {
            return ($this->closure)(...$args);
        }
        $t = $this->row === 0 ? 0 : __mc_refl_row_tramp($this->row);
        if ($t === 0) {
            throw new ReflectionException("Function " . $this->name . " is not invokable");
        }
        return __mc_refl_invoke($t, 0, $args);
    }

    /**
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        return __mc_refl_attrs_of(
            __mc_refl_row_attrs($this->row),
            __mc_refl_row_nattrs($this->row), $name, $flags);
    }

    public function getClosureThis(): ?object
    {
        if ($this->closure === null) { return null; }
        $t = __mc_refl_clo_this($this->closure);
        if (!\is_object($t)) { return null; }
        return $t;
    }

    public function getClosureCalledClass(): ?ReflectionClass
    {
        return $this->getClosureScopeClass();
    }

    /** ponytail: the class of the closure's bound `$this`; a static closure's scope (no `$this`) answers null until the capture table records it. */
    public function getClosureScopeClass(): ?ReflectionClass
    {
        $t = $this->getClosureThis();
        return $t === null ? null : new ReflectionClass($t);
    }

    public function isClosure(): bool
    {
        return $this->closure !== null;
    }

    public function isVariadic(): bool
    {
        foreach ($this->getParameters() as $p) {
            if ($p->isVariadic()) { return true; }
        }
        return false;
    }

    public function returnsReference(): bool
    {
        return false;
    }

    public function hasTentativeReturnType(): bool
    {
        return false;
    }

    public function getTentativeReturnType(): ReflectionType|null
    {
        return null;
    }

    public function getExtension(): ?object
    {
        return null;
    }

    public function getExtensionName(): string|false
    {
        return false;
    }

    public function isAnonymous(): bool
    {
        return $this->closure !== null;
    }

    /** @return mixed[] */
    public function getStaticVariables(): array
    {
        return [];
    }

    /**
     * The variables a closure captured, by name — its `use (...)` list, or the
     * outer variables an arrow function reads. `$this` is not one. A by-ref
     * capture reports null (the env holds a slot address, not a value).
     *
     * @return mixed[]
     */
    public function getClosureUsedVariables(): array
    {
        $out = [];
        if ($this->closure === null) { return $out; }
        $caps = __mc_refl_row_caps($this->row);
        if ($caps === 0) { return $out; }
        $n = __mc_refl_caps_count($caps);
        $ents = $caps + 8;
        for ($i = 0; $i < $n; $i++) {
            $name = __mc_refl_caps_name($ents, $i);
            if ($name === 'this') { continue; }
            $out[$name] = __mc_refl_clo_cap($this->closure, __mc_refl_caps_kind($ents, $i), $i);
        }
        return $out;
    }
}

/**
 * One class constant. getName / getValue / getDeclaringClass are exact; the
 * value comes from the same class-constants factory getConstants() reads.
 * Visibility is not captured in the metadata yet, so every constant reports
 * public (a known gap, not a silent wrong answer for the common getValue path).
 */
class ReflectionClassConstant
{
    public const IS_PUBLIC = 1;
    public const IS_PROTECTED = 2;
    public const IS_PRIVATE = 4;
    public const IS_FINAL = 32;

    public string $name = "";
    public string $class = "";

    public function __construct(object|string $class, string $constant)
    {
        $rc = new ReflectionClass($class);
        $this->class = $rc->getName();
        $this->name = $constant;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The constant's value, fetched fresh each call. NOT cached in a property:
     * an array-valued constant assigned to a property from a local `getConstants()`
     * result is freed when that local drops (an array-element-ownership hazard);
     * returning it directly keeps it retained for the caller.
     */
    public function getValue(): mixed
    {
        $consts = (new ReflectionClass($this->class))->getConstants();
        return $consts[$this->name] ?? null;
    }

    /**
     * A class constant's attributes, looked up in the constant table of this class
     * or the nearest ancestor that declares the constant.
     * @return ReflectionAttribute[]
     */
    public function getAttributes(?string $name = null, int $flags = 0): array
    {
        $row = $this->row();
        if ($row === 0) { return []; }
        return __mc_refl_attrs_of(
            __mc_refl_row_attrs($row), __mc_refl_row_nattrs($row), $name, $flags);
    }

    /** The constant's metadata row on this class or an ancestor, 0 for a plain public one. */
    private function row(): int
    {
        $h = __mc_refl_find(__mc_refl_unqualify($this->class));
        while ($h !== 0) {
            $n = __mc_refl_nconsts($h);
            $base = __mc_refl_consts_base($h);
            $i = 0;
            while ($i < $n) {
                if (__mc_refl_row_name($base, $i) === $this->name) { return __mc_refl_row_at($base, $i); }
                $i = $i + 1;
            }
            $h = __mc_refl_parent($h);
        }
        return 0;
    }

    /** php's dump: `Constant [ final public bool NAME ] { true }`. */
    public function __toString(): string
    {
        $mods = $this->isFinal() ? 'final ' : '';
        $mods .= $this->isPublic() ? 'public' : ($this->isProtected() ? 'protected' : 'private');
        $v = $this->getValue();
        return 'Constant [ ' . $mods . ' ' . __mc_refl_const_type($v) . ' ' . $this->name . ' ] { ' . __mc_refl_const_text($v) . " }\n";
    }

    public function getDeclaringClass(): ReflectionClass
    {
        return new ReflectionClass($this->class);
    }

    /** True for an enum's case, false for an ordinary constant (of an enum too). */
    public function isEnumCase(): bool
    {
        $rc = new ReflectionClass($this->class);
        if (!$rc->isEnum()) { return false; }
        return (new ReflectionEnum($this->class))->hasCase($this->name);
    }

    public function isDeprecated(): bool
    {
        return false;
    }

    public function isPublic(): bool
    {
        return ($this->getModifiers() & self::IS_PUBLIC) !== 0;
    }

    public function isProtected(): bool
    {
        return ($this->getModifiers() & self::IS_PROTECTED) !== 0;
    }

    public function isPrivate(): bool
    {
        return ($this->getModifiers() & self::IS_PRIVATE) !== 0;
    }

    public function isFinal(): bool
    {
        return ($this->getModifiers() & self::IS_FINAL) !== 0;
    }

    public function getModifiers(): int
    {
        $row = $this->row();
        if ($row === 0) { return self::IS_PUBLIC; }
        $f = __mc_refl_row_flags($row);
        $v = $f & 3;
        $m = $v === 0 ? self::IS_PUBLIC : ($v === 1 ? self::IS_PROTECTED : self::IS_PRIVATE);
        return ($f & 16) !== 0 ? $m | self::IS_FINAL : $m;
    }
}

/**
 * Identity of a PHP reference held by an array element. A compiled program does not expose element
 * references as a separate identity, so no element is ever reported as a reference: the factory answers
 * null (php's answer for a plain value) after php's own key check, and an instance cannot be built.
 */
final class ReflectionReference
{
    private function __construct() {}

    /** @param mixed[] $array */
    public static function fromArrayElement(array $array, int|string $key): ?ReflectionReference
    {
        if (!\array_key_exists($key, $array)) {
            throw new ReflectionException("Array key not found");
        }
        return null;
    }

    public function getId(): string
    {
        throw new ReflectionException("Reference identity is not available");
    }

    private function __clone() {}
}

/** The type name php prints for a constant value. */
function __mc_refl_const_type(mixed $v): string
{
    if ($v === null) { return 'null'; }
    if (\is_bool($v)) { return 'bool'; }
    if (\is_int($v)) { return 'int'; }
    if (\is_float($v)) { return 'float'; }
    if (\is_string($v)) { return 'string'; }
    if (\is_array($v)) { return 'array'; }
    return \get_class($v);
}

/** The value inside the braces of a constant's dump; bools are spelled out since 8.6. */
function __mc_refl_const_text(mixed $v): string
{
    if (\is_bool($v)) { return $v ? 'true' : 'false'; }
    if (\is_array($v)) { return 'Array'; }
    if (\is_object($v)) { return 'Object'; }
    return (string) $v;
}

/** `[declared name, value, flags]` of a global constant; the compiler replaces this body with the program's table. */
function __mc_rconst(string $name): ?array
{
    return null;
}

/** A global or namespaced constant. */
final class ReflectionConstant implements Reflector
{
    public string $name = "";

    private string $fqn = "";
    private mixed $value = null;
    private int $flags = 0;

    public function __construct(string $name)
    {
        $row = __mc_rconst($name);
        if ($row === null) {
            throw new ReflectionException('Constant "' . $name . '" does not exist');
        }
        $this->name = $name;
        $this->fqn = $row[0];
        $this->value = $row[1];
        $this->flags = $row[2];
    }

    public function getName(): string
    {
        return $this->fqn;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function getShortName(): string
    {
        $p = __mc_refl_last_sep($this->fqn);
        return $p < 0 ? $this->fqn : \substr($this->fqn, $p + 1);
    }

    public function getNamespaceName(): string
    {
        $p = __mc_refl_last_sep($this->fqn);
        return $p < 0 ? "" : \substr($this->fqn, 0, $p);
    }

    public function inNamespace(): bool
    {
        return __mc_refl_last_sep($this->fqn) >= 0;
    }

    public function isDeprecated(): bool
    {
        return ($this->flags & 2) !== 0;
    }

    public function __toString(): string
    {
        $tags = [];
        if (($this->flags & 1) !== 0) { $tags[] = 'persistent'; }
        if (($this->flags & 2) !== 0) { $tags[] = 'deprecated'; }
        $t = $tags === [] ? '' : '<' . \implode(', ', $tags) . '> ';
        return 'Constant [ ' . $t . __mc_refl_const_type($this->value) . ' ' . $this->fqn . ' ] { ' . __mc_refl_const_text($this->value) . " }\n";
    }
}
