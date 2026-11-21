<?php

namespace Compile\Mir\Passes;

use Compile\Mir\Module;
use Compile\Mir\Node;
use Compile\Mir\Type;
use Compile\Mir\Walk;

/**
 * Which classes need reflection metadata — the opt-in gate.
 *
 * Reflection data is not free: every class carries an rmeta block, a name
 * string, method/property tables and a startup constructor that links it into
 * the registry. A program that reflects two classes should pay for two, not for
 * every class it happens to declare. Go makes the same trade (its linker drops
 * the type data nothing reflects on).
 *
 * ── The rule ──
 * This is an OPTIMIZATION and must never change an answer. So it fails OPEN:
 * anything this pass cannot resolve statically turns on {@see $all}, and every
 * class gets metadata exactly as before. Being wrong here must cost binary size,
 * never correctness. That is why the escape cases below are deliberately blunt.
 *
 * ── Why the closure pulls parents ──
 * `getParentClass()` resolves the parent BY NAME through the runtime registry,
 * and `isSubclassOf()` walks that chain. If `Dog` were reflectable but `Animal`
 * were not, `find("Animal")` would return 0 and `getParentClass()` would answer
 * `false` at a class that plainly has a parent — a wrong answer produced by an
 * optimization. So a root drags its whole ancestry in.
 *
 * ── Where this must run ──
 * At the USER's call sites, never inside `prelude/reflection.php`. There, the
 * constructor's argument is a PARAMETER, so a literal never appears and every
 * program would escape to {@see $all} — the gate would never fire once.
 */
final class ReflectAnalysis
{
    /** The module calls `class_alias()` somewhere. */
    public bool $sawAlias = false;

    public const NAME = 'reflect-analysis';

    /** Every class needs metadata: something reflected on a name this pass
     *  could not resolve. */
    public bool $all = false;

    /** @var array<string, bool> class names that need metadata */
    public array $names = [];

    public function name(): string { return self::NAME; }

    /** @return string[] */
    public function requires(): array { return []; }

    public function run(Module $module): void
    {
        // The stand-in ReflectionClass uses for the compiler-internal Closure type.
        $this->names['__MC_ClosureShape'] = true;
        foreach ($module->functions as $fn) {
            // A prelude body is the reflection implementation itself; its
            // `__mc_refl_find($name)` is a parameter by construction and would
            // escape every program to `all`. The demand comes from user code.
            if ($fn->isPrelude) { continue; }
            // The synthesized static-callable dispatcher walks parents by a computed name; it must not make every class reflectable.
            if (\str_starts_with($fn->name, '__mc_static_callable')) { continue; }
            $this->scan($fn->body);
        }
        if ($this->all) { return; }
        $this->close($module);
    }

    /** Is `$name` reflectable? Always true once anything escaped. */
    public function wants(string $name): bool
    {
        if ($this->all) { return true; }
        return isset($this->names[$name]);
    }

