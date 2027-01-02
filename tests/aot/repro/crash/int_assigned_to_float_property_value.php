<?php
// An int assigned to a float property and used as a value crashes the compiler or prints raw bits
// issue: #1164
class P { public float $f = 1.5; }
$p = new P;
var_dump($p->f = 3);
var_dump($p->f);
