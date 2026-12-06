<?php
// `$this->d[$k] ?? null` / `?? []` over a typed array of arrays: the element array, or the default
class Box {
    /** @var array<string, array<string, int>> */
    public array $d = ['a' => ['b' => 1, 'c' => 2]];
    public function get(mixed $o): mixed { return $this->d[$o] ?? null; }
    /** @return array<string, int> */
    public function getOr(string $o): array { return $this->d[$o] ?? ['none' => 0]; }
}
$b = new Box;
var_dump($b->get('a'), $b->get('zz'));
var_dump($b->getOr('a'), $b->getOr('q'));
$x = $b->getOr('a');
$x['b'] = 9;
echo $b->d['a']['b'], "\n";
