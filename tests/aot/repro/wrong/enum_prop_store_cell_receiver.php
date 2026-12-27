<?php
// a property store on a `mixed` receiver holding an enum case dies with a bare Error (LLVM backend)
// issue: #1119
enum Unit { case A; case B; }
enum Backed: string { case X = 'x'; }
enum Num: int { case One = 1; }
class Box { public $name = ''; public $value = 0; public $other = 0; }
/** @return mixed */
function pick(int $i): mixed
{
    return [Unit::A, Backed::X, Num::One, new Box(), Unit::B][$i];
}
for ($i = 0; $i < 5; $i++) {
    $o = pick($i);
    foreach (['name', 'value', 'other'] as $p) {
        try {
            if ($p === 'name') $o->name = 'n';
            elseif ($p === 'value') $o->value = 7;
            else $o->other = 3;
            echo "stored $p\n";
        } catch (Error $e) {
            echo get_class($e), ': ', $e->getMessage(), "\n";
        }
    }
}
