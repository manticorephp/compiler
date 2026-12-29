<?php
// func_get_args() drops an element when fixed arguments precede an unpacked variadic list
function v($x, ...$a) { echo json_encode(func_get_args()), "\n"; }
$a = [3, 4]; v(1, 2, ...$a); v(1, ...$a);
