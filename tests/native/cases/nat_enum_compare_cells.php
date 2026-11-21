<?php
// Enum cases through cells compare by identity: two cases are unequal and uncomparable.
enum E { case A; case B; }
function mixedOf(mixed $v): mixed { return $v; }
$ca = mixedOf(E::A); $cb = mixedOf(E::B);
var_dump($ca == $cb, $ca == $ca, $ca <=> $cb, $cb <=> $ca, $ca <=> $ca, $ca < $cb, $ca > $cb);
