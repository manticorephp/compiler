<?php

namespace Compile\Native;

use Compile\Mir\ArrayAccess_;
use Compile\Mir\ArrayLit;
use Compile\Mir\Call;
use Compile\Mir\FunctionDef;
use Compile\Mir\Foreach_;
use Compile\Mir\Invoke_;
use Compile\Mir\LoadLocal;
use Compile\Mir\MethodCall_;
use Compile\Mir\NewObj;
use Compile\Mir\Node;
use Compile\Mir\NullCoalesce_;
use Compile\Mir\PropertyAccess_;
use Compile\Mir\Return_;
use Compile\Mir\StaticCall_;
use Compile\Mir\StoreElement;
use Compile\Mir\StoreLocal;
use Compile\Mir\StoreProperty;
use Compile\Mir\StringConst;
use Compile\Mir\Ternary;

/**
 * Which string literals of array literals can reach a callable position (`$f(...)`, `$a[$i](...)`, a callback
 * argument of `array_map` / `usort` / `call_user_func` / ...), so only those names get a thunk
 * ({@see LowerClosures::namedInternals}): `['banana', 'date']` beside a dynamic call no longer pulls `date()`.
 * Flow-insensitive over the user functions the reachable walk visits: places are locals (`L:fn:v`), returns (`R:fn`),
 * properties by name (`P:p`; a method call reads the returns of every method of its name), each at an element depth
 * (0 = the value itself is called, 1 = its elements, ...). A source it cannot follow (a closure's parameter or capture, a static property, a
 * function a string may name) answers every array-literal string, the old over-approximation.
 */
final class CallableFlow
{
    /** Callback arguments of internal functions: name → argument positions (-1 = the last). */
    public const CB_ARGS = ['array_map' => [0], 'array_filter' => [1], 'array_reduce' => [1], 'array_walk' => [1],
        'array_walk_recursive' => [1], 'usort' => [1], 'uasort' => [1], 'uksort' => [1], 'call_user_func' => [0],
        'call_user_func_array' => [0], 'is_callable' => [0], 'iterator_apply' => [1], 'preg_replace_callback' => [1],
        'register_shutdown_function' => [0], 'set_error_handler' => [0], 'set_exception_handler' => [0],
        'spl_autoload_register' => [0], 'ob_start' => [0], 'forward_static_call' => [0], 'forward_static_call_array' => [0],
        'array_udiff' => [-1], 'array_uintersect' => [-1], 'array_diff_ukey' => [-1], 'array_intersect_ukey' => [-1],
        'array_udiff_assoc' => [-1], 'array_uintersect_assoc' => [-1], 'array_diff_uassoc' => [-1],
        'array_intersect_uassoc' => [-1], 'array_udiff_uassoc' => [-1, -2], 'array_uintersect_uassoc' => [-1, -2],
        'header_register_callback' => [0]];
    private const MAX_DEPTH = 4;

    /** @var array<string, array<int, array{0: Node, 1: string, 2: int}>> place → [value, fn, depth offset] */
    private static array $defs = [];
    /** @var array<string, array<int, array{0: Node[], 1: string}>> callee fn / `m:method` → [args, caller] */
    private static array $sites = [];
    /** @var array<int, array{0: Node, 1: string, 2: int}> called values: [value, fn, depth] */
    private static array $seeds = [];
    /** @var array<string, bool> string elements of array literals */
    private static array $arrStrs = [];
    /** @var array<string, bool> user functions collected */
    private static array $fns = [];

    /** @var array<string, bool> per solve */
    private static array $seen = [];
    /** @var array<string, bool> per solve: the answer */
    private static array $out = [];
    private static bool $all = false;
    /** @var array<string, FunctionDef> */
    private static array $byName = [];
    /** @var array<string, array{0: string, 1: int}> method fn → [lowercased method, leading `$this` params] */
    private static array $methOf = [];
    /** @var array<string, string[]> lowercased method → its fns */
    private static array $fnsOf = [];
    /** @var array<string, bool> */
    private static array $named = [];

    public static function reset(): void
    {
        self::$defs = [];
        self::$sites = [];
        self::$seeds = [];
        self::$arrStrs = [];
        self::$fns = [];
        self::$byName = [];
        self::$methOf = [];
        self::$fnsOf = [];
        self::$named = [];
        self::$seen = [];
        self::$out = [];
    }

