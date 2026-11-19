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
    $l = strtolower($name);
    $n = __mc_refl_cap();
    for ($i = 0; $i < $n; $i++) {
        if (__nat_refl_lcname($i) === $l) {
            return __mc_refl_slot($i);
        }
    }
    return 0;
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
    $h = __nat_refl_find(ltrim($c, '\\'));
    $lt = strtolower(ltrim($t, '\\'));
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
