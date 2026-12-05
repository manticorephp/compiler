<?php
// string-keyed literals written entry by entry: small and past the index threshold, duplicate / numeric keys, a value that throws midway
// @nbe-check
function boom(): int { throw new RuntimeException("boom"); }
$sum = 0;
for ($i = 0; $i < 3; $i++) {
    $u = ["id" => $i, "name" => "user$i", "age" => 33];
    $u["age"] += $i;
    $u["new"] = 1;
    $sum += $u["id"] + $u["age"] + strlen($u["name"]) + count($u);
    $big = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6, 'g' => 7, 'h' => 8, 'i' => 9, 'j' => $i];
    $sum += $big['j'] + $big['h'] + (isset($big['z']) ? 100 : 0);
    unset($big['a']);
    $big['k'] = 11;
    $sum += array_sum($big);
}
var_dump($sum);
var_dump(["x" => 1, "x" => 2, "10" => 3, "y" => 4]);
var_dump(array_keys(["p" => "q", "r" => "s"]), ["s" => "t"] === ["s" => "t"]);
try {
    $x = ["k" => "v" . $sum, "m" => boom()];
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
foreach (["one" => 1, "two" => 2.5, "three" => "3"] as $k => $v) { echo $k, '=', $v, "\n"; }
echo json_encode([0.1, 3.25, -1999.99, 100.0, 1e14, 1e-5, 0.0001, 1/3, 2.5e-7, -0.0]), "\n";
