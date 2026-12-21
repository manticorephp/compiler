<?php

// Native-backend runtime in PHP: calls of callable values the compiler does not know statically (a closure or an
// invokable object in a cell, a function name, `'C::m'`, `[$obj, 'm']`, `[C::class, 'm']`) and php's Errors for
// the rest. The tables are per program (LowerClosures::callableTables): table 0 functions `[n, (lcname, thunk)…]`,
// table 1 methods `[n, (cid, lcname, name, thunk, static)…]`, table 2 classes `[n, (lcname, cid)…]`.
// Table 3 (programs with named dynamic arguments) `[n, (thunk, "a,b")…]`: each thunk's parameter names.
// The functions below up to __nat_xh_call are native builtins (Lower::NAT); their bodies only give the front end their types.

function __nat_word(int $t, int $i): int { return $t + $i; }
function __nat_str(int $t, int $i): string { return (string)($t + $i); }
function __nat_obj_thunk(mixed $o): int { return (int)$o; }
function __nat_class_name(int $cid): string { return (string)$cid; }
function __nat_thunk_call(int $t, mixed $recv, int $argc, int $argv): mixed { return $recv; }
function __nat_argv(mixed $a): int { return (int)$a; }
function __nat_undef(): mixed { return null; }
function __nat_is_undef(mixed $v): bool { return $v === null; }
function __nat_clo_word(mixed $c, int $i): int { return $i; }
function __nat_clo_str(mixed $c, int $i): string { return (string)$i; }
function __nat_clo_cap(mixed $c, int $i, int $k): mixed { return $c; }
function __nat_argv_rest(int $argc, int $argv, int $from): mixed { return [$argc, $argv, $from]; }
function __nat_clo_rebind(mixed $c, mixed $newThis): mixed { return $c; }
function __nat_xh_call(Throwable $e): bool { return $e instanceof Exception; }
function __nat_a_refs(mixed $xs): bool { return $xs === []; }
function __nat_elem_ref(mixed $a, mixed $k): bool { return $a === $k; }
/** @return mixed[] */
function __nat_spread_c(mixed $acc, mixed $xs): array { return [$acc, $xs]; }
function __nat_mres(mixed $o, string $l, int $scope, int $ic): int { return $scope + $ic; }
function __nat_mdecl(mixed $o, string $l): string { return $l; }
function __nat_mput(mixed $o, int $ic, string $m, int $scope): int { return $ic + strlen($m) + $scope; }
function __nat_mname(int $e): string { return (string)$e; }
function __nat_dsite(string $at): int { return strlen($at); }

/** The parameter names of thunk `$t`, comma-separated (table 3). */
function __nat_thunk_names(int $t): string
{
    $n = __nat_word(3, 0);
    for ($i = 0; $i < $n; $i++) {
        if (__nat_word(3, 1 + 2 * $i) === $t) {
            return __nat_str(3, 2 + 2 * $i);
        }
    }
    return '';
}

/** Thunk of the function `$name` names, case-insensitively; 0 when none. */
function __nat_fn_find(string $name): int
{
    /** @var array<string, int> $memo the tables are fixed per program: a name's answer never changes */
    static $memo = [];
    $hit = $memo[$name] ?? -1;
    if ($hit >= 0) {
        return $hit;
    }
    $l = strtolower(ltrim($name, '\\'));
    $n = __nat_word(0, 0);
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        if (__nat_str(0, 1 + 2 * $i) === $l) {
            $t = __nat_word(0, 2 + 2 * $i);
            break;
        }
    }
    // ponytail: dropped whole past 4096 names (names built from input); an LRU if a program shows the churn
    if (count($memo) >= 4096) {
        $memo = [];
    }
    $memo[$name] = $t;
    return $t;
}

