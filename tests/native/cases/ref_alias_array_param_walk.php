<?php
// `$e = &$t; $e = &$e[$k];`: a by-ref / by-value array parameter aliased to a name that walks into its elements
function &g(array &$t, string $k): mixed { $e = &$t; $e = &$e[$k]; return $e; }
function w() { $t = ['q' => 1]; $r = &g($t, 'a'); $r = 'x1'; unset($r); return $t; }
function w2() { $t = []; $r = &g($t, 'a'); $r = 'x1'; unset($r); echo json_encode($t), "\n"; return $t; }
function by_value(array $m, string $k) { $e = &$m; $e = &$e[$k]; $e = 5; return $m; }
function by_ref(array &$m, string $k) { $p = null; $e = &$m; $p = &$e; $e = &$e[$k]; $e = 5; $p['z'] = 1; }
$q = w(); echo $q['a'], "\n"; $q = w2(); echo $q['a'], "\n";
echo json_encode(by_value(['a' => ['b' => 1], 'c' => 2], 'a')), "\n";
$a = ['a' => ['b' => 1], 'c' => 2]; by_ref($a, 'a'); echo json_encode($a), "\n";
function mixedIn($v) { try { by_ref($v, 'a'); echo json_encode($v), "\n"; } catch (TypeError $e) { echo substr($e->getMessage(), 0, 62), "\n"; } }
mixedIn(['a' => 1]); mixedIn(7);
class AC {
    public static function expand(array $m): array {
        $tree = [];
        foreach ($m as $id => $v) { $r = &self::get($tree, explode('.', $id)); $r = $v; unset($r); }
        return $tree;
    }
    private static function &get(array &$tree, array $parts): mixed {
        $elem = &$tree; $parentOfElem = null;
        foreach ($parts as $i => $part) {
            if (isset($elem[$part]) && \is_string($elem[$part])) { $elem = &$elem[implode('.', \array_slice($parts, $i))]; break; }
            $parentOfElem = &$elem;
            $elem = &$elem[$part];
        }
        if ($elem && \is_array($elem) && $parentOfElem) { self::cancel($parentOfElem, $part, $elem); }
        return $elem;
    }
    private static function cancel(array &$tree, string $prefix, array $node): void {
        $prefix .= '.';
        foreach ($node as $id => $value) {
            if (\is_string($value)) { $tree[$prefix . $id] = $value; } else { self::cancel($tree, $prefix . $id, $value); }
        }
    }
}
var_dump(AC::expand(['foo.bar' => 't1', 'a.b.c' => 'x', 'foo' => 't2', 'z' => 'q', 'z.w' => 'r']));
for ($i = 0, $m0 = 0; $i < 60000; $i++) {
    AC::expand(['foo.bar' => 't' . $i, 'foo' => 'u' . $i, 'a.b' => str_repeat('x', 200) . $i]); by_value(['a' => ['s' . $i]], 'a');
    if ($i === 5000) { $m0 = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $m0 < 4000000 ? "flat\n" : 'grew ' . (memory_get_peak_usage() - $m0) . "\n";
