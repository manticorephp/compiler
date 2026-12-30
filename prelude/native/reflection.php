<?php

// Native-backend runtime in PHP: the name lookups of the reflection builtins over the static records
// (Compile\Native\ReflData). A call to `__mc_refl_find` & co. is routed here (Lower::ROUTES).

// Typing stubs of builtins the native backend lowers itself (LowerRefl::REFL_NAT): the lower-cased names of the
// registries, the free-function registry, a word / string at an address.
function __nat_refl_lcname(int $i): string { return (string)$i; }
function __nat_refl_fn_n(): int { return 0; }
function __nat_refl_fn_slot(int $i): int { return $i; }
function __nat_refl_fn_lcname(int $i): string { return (string)$i; }
function __nat_refl_word(int $h, int $off): int { return $h + $off; }
function __nat_refl_str(int $h, int $off): string { return (string)($h + $off); }

/** A class / interface / trait / enum record by name (case-insensitive), 0 when the program has none. */
function __nat_refl_find(string $name): int
{
    /** @var array<string, int> $memo found records only */
    static $memo = [];
    /** @var array<string, string> $missed lowercased names the registry lacks: it is fixed, only an alias can add one */
    static $missed = [];
    $hit = $memo[$name] ?? 0;
    if ($hit !== 0) {
        return $hit;
    }
    if (isset($missed[$name])) {
        return __NatAlias::$m[$missed[$name]] ?? 0;
    }
    $l = strtolower(ltrim($name, '\\'));
    $n = __mc_refl_cap();
    $h = 0;
    for ($i = 0; $i < $n; $i++) {
        if (__nat_refl_lcname($i) === $l) {
            $h = __mc_refl_slot($i);
            break;
        }
    }
    // ponytail: dropped whole past 4096 names, as in callables.php
    if ($h === 0) {
        if (count($missed) >= 4096) {
            $missed = [];
        }
        $missed[$name] = $l;
        return __NatAlias::$m[$l] ?? 0;
    }
    if (count($memo) >= 4096) {
        $memo = [];
    }
    $memo[$name] = $h;
    return $h;
}

/** The names `class_alias()` registered (lower-cased) → the target's record. */
final class __NatAlias
{
    /** @var array<string, int> */
    public static array $m = [];

    /**
     * __nat_is_a_str answers, 1 yes / 2 no, by strictness, subject and target as spelled. The class set is fixed,
     * so only a new alias can change one.
     * @var array<int, array<string, array<string, int>>>
     */
    public static array $isa = [];
}

/** class_alias(): a second name every registry lookup answers for an existing class (a closed world mints none). */
function __nat_class_alias(string $class, string $alias, bool $autoload = true): bool
{
    $h = __nat_refl_find(ltrim($class, '\\'));
    if ($h === 0 || __nat_refl_find(ltrim($alias, '\\')) !== 0) {
        return false;
    }
    __NatAlias::$m[strtolower(ltrim($alias, '\\'))] = $h;
    __NatAlias::$isa = [];
    return true;
}

/** A free function's row by name (case-insensitive), 0 when none. */
function __nat_refl_fn_find(string $name): int
{
    $l = strtolower(ltrim($name, '\\'));
    $n = __nat_refl_fn_n();
    for ($i = 0; $i < $n; $i++) {
        if (__nat_refl_fn_lcname($i) === $l) {
            return __nat_refl_fn_slot($i);
        }
    }
    return 0;
}

/** The parent class's record, 0 without one. */
function __nat_refl_parent(int $h): int
{
    if (__nat_refl_word($h, 24) === 0) {
        return 0;
    }
    return __nat_refl_find(__nat_refl_str($h, 24));
}

/** A row of a record's table (`$props`: the property table) by exact name, 0 when absent. */
function __nat_refl_row(int $h, string $name, bool $props): int
{
    if ($h === 0) {
        return 0;
    }
    $n = $props ? __mc_refl_nprops($h) : __mc_refl_nmethods($h);
    $b = $props ? __mc_refl_props_base($h) : __mc_refl_methods_base($h);
    for ($i = 0; $i < $n; $i++) {
        if (__mc_refl_row_name($b, $i) === $name) {
            return __mc_refl_row_at($b, $i);
        }
    }
    return 0;
}

function __nat_refl_mrow(int $h, string $name): int
{
    return __nat_refl_row($h, $name, false);
}

function __nat_refl_prow(int $h, string $name): int
{
    return __nat_refl_row($h, $name, true);
}

