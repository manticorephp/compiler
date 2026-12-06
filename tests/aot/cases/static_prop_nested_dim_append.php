<?php
// A nested append into a static array property (`self::$d[$k][] = $v`) loses or mixes up the outer keys
final class F
{
    /** @var array<string, int[]> */
    private static array $d = [];
    public static function add(string $k, int $v): void { self::$d['L:' . $k][] = $v; }
    public static function show(): void { var_dump(self::$d); }
}
F::add('a', 1);
F::add('b', 2);
F::add('a', 3);
F::show();
final class G
{
    /** @var array<string, int[]> */
    public array $d = [];
    public function add(string $k): void { $this->d['L:' . $k][] = 1; }
}
$g = new G();
$g->add('a');
$g->add('b');
var_dump(array_keys($g->d));
