<?php

namespace Compile\Mir\Passes;

use Compile\Mir\ClassDef;
use Compile\Mir\MethodMeta;

/**
 * Reflection Ф2 — synthesizes an invoke TRAMPOLINE per (class, method) and per
 * class constructor, as ordinary PHP source lowered through the normal pipeline.
 *
 * Why source, not hand-emitted LLVM: a trampoline must reuse the WHOLE method
 * call path — the class_id virtual-dispatch switch, per-param coercion
 * (`unboxCellArg` / `taggedParams` / `refParams`), default padding, LSB and
 * Monomorphize. Re-implementing that at emit time is ~150 lines of subtlety;
 * lowering a `return $t->m($a[0], $a[1]);` gets it for free.
 *
 * ABI (uniform across every trampoline, so ONE indirect-call signature works):
 *   __mc_rtramp_<C>__<m>(i64 recv, ptr args) -> i64 cell
 * The first param is the object for an instance method (an untagged pointer,
 * declared `\C $t`) and is IGNORED for a static method / constructor (declared
 * `int $t`). The second is the boxed `mixed[]` argument array. The body reads a
 * legal-arity arm per `count($args)`, so normal lowering fills each arm's
 * defaults. A variadic callee gets one `...$a` spread instead of arms.
 *
 * Keyed by the DECLARING class: `Dog` inheriting `Animal::feed` reuses
 * `__mc_rtramp_Animal__feed` (its `$t->feed()` still dispatches virtually to
 * Dog's body). One trampoline per declared method, not per inheritor.
 *
 * NOT invokable (no trampoline; the rmeta row's tramp stays null): abstract and
 * interface methods. A by-ref parameter binds the boxed array's element: a REF
 * cell in `$a` (`invokeArgs($o, [&$x])`) writes through, a plain value is a
 * throwaway the callee's write is discarded on, as php's.
 */
final class TrampolineSynth
{
    /**
     * Forces the args param to `vec[cell]` so `$a[$i]` reads a tagged cell that
     * `$t->m(...)` unboxes to the method's concrete param type. Load-bearing: a
     * trampoline has NO direct MIR call site (only the indirect `__mc_refl_invoke`
     * builtin), so neither InferScans nor Monomorphize can reconcile the arg repr
     * the prelude passes with a body-usage guess — the param must be pinned to the
     * universal boxed repr, and the prelude must pass a boxed array.
     */
    /** The module spreads a string-keyed array into a call ({@see \Compile\Mir\Module::$namedSpread}). */
    public static bool $bindByName = false;

    /** Reflection is linked: a constructor also gets the instance-style trampoline. */
    public static bool $ctorCall = false;

    /** Reflection is linked: a method with a by-ref parameter gets a trampoline too. Without reflection only
     *  {@see invokable} ones do — the dynamic-method table dispatches no other, and a dead trampoline's
     *  `$a[0]` argument still counted as a call site of the method's parameters. */
    public static bool $byRefMethods = false;

    /** The class registry already synthesized every constructor trampoline ({@see ctorSourceFor}): {@see sourceFor} skips them. */
    public static bool $noCtor = false;

    /** @var array<string, bool> names of the synthesized parameter-default factories (`__mc_pdef_*`) */
    public static array $defaultFactories = [];
    /** @var array<string, bool> lower-cased `class::method` whose body counts its arguments ({@see \Parser\Ast\MethodDecl::$countsArgs}) */
    public static array $countsArgs = [];

    /** The symbol suffix of a constructor's instance-style trampoline ({@see sourceFor}). */
    public const CTOR_CALL = '__construct_call';

    private const ARGS_HINT = "/** @param mixed[] \$a */\n";

    /**
     * The backslash-free symbol base shared by the synthesized FunctionDef name
     * and the emitter's rmeta reference ({@see
     * \Compile\Mir\Passes\EmitLlvmRuntime::methodTrampField}) — a PHP function
     * name cannot contain `\` (it would read as a namespace), so the class part
     * is flattened here identically on both sides.
     */
    public static function symBase(string $class, string $method): string
    {
        $c = \Compile\SymbolName::ident($class);
        return '__mc_rtramp_' . $c . '__' . $method;
    }

