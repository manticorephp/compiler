<?php
interface Cfg { public function dataClass(): ?string; }
final class ArrCfg implements Cfg {
    public function __construct(private ?string $d) {}
    public function dataClass(): ?string { return $this->d; }
}
final class NoCfg implements Cfg {
    public function dataClass(): ?string { return null; }
}
function pick(array $list, int $i): mixed { return $list[$i]; }
function kind(array $l, int $i): string {
    $c = pick($l, $i);
    return gettype($c->dataClass());
}
final class Magic { public function __call(string $n, array $a): mixed { return null; } }
$l = [new ArrCfg(null), new ArrCfg("X"), new NoCfg, new Magic];
echo kind($l, 0), " ", kind($l, 1), " ", kind($l, 2), " ", kind($l, 3), "\n";
