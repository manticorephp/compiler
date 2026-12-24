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
        // by-ref captures (kind code past 8) print php's `&` ponytail: also when the closure holds the box's only count
        /** @var array<string, bool> $refs */
        $refs = [];
        $names = __nat_clo_str($v, 4);
        $kinds = __nat_clo_str($v, 5);
        if ($names !== '') {
            foreach (explode(',', $names) as $i => $nm) {
                if (ord($kinds[$i]) - 48 > 8) {
                    $refs[$nm] = true;
                }
            }
        }
        echo 'object(Closure)#', spl_object_id($v), ' (', count($d), ") {\n";
        foreach ($d as $k => $e) {
            echo $pad, '  ["', $k, "\"]=>\n", $pad, '  ';
            __nat_var_dump_r($e, $indent + 1, $k === 'static' ? $refs : []);
        }
        echo $pad, "}\n";
        return;
    }
    if (__nat_rec($v, 1)) {
        echo "*RECURSION*\n";
        return;
    }
    if (method_exists($v, '__debugInfo')) {
        // php dumps what `__debugInfo` answers instead of the properties
        $pad = str_repeat('  ', $indent);
        $dbg = __nat_debug_info($v);
        $en = __mir_enum_name($v);
        echo $en !== '' ? 'enum(' . $en . ')' : 'object(' . get_class($v) . ')#' . spl_object_id($v), ' (', count($dbg), ") {\n";
        foreach ($dbg as $k => $e) {
            if (is_string($k) && $k !== '' && $k[0] === "\0" && ($z = strpos($k, "\0", 1)) !== false) {
                // a mangled key (`\0C\0p` private, `\0*\0p` protected) prints as php's property view
                $cls = substr($k, 1, $z - 1);
                $k = '"' . substr($k, $z + 1) . '"' . ($cls === '*' ? ':protected' : ':"' . $cls . '":private');
            } elseif (!is_int($k)) {
                $k = '"' . $k . '"';
            }
            echo $pad, '  [', $k, "]=>\n", $pad, '  ';
            __nat_var_dump_r($e, $indent + 1, []);
        }
        echo $pad, "}\n";
        __nat_rec($v, 0);
        return;
    }
    __mir_dump_object($v, $indent);
    __nat_rec($v, 0);
}

/**
 * print_r's object arm (the generated `__mir_print_r_object`): `__debugInfo`'s answer when the class has one.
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
    // `__debugInfo()` replaces the walk (the prelude's SplHeap / SplObjectStorage / …, a user class)
    $d = method_exists($v, '__debugInfo') ? __nat_debug_info($v) : (array)$v;
    $en = __mir_enum_name($v);
    if ($en !== '') {
        $head = substr($en, 0, (int)strrpos($en, '::')) . ' Enum';
        // the head reads the case itself: `__debugInfo` may have replaced `$d`
        $case = (array)$v;
        if (array_key_exists('value', $case)) {
            $head = $head . (is_int($case['value']) ? ':int' : ':string');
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
        __nat_var_dump($v, 0);
    }
}

/**
 * var_dump's walk (`__mir_var_dump`) with php's `&` before an array element that is a reference another holder shares
 * (a REF cell whose box has a count besides the slot's; `$refs`: keys that print it anyway, a closure's by-ref captures).
 * @param array<string, bool> $refs
 */
function __nat_var_dump_r(mixed $v, int $indent, array $refs): void
{
    if (!is_array($v)) {
        __mir_var_dump($v, $indent);
        return;
    }
    $pad = str_repeat('  ', $indent);
    echo 'array(', count($v), ") {\n";
    foreach ($v as $k => $e) {
        if (is_int($k)) {
            echo $pad, '  [', $k, "]=>\n", $pad, '  ';
        } else {
            echo $pad, '  ["', $k, "\"]=>\n", $pad, '  ';
        }
        if (isset($refs[$k]) || __nat_elem_ref($v, $k)) {
            echo '&';
        }
        __nat_var_dump_r($e, $indent + 1, []);
    }
    echo $pad, "}\n";
}

function __nat_var_dump(mixed $v, int $indent): void
{
    __nat_var_dump_r($v, $indent, []);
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

/**
 * The frame objects of the trace a fresh `$e` recorded here into its trace vecs (lowered natively: ObjectRuntime::BT_OBJS);
 * untouched when the program records none (only the prelude calls `debug_backtrace`: `debug_print_backtrace`).
 */
function __nat_bt_objs(Exception $e): void
{
}

/**
 * `debug_backtrace()` (a codegen builtin on the LLVM path): the frames an exception made here records, minus this
 * function's own; DEBUG_BACKTRACE_PROVIDE_OBJECT adds each method frame's `object`. ponytail: no `args`, as in every trace.
 * @return array<int, array<string, mixed>>
 */
function debug_backtrace(int $options = 1, int $limit = 0): array
{
    $e = new Exception();
    // Build only the frames asked for (+1 for this function's own), not the whole stack.
    $t = __mir_bt_frames($e->traceNames, $e->traceLines, $e->getFile(), $e->traceFiles, $limit > 0 ? $limit + 1 : 0);
    \array_shift($t);
    if (($options & 1) !== 0) {
        $e->traceLines = [];
        __nat_bt_objs($e);
        $n = \count($t);
        for ($i = 0; $i < $n; $i++) {
            $o = $e->traceLines[$i + 1] ?? 0;
            if ($o !== 0) {
                $t[$i]['object'] = \__mc_obj_from_addr($o);
            }
        }
    }
    return $t;
}

/** print_r with a run-time `$return` (a literal one is lowered inline: LowerBuiltins). */
function __nat_print_r_dyn(mixed $value, bool $return): string|bool
{
    $s = __mir_print_r_str($value, 0);
    if ($return) {
        return $s;
    }
    echo $s;
    return true;
}

/** var_export with a run-time `$return`. */
function __nat_var_export_dyn(mixed $value, bool $return): ?string
{
    $s = __mir_var_export($value, 0);
    if ($return) {
        return $s;
    }
    echo $s;
    return null;
}

/** @return array<array-key, mixed> */
function __nat_debug_info(mixed $v): array
{
    return $v->__debugInfo();
}
