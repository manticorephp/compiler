<?php
function bump(array &$out): int { $out[] = 9; return \count($out); }
final class Holder {
    public function __construct(private \Closure $f) {}
    public function run(array $a): string { $n = ($this->f)($a); return $n . ':' . \implode(',', $a); }
}
$h = new Holder(bump(...));
echo $h->run([1, 2]), "\n";
$g = new Holder(fn(array $x): int => \count($x));
echo $g->run([5]), "\n";
