<?php
// A local array iterated by the foreach that returns is destroyed inside the enclosing try on the native backend, which catches what php raises in the caller.
// issue: #1058
// @native
class D { function __destruct() { throw new Exception('dtor'); } }
function f() { try { $l = [new D]; foreach ($l as $v) { unset($v); return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } }
try { var_dump(f()); } catch (Exception $e) { echo "outer ", $e->getMessage(), "\n"; }
