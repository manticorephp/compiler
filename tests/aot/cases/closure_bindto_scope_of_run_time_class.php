<?php
// bindTo() on a closure property, the scope computed at the call
class Q
{
    public ?\Closure $c = null;
    private int $v = 7;

    public function get(object $o): int
    {
        return ($this->c->bindTo($o, $o::class))();
    }

    public function sum(object $o, int $n): int
    {
        return $this->c->call($o, \strlen(\str_repeat('a', $n)));
    }
}
$q = new Q();
$q->c = function (int $n = 1) { return $this->v * $n; };
echo $q->get($q), ' ', $q->sum($q, 3), "\n";
