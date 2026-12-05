<?php
// one front-end round (NBE_ROUNDS=1): PHP_SAPI (php_sapi_name), sscanf with output variables (__mc_scanf_vals /
// __mc_scanf_ret) and an #[Overload] stdlib variant (array_fill → array_fill__int) are demanded before round 0
echo PHP_SAPI, "\n";
$n = sscanf("age: 42 name: ada", "age: %d name: %s", $age, $name);
var_dump($n, $age, $name);
var_dump(array_fill(5, 3, 7));
