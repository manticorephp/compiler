<?php
// Native: a string / array callable passed to a `callable` parameter answers `instanceof Closure` true (the boundary made it a closure object).
// issue: #806
// @native
final class Inv { public function __invoke($v) { return true; } }
function cb(callable $c): bool { return $c instanceof Closure; }
var_dump(cb('strlen'), cb(fn() => 1), cb(new Inv()), cb([new Inv(), '__invoke']));