    /**
     * Fields are read through an `instanceof`-narrowed local, never off the
     * base `Node`. A base-Node field read resolves the WRONG OFFSET under the
     * native self-build — Node declares none of these — and is invisible under
     * Zend, which resolves by name. Same family as the `emitDynMethodCall`
     * callee bug.
     */
    private function scan(Node $n): void
    {
        if ($n instanceof \Compile\Mir\NewObj) {
            $cls = \ltrim($n->class, '\\');
            // ReflectionEnum reads the SAME metadata block through the same
            // constructor — it extends ReflectionClass. Left out, `new
            // ReflectionEnum(Status::class)` demanded no metadata for Status and
            // the constructor threw `Class "Status" does not exist` on a class
            // that plainly does.
            if ($cls === 'ReflectionClass' || $cls === 'ReflectionObject'
                || $cls === 'ReflectionEnum') {
                $args = $n->args;
                if (\count($args) === 1) {
                    $this->fromArg($args[0]);
                } else {
                    // No argument to reason about — assume the worst.
                    $this->all = true;
                }
            }
            // ReflectionMethod / ReflectionProperty / ReflectionClassConstant
            // take (class-or-object, member): the CLASS whose metadata they read
            // is the FIRST argument, exactly like ReflectionClass's operand.
            if ($cls === 'ReflectionMethod' || $cls === 'ReflectionProperty'
                || $cls === 'ReflectionClassConstant') {
                if (\count($n->args) >= 1) {
                    $this->fromArg($n->args[0]);
                } else {
                    $this->all = true;
                }
            }
        }
        // mysqli_result::fetch_object($class) / mysqli_fetch_object($result, $class) reflect on the class the USER names
        // (the prelude body that does it is skipped above): the class argument is the root, a computed one escapes to all.
        if ($n instanceof \Compile\Mir\MethodCall_ && \strtolower($n->method) === 'fetch_object' && \count($n->args) >= 1) {
            $this->fromArg($n->args[0]);
        }
        // PDOStatement::fetchAll / setFetchMode (PDO::FETCH_CLASS, 'C', …) and fetchObject('C') build the class by name in
        // the prelude: a literal class names the root
        if ($n instanceof \Compile\Mir\MethodCall_) {
            $lm = \strtolower($n->method);
            $at = $lm === 'fetchobject' ? 0 : ($lm === 'fetchall' || $lm === 'setfetchmode' ? 1 : -1);
            $lit = $at >= 0 ? self::packedLit($n->args[$at] ?? null) : null;
            if ($lit !== null) {
                $this->fromArg($lit);
            }
        }
        if ($n instanceof \Compile\Mir\Call) {
            // the same calls resolved to the method's function (`PDOStatement__fetchAll($this, …)`)
            $lf = \strtolower($n->function);
            $at = \str_ends_with($lf, 'pdostatement__fetchobject') ? 1
                : (\str_ends_with($lf, 'pdostatement__fetchall') || \str_ends_with($lf, 'pdostatement__setfetchmode') ? 2 : -1);
            $lit = $at >= 0 ? self::packedLit($n->args[$at] ?? null) : null;
            if ($lit !== null) {
                $this->fromArg($lit);
            }
        }
        if ($n instanceof \Compile\Mir\Call) {
            $fname = \ltrim($n->function, '\\');
            if (($fname === 'mysqli_fetch_object' || \str_ends_with($fname, 'mysqli_result__fetch_object')) && \count($n->args) >= 2) {
                $this->fromArg($n->args[1]);
            }
            if ($fname === '__mc_refl_find' && \count($n->args) >= 1) {
                $this->fromArg($n->args[0]);
            }
            if ($fname === 'get_parent_class' && \count($n->args) >= 1) {
                $this->fromArg($n->args[0]);
            }
            // natively these answer from the registry's member rows (prelude/native/reflection.php); LLVM emits them inline
            if (($fname === 'get_class_methods' || $fname === 'property_exists') && \count($n->args) >= 1 && \Manticore\CompileArgs::$backend === 'native') {
                $this->fromArg($n->args[0]);
            }
            if ($fname === '__mc_get_class_vars' && \count($n->args) >= 1) {
                $this->fromArg($n->args[0]);
            }
            if ($fname === '__mc_refl_of' && \count($n->args) >= 1) {
                $this->fromReceiver($n->args[0]);
            }
            // `class_exists($runtimeName)` and friends are answered from the
            // registry, so a non-literal name means EVERY class must be in it.
            // Without this the gate would not shrink the binary, it would
            // manufacture a wrong answer — the one thing it must never do.
            // Enumerating the class table means EVERY class must be in it.
            if ($fname === 'get_declared_classes' || $fname === 'get_declared_interfaces'
                || $fname === 'get_declared_traits') {
                $this->all = true;
            }
            // `class_implements($x)` reflects INSIDE the prelude, and prelude
            // bodies are skipped above (their `__mc_refl_find($name)` would
            // escape every program to `all`). The user's CALL is the demand: the
            // answer is the runtime class's interface list, so every class needs
            // metadata. Without this the call compiled to an empty array.
            if ($fname === 'class_implements' || $fname === 'class_parents'
                || $fname === 'get_mangled_object_vars') {
                $this->all = true;
            }
            // `class_alias($orig, $alias)` resolves $orig THROUGH THE REGISTRY at
            // run time, so the target needs metadata like any reflected class —
            // without this the alias always answered false, because the class it
            // names was not registered. A literal target demands only itself; a
            // computed one demands the whole set, same rule as class_exists.
            if ($fname === 'class_alias' && \count($n->args) >= 1) {
                $this->fromArg($n->args[0]);
                $this->sawAlias = true;
            }
            if ($fname === 'class_exists' || $fname === 'interface_exists'
                || $fname === 'trait_exists' || $fname === 'enum_exists') {
                if (\count($n->args) >= 1 && !($n->args[0] instanceof \Compile\Mir\StringConst)) {
                    $this->all = true;
                }
            }
        }
        foreach (Walk::children($n) as $c) {
            $this->scan($c);
        }
    }