/** A member's flags + 1 (methods when `$want` is not 0, else properties), 0 when absent. */
function __nat_refl_member(int $h, string $name, int $want): int
{
    $r = __nat_refl_row($h, $name, $want === 0);
    return $r === 0 ? 0 : __mc_refl_row_flags($r) + 1;
}

/** A method's invoke trampoline, 0 when absent or not invokable. */
function __nat_refl_tramp(int $h, string $name): int
{
    $r = __nat_refl_row($h, $name, false);
    return $r === 0 ? 0 : __mc_refl_row_tramp($r);
}

/**
 * class_exists / enum_exists / interface_exists / trait_exists of a runtime name over the registry ($kind 0 class,
 * 1 enum, 2 interface, 3 trait): an enum is a class, an interface or a trait is not.
 */
function __nat_class_exists(string $name, int $kind): bool
{
    $h = __nat_refl_find(ltrim($name, '\\'));
    if ($h === 0) {
        $l = strtolower(ltrim($name, '\\'));
        return $kind === 0 && ($l === 'closure' || $l === 'generator');
    }
    $f = __mc_refl_flags($h);
    if ($kind === 1) {
        return ($f & 8) !== 0;
    }
    if ($kind === 2) {
        return ($f & 4) !== 0;
    }
    if ($kind === 3) {
        return ($f & 16) !== 0;
    }
    return ($f & 20) === 0;
}

/** is_a / is_subclass_of of a class-name subject ($strict: not the class itself), over the registry. */
function __nat_is_a_str(string $c, string $t, bool $strict): bool
{
    $k = $strict ? 1 : 0;
    $hit = __NatAlias::$isa[$k][$c][$t] ?? 0;
    if ($hit !== 0) {
        return $hit === 1;
    }
    $h = __nat_refl_find(ltrim($c, '\\'));
    if ($h === 0) {
        return false;
    }
    $yes = __nat_is_a_walk($h, $t, $strict);
    // ponytail: targets past 256 per subject are walked each time, not cached
    if (count(__NatAlias::$isa[$k][$c] ?? []) < 256) {
        __NatAlias::$isa[$k][$c][$t] = $yes ? 1 : 2;
    }
    return $yes;
}

/** The walk behind __nat_is_a_str, from record `$h` up the parent chain; `$t` may be an alias. */
function __nat_is_a_walk(int $h, string $t, bool $strict): bool
{
    $lt = strtolower(ltrim($t, '\\'));
    $alias = __NatAlias::$m[$lt] ?? 0;
    if ($alias !== 0) {
        $lt = strtolower(__mc_refl_name($alias));
    }
    $first = true;
    while ($h !== 0) {
        if (!($strict && $first) && strtolower(__mc_refl_name($h)) === $lt) {
            return true;
        }
        $first = false;
        $fn = __mc_refl_ifaces_fn($h);
        if ($fn !== 0) {
            foreach (__mc_refl_call0($fn) as $i) {
                if (strtolower((string)$i) === $lt) {
                    return true;
                }
            }
        }
        $h = __nat_refl_parent($h);
    }
    return false;
}

/** function_exists over the reflection registry (a program without callable tables). */
function __nat_refl_fn_exists(string $name): bool
{
    return __nat_refl_fn_find($name) !== 0;
}

/**
 * `new $name(...$args)` (Lower::newDyn): the class by name over the registry, php's Errors for no class / an interface,
 * trait, enum or abstract class / a constructor `$scope` (the site's class, '' at the top level) may not call, then the
 * constructor trampoline (the arguments coerced as a call to it). An object `$name` instantiates its class. `$ic`: the
 * site's cache (Lower::newDynIc, `new $c()` of no arguments), filled for name address `$k0` once the class is instantiable
 * from any scope.
 * @param mixed[] $args
 */
