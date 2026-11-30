<?php
final class Src
{
    private array $m = [];
    public function fill(): void { $this->m['a'] = ['x']; $this->m['b'] = ['y', 'z']; }
    /** @return string[][] */
    public function all(): array { return $this->m; }
    /** @return array<string, int> */
    public function counts(): array { return array_values(array_map('count', $this->m)); }
}
$s = new Src();
$s->fill();
foreach ($s->all() as $k => $v) { echo $k, ' => ', implode(',', $v), "\n"; }
foreach ($s->counts() as $k => $v) { echo var_export($k, true), ' => ', $v, "\n"; }
