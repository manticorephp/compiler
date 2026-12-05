<?php
// An undefined variable passed to a typed by-reference int parameter raises no TypeError (php: null given).
// issue: #816
function f(int &$s): int { $s = 5; return 1; }
try { f($st); echo "no error ", $st, "\n"; } catch (TypeError $e) { echo "TypeError\n"; }