/** Class id of the class `$name` names; 0 when none. */
function __nat_class_find(string $name): int
{
    /** @var array<string, int> $memo as {@see __nat_fn_find}'s */
    static $memo = [];
    $hit = $memo[$name] ?? -1;
    if ($hit >= 0) {
        return $hit;
    }
    $l = strtolower(ltrim($name, '\\'));
    $n = __nat_word(2, 0);
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        if (__nat_str(2, 1 + 3 * $i) === $l) {
            $c = __nat_word(2, 2 + 3 * $i);
            break;
        }
    }
    if (count($memo) >= 4096) {
        $memo = [];
    }
    $memo[$name] = $c;
    return $c;
}

/** Row (its first word's index) of method `$m` of class id `$cid`; 0 when none. */
function __nat_meth_find(int $cid, string $m): int
{
    /** @var array<int, array<string, int>> $memo as {@see __nat_fn_find}'s, per class id */
    static $memo = [];
    $hit = $memo[$cid][$m] ?? -1;
    if ($hit >= 0) {
        return $hit;
    }
    $l = strtolower($m);
    $n = __nat_word(1, 0);
    $row = 0;
    for ($i = 0; $i < $n; $i++) {
        $r = 1 + 6 * $i;
        if (__nat_word(1, $r) === $cid && __nat_str(1, $r + 1) === $l) {
            $row = $r;
            break;
        }
    }
    if (count($memo) >= 4096) {
        $memo = [];
    }
    $memo[$cid][$m] = $row;
    return $row;
}

/** `$c` is `$t` or descends from it (table 4). */
function __nat_cid_isa(int $c, int $t): bool
{
    $n = __nat_word(4, 0);
    while ($c !== $t) {
        $p = 0;
        for ($i = 0; $i < $n; $i++) {
            if (__nat_word(4, 1 + 2 * $i) === $c) {
                $p = __nat_word(4, 2 + 2 * $i);
                break;
            }
        }
        if ($p === 0) {
            return false;
        }
        $c = $p;
    }
    return true;
}

/**
 * `$o->$m(args)`'s callee: `[$o, $m]`, `[$o, $m, 1]` (resolve through `__call`) when the method is private / protected
 * out of `$scope` ('' = global scope) and the class has `__call`, else php's Error.
 */
function __nat_dyn_vis(mixed $o, mixed $m, string $scope): mixed
{
    if ($scope !== '*' && is_object($o) && is_string($m)) {
        $cid = __mir_object_class_id($o);
        $r = __nat_meth_find($cid, $m);
        if ($r !== 0) {
            $w = __nat_word(1, $r + 5);
            $v = $w & 3;
            if ($v !== 0) {
                $decl = $w >> 2;
                $s = $scope === '' ? 0 : __nat_class_find($scope);
                $ok = $s !== 0 && ($v === 2 ? $s === $decl : (__nat_cid_isa($s, $decl) || __nat_cid_isa($decl, $s)));
                if (!$ok) {
                    if (__nat_meth_find($cid, '__call') !== 0) {
                        return [$o, $m, 1];
                    }
                    throw new Error('Call to ' . ($v === 2 ? 'private' : 'protected') . ' method ' . __nat_class_disp($decl) . '::' . __nat_str(1, $r + 2) . '() from ' . ($scope === '' ? 'global scope' : 'scope ' . $scope));
                }
            }
        }
    }
    return [$o, $m];
}

/**
 * `$o->$m(args)` with the `$argc` cells at `$argv`: a public method of the object's class straight through its row's thunk
 * (one lookup, no callable array), filling the site's inline-cache entry `$ic` under keys `$k0`, `$k1` (LowerClosures::dynCallIc;
 * `$k0` 0: none); anything else (a non-public method, `__call`, a non-object) as {@see __nat_dyn_vis} + {@see __nat_call_dyn} do it.
 */
