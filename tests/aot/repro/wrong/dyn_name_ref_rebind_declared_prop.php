<?php
// Rebinding a declared property by a dynamic name to an array element reference (`$o->$n = &$a[$k]` twice) prints an address (LLVM) or crashes (native).
// issue: #891
class P { public $a; public $b; }
$refs = [1 => 'one', 2 => 'two'];
$p = new P;
$n = 'b';
$p->$n = &$refs[2];
echo $p->b, "\n";
$p->$n = &$refs[1];
echo $p->b, "\n";
echo $refs[2], "\n";
