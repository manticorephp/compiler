<?php
// stdlib / prelude array functions without callbacks, compiled from their PHP bodies
$a = [3, 1, 2];
echo implode(",", array_keys(["x" => 1, "y" => 2])), "\n";
echo implode(",", array_values(["x" => 1, "y" => 2])), "\n";
var_dump(in_array(2, $a), array_search(2, $a), array_search(9, $a));
echo implode(",", array_slice([1, 2, 3, 4, 5], 1, 3)), "|", implode(",", array_slice([1, 2, 3], -2)), "\n";
echo implode(",", array_merge([1, 2], [3, 4])), "\n";
echo implode(",", array_reverse($a)), "\n";
echo implode("|", explode(",", "a,b,,c")), "|", count(explode(" ", "one two")), "\n";
echo implode(",", range(1, 5)), "|", implode(",", range(10, 0, 5)), "|", implode(",", range('a', 'e')), "\n";
echo count(array_fill(0, 3, "z")), "\n";
echo implode(",", array_unique([1, 2, 2, 3, 1])), "\n";
echo implode(",", array_flip(["a", "b"])), "\n";
echo array_sum([1, 2, 3]), " ", array_product([2, 3]), "\n";
echo implode(",", str_split("abcdef", 2)), "\n";
echo implode(",", array_chunk([1, 2, 3], 2)[1]), "\n";
print_r(array_combine(["k1", "k2"], [1, 2]));
print_r(array_diff([1, 2, 3], [2]));
print_r(array_intersect([1, 2, 3], [2, 3, 4]));
var_dump(array_is_list([1, 2]), array_is_list([1 => 1]), array_key_exists("x", ["x" => null]));
echo implode(",", array_keys(["p" => 1, "q" => 2, "r" => 1], 1)), "\n";