function __nat_call_meth(mixed $o, mixed $m, string $scope, int $argc, int $argv, int $ic = 0, int $k0 = 0, int $k1 = 0): mixed
{
    if (is_object($o) && is_string($m)) {
        $r = __nat_meth_find(__mir_object_class_id($o), $m);
        if ($r !== 0 && (__nat_word(1, $r + 5) & 3) === 0) {
            $t = __nat_word(1, $r + 3);
            $st = __nat_word(1, $r + 4);
            if ($k0 !== 0) {
                __nat_ic_put($ic, $k0, $k1, $t, $st, $m);
            }
            return __nat_thunk_call($t, $st !== 0 ? null : $o, $argc, $argv);
        }
    }
    return __nat_call_dyn(__nat_dyn_vis($o, $m, $scope), $argc, $argv);
}

/**
 * The lookup of a method call `$o->m()` on a cell receiver (LowerCellObjects::cellTabCall, docs/design/native/name-tables.md),
 * before any argument runs: the filled inline-cache entry `(key, thunk, receiver mask, name)` of `$o`'s class's row for
 * lowercased name `$l` visible from scope class id `$scope` (0 global code, -1 any; `$sname` its name), or of
 * {@see __nat_magic_call} for a class answering through `__call`; else php's Error. A hop: it calls nothing that names a frame
 * (the Error's trace is the site's).
 */
function __nat_meth_res(mixed $o, string $m, string $l, int $scope, string $sname, int $ic): int
{
    if (is_object($o)) {
        $e = __nat_mres($o, $l, $scope, $ic);
        if ($e !== 0) {
            return $e;
        }
        $e = __nat_meth_miss($o, $m, $scope, $ic);
        if ($e !== 0) {
            return $e;
        }
    }
    __mir_throw_error(__nat_meth_msg($o, $m, $l, $scope, $sname));
    return 0;
}

/** {@see __nat_meth_res} for a name `$o`'s class has no visible row of: the `__call` entry, or 0. */
function __nat_meth_miss(mixed $o, string $m, int $scope, int $ic): int
{
    return __nat_meth_find(__mir_object_class_id($o), '__call') !== 0 ? __nat_mput($o, $ic, $m, $scope) : 0;
}
/** A cache entry's thunk for a class answering a cell method call through `__call` (the thunk's operands, then the object and the entry). */
function __nat_magic_call(int $env, int $argc, int $argv, mixed $o, int $e): mixed
{
    return __nat_call_dyn([$o, __nat_mname($e), 1], $argc, $argv);
}
/** The Error text of a method call {@see __nat_meth_res} finds no visible method for (`$m` as written, scope `$scope` named `$sname`). */
function __nat_meth_msg(mixed $o, string $m, string $l, int $scope, string $sname): string
{
    if (!is_object($o)) {
        return 'Call to a member function ' . $m . '() on ' . (\is_bool($o) ? ($o ? 'true' : 'false') : get_debug_type($o));
    }
    $cid = __mir_object_class_id($o);
    $r = __nat_meth_find($cid, $m);
    if ($r !== 0) {
        $w = __nat_word(1, $r + 5);
        return 'Call to ' . (($w & 3) === 2 ? 'private' : 'protected') . ' method ' . __nat_mdecl($o, $l) . '::' . __nat_str(1, $r + 2)
            . '() from ' . ($scope === 0 ? 'global scope' : 'scope ' . $sname);
    }
    return 'Call to undefined method ' . __nat_class_disp($cid) . '::' . $m . '()';
}
/**
 * Fill the next entry of inline cache `$ic` (four entries of four words: keys `$k0`, `$k1`, thunk `$t`, receiver mask:
 * 0 when the thunk takes no receiver; then the next entry's index, round-robin). `$keep` holds the strings whose
 * addresses are keys for as long as the entry names them: an address of a string still held cannot be another string's.
 */
function __nat_ic_put(int $ic, int $k0, int $k1, int $t, int $noRecv, mixed $keep): void
{
    $q = int_to_ptr($ic);
    $j = peek_i64($q, 128);
    poke_i64($q, 128, ($j + 1) & 3);
    $e = $ic + 32 * $j;
    __NatDyn::$icKeep[$e] = $keep;
    $p = int_to_ptr($e);
    poke_i64($p, 0, $k0);
    poke_i64($p, 8, $k1);
    poke_i64($p, 16, $t);
    poke_i64($p, 24, $noRecv !== 0 ? 0 : -1);
}

