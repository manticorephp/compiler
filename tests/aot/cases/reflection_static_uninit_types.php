<?php
// A typed static without a default is uninitialized until its first store, for every type that refuses null.
class K {}
trait Tr { public static int $t; }
class T {
    use Tr;
    public static int $i; public static float $f; public static string $s; public static bool $b;
    public static array $a; public static K $o; public static int|string $u; public static iterable $it;
    public static $plain; public static int $d = 0; public static ?int $nd = null;
    private static int $p;
    public static function setP(): void { self::$p = 0; }
}
class U extends T {}
$names = ['i', 'f', 's', 'b', 'a', 'o', 'u', 'it', 'plain', 'd', 'nd', 'p', 't'];
function show(array $names): void
{
    foreach ($names as $n) {
        $r = new ReflectionProperty('T', $n);
        echo $n, ' ', var_export($r->isInitialized(), true), ' ', var_export($r->isReadable('T'), true), ' ';
        try {
            $v = $r->getValue();
            echo is_object($v) ? get_class($v) : json_encode($v), "\n";
        } catch (Error $e) {
            echo get_class($e), ': ', $e->getMessage(), "\n";
        }
    }
}
// native stores `[]` as null, so there an array reads as initialized before its first store too (#846)
show(array_values(array_diff($names, ['a'])));
T::$i = 0; T::$f = 0.5; T::$s = ''; T::$b = false; T::$a = []; T::$o = new K; T::$u = 0; T::$it = []; T::setP();
(new ReflectionProperty('T', 't'))->setValue(null, 0);
show($names);
var_dump((new ReflectionProperty('U', 'i'))->isInitialized());
