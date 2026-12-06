<?php
// @nbe-openssl
// new $c(...$assoc): string keys bind constructor parameters by name, skipped ones take their defaults.
class Def { public function __construct(public $a = 1, public $b = "d", public array $c = [7]) {} }
class Two { public function __construct(public readonly int $x, public readonly string $y = "yy") {} }
class Child extends Two {}
class Plain {}
class Req { public function __construct(public int $a, public int $b) {} }
function mk(string $c, array $a): string
{
    try {
        return json_encode(new $c(...$a));
    } catch (\Throwable $e) {
        return get_class($e) . ": " . $e->getMessage();
    }
}
echo mk("Def", ["b" => "nm"]), "\n";
echo mk("Def", ["c" => [1, 2]]), "\n";
echo mk("Def", [5, "c" => []]), "\n";
echo mk("Two", ["y" => "k", "x" => 9]), "\n";
echo mk("Child", ["x" => 4]), "\n";
echo mk("Two", [3, "x" => 4]), "\n";
echo mk("Two", ["z" => 1]), "\n";
echo mk("Plain", ["a" => 1]), "\n";
echo mk("Req", ["b" => 2]), "\n";
echo mk("Req", ["b" => 2, "a" => 1]), "\n";
