<?php
// @nbe-openssl
final class Item
{
    public function __construct(public string $name, public int $w) {}
}

function show(mixed $a): void
{
    $out = [];
    foreach ($a as $k => $v) {
        $out[] = $k . "=" . (is_object($v) ? $v->name : (is_array($v) ? "[" . implode(",", $v) . "]" : var_export($v, true)));
    }
    echo implode(" ", $out), "\n";
}

$nums = [5, 3, 8, 1, 9, 2];
$words = ["pear", "Apple", "fig", "banana", "Cherry", "date"];
$assoc = ["b" => 2, "a" => 3, "c" => 1, "d" => 3];
$k = 10;

show(array_map(fn($x) => $x * 2, $nums));
show(array_map(fn(int $x): int => $x + $k, $assoc));
show(array_map('strtoupper', $words));
show(array_filter($nums, fn($x) => $x % 2 === 1));
show(array_filter($assoc, fn($k) => $k !== "a", ARRAY_FILTER_USE_KEY));
show(array_filter($assoc, fn($v, $k) => $v > 1 && $k !== "d", ARRAY_FILTER_USE_BOTH));
show(array_filter([0, 1, "", "x", null, [], [1]]));
echo array_reduce($nums, fn($c, $x) => $c + $x, 0), " ", array_reduce($words, fn($c, $w) => $c . $w[0], ">"), "\n";

$copy = $nums;
array_walk($copy, function (int &$v, int $i): void { $v = $v * 10 + $i; });
show($copy);

$items = [new Item("a", 3), new Item("b", 1), new Item("c", 3), new Item("d", 2), new Item("e", 1)];
usort($items, fn(Item $x, Item $y): int => $x->w <=> $y->w);
show($items);
usort($items, fn(Item $x, Item $y): int => $y->w <=> $x->w);
show($items);
$ua = $assoc;
uasort($ua, fn($x, $y) => $x <=> $y);
show($ua);
$uk = $assoc;
uksort($uk, fn($x, $y) => strcmp($y, $x));
show($uk);
$w2 = $words;
usort($w2, 'strcasecmp');
show($w2);

$s1 = $nums; sort($s1); show($s1);
$s2 = $nums; rsort($s2); show($s2);
$s3 = $words; sort($s3); show($s3);
$s4 = $words; sort($s4, SORT_FLAG_CASE | SORT_STRING); show($s4);
$s5 = ["10", "9", "2", "1"]; sort($s5, SORT_STRING); show($s5);
$s6 = ["10", "9", "2", "1"]; sort($s6); show($s6);
$s7 = ["img12", "img10", "img2", "img1"]; sort($s7, SORT_NATURAL); show($s7);
$s8 = $assoc; asort($s8); show($s8);
$s9 = $assoc; arsort($s9); show($s9);
$s10 = $assoc; ksort($s10); show($s10);
$s11 = $assoc; krsort($s11); show($s11);

var_dump(array_search(3, $assoc), array_search("3", $assoc), array_search("3", $assoc, true), array_search(7, $nums));
