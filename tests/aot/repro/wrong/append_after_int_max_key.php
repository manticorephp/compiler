<?php
// `$a[] = v` after a PHP_INT_MAX key overwrites that element instead of throwing "next element is already occupied"
// issue: #1137
$a = [PHP_INT_MAX => 'a'];
try {
    $a[] = 'b';
    var_dump($a);
} catch (\Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
