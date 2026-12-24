<?php
// A dynamically callable method keeps the element type of its by-reference array parameter for direct callers,
// and every dynamic way of calling it still sees and writes the same values as php.
final class Item { public function __construct(public string $name) {} }
final class Bag {
    /** @param array<string, Item> $items */
    public static function add(array &$items, string $k): void { $items[$k] = new Item("n$k"); }
    /** @param array<string, Item> $items */
    public static function names(array $items): string { $o = ''; foreach ($items as $k => $i) $o .= "$k=" . $i->name . ' '; return $o; }
    /** @param int[] $xs */
    public static function push(array &$xs): void { $xs[] = count($xs) + 1; }
}
/** @var array<string, Item> $items */
$items = ['a' => new Item('na')];
Bag::add($items, 'b');
$m = $argc > 5 ? 'names' : 'add';
call_user_func_array([Bag::class, 'add'], [&$items, 'd']);
call_user_func_array('Bag::add', [&$items, 'e']);
(new ReflectionMethod(Bag::class, $m))->invokeArgs(null, [&$items, 'f']);
echo Bag::names($items), count($items), "\n";
$p = 'push';
$xs = [1, 2];
Bag::push($xs);
call_user_func_array([Bag::class, 'push'], [&$xs]);
(new ReflectionMethod(Bag::class, $p))->invokeArgs(null, [&$xs]);
echo implode(',', $xs), ' ', array_sum($xs), "\n";