function __nat_new_dyn(mixed $name, array $args, string $scope, int $ic = 0, int $k0 = 0): object
{
    /** @var array<int, int> $ready record → constructor row (0: none) of a class instantiable from any scope */
    static $ready = [];
    if (is_object($name)) {
        $name = get_class($name);
    } elseif (!is_string($name)) {
        throw new Error('Class name must be a valid object or a string');
    }
    $h = __nat_refl_find($name);
    if ($h === 0) {
        throw new Error('Class "' . $name . '" not found');
    }
    $r = $ready[$h] ?? -1;
    if ($r >= 0) {
        if ($k0 !== 0) {
            __nat_ic_put($ic, $k0, 0, __mc_refl_ctor($h), 1, $name);
        }
        return __mc_refl_invoke(__mc_refl_ctor($h), 0, __nat_bind_named($r, $args, $h));
    }
    $f = __mc_refl_flags($h);
    $cn = __mc_refl_name($h);
    if (($f & 4) !== 0) {
        throw new Error('Cannot instantiate interface ' . $cn);
    }
    if (($f & 16) !== 0) {
        throw new Error('Cannot instantiate trait ' . $cn);
    }
    if (($f & 8) !== 0) {
        throw new Error('Cannot instantiate enum ' . $cn);
    }
    if (($f & 2) !== 0) {
        throw new Error('Cannot instantiate abstract class ' . $cn);
    }
    $r = __nat_refl_mrow($h, '__construct');
    if ($r !== 0 && (__mc_refl_row_flags($r) & 3) !== 0) {
        $decl = __mc_refl_row_declclass($r);
        $priv = (__mc_refl_row_flags($r) & 3) === 2;
        $ok = $scope !== '' && ($priv ? strcasecmp($scope, $decl) === 0 : (__nat_is_a_str($scope, $decl, false) || __nat_is_a_str($decl, $scope, false)));
        if (!$ok) {
            throw new Error('Call to ' . ($priv ? 'private ' : 'protected ') . $decl . '::__construct() from ' . ($scope === '' ? 'global scope' : 'scope ' . $scope));
        }
    }
    $t = __mc_refl_ctor($h);
    if ($t === 0) {
        throw new Error('Cannot instantiate ' . $cn);
    }
    $public = $r === 0 || (__mc_refl_row_flags($r) & 3) === 0;
    if ($r === 0) {
        for ($p = __nat_refl_parent($h); $p !== 0 && $r === 0; $p = __nat_refl_parent($p)) {
            $r = __nat_refl_mrow($p, '__construct');
        }
    }
    if ($public) {
        // the registry is fixed: the next `new` of this class skips the checks and the row search
        $ready[$h] = $r;
        if ($k0 !== 0) {
            __nat_ic_put($ic, $k0, 0, $t, 1, $name);
        }
    }
    return __mc_refl_invoke($t, 0, __nat_bind_named($r, $args, $h));
}

/**
 * Arguments `$args` (integer keys positional, string keys named) bound to the parameters of method row `$r` in
 * order, php's way: a named argument takes its parameter's slot, a skipped parameter its default (an Error naming it
 * when it has none), a name no parameter has is an Error. `$h`: the class record, named in the messages.
 * @param mixed[] $args
 * @return mixed[]
 */
function __nat_bind_named(int $r, array $args, int $h): array
{
    $named = false;
    foreach ($args as $k => $_) {
        if (is_string($k)) {
            $named = true;
        }
    }
    if (!$named) {
        return $args;
    }
    $cn = __mc_refl_name($h);
    $base = $r === 0 ? 0 : __mc_refl_row_params($r);
    $n = $r === 0 ? 0 : __mc_refl_row_nparams($r);
    /** @var mixed[] $pos */
    $pos = [];
    /** @var array<int, bool> $set */
    $set = [];
    foreach ($args as $k => $v) {
        if (is_int($k)) {
            $set[count($pos)] = true;
            $pos[] = $v;
            continue;
        }
        $i = -1;
        for ($j = 0; $j < $n; $j++) {
            if (__mc_refl_param_name($base, $j) === (string)$k) {
                $i = $j;
                break;
            }
        }
        if ($i < 0 || (__mc_refl_param_flags($base, $i) & 4) !== 0) {
            if ($n > 0 && (__mc_refl_param_flags($base, $n - 1) & 4) !== 0) {
                // ponytail: a variadic constructor collecting named extras needs keyed variadic binding in the trampoline
                throw new Error('Named arguments collected by a variadic parameter through `new $c(...)` are not supported by the native backend (' . $cn . '::__construct)');
            }
            throw new Error('Unknown named parameter $' . $k);
        }
        if (isset($set[$i])) {
            throw new Error('Named parameter $' . $k . ' overwrites previous argument');
        }
        $set[$i] = true;
        while (count($pos) <= $i) {
            $pos[] = null;
        }
        $pos[$i] = $v;
    }
    $m = count($pos);
    for ($j = 0; $j < $m; $j++) {
        if (isset($set[$j])) {
            continue;
        }
        $fn = __mc_refl_param_deffn($base, $j);
        if ((__mc_refl_param_flags($base, $j) & 1) === 0 || $fn === 0) {
            throw new ArgumentCountError($cn . '::__construct(): Argument #' . ($j + 1) . ' ($' . __mc_refl_param_name($base, $j) . ') not passed');
        }
        $pos[$j] = __mc_refl_call0($fn);
    }
    return $pos;
}

