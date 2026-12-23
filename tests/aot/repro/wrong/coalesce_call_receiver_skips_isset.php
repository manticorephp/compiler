<?php
// `f()->p ?? d` and empty(f()->p) read through __get without asking __isset
// issue: #983
class M { public function __isset($n) { echo "isset "; return true; } public function __get($n) { echo "get "; return 1; } }
function mk(): M { return new M; }
var_dump(mk()->a ?? 5, empty(mk()->z));
