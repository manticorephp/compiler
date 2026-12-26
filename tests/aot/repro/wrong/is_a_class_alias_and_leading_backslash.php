<?php
// is_a()/is_subclass_of() of a runtime name ignore class_alias() and a leading backslash on LLVM
// issue: #1113

interface Shape {}
class Base implements Shape {}
class Cube extends Base {}

/** @return string[] */
function names(): array
{
    return ['Base', '\\Base', 'Later'];
}

function show(mixed $subject, string $target): string
{
    return (is_a($subject, $target, true) ? '1' : '0') . (is_subclass_of($subject, $target) ? '1' : '0');
}

for ($round = 0; $round < 2; $round++) {
    foreach ([new Cube(), 'Cube', '\\Cube', 'LaterSubject'] as $s) {
        $line = [];
        foreach (names() as $t) {
            $line[] = show($s, $t);
        }
        echo is_object($s) ? get_class($s) . '()' : $s, ' ', implode(' ', $line), "\n";
    }
    if ($round === 0) {
        class_alias('Base', 'Later');
        class_alias('Cube', 'LaterSubject');
    }
}
