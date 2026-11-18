<?php
class Foo {}
function show(mixed $v): void { echo gettype($v), " ", get_debug_type($v), " ", is_numeric($v) ? "num" : "-", "\n"; }
show(1); show(2.5); show("12"); show(" 1e3 "); show("abc"); show(true); show(null); show([1]); show(new Foo());
echo dechex(255), " ", dechex(-1), " ", addslashes("O'Re\"il\\ly"), "\n";
echo strcspn("hello world", "ow"), " ", strcspn("abc", "x"), " ", strcspn("abcdhello", "l", -5, -1), "\n";
