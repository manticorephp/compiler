<?php
final class B { public function k(): string { return '_x'; } }
function d2() { $b = new B; var_dump(empty($_SESSION[$b->k()])); }
function d3() { $b = new B; var_dump(empty($_GET[$key = $b->k()])); unset($_GET[$key]); }
$_SESSION = [];
d2();
d3();
$_SESSION['_x'] = [1];
d2();