/** Display name of class id `$cid` (table 2, else the class-name table). */
function __nat_class_disp(int $cid): string
{
    $n = __nat_word(2, 0);
    for ($i = 0; $i < $n; $i++) {
        if (__nat_word(2, 2 + 3 * $i) === $cid) {
            return __nat_str(2, 3 + 3 * $i);
        }
    }
    return __nat_class_name($cid);
}

/** The method row a static callable `$cls::$m` names, or php's Error. */
function __nat_static_row(string $cls, string $m): int
{
    $cid = __nat_class_find($cls);
    if ($cid === 0) {
        throw new Error('Class "' . $cls . '" not found');
    }
    $r = __nat_meth_find($cid, $m);
    if ($r === 0) {
        $r = __nat_meth_find($cid, '__callStatic');
        if ($r !== 0) {
            __NatDyn::$magic = $m;
            return $r;
        }
        throw new Error('Call to undefined method ' . __nat_class_disp($cid) . '::' . $m . '()');
    }
    if (__nat_word(1, $r + 4) === 0) {
        throw new Error('Non-static method ' . __nat_class_disp($cid) . '::' . __nat_str(1, $r + 2) . '() cannot be called statically');
    }
    return $r;
}

/** The receiver {@see __nat_thunk_of} found for the callable it resolved last: 1 when the thunk takes none. */
final class __NatDyn
{
    public static int $noRecv = 0;
    /** @var array<string, mixed> named arguments the next variadic thunk collects ({@see __nat_call_arr}) */
    public static array $extra = [];
    /** The method name {@see __nat_thunk_of} resolved to `__call` / `__callStatic` (the thunk takes `(name, args)`); null when none. */
    public static ?string $magic = null;
    /** @var array<int, mixed> inline-cache entry address → the key strings it names ({@see __nat_ic_put}) */
    public static array $icKeep = [];
}

/** A variadic thunk's rest array, with the named extras {@see __nat_call_arr} left for it (string keys, after the positional ones). */
function __nat_rest_extra(mixed $rest): mixed
{
    if (__NatDyn::$extra === []) {
        return $rest;
    }
    $x = __NatDyn::$extra;
    __NatDyn::$extra = [];
    foreach ($x as $k => $v) {
        $rest[$k] = $v;
    }
    return $rest;
}

/** The thunk of `Closure::fromCallable` named as a run-time callable (`['Closure', 'fromCallable']`: a DI factory), 0 for any other. */
function __nat_closure_static(string $cls, string $m): int
{
    if (strcasecmp(ltrim($cls, '\\'), 'Closure') !== 0 || strcasecmp($m, 'fromCallable') !== 0) {
        return 0;
    }
    return __nat_fn_find('__mc_closure_from');
}

/**
 * The thunk callable `$c` calls (an object's thunk word, a function in table 0, a method row of table 1), or php's
 * Error. Sets {@see __NatDyn::$noRecv} for {@see __nat_recv}.
 */