// Typing stubs (LowerRefl::REFL_NAT): the closed-world function-name table (ReflData::NAMES), lower-cased, sorted.
function __nat_fn_name_n(): int { return 0; }
function __nat_fn_name(int $i): string { return (string)$i; }

/** function_exists of a runtime name: a binary search of the closed-world table (every function the build knows). */
function __nat_fn_exists(string $name): bool
{
    $l = strtolower(ltrim($name, '\\'));
    $lo = 0;
    $hi = __nat_fn_name_n();
    while ($lo < $hi) {
        $mid = ($lo + $hi) >> 1;
        $c = strcmp($l, __nat_fn_name($mid));
        if ($c === 0) {
            return true;
        }
        if ($c < 0) {
            $hi = $mid;
        } else {
            $lo = $mid + 1;
        }
    }
    return false;
}

/**
 * The properties `foreach` walks over a plain object from scope `$scope` (the loop's class, '' at the top level):
 * its `(array)` view `$view` without the members that scope may not see, keys unmangled. `$prot`: the scope sees
 * the object's protected members (decided per candidate class at compile time, LowerBags::objPropsView).
 * @param array<string, mixed> $view
 * @return array<string, mixed>
 */
function __nat_obj_scope_view(array $view, string $scope, bool $prot): array
{
    $out = [];
    foreach ($view as $k => $v) {
        $k = (string)$k;
        if ($k !== '' && $k[0] === "\0") {
            $e = (int)strpos($k, "\0", 1);
            $owner = substr($k, 1, $e - 1);
            if ($owner === '*' ? !$prot : strcasecmp($owner, $scope) !== 0) {
                continue;
            }
            $k = substr($k, $e + 1);
        }
        $out[$k] = $v;
    }
    return $out;
}

/**
 * is_a / is_subclass_of / `instanceof` of a runtime class `$t` (a name or an object) over the registry: `$allowStr`
 * takes a class-name subject, `$strict` (is_subclass_of) skips the class itself.
 */
function __nat_is_a_any(mixed $x, mixed $t, bool $allowStr, bool $strict): bool
{
    if (is_object($t)) {
        $t = get_class($t);
    } elseif (!is_string($t)) {
        throw new Error('Class name must be a valid object or a string');
    }
    if (is_object($x)) {
        if ($x instanceof \Closure) {
            // Closure has no registry record
            return !$strict && strtolower(ltrim($t, '\\')) === 'closure';
        }
        if (__nat_is_a_str(get_class($x), $t, $strict)) {
            return true;
        }
        if ($x instanceof \UnitEnum) {
            // an enum's implicit interfaces are not in its record
            $lt = strtolower(ltrim($t, '\\'));
            return $lt === 'unitenum' || ($lt === 'backedenum' && $x instanceof \BackedEnum);
        }
        return false;
    }
    if ($allowStr && is_string($x)) {
        return __nat_is_a_str($x, $t, $strict);
    }
    return false;
}

/** ReflectionFunction::getClosureThis: the closure's `$this` capture by its row's capture table, null without one. */
function __nat_clo_this(mixed $c): mixed
{
    $h = __mc_refl_clo_find($c);
    $caps = $h === 0 ? 0 : __mc_refl_row_caps($h);
    if ($caps === 0) {
        return null;
    }
    $n = __mc_refl_caps_count($caps);
    $e = $caps + 8;
    for ($i = 0; $i < $n; $i++) {
        if (__mc_refl_caps_name($e, $i) === 'this') {
            return __mc_refl_clo_cap($c, __mc_refl_caps_kind($e, $i), $i);
        }
    }
    return null;
}

/**
 * property_exists() over the registry: a property the class declares or inherits (static too; a parent's private one
 * is not visible), or an object's dynamic property.
 */
function __nat_property_exists(mixed $object_or_class, string $property): bool
{
    $h = __nat_refl_find(\is_string($object_or_class) ? \ltrim($object_or_class, '\\') : \get_class($object_or_class));
    $r = __nat_refl_row($h, $property, true);
    if ($r !== 0 && (__mc_refl_row_flags($r) & 258) !== 2) {
        return true;
    }
    return \is_object($object_or_class) && \array_key_exists($property, (array)$object_or_class);
}

/** get_object_vars() left as the builtin (a `__mc_*` helper, a closure over `$this`): every property through the get hooks, keys unmangled. */
function __nat_object_vars(object $object): array
{
    $out = [];
    foreach ((array)$object as $k => $v) {
        if (\is_string($k) && $k !== '' && $k[0] === "\0") {
            $k = \substr($k, (int)\strpos($k, "\0", 1) + 1);
        }
        $out[$k] = $v;
    }
    return $out;
}

