<?php
// A spread into a method whose omitted default is `new C()` evaluates the default once per call, in the callee
class Box { public static int $made = 0; public function __construct(public string $tag = 'box') { self::$made++; } public function __destruct() { echo "drop {$this->tag}\n"; } }
class Svc {
    public function run(int $a, string $s = 'x', Box $nb = new Box('fresh'), array $xs = [1, 2]): string { return $a . $s . $nb->tag . count($xs); }
}
$args = [1];
echo (new Svc())->run(...$args), ' ', Box::$made, "\n";
$args = [2, 'y'];
echo (new Svc())->run(...$args), ' ', Box::$made, "\n";
$args = [3, 'z', new Box('given')];
echo (new Svc())->run(...$args), ' ', Box::$made, "\n";
unset($args);
$f = [new Svc(), 'run'];
echo $f(4), ' ', Box::$made, "\n";
echo call_user_func_array([new Svc(), 'run'], ['a' => 5, 'xs' => []]), ' ', Box::$made, "\n";
echo "end\n";