function __nat_thunk_of(mixed $c): int
{
    __NatDyn::$noRecv = 1;
    __NatDyn::$magic = null;
    if (is_object($c)) {
        $t = __nat_obj_thunk($c);
        if ($t === 0) {
            throw new Error('Object of type ' . get_class($c) . ' is not callable');
        }
        __NatDyn::$noRecv = 0;
        return $t;
    }
    if (is_string($c)) {
        $p = strpos($c, '::');
        if ($p === false) {
            $t = __nat_fn_find($c);
            if ($t === 0) {
                throw new Error('Call to undefined function ' . $c . '()');
            }
            return $t;
        }
        $t = __nat_closure_static(substr($c, 0, $p), substr($c, $p + 2));
        return $t !== 0 ? $t : __nat_word(1, __nat_static_row(substr($c, 0, $p), substr($c, $p + 2)) + 3);
    }
    if (is_array($c)) {
        // a third element: `$o->$m()` found the method out of the scope's reach ({@see __nat_dyn_vis}): `__call` or nothing
        $deny = count($c) === 3;
        if (count($c) !== 2 && !$deny) {
            throw new Error('Array callback must have exactly two elements');
        }
        $o = $c[0] ?? null;
        $m = $c[1] ?? null;
        if (!is_string($m)) {
            throw new Error('Second array member is not a valid method');
        }
        if (is_object($o)) {
            $cid = __mir_object_class_id($o);
            $q = strpos($m, '::');
            if ($q !== false && !$deny) {
                // `[$this, 'P::m']` (a `parent::m(...$args)` call): P's method on the object, not its override
                $pc = __nat_class_find(substr($m, 0, $q));
                $r = $pc === 0 ? 0 : __nat_meth_find($pc, substr($m, $q + 2));
                if ($r === 0) {
                    throw new Error('Call to undefined method ' . substr($m, 0, $q) . '::' . substr($m, $q + 2) . '()');
                }
                __NatDyn::$noRecv = __nat_word(1, $r + 4);
                return __nat_word(1, $r + 3);
            }
            $r = $deny ? 0 : __nat_meth_find($cid, $m);
            if ($r === 0) {
                $r = __nat_meth_find($cid, '__call');
                if ($r === 0) {
                    throw new Error('Call to undefined method ' . get_class($o) . '::' . $m . '()');
                }
                __NatDyn::$magic = $m;
            }
            __NatDyn::$noRecv = __nat_word(1, $r + 4);
            return __nat_word(1, $r + 3);
        }
        if (is_string($o)) {
            $t = __nat_closure_static($o, $m);
            return $t !== 0 ? $t : __nat_word(1, __nat_static_row($o, $m) + 3);
        }
        throw new Error('First array member is not a valid class name or object');
    }
    throw new Error('Value of type ' . get_debug_type($c) . ' is not callable');
}

/** The receiver (env) of the thunk {@see __nat_thunk_of} just resolved for `$c`: the closure / object, `$o` of `[$o, 'm']`. */
function __nat_recv(mixed $c): mixed
{
    if (__NatDyn::$noRecv !== 0) {
        return null;
    }
    return is_object($c) ? $c : ($c[0] ?? null);
}

/**
 * Call callable `$c` with the `$argc` cells at address `$argv` (the caller's frame); a string or a `[x, 'm']` callable
 * fills the site's inline-cache entry `$ic` under keys `$k0`, `$k1` (LowerClosures::dynCallIc; `$k0` 0: none).
 */
function __nat_call_dyn(mixed $c, int $argc, int $argv, int $ic = 0, int $k0 = 0, int $k1 = 0): mixed
{
    $t = __nat_thunk_of($c);
    if (__NatDyn::$magic !== null) {
        $m = __NatDyn::$magic;
        __NatDyn::$magic = null;
        // (the argc bits from 40 up are flags: LowerClosures::SPREAD_ARGC, MemoryAbi::THUNK_REF_ARGC)
        $pos = [$m, __nat_argv_rest($argc & 0xFFFFFFFFFF, $argv, 0)];
        return __nat_thunk_call($t, __nat_recv($c), 2, __nat_argv($pos));
    }
    if ($k0 !== 0) {
        __nat_ic_put($ic, $k0, $k1, $t, __NatDyn::$noRecv, is_string($c) ? $c : [is_string($c[0]) ? $c[0] : null, $c[1]]);
    }
    return __nat_thunk_call($t, __nat_recv($c), $argc, $argv);
}

/**
 * Call callable `$c` with an argument array (a spread, named arguments): integer keys are positional, string keys
 * name a parameter of the target (its thunk's names, table 3); a parameter skipped between them is passed as the
 * "not passed" mark, which the thunk replaces by its default or reports. `$spread`: a call site's `...$xs` (not
 * call_user_func_array): argc carries bit 40 (LowerClosures::SPREAD_ARGC), a by-ref parameter binds a box of the value.
 * @param mixed[] $args
 */
