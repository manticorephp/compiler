<?php

// Native-backend runtime in PHP: the object arms of var_dump / print_r / var_export behind php's recursion
// guard. A call to a generated arm (`__mir_dump_object`, …) is routed here (Lower::ROUTES); the call inside
// reaches the arm itself.

/** The objects being printed, by handle: `$op` 1 enters (true when `$v` is in already), 0 leaves, 2 forgets all. */
function __nat_rec(mixed $v, int $op): bool
{
    static $on = [];
    if ($op === 2) {
        $on = [];
        return false;
    }
    $id = spl_object_id($v);
    if ($op === 0) {
        unset($on[$id]);
        return false;
    }
    if (isset($on[$id])) {
        return true;
    }
    $on[$id] = true;
    return false;
}

function __nat_dump_object(mixed $v, int $indent): void
{
    if ($v instanceof Closure) {
        $pad = str_repeat('  ', $indent);
        $d = __nat_closure_view($v);
        echo 'object(Closure)#', spl_object_id($v), ' (', count($d), ") {\n";
        foreach ($d as $k => $e) {
            echo $pad, '  ["', $k, "\"]=>\n", $pad, '  ';
            __mir_var_dump($e, $indent + 1);
        }
        echo $pad, "}\n";
        return;
    }
    if (__nat_rec($v, 1)) {
        echo "*RECURSION*\n";
        return;
    }
    __mir_dump_object($v, $indent);
    __nat_rec($v, 0);
}

/**
 * print_r's object arm (the generated `__mir_print_r_object` minus its `__debugInfo` call on a `mixed`, which
 * this backend cannot type; a program declaring `__debugInfo` is refused instead).
 */
function __nat_print_r_object(mixed $v, int $indent): string
{
    if ($v instanceof Closure) {
        return __mir_print_r_obj_map('Closure Object', __nat_closure_view($v), $indent, str_repeat(' ', $indent));
    }
    if (__nat_rec($v, 1)) {
        return get_class($v) . " Object\n *RECURSION*";
    }
    $pad = str_repeat(' ', $indent);
    $d = (array)$v;
    $en = __mir_enum_name($v);
    if ($en !== '') {
        $head = substr($en, 0, (int)strrpos($en, '::')) . ' Enum';
        if (array_key_exists('value', $d)) {
            $head = $head . (is_int($d['value']) ? ':int' : ':string');
        }
    } else {
        $head = get_class($v) . ' Object';
    }
    $s = __mir_print_r_obj_map($head, $d, $indent, $pad);
    __nat_rec($v, 0);
    return $s;
}

function __nat_export_object(mixed $v, int $indent): string
{
    if ($v instanceof Closure) {
        // php exports no state of a closure
        $pad = str_repeat(' ', $indent);
        return ($indent > 0 ? "\n" . $pad : '') . "\\Closure::__set_state(array(\n" . $pad . '))';
    }
    if (__nat_rec($v, 1)) {
        // php warns and prints NULL; Manticore throws where php warns
        __nat_rec($v, 2);
        throw new \Error('var_export does not handle circular references');
    }
    $s = __mir_export_object($v, $indent);
    __nat_rec($v, 0);
    return $s;
}

/**
 * The message of an UnhandledMatchError (the prelude `__mc_unhandled_match_msg`, routed here): its float arm
 * renders like var_export without needing the var_export runtime a program may not carry.
 */
function __nat_unhandled_match_msg(mixed $v): string
{
    if (\is_string($v)) {
        $t = \strlen($v) > 15 ? \substr($v, 0, 15) . '...' : $v;
        return "Unhandled match case '" . \addcslashes($t, "\\") . "'";
    }
    if (\is_int($v)) {
        return 'Unhandled match case ' . $v;
    }
    if (\is_float($v)) {
        $r = __mir_float_repr($v);
        return 'Unhandled match case ' . (\strspn($r, '-0123456789') === \strlen($r) ? $r . '.0' : $r);
    }
    if (\is_bool($v)) {
        return 'Unhandled match case ' . ($v ? 'true' : 'false');
    }
    if ($v === null) {
        return 'Unhandled match case NULL';
    }
    if (\is_object($v)) {
        $en = __mir_enum_name($v);
        if ($en !== '') {
            return 'Unhandled match case ' . $en;
        }
    }
    return 'Unhandled match case of type ' . \get_debug_type($v);
}

/** `var_dump(a, b, …)`: every argument is evaluated before the first is printed (the call packs them). */
function __nat_var_dump_list(mixed $vs): void
{
    foreach ($vs as $v) {
        __mir_var_dump($v, 0);
    }
}

/**
 * php 8.4's debug view of a closure: name, file, line, then `static` (the by-value captures), `this`, `parameter`
 * (`$a` / `&$b` => `<required>` / `<optional>`) when present. From the closure's view record
 * (LowerClosures::cloView, read by the native builtins below).
 * @return mixed[]
 */
function __nat_closure_view(mixed $c): array
{
    /** @var mixed[] $d */
    $d = ['name' => __nat_clo_str($c, 0), 'file' => __nat_clo_str($c, 1), 'line' => __nat_clo_word($c, 2)];
    $names = __nat_clo_str($c, 4);
    $kinds = __nat_clo_str($c, 5);
    /** @var mixed[] $static */
    $static = [];
    $this_ = null;
    if ($names !== '') {
        foreach (explode(',', $names) as $i => $nm) {
            $v = __nat_clo_cap($c, $i, ord($kinds[$i]) - 48);
            if ($nm === 'this') {
                $this_ = $v;
            } else {
                $static[$nm] = $v;
            }
        }
    }
    if ($static !== []) {
        $d['static'] = $static;
    }
    if ($this_ !== null) {
        $d['this'] = $this_;
    }
    $ps = __nat_clo_str($c, 3);
    if ($ps !== '') {
        /** @var mixed[] $pa */
        $pa = [];
        foreach (explode(',', $ps) as $p) {
            if ($p[0] === '?') {
                $pa[substr($p, 1)] = '<optional>';
            } else {
                $pa[$p] = '<required>';
            }
        }
        $d['parameter'] = $pa;
    }
    return $d;
}

