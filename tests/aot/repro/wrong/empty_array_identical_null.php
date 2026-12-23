<?php
// native: an empty array is identical to null
// issue: #1029
// @native
$e = [];
var_dump($e === null);
$a = [[1], []];
var_dump($a[1] === null);
