<?php
// @nbe-check
// `return $this->p ?? parent::get()` from an `array` method whose arms differ in shape (a borrowed property, a fresh
// call): every arm gives its +1, as the plan reads an erased-array return
function mix(int $i): mixed { return $i > 0 ? 'v' . $i : $i; }
class Bag {
    /** @return string[][] */
    public function getEnv(): array { $a = []; $a['p' . \mt_rand(1, 1)] = ['x' => 'y']; $a['q'] = ['z' => (string)mix(2)]; return $a; }
}
final class MBag extends Bag {
    private array $processed;
    public function freeze(): void { $this->processed = [[mix(3)], [mix(0)]]; }
    public function getEnv(): array { return $this->processed ?? parent::getEnv(); }
}
function merge(Bag $other): int
{
    $env = $other->getEnv();
    $n = 0;
    foreach ($env as $k => $v) { $n += \strlen((string)$k) + count($v); }
    return $n;
}
for ($i = 0; $i < 3; $i++) {
    $b = new MBag();
    echo merge($b), ' ';
    $b->freeze();
    echo merge($b), ' ', merge($b), ' ', merge($b), "\n";
    $junk = [str_repeat('j', $i + 1), [1, 2, 3], ['k' => 'v']];
}