    /** Uniform erased fallback for `__call(string $name, array $arguments)`. */
    public static function magicSymBase(string $class): string
    {
        $c = \Compile\SymbolName::ident($class);
        return '__mc_rmagic_' . $c;
    }

    /** Only the canonical two-parameter __call shape is safe to forward. */
    public static function magicInvokable(MethodMeta $mm): bool
    {
        if ($mm->isAbstract || $mm->isStatic || \count($mm->params) !== 2) { return false; }
        foreach ($mm->params as $p) {
            if ($p->byRef || $p->variadic) { return false; }
        }
        return true;
    }

    /**
     * True for any reflection-synthesized function whose `mixed` return shares
     * the trampoline's uniform cell-return ABI — a scalar slot must box on
     * return (else a caller reading it as a cell decodes garbage), and
     * NarrowReturns must not strip the box (these have no direct MIR caller).
     * The invoke trampolines plus {@see ReflectSynth}'s accessors / factories.
     */
    public static function isSynthReturn(string $name): bool
    {
        return \str_contains($name, '__mc_rtramp_')
            || \str_contains($name, '__mc_rmagic_')
            || \str_contains($name, '__mc_static_callable')
            || \str_contains($name, '__mc_fntramp_')
            || \str_contains($name, '__mc_pget_')
            || \str_contains($name, '__mc_pset_')
            || \str_contains($name, '__mc_prraw_')
            || \str_contains($name, '__mc_attr_args_')
            || \str_contains($name, '__mc_attr_new_')
            || \str_contains($name, '__mc_consts_')
            || \str_contains($name, '__mc_cfile_')
            || \str_contains($name, '__mc_cdoc_')
            || \str_contains($name, '__mc_enum_cases_');
    }

    /** The free-function invoke-trampoline symbol (Ф5, ReflectionFunction).
     *  Backslash-free, matched on the synthesis + emission sides. */
    public static function fnTrampBase(string $fn): string
    {
        return '__mc_fntramp_' . \Compile\SymbolName::ident($fn);
    }

    /**
     * A free function's invoke trampoline — the static-method shape with the
     * receiver ignored: `__mc_fntramp_<f>(int $t, array $a): mixed { return
     * \f($a[0], …); }`. Arms from required..total so lowering fills defaults.
     */
    public static function functionTramp(string $fn, int $req, int $tot, bool $void, bool $variadic = false): string
    {
        $fqn = '\\' . \ltrim($fn, '\\');
        $mk = fn (string $args): string => $fqn . '(' . $args . ')';
        $body = $variadic ? self::spreadBody($mk, $void) : self::arms($req, $tot, $mk, $void);
        return self::ARGS_HINT . 'function ' . self::fnTrampBase($fn)
             . "(int \$t, array \$a): mixed {\n" . $body . "}\n";
    }

    /** True when a method can carry a reflection invoke trampoline (by-ref params included). */
    public static function reflectable(MethodMeta $mm): bool
    {
        return !$mm->isAbstract;
    }

    /**
     * True when the DYNAMIC-dispatch tables may call a method through its
     * trampoline: a by-ref parameter must reach the inline dispatcher, which
     * writes back to the caller's variable.
     */
    public static function invokable(MethodMeta $mm): bool
    {
        if ($mm->isAbstract) { return false; }
        foreach ($mm->params as $p) {
            if ($p->byRef) { return false; }
        }
        return true;
    }

    /** The class registry's trampoline of class `$cls`: its constructor only ('' for a struct or an abstract class). */
    public static function ctorSourceFor(ClassDef $cls): string
    {
        return $cls->isStruct || $cls->isAbstract ? '' : self::ctorTramp($cls->name, $cls->methodMeta['__construct'] ?? null);
    }