    /** Record node `$n` of user function `$fn` (the reachable walk visits each node once). */
    public static function collect(Node $n, string $fn, bool $dynCallee): void
    {
        self::$fns[$fn] = true;
        if ($n instanceof StoreLocal) {
            self::$defs['L:' . $fn . ':' . $n->name][] = [$n->value, $fn, 0];
        } elseif ($n instanceof Foreach_) {
            self::$defs['L:' . $fn . ':' . $n->valueVar][] = [$n->array, $fn, 1];
        } elseif ($n instanceof StoreElement) {
            $off = -1;
            $b = $n->array;
            while ($b instanceof ArrayAccess_) {
                $b = $b->array;
                $off--;
            }
            $p = self::placeOf($b, $fn);
            if ($p !== '') {
                self::$defs[$p][] = [$n->value, $fn, $off];
            }
        } elseif ($n instanceof StoreProperty) {
            self::$defs['P:' . $n->property][] = [$n->value, $fn, 0];
        } elseif ($n instanceof Return_ && $n->value !== null) {
            self::$defs['R:' . $fn][] = [$n->value, $fn, 0];
        } elseif ($n instanceof Call) {
            self::$sites[$n->function][] = [$n->args, $fn];
            $pos = self::CB_ARGS[\strtolower($n->function)] ?? [];
            foreach ($pos as $i) {
                $a = $n->args[$i < 0 ? \count($n->args) + $i : $i] ?? null;
                if ($a !== null) {
                    self::$seeds[] = [$a, $fn, 0];
                }
            }
            if (\strtolower($n->function) === 'preg_replace_callback_array' && isset($n->args[0])) {
                self::$seeds[] = [$n->args[0], $fn, 1];
            }
        } elseif ($n instanceof MethodCall_) {
            self::$sites['m:' . \strtolower($n->method)][] = [$n->args, $fn];
        } elseif ($n instanceof StaticCall_) {
            self::$sites['m:' . \strtolower($n->method)][] = [$n->args, $fn];
            if (\strcasecmp($n->method, 'fromCallable') === 0 && isset($n->args[0])) {
                self::$seeds[] = [$n->args[0], $fn, 0];
            }
        } elseif ($n instanceof NewObj) {
            self::$sites['m:__construct'][] = [$n->args, $fn];
        } elseif ($n instanceof Invoke_ && $dynCallee) {
            self::$seeds[] = [$n->callee, $fn, 0];
        } elseif ($n instanceof ArrayLit) {
            foreach ($n->elements as $el) {
                if ($el->value instanceof StringConst) {
                    self::$arrStrs[$el->value->value] = true;
                }
            }
        }
    }

    /**
     * The array-literal strings that may be called.
     * @param array<string, FunctionDef> $byName
     * @param array<string, bool> $strLits every string literal of the user code (a function one names may be called with anything)
     * @return array<string, bool>
     */
    public static function solve(array $byName, ClassTable $ct, array $strLits): array
    {
        if (\count(self::$arrStrs) === 0 || \count(self::$seeds) === 0) {
            return [];
        }
        self::$byName = $byName;
        self::$seen = [];
        self::$out = [];
        self::$all = false;
        self::$named = [];
        foreach ($strLits as $s => $_) {
            self::$named[\strtolower(\ltrim((string)$s, '\\'))] = true;
        }
        self::$methOf = [];
        self::$fnsOf = [];
        foreach ($ct->classes as $c => $cd) {
            foreach ($cd->methodNames as $mn => $_) {
                $mfn = $ct->methodFn((string)$c, (string)$mn);
                $fd = $byName[$mfn] ?? null;
                if ($fd === null || isset(self::$methOf[$mfn])) {
                    continue;
                }
                $lc = \strtolower((string)$mn);
                self::$methOf[$mfn] = [$lc, \count($fd->params) > 0 && $fd->params[0]->name === 'this' ? 1 : 0];
                self::$fnsOf[$lc][] = $mfn;
            }
        }
        foreach (self::$seeds as [$v, $fn, $d]) {
            self::value($v, $fn, $d);
            if (self::$all) {
                return self::$arrStrs;
            }
        }
        $res = [];
        foreach (self::$out as $s => $_) {
            if (isset(self::$arrStrs[$s])) {
                $res[(string)$s] = true;
            }
        }
        return $res;
    }

    private static function placeOf(Node $b, string $fn): string
    {
        if ($b instanceof LoadLocal) {
            return 'L:' . $fn . ':' . $b->name;
        }
        if ($b instanceof PropertyAccess_) {
            return 'P:' . $b->property;
        }
        return '';
    }