function __nat_call_arr(mixed $c, array $args, bool $spread = false): mixed
{
    $t = __nat_thunk_of($c);
    if (__NatDyn::$magic !== null) {
        $m = __NatDyn::$magic;
        __NatDyn::$magic = null;
        $pos = [$m, $args];
        return __nat_thunk_call($t, __nat_recv($c), 2, __nat_argv($pos));
    }
    /** @var mixed[] $pos */
    $pos = [];
    /** @var array<string, mixed> $extra */
    $extra = [];
    $named = false;
    /** @var string[] $names */
    $names = [];
    // in order, as php binds them: the first offending key raises
    foreach ($args as $k => $v) {
        if (is_int($k)) {
            if ($named) {
                throw new Error('Cannot use positional argument after named argument during unpacking');
            }
            $pos[] = $v;
            continue;
        }
        if (!$named) {
            $names = explode(',', __nat_thunk_names($t));
            $named = true;
        }
        $i = array_search((string)$k, $names, true);
        if ($i === false) {
            if ($names[count($names) - 1] === '...') {
                // the variadic parameter collects it, keyed
                $extra[(string)$k] = $v;
                continue;
            }
            throw new Error('Unknown named parameter $' . $k);
        }
        if ($i < count($pos) && !__nat_is_undef($pos[$i])) {
            throw new Error('Named parameter $' . $k . ' overwrites previous argument');
        }
        while (count($pos) <= $i) {
            $pos[] = __nat_undef();
        }
        $pos[$i] = $v;
    }
    __NatDyn::$extra = $extra;
    return __nat_thunk_call($t, __nat_recv($c), $spread ? count($pos) | 1099511627776 : count($pos), __nat_argv($pos));
}

/**
 * `$acc` with `$k => $v` set after a spread (`[...$a, $key => $v]`): php's `$acc[$k] = $v`, `$k` kept whatever it is.
 * @param mixed[] $acc
 * @return mixed[]
 */
function __nat_spread_set(array $acc, mixed $k, mixed $v): array
{
    $acc[$k] = $v;
    return $acc;
}

/**
 * `$acc` with `$xs` spread onto it (a call's `...$xs`): integer keys appended, string keys kept (named arguments).
 * @param mixed[] $acc
 * @return mixed[]
 */
function __nat_spread(array $acc, mixed $xs): array
{
    if (!is_array($xs) && !($xs instanceof Traversable)) {
        throw new Error('Only arrays and Traversables can be unpacked, ' . get_debug_type($xs) . ' given');
    }
    if (is_array($xs) && __nat_a_refs($xs)) {
        return __nat_spread_c($acc, $xs);
    }
    foreach ($xs as $k => $v) {
        if (is_int($k)) {
            $acc[] = $v;
        } else {
            $acc[(string)$k] = $v;
        }
    }
    return $acc;
}

/**
 * `$acc` with `$xs` spread onto it, `$xs` being `call_user_func_array`'s argument array: php binds it before the call,
 * so a positional entry after a named one is its own Error, not the unpacking one.
 * @param mixed[] $acc
 * @return mixed[]
 */
function __nat_spread_bound(array $acc, mixed $xs): array
{
    if (is_array($xs)) {
        $named = false;
        foreach ($xs as $k => $_) {
            if (is_string($k)) {
                $named = true;
            } elseif ($named) {
                throw new Error('Cannot use positional argument after named argument');
            }
        }
    }
    return __nat_spread($acc, $xs);
}

/**
 * `$acc` with `$xs` spread onto it by reference (a call's `...$xs` into a target with a by-ref parameter: php binds
 * each parameter to the element): every element of `$xs` becomes a reference `$acc` shares.
 * @param mixed[] $acc
 * @param mixed[] $xs
 * @return mixed[]
 */
function __nat_spread_ref(array $acc, array &$xs): array
{
    foreach ($xs as $k => $_) {
        if (is_int($k)) {
            $acc[] = &$xs[$k];
        } else {
            $acc[(string)$k] = &$xs[$k];
        }
    }
    return $acc;
}