    /**
     * PHP source (no `<?php`) for every trampoline this class contributes: its
     * constructor (unless abstract) plus its OWN invokable methods. '' when it
     * contributes none.
     */
    public static function sourceFor(ClassDef $cls): string
    {
        if ($cls->isStruct) { return ''; }
        // A prelude class (ArrayObject, DateTime, SplStack…) is built by name through
        // ReflectionClass::newInstance*, so it gets its constructor trampoline; its
        // methods stay un-reflected.
        if ($cls->isPreludeClass) {
            return $cls->isAbstract || self::$noCtor ? '' : self::ctorTramp($cls->name, $cls->methodMeta['__construct'] ?? null);
        }
        $out = '';
        if (!$cls->isAbstract && !self::$noCtor) {
            $ctor = $cls->methodMeta['__construct'] ?? null;
            $out .= self::ctorTramp($cls->name, $ctor);
        }
        $magic = $cls->methodMeta['__call'] ?? null;
        if ($magic !== null && ($magic->declaringClass === '' || $magic->declaringClass === $cls->name)
            && self::magicInvokable($magic)) {
            $out .= self::magicTramp($cls->name);
        }
        // `ReflectionMethod::invoke` of `__construct` runs the body on an EXISTING object; the
        // constructor trampoline above builds a new one.
        $ctorMeta = $cls->methodMeta['__construct'] ?? null;
        if (self::$ctorCall && $ctorMeta !== null && ($ctorMeta->declaringClass === '' || $ctorMeta->declaringClass === $cls->name)
            && self::reflectable($ctorMeta)) {
            $out .= self::methodTramp($cls->name, '__construct', $ctorMeta, self::CTOR_CALL);
        }
        foreach ($cls->methodMeta as $mn => $mm) {
            if ($mn === '__construct' || $mn === '__call') { continue; }
            $decl = $mm->declaringClass !== '' ? $mm->declaringClass : $cls->name;
            if ($decl !== $cls->name) { continue; }   // emitted by the declaring class
            if (!(self::$byRefMethods ? self::reflectable($mm) : self::invokable($mm))) { continue; }
            $out .= self::methodTramp($cls->name, $mn, $mm);
        }
        return $out;
    }

    /** `__call(name, args)` with the same erased receiver ABI plus the name. */
    private static function magicTramp(string $class): string
    {
        $fqn = '\\' . \ltrim($class, '\\');
        $name = self::magicSymBase($class);
        return self::ARGS_HINT . 'function ' . $name . '(' . $fqn
             . " \$t, string \$name, array \$a): mixed { return \$t->__call(\$name, \$a); }\n";
    }

    /**
     * One reusable slow path for erased `$o->$name(...$args)` calls that the
     * method table could not answer. Every user class owns a table row (and a
     * trampoline) for each safe name, so only objects WITHOUT a table — prelude
     * and struct classes — can reach here: one `instanceof`-guarded, monomorphic
     * arm per (such class, safe method) instead of an erased dispatch over every
     * class of the program, whose per-candidate argument unpacking made this one
     * function 160k IR lines.
     *
     * @param array<string, true>     $methods   safe names, keyed by method name
     * @param array<string, string[]> $tableless class name => its method names
     */
    public static function spreadFallbackSource(array $methods, array $tableless = []): string
    {
        // A tree over the names, and each (class, method) call its own function: a chain
        // with every spread call inline was 104K IR lines of one function in Laravel.
        $fns = '';
        /** @var array<string, string> $byName method => its instanceof chain */
        $byName = [];
        $n = 0;
        foreach ($tableless as $class => $names) {
            foreach ($names as $method) {
                if (!isset($methods[$method]) || $method === '' || $method === '__construct' || $method === '__call') { continue; }
                $cls = '\\' . \ltrim($class, '\\');
                $arm = '__mc_dsf_arm_' . \substr(\sha1(\strtolower($class . '::' . $method)), 0, 12);
                $n = $n + 1;
                $fns .= self::ARGS_HINT . 'function ' . $arm . '(' . $cls . ' $o, array $a): mixed { return $o->' . $method . "(...\$a); }\n";
                if (!isset($byName[$method])) { $byName[$method] = ''; }
                $byName[$method] .= 'if ($o instanceof ' . $cls . ') { return ' . $arm . '($o, $a); } ';
            }
        }
        $out = $fns . self::ARGS_HINT . "function __mc_dyn_spread_fallback(object \$o, string \$name, array \$a): mixed {\n";
        return $out . self::nameTree('$name', $byName) . "  return null;\n}\n";
    }