    /** Value `$v` of function `$fn` is called at element depth `$d`. */
    private static function value(Node $v, string $fn, int $d): void
    {
        if (self::$all) {
            return;
        }
        if ($d > self::MAX_DEPTH) {
            self::$all = true;
            return;
        }
        if ($v instanceof StringConst) {
            if ($d === 0) {
                self::$out[$v->value] = true;
            }
        } elseif ($v instanceof ArrayLit) {
            foreach ($v->elements as $el) {
                if ($el->value instanceof \Compile\Mir\Spread_) {
                    self::value($el->value->operand, $fn, $d);
                } elseif ($d > 0) {
                    self::value($el->value, $fn, $d - 1);
                }
            }
        } elseif ($v instanceof LoadLocal || $v instanceof PropertyAccess_) {
            self::place(self::placeOf($v, $fn), $d);
        } elseif ($v instanceof ArrayAccess_) {
            self::value($v->array, $fn, $d + 1);
        } elseif ($v instanceof Ternary) {
            self::value($v->then ?? $v->cond, $fn, $d);
            self::value($v->else_, $fn, $d);
        } elseif ($v instanceof NullCoalesce_) {
            self::value($v->left, $fn, $d);
            self::value($v->right, $fn, $d);
        } elseif ($v instanceof StoreLocal) {
            self::value($v->value, $fn, $d);
        } elseif ($v instanceof Call) {
            if (isset(self::$fns[$v->function])) {
                self::place('R:' . $v->function, $d);
            } else {
                // an internal function: its result may be made of its arguments (array_merge, current, ...); a literal
                // argument may be a variadic pack (`array_merge(...)` gets `[[...], [...]]`), one level deeper
                foreach ($v->args as $a) {
                    self::value($a, $fn, $d);
                    if ($a instanceof ArrayLit) {
                        self::value($a, $fn, $d + 1);
                    }
                }
            }
        } elseif ($v instanceof MethodCall_ || $v instanceof StaticCall_) {
            foreach (self::$fnsOf[\strtolower($v->method)] ?? [] as $mfn) {
                self::place('R:' . $mfn, $d);
            }
        } elseif ($v instanceof \Compile\Mir\StaticProp_ || $v instanceof \Compile\Mir\Yield_ || $v instanceof \Compile\Mir\DynProp_
            || $v instanceof Invoke_) {
            self::$all = true;
        } elseif ($v instanceof \Compile\Mir\Box_ || $v instanceof \Compile\Mir\Cast || $v instanceof \Compile\Mir\MemoryOp_) {
            foreach ($v->children() as $c) {
                if ($c !== null) {
                    self::value($c, $fn, $d);
                }
            }
        }
    }

    private static function place(string $p, int $d): void
    {
        $key = $p . '@' . (string)$d;
        if ($p === '' || isset(self::$seen[$key]) || self::$all) {
            return;
        }
        self::$seen[$key] = true;
        $defs = self::$defs[$p] ?? [];
        foreach ($defs as [$v, $fn, $off]) {
            if ($d + $off >= 0) {
                self::value($v, $fn, $d + $off);
            }
        }
        if (!\str_starts_with($p, 'L:')) {
            return;
        }
        $cut = \strrpos($p, ':');
        $fn = \substr($p, 2, $cut - 2);
        $var = \substr($p, $cut + 1);
        $fd = self::$byName[$fn] ?? null;
        $idx = -1;
        foreach ($fd === null ? [] : $fd->params as $i => $prm) {
            if ($prm->name === $var) {
                $idx = $i;
            }
        }
        if ($idx < 0) {
            if (\count($defs) === 0 && $var !== 'this') {
                // a capture, a global, a by-reference out value: not followed
                self::$all = true;
            }
            return;
        }
        if (\str_starts_with($fn, '__closure_') || isset(self::$named[\strtolower($fn)]) || isset(self::$named[self::$methOf[$fn][0] ?? "\0"])) {
            // a closure's parameter, or a function a string names: any dynamic call may pass anything
            self::$all = true;
            return;
        }
        [$sk, $lead] = isset(self::$methOf[$fn]) ? ['m:' . self::$methOf[$fn][0], self::$methOf[$fn][1]] : [$fn, 0];
        if ($idx < $lead) {
            return;
        }
        $variadic = $fd !== null && $fd->params[$idx]->variadic;
        foreach (self::$sites[$sk] ?? [] as [$args, $caller]) {
            foreach ($args as $i => $a) {
                if ($variadic && $i >= $idx - $lead) {
                    // the variadic array's elements are the arguments
                    if ($a instanceof \Compile\Mir\Spread_) {
                        self::value($a->operand, $caller, $d);
                    } elseif ($d > 0) {
                        self::value($a, $caller, $d - 1);
                    }
                    continue;
                }
                if ($a instanceof \Compile\Mir\Spread_ && $i <= $idx - $lead) {
                    // `f(...$xs)`: the parameter is an element of the spread array
                    self::value($a->operand, $caller, $d + 1);
                } elseif ($i === $idx - $lead) {
                    self::value($a, $caller, $d);
                }
            }
        }
    }
}
