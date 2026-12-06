<?php
// a ternary guard narrows only the reads of its arms: past the join the variable keeps its declared type
class Svc { public function index(): string { return 'ok'; } }
final class CE { public function __construct(private mixed $c) {} public function get(): callable { return $this->c; } }
function changed(CE $e, mixed $prev): int {
    $n = 0;
    foreach ([1, 2] as $i) {
        $c = $e->get();
        if ($c instanceof \Closure ? $c != $prev : $c !== $prev) { $prev = $c; $n++; }
    }
    return $n;
}
echo changed(new CE([new Svc, 'index']), null), changed(new CE(fn() => 1), null), "\n";