    /**
     * `['C', 'm'](...$a)` — a STATIC callable array reached through an erased
     * invoke ({@see EmitLlvmCalls::emitErasedInvoke}): one arm per public static
     * method some callable-array literal names, matched case-insensitively.
     *
     * @param array<int, array{0: string, 1: string, 2: bool}> $arms [class, method, void]
     */
    public static function staticCallableSource(array $arms): string
    {
        // One small function per arm, and the dispatcher only compares names: a program with a
        // dynamic `$c::$m()` gets an arm for EVERY static method (symfony/laravel: ~9 000), and
        // inlining each arm's argument unpacking made this one function 900k IR lines and ~10k
        // allocas, which clang optimises super-linearly. Grouped by class, and each level a balanced
        // tree of comparisons ({@see nameTree}): a chain compared the name against every class on
        // every call, ~10% of a Laravel request (Carbon's `Date::` calls go through here).
        $fns = "function __mc_static_callable_box(mixed \$v): mixed { return \$v; }\n";
        /** @var array<string, array<string, string>> $byClass lower-case class → lower-case method → its call */
        $byClass = [];
        $n = 0;
        foreach ($arms as $arm) {
            $fqn = '\\' . \ltrim($arm[0], '\\');
            // `Closure::fromCallable` is a compiler intrinsic, not a declared method.
            $call = \strtolower($fqn . '::' . $arm[1]) === '\\closure::fromcallable'
                ? '\\Closure::fromCallable($a[0])' : $fqn . '::' . $arm[1] . '(...$a)';
            $name = '__mc_static_callable_arm_' . \substr(\sha1(\strtolower($fqn . '::' . $arm[1])), 0, 12);
            $n = $n + 1;
            // Through `__mc_static_callable_box`: a function with a direct caller has its `mixed` return
            // narrowed to the body's scalar, while the trampoline ABI still boxes it — the value must
            // already be a cell for the two to agree.
            $fns .= self::ARGS_HINT . 'function ' . $name . "(array \$a): mixed { "
                  . ($arm[2] ? $call . '; return __mc_static_callable_box(null);' : 'return __mc_static_callable_box(' . $call . ');') . " }\n";
            $lc = \strtolower(\ltrim($arm[0], '\\'));
            $lm = \strtolower($arm[1]);
            if (!isset($byClass[$lc])) { $byClass[$lc] = []; }
            if (!isset($byClass[$lc][$lm])) { $byClass[$lc][$lm] = 'return ' . $name . '($a);'; }
        }
        $out = $fns . self::ARGS_HINT . "function __mc_static_callable(string \$c, string \$m, array \$a): mixed {\n"
             . "  \$lc = \\strtolower(\\ltrim(\$c, '\\\\'));\n  \$lm = \\strtolower(\$m);\n";
        // A subclass the program names but no arm covers runs its parent's method.
        $miss = "  \$p = \\get_parent_class(\$c);\n  if (\$p !== false) { return __mc_static_callable(\$p, \$m, \$a); }\n"
              . "  throw new \\Error('Call to undefined method ' . \\ltrim(\$c, '\\\\') . '::' . \$m . '()');\n}\n";
        // Each class's method tree is its own function: one tree over all ~9 000 arms was
        // 308K IR lines of one function in a Laravel build.
        /** @var array<string, string> $classBodies */
        $classBodies = [];
        $k = 0;
        foreach ($byClass as $lc => $methods) {
            $cf = '__mc_static_callable_cls_' . (string)$k;
            $k = $k + 1;
            $out = self::ARGS_HINT . 'function ' . $cf . "(string \$c, string \$m, string \$lm, array \$a): mixed {\n"
                 . self::nameTree('$lm', $methods) . $miss . $out;
            $classBodies[(string)$lc] = 'return ' . $cf . '($c, $m, $lm, $a);';
        }
        $out .= self::nameTree('$lc', $classBodies);
        return $out . $miss;
    }

    /**
     * `$var` against sorted names as a balanced tree of `strcmp`s, each leaf `$var === name` running
     * its body. A body that does not return falls out past the tree, like the chain it replaces.
     *
     * @param array<string, string> $bodies name => PHP statements
     */
    private static function nameTree(string $var, array $bodies): string
    {
        /** @var string[] $names */
        $names = [];
        foreach ($bodies as $name => $unused) { $names[] = (string)$name; }
        \usort($names, fn (string $x, string $y): int => \strcmp($x, $y));
        return self::nameTreeRange($var, $names, 0, \count($names), $bodies);
    }

