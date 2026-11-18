<?php
// Static property defaults that are no link-time constants: literal arrays, folded constant arithmetic,
// namespaced / define()d / predefined constants; typed, untyped (cell) and float slots.
namespace N;

const X = 5;
define('Y', 7);

class U
{
    public static array $a = [X, Y, \PHP_INT_SIZE, \CURLE_OK];
    public static int $b = X + 1;
    public static float $f = X / 2;
    public static string $s = 'k' . X;
    public static $m = ['x' => X, 'y' => [Y]];
    /** @var array<string, int> */
    public static array $h = ['one' => 1, 'two' => X * 2];
}

echo implode(',', U::$a), '|', U::$b, '|', U::$f, '|', U::$s, "\n";
echo U::$m['x'], ',', U::$m['y'][0], ',', U::$h['two'], "\n";
$t = U::$a; $t[] = 9; U::$a = $t;
U::$b++;
echo \count(U::$a), ' ', U::$b, "\n";
U::$m = 'replaced';
echo U::$m, "\n";
