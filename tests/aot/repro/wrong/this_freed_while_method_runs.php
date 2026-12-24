<?php
// `$this` is freed while its method still runs when the method clears the last variable holding the object.
// issue: #1043
class I {
    public string $n;
    public function __construct() { $this->n = str_repeat('i', 4); }
    public function m(): string { global $g; $g = null; $j = str_repeat('jj', 2); return $this->n; }
    public function __invoke(): string { global $g; $g = null; $j = str_repeat('jj', 2); return $this->n; }
}
$g = new I; echo $g->m(), "\n";
$g = new I; echo $g(), "\n";
$g = [new I, 'm']; echo $g(), "\n";