/**
 * {@see __nat_call_arr} keeping the references {@see __nat_spread_ref} made: positional arguments only (built by
 * appends: a packed buffer), handed to the thunk as they are, so a by-ref parameter binds the element's box.
 * @param mixed[] $args
 */
function __nat_call_arr_ref(mixed $c, array $args, bool $spread = false): mixed
{
    foreach ($args as $k => $_) {
        if (!is_int($k)) {
            return __nat_call_arr($c, $args);
        }
    }
    $t = __nat_thunk_of($c);
    if (__NatDyn::$magic !== null) {
        return __nat_call_arr($c, $args);
    }
    return __nat_thunk_call($t, __nat_recv($c), $spread ? count($args) | 1099511627776 : count($args), __nat_argv($args));
}

/**
 * `$acc` with the named argument `$name: $v`.
 * @param mixed[] $acc
 * @return mixed[]
 */
function __nat_named(array $acc, string $name, mixed $v): array
{
    $acc[$name] = $v;
    return $acc;
}

/** is_callable's `$callable_name`: the string itself, `Class::method`, `Class::__invoke`, else the value as a string. */
function __nat_callable_name(mixed $c): string
{
    if (is_string($c)) {
        return $c;
    }
    if (is_object($c)) {
        return get_class($c) . '::__invoke';
    }
    if (is_array($c)) {
        $o = count($c) === 2 ? ($c[0] ?? null) : null;
        $m = count($c) === 2 ? ($c[1] ?? null) : null;
        if (is_string($m) && (is_object($o) || is_string($o))) {
            return (is_object($o) ? get_class($o) : $o) . '::' . $m;
        }
        return 'Array';
    }
    return is_scalar($c) ? (string)$c : '';
}

/** is_callable's `$syntax_only` form: a name or a `[class|object, name]` pair is callable by its shape; the full check otherwise. */
function __nat_is_callable_syntax(mixed $c, bool $syntax): bool
{
    if (!$syntax) {
        return __nat_is_callable($c);
    }
    if (is_string($c)) {
        return true;
    }
    if (is_array($c)) {
        $o = count($c) === 2 ? ($c[0] ?? null) : null;
        $m = count($c) === 2 ? ($c[1] ?? null) : null;
        return is_string($m) && (is_string($o) || is_object($o));
    }
    return is_object($c) && __nat_is_callable($c);
}

/** php's is_callable, over what this program can call dynamically. */
function __nat_is_callable(mixed $c): bool
{
    if (is_object($c)) {
        return __nat_obj_thunk($c) !== 0;
    }
    if (is_string($c)) {
        $p = strpos($c, '::');
        if ($p === false) {
            return __nat_fn_find($c) !== 0;
        }
        $cid = __nat_class_find(substr($c, 0, $p));
        $r = $cid === 0 ? 0 : __nat_meth_find($cid, substr($c, $p + 2));
        return $r !== 0 && __nat_word(1, $r + 4) !== 0;
    }
    if (is_array($c) && count($c) === 2) {
        $o = $c[0] ?? null;
        $m = $c[1] ?? null;
        if (!is_string($m)) {
            return false;
        }
        if (is_object($o)) {
            // a name the class lacks reaches its `__call`
            $cid = __mir_object_class_id($o);
            return __nat_meth_find($cid, $m) !== 0 || __nat_meth_find($cid, '__call') !== 0;
        }
        if (is_string($o)) {
            $cid = __nat_class_find($o);
            if ($cid === 0) {
                return false;
            }
            $r = __nat_meth_find($cid, $m);
            return $r !== 0 ? __nat_word(1, $r + 4) !== 0 : __nat_meth_find($cid, '__callStatic') !== 0;
        }
    }
    return false;
}

/**
 * The exception handlers that are not a plain function name (a closure, a callable array): `$op` 1 pushes `$h`, 2
 * pops, 0 answers the top. The native handler stack holds `__nat_xh_dispatch` for each of them (a name handler
 * pushes null here, so the two stacks pop together).
 */
