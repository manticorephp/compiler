<?php
// A by-ref argument that is an element of an erased-element array property: the buffer is cellified, the element boxed.
class Pool {
    private array $nonces = [];
    public function add(string $pool, string $k, $v): void {
        $this->nonces[$pool] = [$k => $v] + ($this->nonces[$pool] ?? []);
        if (\count($this->nonces[$pool]) > 2) {
            array_pop($this->nonces[$pool]);
        }
    }
    public function order(string $pool): void { ksort($this->nonces[$pool]); }
    public function dump(): string { return json_encode($this->nonces); }
}
$p = new Pool;
foreach (['c' => 3, 'a' => 1, 'b' => [2], 'd' => 'x'] as $k => $v) { $p->add('p', $k, $v); }
$p->order('p');
echo $p->dump(), "\n";
