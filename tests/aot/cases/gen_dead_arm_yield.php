<?php
// A yield in an arm the compiler folds away still makes the function a generator
function empty_gen() { if (false) { yield 1; } }
function maybe() { if (PHP_INT_SIZE === 2) { yield 'x'; } elseif (true) { return 5; } }
foreach (empty_gen() as $v) { echo "X"; } echo "(empty)\n";
$g = maybe();
var_dump($g instanceof Generator);
foreach ($g as $v) { echo $v; }
var_dump($g->getReturn());
