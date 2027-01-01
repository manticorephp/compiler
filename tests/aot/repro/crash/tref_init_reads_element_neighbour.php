<?php
// A nested write into a null element whose key equals the typed-box header segfaults in a program with typed references
// issue: #1191
class T { public int $n = 1; }
function f(): void { $a = [0x7E66000000000009 => null, 'y' => 'str', 'z' => 'w', 'q' => 2.5]; $a[0x7E66000000000009][] = 1; echo json_encode($a), "\n"; }
$t = new T; $r = &$t->n; $r = 2;
f();