    /**
     * @param string[]              $names
     * @param array<string, string> $bodies
     */
    private static function nameTreeRange(string $var, array $names, int $lo, int $hi, array $bodies): string
    {
        if ($hi - $lo <= 2) {
            $out = '';
            for ($i = $lo; $i < $hi; $i = $i + 1) {
                $out .= 'if (' . $var . ' === ' . \var_export($names[$i], true) . ') { ' . $bodies[$names[$i]] . " }\n";
            }
            return $out;
        }
        $mid = $lo + (int)(($hi - $lo) / 2);
        return 'if (\\strcmp(' . $var . ', ' . \var_export($names[$mid], true) . ") < 0) {\n"
            . self::nameTreeRange($var, $names, $lo, $mid, $bodies) . "} else {\n"
            . self::nameTreeRange($var, $names, $mid, $hi, $bodies) . "}\n";
    }

    /**
     * php's Error for a dynamic `$o->$name()` that resolves to nothing the
     * call site may run: `$kind` -1 = no such method, 1 = protected, 2 =
     * private (MemoryAbi::DYN_METHOD_VIS_*); `$scope` '' = global scope. Called
     * from `__mc_dyn_method_dispatch` after the class's `__call` was not there.
     */
    public static function dynMethodErrorSource(): string
    {
        return "function __mc_dyn_method_error(object \$o, string \$name, int \$kind, string \$decl, string \$scope): mixed {\n"
            . "  if (\$kind < 0) { throw new \\Error('Call to undefined method ' . \\get_class(\$o) . '::' . \$name . '()'); }\n"
            . "  \$v = \$kind === 2 ? 'private' : 'protected';\n"
            . "  throw new \\Error('Call to ' . \$v . ' method ' . \$decl . '::' . \$name . '() from '\n"
            . "      . (\$scope === '' ? 'global scope' : 'scope ' . \$scope));\n"
            . "}\n";
    }

    /** The one function every trampoline's arity guard calls. */
    public const TOO_FEW = '__mc_tramp_too_few';

    /**
     * php's ArgumentCountError for a trampoline handed fewer arguments than the method requires —
     * one shared body: built inline, the error object and its message were ~75 IR lines in every
     * trampoline with a required parameter (a fifth of all trampoline IR on a Symfony app).
     */
    public static function tooFewSource(): string
    {
        return 'function ' . self::TOO_FEW . "(int \$n, int \$req): void {\n"
            . "  throw new \\ArgumentCountError('Too few arguments: ' . \$n . ' passed and at least ' . \$req . ' expected');\n}\n";
    }

    /** `new \\C(args)` — recv ignored. Arms from the ctor's required..total. */
    private static function ctorTramp(string $class, ?MethodMeta $ctor): string
    {
        $fqn = '\\' . \ltrim($class, '\\');
        $req = $ctor === null ? 0 : $ctor->requiredParams();
        $tot = $ctor === null ? 0 : \count($ctor->params);
        $name = self::symBase($class, '__construct');
        $mk = fn (string $args): string => 'new ' . $fqn . '(' . $args . ')';
        $decl = $ctor === null || $ctor->declaringClass === '' ? $class : $ctor->declaringClass;
        $defaults = $ctor === null ? null : self::singleCallDefaults($decl, '__construct', $ctor);
        $body = self::$bindByName ? self::spreadBody($mk, false) : self::arms($req, $tot, $mk, false, $defaults);
        return self::ARGS_HINT . 'function ' . $name . "(int \$t, array \$a): mixed {\n" . $body . "}\n";
    }

    /** `$t->m(args)` (instance) or `\C::m(args)` (static). */
    private static function methodTramp(string $class, string $method, MethodMeta $mm, string $symMethod = ''): string
    {
        $fqn = '\\' . \ltrim($class, '\\');
        $req = $mm->requiredParams();
        $tot = \count($mm->params);
        $void = \strtolower($mm->returnType) === 'void';
        if ($mm->isStatic) {
            $recv = 'int $t';
            $mk = fn (string $args): string => $fqn . '::' . $method . '(' . $args . ')';
        } else {
            $recv = $fqn . ' $t';
            $mk = fn (string $args): string => '$t->' . $method . '(' . $args . ')';
        }
        $name = self::symBase($class, $symMethod !== '' ? $symMethod : $method);
        $variadic = $tot > 0 && $mm->params[$tot - 1]->variadic;
        $defaults = self::singleCallDefaults($class, $method, $mm);
        // a method that counts its arguments takes the pack as one spread: the call pushes the count and the surplus
        $counts = isset(self::$countsArgs[\strtolower(\ltrim($class, '\\') . '::' . $method)]);
        $body = ($variadic || $counts || self::$bindByName) ? self::spreadBody($mk, $void) : self::arms($req, $tot, $mk, $void, $defaults);
        return self::ARGS_HINT . 'function ' . $name . '(' . $recv . ", array \$a): mixed {\n" . $body . "}\n";
    }

