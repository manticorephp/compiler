<?php
// Binding a ?array property to a reference of a local array crashes in the native binary.
// issue: #1177
class D { public ?array $n = [1, 2]; }
function bind(D $d): void { $n = [7]; $d->n = &$n; }
$d = new D;
bind($d);
echo json_encode($d), "\n";
