<?php
// A float local keeps its type through both prefix and postfix updates.
$p = count([1, 2, 3, 4]) / 4.0;
--$p;
var_dump($p);
$q = 2.5;
var_dump($q++);
var_dump(++$q);
var_dump($q);
var_dump($q--);
var_dump($q);
