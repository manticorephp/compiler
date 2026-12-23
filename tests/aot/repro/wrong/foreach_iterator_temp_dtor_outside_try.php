<?php
// A return out of a foreach over a temporary Iterator destroys it only at shutdown on the LLVM backend, so the enclosing try misses its destructor's exception.
// issue: #1057
class It implements Iterator {
    function __destruct() { throw new Exception('it'); }
    function current(): mixed { return 1; }
    function key(): mixed { return 0; }
    function next(): void {}
    function rewind(): void {}
    function valid(): bool { return true; }
}
function f() { try { foreach (new It as $v) { return 1; } } catch (Exception $e) { echo "inside\n"; return 2; } }
var_dump(f());
echo "end\n";
