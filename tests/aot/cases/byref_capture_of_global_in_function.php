<?php
// A closure that captures by reference a name the enclosing function bound with `global` (`global $g; function () use (&$g) {...}`) crashes (SIGSEGV).
function f(): void
{
    global $g;
    $h = function () use (&$g): void { $g .= "!"; };
    $h();
}
$g = "hi";
f();
echo $g, "\n";
