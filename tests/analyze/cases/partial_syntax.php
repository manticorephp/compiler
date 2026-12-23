<?php

declare(strict_types=1);

function f(int $a, int $b): int { return $a + $b; }
function takes(Closure $c): void {}

class C
{
    public function m(int $x, int $y): int { return $x + $y; }
    public static function s(int $x, int $y): int { return $x - $y; }
}

takes(f(?, 1));
takes(f(a: ?, b: 2));
takes(f(b: ?, a: 1));
takes(f(1, ...));
takes(f(?, ...));
takes((new C())->m(?, 1));
takes(C::s(1, ?));
$g = 'f';
takes($g(?, 1));

function n(string $s): void {}
n(f(?, 1));
