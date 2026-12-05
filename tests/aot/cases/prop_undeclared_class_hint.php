<?php
final class Holder
{
    public function __construct(private ?\Missing\ClockInterface $clock = null, public int $n = 1) {}
    public function hasClock(): bool { return $this->clock !== null; }
    public function reset(): void { $this->clock = null; }
}
$h = new Holder(null, 3);
var_dump($h->hasClock());
$h->reset();
echo $h->n, "\n";
