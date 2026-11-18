<?php

// Native-backend runtime in PHP: calls of callable values the compiler does not know statically (a closure or an
// invokable object in a cell, a function name, `'C::m'`, `[$obj, 'm']`, `[C::class, 'm']`) and php's Errors for
// the rest. The tables are per program (LowerClosures::callableTables): table 0 functions `[n, (lcname, thunk)…]`,
// table 1 methods `[n, (cid, lcname, name, thunk, static)…]`, table 2 classes `[n, (lcname, cid)…]`.
// The four functions below are native builtins (Lower::NAT); their bodies only give the front end their types.

function __nat_word(int $t, int $i): int { return $t + $i; }
function __nat_str(int $t, int $i): string { return (string)($t + $i); }
function __nat_obj_thunk(mixed $o): int { return (int)$o; }
function __nat_class_name(int $cid): string { return (string)$cid; }
function __nat_thunk_call(int $t, mixed $recv, int $argc, mixed $a0, mixed $a1, mixed $a2, mixed $a3, mixed $a4, mixed $a5): mixed { return $recv; }

/** Thunk of the function `$name` names, case-insensitively; 0 when none. */
function __nat_fn_find(string $name): int
{
    $l = strtolower(ltrim($name, '\\'));
    $n = __nat_word(0, 0);
    for ($i = 0; $i < $n; $i++) {
        if (__nat_str(0, 1 + 2 * $i) === $l) {
            return __nat_word(0, 2 + 2 * $i);
        }
    }
    return 0;
}

/** Class id of the class `$name` names; 0 when none. */
function __nat_class_find(string $name): int
{
    $l = strtolower(ltrim($name, '\\'));
    $n = __nat_word(2, 0);
    for ($i = 0; $i < $n; $i++) {
        if (__nat_str(2, 1 + 3 * $i) === $l) {
            return __nat_word(2, 2 + 3 * $i);
        }
    }
    return 0;
}

/** Row (its first word's index) of method `$m` of class id `$cid`; 0 when none. */
function __nat_meth_find(int $cid, string $m): int
{
    $l = strtolower($m);
    $n = __nat_word(1, 0);
    for ($i = 0; $i < $n; $i++) {
        $r = 1 + 5 * $i;
        if (__nat_word(1, $r) === $cid && __nat_str(1, $r + 1) === $l) {
            return $r;
        }
    }
    return 0;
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
        throw new Error('Call to undefined method ' . __nat_class_disp($cid) . '::' . $m . '()');
    }
    if (__nat_word(1, $r + 4) === 0) {
        throw new Error('Non-static method ' . __nat_class_disp($cid) . '::' . __nat_str(1, $r + 2) . '() cannot be called statically');
    }
    return $r;
}

/** Call callable `$c` with the first `$argc` of `$a0..$a5`. */
function __nat_call_dyn(mixed $c, int $argc, mixed $a0, mixed $a1, mixed $a2, mixed $a3, mixed $a4, mixed $a5): mixed
{
    if (is_object($c)) {
        $t = __nat_obj_thunk($c);
        if ($t === 0) {
            throw new Error('Object of type ' . get_class($c) . ' is not callable');
        }
        return __nat_thunk_call($t, $c, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
    }
    if (is_string($c)) {
        $p = strpos($c, '::');
        if ($p === false) {
            $t = __nat_fn_find($c);
            if ($t === 0) {
                throw new Error('Call to undefined function ' . $c . '()');
            }
            return __nat_thunk_call($t, null, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
        }
        $r = __nat_static_row(substr($c, 0, $p), substr($c, $p + 2));
        return __nat_thunk_call(__nat_word(1, $r + 3), null, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
    }
    if (is_array($c)) {
        if (count($c) !== 2) {
            throw new Error('Array callback must have exactly two elements');
        }
        $o = $c[0] ?? null;
        $m = $c[1] ?? null;
        if (!is_string($m)) {
            throw new Error('Second array member is not a valid method');
        }
        if (is_object($o)) {
            $r = __nat_meth_find(__mir_object_class_id($o), $m);
            if ($r === 0) {
                throw new Error('Call to undefined method ' . get_class($o) . '::' . $m . '()');
            }
            if (__nat_word(1, $r + 4) !== 0) {
                return __nat_thunk_call(__nat_word(1, $r + 3), null, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
            }
            return __nat_thunk_call(__nat_word(1, $r + 3), $o, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
        }
        if (is_string($o)) {
            $r = __nat_static_row($o, $m);
            return __nat_thunk_call(__nat_word(1, $r + 3), null, $argc, $a0, $a1, $a2, $a3, $a4, $a5);
        }
        throw new Error('First array member is not a valid class name or object');
    }
    throw new Error('Value of type ' . get_debug_type($c) . ' is not callable');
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
            return __nat_meth_find(__mir_object_class_id($o), $m) !== 0;
        }
        if (is_string($o)) {
            $cid = __nat_class_find($o);
            $r = $cid === 0 ? 0 : __nat_meth_find($cid, $m);
            return $r !== 0 && __nat_word(1, $r + 4) !== 0;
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
            unset($s[$n - 1]);
            __NatXh::$s = $s;
        }
        return null;
    }
    return $n > 0 ? $s[$n - 1] : null;
}

function __nat_xh_dispatch(Throwable $e): void
{
    __nat_call_dyn(__nat_xh_stack(0, null), 1, $e, null, null, null, null, null);
}
