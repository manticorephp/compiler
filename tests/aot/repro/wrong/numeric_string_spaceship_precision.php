<?php
// Two integer strings past int64 that share a double compare equal: <=> drops php's strcmp fallback
// issue: #1088
$a = '18446744073709551615000000000';
$b = '18446744073709551616000000000';
var_dump($a <=> $b, $a == $b);
