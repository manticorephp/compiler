<?php
// Fibers: start / suspend / resume / getReturn, values both ways, arguments, the state predicates, getCurrent, a
// fiber that never suspends, many switches, a method and a static callable, locals that live across a suspend.
final class Acc { public array $log = []; public function add(string $s): void { $this->log[] = $s; } }
function states(Fiber $f): string {
    return ($f->isStarted() ? 'S' : '-') . ($f->isSuspended() ? 's' : '-') . ($f->isRunning() ? 'r' : '-') . ($f->isTerminated() ? 't' : '-');
}
$f = new Fiber(function (int $a, string $b): string {
    $acc = new Acc();
    $acc->add("start $a $b");
    $x = Fiber::suspend($a + 1);
    $acc->add("got $x");
    $y = Fiber::suspend("two");
    $acc->add("got " . var_export($y, true));
    echo Fiber::getCurrent() !== null ? "inside\n" : "no\n";
    return implode(",", $acc->log);
});
echo states($f), "\n";
$v = $f->start(1, "b");
echo "susp ", $v, " ", states($f), "\n";
$v = $f->resume(10);
echo "susp ", $v, "\n";
$v = $f->resume();
var_dump($v);
echo states($f), "\n";
echo $f->getReturn(), "\n";
var_dump(Fiber::getCurrent());

$g = new Fiber(fn() => 42);
var_dump($g->start());
var_dump($g->getReturn(), $g->isTerminated());

$n = 0;
$h = new Fiber(function (): int {
    $sum = 0;
    for ($i = 0; $i < 100000; $i++) { $sum += Fiber::suspend($i); }
    return $sum;
});
$k = $h->start();
while (!$h->isTerminated()) { $k = $h->resume($k * 2); $n++; }
echo $n, " ", $h->getReturn(), "\n";

class Worker {
    public function __construct(private string $name) {}
    public function run(int $times): string { for ($i = 0; $i < $times; $i++) { Fiber::suspend("$this->name:$i"); } return "done $this->name"; }
    public static function st(float $x): float { return Fiber::suspend($x * 2) + 0.5; }
}
$w = new Fiber([new Worker("w"), 'run']);
echo $w->start(2), " ", $w->resume(), " ";
$w->resume();
echo $w->getReturn(), "\n";
$s = new Fiber([Worker::class, 'st']);
echo $s->start(1.25), " ";
$s->resume(3.0);
echo $s->getReturn(), "\n";
