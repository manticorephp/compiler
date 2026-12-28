<?php
interface LogI { public function info(string $m, array $c = []): void; }
class Log implements LogI { public function info(string $m, array $c = []): void { echo $m, json_encode($c), "\n"; } }
class Redis_ { public function info(...$sections) { echo 'R', json_encode($sections), "\n"; return 1; } }
class Tag { public function __construct(public string $n) {} }
class Post { public function addTag(Tag ...$tags): void { foreach ($tags as $t) { echo $t->n, "\n"; } } }
class Def { public function addTag(string $n, array $a = []): static { echo $n, json_encode($a), "\n"; return $this; } }
class S {
    public function __construct(private ?LogI $logger = null) {}
    public function a() { $this->logger?->info('hello', ['e' => $this::class]); $this->logger?->info('one'); }
    public function b() { return fn() => $this->logger?->info('cl', ['x' => 1]); }
}
function any($i) { return [new Log, new Redis_, new Post, new Def][$i]; }
(new S(new Log))->a(); (new S)->a(); ((new S(new Log))->b())();
any(1)->info('Server'); any(0)->info('q', ['z' => 2]);
any(3)->addTag('t', ['k' => 1])->addTag('u'); any(2)->addTag(new Tag('p'), new Tag('q'));
try { any(2)->addTag('str', ['k' => 1]); } catch (TypeError $e) { echo get_class($e), "\n"; }
class S2 { public Log|Redis_|null $l = null; public function go(LogI|Redis_ $x) { $x->info('one'); $x->info('two', ['a' => 1]); } }
foreach ([0, 1] as $i) { (new S2)->go(any($i)); }
$xs = ['sp', ['b' => 2]]; any(1)->info(...$xs); any(0)->info(...$xs);
