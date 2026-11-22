<?php
abstract class Nd {}
final class Bind extends Nd { public function __construct(public Nd $call) {} }
final class Lf extends Nd { public function __construct(public string $v) {} }
final class Plan {
    public function __construct(private \Closure $targets) {}
    /** @param array<string, bool> $out */
    public function scan(Nd $n, array &$out): void {
        if ($n instanceof Bind) { foreach (($this->targets)($n->call) as $t) { $out[$t] = true; } $this->scan($n->call, $out); }
        foreach (($this->targets)($n) as $t) { $out[$t . '!'] = true; }
    }
}
$names = ['sort', 'shuffle'];
$f = $names[$argc > 5 ? 1 : 0];
$xs = [2, 1];
$f($xs);
$p = new Plan(fn(Nd $n): array => $n instanceof Lf ? [$n->v] : ['bind']);
$o = [];
$p->scan(new Bind(new Lf('x')), $o);
echo implode(',', array_keys($o)), ' ', implode(',', $xs), "\n";
