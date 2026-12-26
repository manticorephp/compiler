<?php

// Repeated is_a / is_subclass_of of runtime names: the same answer every time, strict and non-strict apart,
// through both the cached and the first walk.

interface Shape {}
interface Solid extends Shape {}
class Base implements Solid {}
class Cube extends Base {}
enum Suit { case Hearts; }
enum Rank: int { case Ace = 1; }

/** @return string[] */
function names(): array
{
    return ['Base', 'base', 'Cube', 'Shape', 'solid', 'Nope'];
}

function show(mixed $subject, string $target): string
{
    return (is_a($subject, $target, true) ? '1' : '0') . (is_subclass_of($subject, $target) ? '1' : '0') . (is_object($subject) ? (is_a($subject, $target) ? '1' : '0') : '-');
}

$subjects = [new Cube(), new Base(), 'Cube', 'cube', 'Base', 'Missing'];
for ($round = 0; $round < 2; $round++) {
    foreach ($subjects as $s) {
        $line = [];
        foreach (names() as $t) {
            $line[] = show($s, $t);
        }
        echo is_object($s) ? get_class($s) . '()' : $s, ' ', implode(' ', $line), "\n";
    }
    foreach ([Suit::Hearts, Rank::Ace] as $case) {
        echo get_class($case), ' ', show($case, 'UnitEnum'), ' ', show($case, 'BackedEnum'), ' ', show($case, 'Shape'), "\n";
    }
}
