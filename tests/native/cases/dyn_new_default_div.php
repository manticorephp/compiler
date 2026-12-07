<?php
final class Bar {
    public float $min = 0;
    public function __construct(public int $max = 0, float $every = 1 / 25) { $this->min = $every; }
}
$c = 'Bar';
$b = new $c(3);
var_dump($b->min, $b->max);
$b = new $c(4, 0.5);
var_dump($b->min);