final class __NatXh
{
    /** @var mixed[] */
    public static array $s = [];
}

function __nat_xh_stack(int $op, mixed $h): mixed
{
    $s = __NatXh::$s;
    $n = count($s);
    if ($op === 1) {
        $s[] = $h;
        __NatXh::$s = $s;
        return null;
    }
    if ($op === 2) {
        if ($n > 0) {
            // (array_pop, not unset: a later push must land at the next index again)
            \array_pop($s);
            __NatXh::$s = $s;
        }
        return null;
    }
    return $n > 0 ? $s[$n - 1] : null;
}

function __nat_xh_dispatch(Throwable $e): void
{
    $h = __nat_xh_stack(0, null);
    $h($e);
}

/**
 * Closure::bind / bindTo / call: a copy of closure `$c` whose `$this` is `$newThis`. The scope is lexical natively
 * (the body was compiled against it). ponytail: binding an object of another class than the one the body reads
 * `$this` as is an Error (php rebinds dynamically); a static closure is copied rather than refused.
 */
function __nat_closure_bind(mixed $c, mixed $newThis, mixed $scope = 'static'): mixed
{
    if ($newThis !== null && !is_object($newThis)) {
        throw new TypeError('Closure::bind(): Argument #2 ($newThis) must be of type ?object, ' . get_debug_type($newThis) . ' given');
    }
    $r = __nat_clo_rebind($c, $newThis);
    if ($r === null) {
        throw new Error('native: cannot bind a closure to ' . get_class($newThis) . ': its body reads $this as another class');
    }
    return $r;
}
// Builtins called by a run-time name ({@see \Compile\Native\LowerClosures::BI_WRAPS}): php's signatures (optional and
// variadic parameters), each the builtin called directly with what was passed.

function __nat_bi_max(mixed $value, mixed ...$values): mixed
{
    if ($values === []) {
        return \max($value);
    }
    $m = $value;
    foreach ($values as $v) {
        if ($v > $m) {
            $m = $v;
        }
    }
    return $m;
}

function __nat_bi_min(mixed $value, mixed ...$values): mixed
{
    if ($values === []) {
        return \min($value);
    }
    $m = $value;
    foreach ($values as $v) {
        if ($v < $m) {
            $m = $v;
        }
    }
    return $m;
}

function __nat_bi_count(mixed $value, int $mode = 0): int
{
    return \count($value, $mode);
}

function __nat_bi_sizeof(mixed $value, int $mode = 0): int
{
    return \count($value, $mode);
}

function __nat_bi_sprintf(string $format, mixed ...$values): string
{
    return \vsprintf($format, $values);
}

function __nat_bi_substr(string $string, int $offset, ?int $length = null): string
{
    return $length === null ? \substr($string, $offset) : \substr($string, $offset, $length);
}

function __nat_bi_implode(mixed $separator, ?array $array = null): string
{
    if ($array !== null) {
        return \implode((string)$separator, $array);
    }
    if (!is_array($separator)) {
        throw new TypeError('implode(): Argument #2 ($array) must be of type ?array, ' . get_debug_type($separator) . ' given');
    }
    return \implode('', $separator);
}

function __nat_bi_join(mixed $separator, ?array $array = null): string
{
    if ($array !== null) {
        return \implode((string)$separator, $array);
    }
    if (!is_array($separator)) {
        throw new TypeError('join(): Argument #2 ($array) must be of type ?array, ' . get_debug_type($separator) . ' given');
    }
    return \implode('', $separator);
}

function __nat_bi_intval(mixed $value, int $base = 10): int
{
    return $base === 10 ? \intval($value) : \intval($value, $base);
}

function __nat_bi_round(int|float $num, int $precision = 0): float
{
    return \round($num, $precision);
}

function __nat_bi_pow(mixed $num, mixed $exponent): mixed
{
    return $num ** $exponent;
}
