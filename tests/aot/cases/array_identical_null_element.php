<?php
final class P {}
function s(int $x): ?string { return $x ? "a" : null; }
function o(int $x): ?P { static $p = new P(); return $x ? $p : null; }
$h = [s(1), s(0)];
var_dump($h === ['a', null], ['a', null] === $h, $h == ['a', null], $h === ['a', ''], $h <=> ['a', null]);
$q = [o(1), o(0)];
var_dump($q === [o(1), null], $q === [o(1), o(1)]);
