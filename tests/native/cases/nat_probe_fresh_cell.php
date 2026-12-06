<?php
final class Prm { public function __construct(public bool $byRef) {} }
final class Fd {
    /** @param Prm[] $params */
    public function __construct(public array $params) {}
}
final class T {
    /** @var array<string, Fd> */
    public array $callees = [];
    public function refAt(string $f, int $i): bool { return ($this->callees[$f] ?? null)?->params[$i]->byRef ?? false; }
}
$t = new T();
$t->callees['a'] = new Fd([new Prm(false), new Prm(true)]);
echo \json_encode([$t->refAt('a', 1), $t->refAt('a', 0), $t->refAt('a', 5), $t->refAt('zz', 0)]), "\n";
$m0 = 0; $n = 0;
for ($i = 0; $i < 30000; $i++) {
    $t->callees['b' . ($i % 50)] = new Fd([new Prm(true)]);
    $n += $t->refAt('b' . ($i % 50), 0) ? 1 : 0;
    if ($i === 100) { $m0 = memory_get_peak_usage(); }
}
echo $n, ' ', memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grows\n";
