<?php
function f(array &$a) { try { foreach ($a as &$v) {} $b = $a; $v = 9; echo $b[2], "\n"; } finally { echo "f\n"; } }
function g(array &$a) { try { echo "t\n"; } catch (\Exception $e) { foreach ($a as &$v) {} $b = $a; $v = 9; echo $b[2], "\n"; } }
function h(array &$a) { try { echo "t\n"; } finally { foreach ($a as &$v) {} $b = $a; $v = 9; echo $b[2], "\n"; } }
$a = [1,2,3]; f($a);
$a = [1,2,3]; h($a);
$a = [1,2,3]; g($a);
