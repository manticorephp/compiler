<?php
// A static method reached only through a callable array with a run-time method name is "undefined" on LLVM
// issue: #1068
final class Bag {
    public static function add(array &$items, string $k): void { $items[] = $k; }
    public static function names(array $items): string { return implode(',', $items); }
}
$items = ['a'];
$m = $argc > 5 ? 'names' : 'add';
call_user_func_array([Bag::class, $m], [&$items, 'd']);
echo Bag::names($items), "\n";
