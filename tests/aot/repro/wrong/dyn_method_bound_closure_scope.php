<?php
// $o->$m() on an inaccessible method inside a Closure::bind-scoped closure names "global scope" instead of the bound scope
// issue: #951
class Box { private function hid(): string { return 'h'; } }
class Other {}
$f = function (Box $o, string $m): string { try { return $o->$m(); } catch (\Error $e) { return $e->getMessage(); } };
echo Closure::bind($f, null, Other::class)(new Box(), 'hid'), "\n";
