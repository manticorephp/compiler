<?php
// a typed-array property returned from a cell-element array function (`return self::asA($n)->live;`): the boxed copy is the +1, the borrowed source keeps its count (it was freed on the first call); fresh and local sources do not leak
final class Op { public function __construct(public string $n) {} }
abstract class Node { public function __construct(public string $kind) {} }
final class A extends Node { /** @var array<string, Op> */ public array $live = []; public function __construct() { parent::__construct('a'); } }
final class B extends Node { /** @var array<string, mixed> */ public array $live = []; public function __construct() { parent::__construct('b'); } }
final class S {
    private static function asA(Node $n): A { return $n; }
    private static function asB(Node $n): B { return $n; }
    /** @return array<string, mixed> */
    public static function live(Node $n): array
    {
        $k = $n->kind;
        if ($k === 'a') { return self::asA($n)->live; }
        if ($k === 'b') { return self::asB($n)->live; }
        return [];
    }
}
$a = new A(); $a->live = ['p' => new Op('p'), 'q' => new Op('q')];
$b = new B(); $b->live = ['z' => 1];
for ($i = 0; $i < 3; $i++) {
    foreach (S::live($a) as $k => $o) { echo $k, $o->n, ' '; }
    foreach (S::live($b) as $k => $o) { echo $k, $o, ' '; }
    $junk = []; for ($j = 0; $j < 100; $j++) { $junk[] = [$j, 'x' . $j]; }
    echo "\n";
}
final class Mk {
    /** @return Op[] */
    public static function ops(int $i): array { return [new Op('o' . $i)]; }
    /** @return array<int, mixed> */
    public static function fresh(int $i): array { return self::ops($i); }
    /** @return array<int, mixed> */
    public static function local(int $i): array { $x = self::ops($i); $x[] = new Op('l'); return $x; }
}
echo Mk::fresh(1)[0]->n, ' ', count(Mk::local(2)), "\n";
$m0 = 0;
for ($i = 0; $i < 30000; $i++) {
    $f = Mk::fresh($i); $l = Mk::local($i);
    if ($i === 1000) { $m0 = memory_get_peak_usage(); }
}
echo memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "leak\n";