    /** A variadic callee takes the whole pack as one spread: the emitter splits it into the
     *  fixed params and the variadic vec against the signature (and checks the arity). */
    private static function spreadBody(callable $mk, bool $void): string
    {
        $call = $mk('...$a');
        return $void ? ('  ' . $call . "; return null;\n") : ('  return ' . $call . ";\n");
    }

    /**
     * One arm per legal arity R..T, each a literal-arity call so lowering fills
     * that arm's defaults. `$mk(argsExpr)` builds the call expression from a
     * comma list `$a[0], $a[1], …`. A void call returns null (an undefined i64
     * result otherwise). When R==T there is a single tail call, no count().
     *
     * With `$defaults` (one default-factory name per optional position R..T-1)
     * there is ONE call instead: a missing argument is that parameter's
     * `__mc_pdef_*` factory value, so each argument is read and coerced once,
     * not once per arm. Passing a default explicitly is what an omitted argument
     * means, for every callee that does not count its arguments.
     *
     * @param string[]|null $defaults
     */
    private static function arms(int $req, int $tot, callable $mk, bool $void, ?array $defaults = null): string
    {
        $stmt = function (string $call) use ($void): string {
            return $void ? ('  ' . $call . "; return null;\n") : ('  return ' . $call . ";\n");
        };
        $argsUpTo = function (int $k): string {
            $parts = [];
            for ($i = 0; $i < $k; $i = $i + 1) { $parts[] = '$a[' . (string)$i . ']'; }
            return \implode(', ', $parts);
        };
        // One count: the guard and the optional arms read the same $n.
        $count = "  \$n = count(\$a);\n";
        $guard = $req > 0
            ? $count . '  if ($n < ' . (string)$req . ') { \\' . self::TOO_FEW . '($n, ' . (string)$req . "); }\n"
            : '';
        if ($req >= $tot) {
            return $guard . $stmt($mk($argsUpTo($tot)));
        }
        $out = $req > 0 ? $guard : $count;
        if ($defaults !== null) {
            $parts = [];
            for ($i = 0; $i < $req; $i = $i + 1) { $parts[] = '$a[' . (string)$i . ']'; }
            for ($k = $req; $k < $tot; $k = $k + 1) {
                $parts[] = '($n > ' . (string)$k . ' ? $a[' . (string)$k . '] : \\' . $defaults[$k - $req] . '())';
            }
            return $out . $stmt($mk(\implode(', ', $parts)));
        }
        for ($k = $req; $k < $tot; $k = $k + 1) {
            $out .= '  if ($n <= ' . (string)$k . ") {\n  " . $stmt($mk($argsUpTo($k))) . "  }\n";
        }
        $out .= $stmt($mk($argsUpTo($tot)));
        return $out;
    }

    /**
     * The default factories a single-call trampoline for `$declClass::$method` may use for its
     * optional parameters, or null when it must keep its per-arity arms: a by-reference parameter
     * (a ternary hands it a temporary, not the element), a method that counts its arguments
     * (`func_get_args`), or a default without a synthesized factory.
     *
     * @return string[]|null
     */
    private static function singleCallDefaults(string $declClass, string $method, MethodMeta $mm): ?array
    {
        if (isset(self::$countsArgs[\strtolower(\ltrim($declClass, '\\') . '::' . $method)])) { return null; }
        $req = $mm->requiredParams();
        $out = [];
        foreach ($mm->params as $pi => $p) {
            if ($p->byRef) { return null; }
            if ($pi < $req) { continue; }
            $f = ReflectSynth::paramDefaultFn($declClass, $method, (int)$pi);
            if (!isset(self::$defaultFactories[$f])) { return null; }
            $out[] = $f;
        }
        return $out;
    }
}