    /** A `new ReflectionClass(<arg>)` / `__mc_refl_find(<arg>)` operand. */
    /** A class-name literal argument, or the first element of a variadic pack (`fetchAll($mode, ...$args)`); null otherwise. */
    private static function packedLit(?Node $a): ?\Compile\Mir\StringConst
    {
        if ($a instanceof \Compile\Mir\ArrayLit && $a->elements !== [] && $a->elements[0]->key === null) {
            $a = $a->elements[0]->value;
        }
        return $a instanceof \Compile\Mir\StringConst ? $a : null;
    }

    private function fromArg(Node $a): void
    {
        if ($a instanceof \Compile\Mir\StringConst) {
            $this->names[\ltrim($a->value, '\\')] = true;
            return;
        }
        if ($a->type->kind === Type::KIND_OBJ) {
            $this->fromReceiver($a);
            return;
        }
        // A computed name. Nothing static to resolve, so everything stays
        // reflectable — the case the registry exists for.
        $this->all = true;
    }

    /** An OBJECT operand: its class, and — since the value may hold any
     *  subclass at runtime — every descendant of it. */
    private function fromReceiver(Node $a): void
    {
        $cls = $a->type->class ?? '';
        if ($cls === '') { $this->all = true; return; }
        $this->names[\ltrim($cls, '\\')] = true;
        $this->descendants = true;
    }

    /** Set when a receiver's runtime class may be a subclass of its static
     *  type, so {@see close} must pull descendants too. */
    private bool $descendants = false;

    /**
     * Grow the root set to what reflection can actually reach: ancestors
     * (getParentClass / isSubclassOf walk them by name), and descendants of any
     * object-typed root (the value may hold a subclass).
     */
    private function close(Module $module): void
    {
        foreach ($module->classes as $name => $cd) {
            if (!isset($this->names[$name])) { continue; }
            $p = $cd->parent;
            while ($p !== '' && isset($module->classes[$p])) {
                if (isset($this->names[$p])) { break; }
                $this->names[$p] = true;
                $p = $module->classes[$p]->parent;
            }
        }
        // `getInterfaces()` builds a ReflectionClass for each interface BY NAME,
        // so a reflected class drags its interfaces in, and the ones they extend.
        // An interface has no ClassDef, only a name (and its ancestors in
        // Module::$interfaceAncestors), which is all its registry entry needs.
        foreach ($module->classes as $name => $cd) {
            if (!isset($this->names[$name])) { continue; }
            foreach ($cd->interfaces as $iface) {
                $iface = \ltrim($iface, '\\');
                $this->names[$iface] = true;
                foreach ($module->interfaceAncestors[$iface] ?? [] as $anc) {
                    $this->names[\ltrim($anc, '\\')] = true;
                }
            }
        }
        // `getTraits()` likewise builds a ReflectionClass per trait by name.
        foreach ($module->classes as $name => $cd) {
            if (!isset($this->names[$name])) { continue; }
            foreach ($module->classTraitNames[$name] ?? [] as $tn) {
                $this->names[$tn] = true;
            }
        }
        if (!$this->descendants) { return; }
        // A root reached through an object: any subclass could be the runtime
        // class, so each needs its own block. Repeat until nothing new appears —
        // a descendant's own ancestry is already covered above.
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($module->classes as $name => $cd) {
                if (isset($this->names[$name])) { continue; }
                $p = $cd->parent;
                while ($p !== '') {
                    if (isset($this->names[$p])) {
                        $this->names[$name] = true;
                        $changed = true;
                        break;
                    }
                    $pc = $module->classes[$p] ?? null;
                    if ($pc === null) { break; }
                    $p = $pc->parent;
                }
            }
        }
    }
}