/** get_parent_class() of an object or a class name over the registry: the parent's name, false without one. */
function __nat_get_parent_class(mixed $object_or_class): string|false
{
    $h = __nat_refl_find(\is_string($object_or_class) ? \ltrim($object_or_class, '\\') : \get_class($object_or_class));
    $p = $h === 0 ? 0 : __nat_refl_parent($h);
    return $p === 0 ? false : __mc_refl_name($p);
}

/** get_class_methods() from no class scope over the registry: the public methods, the class's then its ancestors' not yet listed. */
function __nat_get_class_methods(mixed $object_or_class): array
{
    if ($object_or_class instanceof \Closure || (\is_string($object_or_class) && \strtolower(\ltrim($object_or_class, '\\')) === 'closure')) {
        return ['bind', 'bindTo', 'call', 'fromCallable', 'getCurrent'];
    }
    $name = \is_string($object_or_class) ? \ltrim($object_or_class, '\\') : \get_class($object_or_class);
    $h = __nat_refl_find($name);
    $h0 = $h;
    $enum = $h !== 0 && (__mc_refl_flags($h) & 8) !== 0;
    $out = [];
    $seen = [];
    while ($h !== 0) {
        $n = __mc_refl_nmethods($h);
        $b = __mc_refl_methods_base($h);
        for ($i = 0; $i < $n; $i++) {
            $m = __mc_refl_row_name($b, $i);
            $l = \strtolower($m);
            if (!isset($seen[$l])) {
                $seen[$l] = true;
                if ((__mc_refl_row_flags(__mc_refl_row_at($b, $i)) & 3) === 0) {
                    $out[] = $m;
                }
            }
        }
        $h = __nat_refl_parent($h);
    }
    if ($enum) {
        // an enum's built-in methods, after its own
        $out[] = 'cases';
        if ((__mc_refl_flags($h0) & 64) !== 0) {
            $out[] = 'from';
            $out[] = 'tryFrom';
        }
    }
    return $out;
}

/** method_exists() of a mixed value holding no object: a class name among `$names` (lower-cased, `|`-separated), else php's TypeError. */
function __nat_method_exists_cls(mixed $v, string $names): bool
{
    if (!is_string($v)) {
        throw new TypeError('method_exists(): Argument #1 ($object_or_class) must be of type object|string, ' . get_debug_type($v) . ' given');
    }
    return $names !== '' && str_contains('|' . $names . '|', '|' . strtolower(ltrim($v, '\\')) . '|');
}
/** method_exists() with a run-time method name: `$table` lists every class as `\n<class>|<method>|…|`, lower-cased (LowerObjects::methodExistsDyn). */
function __nat_method_exists_dyn(mixed $object_or_class, string $method, string $table): bool
{
    if ($object_or_class instanceof \Closure) {
        return \in_array(\strtolower($method), ['bind', 'bindto', 'call', 'fromcallable', '__invoke', '__construct'], true);
    }
    if (\is_object($object_or_class)) {
        $c = \get_class($object_or_class);
    } elseif (\is_string($object_or_class)) {
        $c = \ltrim($object_or_class, '\\');
        if (\strcasecmp($c, 'Closure') === 0 && \strcasecmp($method, '__construct') === 0) {
            return true;
        }
    } else {
        throw new TypeError('method_exists(): Argument #1 ($object_or_class) must be of type object|string, ' . get_debug_type($object_or_class) . ' given');
    }
    // (the table is one program-wide constant: the answer is a function of the two names. A scan of it is a memmem over every class
    // of the program: ServicesResetter asks per service per request, 20 % of a symfony request. Capped, the names are user data.)
    static $memo = [];
    if ($method === '') {
        return false; // ('||' would match the end of a class with no methods)
    }
    $mk = $c . '|' . $method;
    if (isset($memo[$mk])) {
        return $memo[$mk];
    }
    $r = false;
    $k = "\n" . \strtolower($c) . '|';
    $p = \strpos($table, $k);
    if ($p !== false) {
        $e = \strpos($table, "\n", $p + 1);
        $seg = \substr($table, $p + \strlen($k) - 1, ($e === false ? \strlen($table) : $e) - $p - \strlen($k) + 1);
        $r = \str_contains($seg, '|' . \strtolower($method) . '|');
    }
    if (\count($memo) < 4096) {
        $memo[$mk] = $r;
    }
    return $r;
}
