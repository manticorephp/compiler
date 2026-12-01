<?php
// LLVM: parent::m() in a closure rebound with bindTo($o, $o::class) raises Call to undefined method object::m().
// issue: #864
class Bag { protected array $p = ['a' => 1]; public function get(string $n): mixed { return $this->p[$n] ?? null; } }
class EnvBag extends Bag { public function get(string $n): mixed { return 'env:' . parent::get($n); } }
abstract class Desc {
    public function defaults(Bag $bag, string $n): mixed {
        $get = fn (string $name) => parent::get($name);
        $get = $get->bindTo($bag, $bag::class);
        return $get($n);
    }
}
class D extends Desc {}
$d = new D;
var_dump($d->defaults(new EnvBag, 'a'), (new EnvBag)->get('a'));
$n = 0;
for ($i = 0; $i < 20000; $i++) { $n += strlen((string)$d->defaults(new EnvBag, 'a')); }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { $n += strlen((string)$d->defaults(new EnvBag, 'a')); }
echo $n, ' ', memory_get_peak_usage() - $m0 < 200000 ? 'flat' : 'grows', "\n";
