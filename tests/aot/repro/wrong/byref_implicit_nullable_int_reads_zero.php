<?php
// A by-reference `int &$p = null` parameter given a null element reads int(0) instead of NULL
// issue: #989
$imp = function (int &$p = null) { var_dump($p); };
$a = [null];
$imp($a[0]);
var_dump($a[0]);
