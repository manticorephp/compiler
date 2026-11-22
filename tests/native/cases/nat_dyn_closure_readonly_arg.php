<?php
final class Req { /** @param array<string, mixed> $params */ public function __construct(public readonly string $method, public readonly array $params) {} }
final class Disp {
    /** @var array<string, \Closure> */
    private array $handlers = [];
    public function on(string $m, \Closure $h): void { $this->handlers[$m] = $h; }
    public function handle(Req $r): mixed { $h = $this->handlers[$r->method] ?? null; return $h === null ? null : $h($r->params); }
}
final class Walker {
    public function __construct(private \Closure $targets) {}
    public function scan(Box $n): string { return implode(',', ($this->targets)($n->call)); }
}
final class Box { public function __construct(public string $call) {} }
$names = ['sort', 'usort', 'preg_match'];
$fn = $names[$argc > 5 ? 1 : 0];
$xs = [3, 1, 2];
$fn($xs);
echo implode(',', $xs), "\n";
$d = new Disp();
$d->on('ping', fn(array $p): string => 'pong ' . count($p));
echo $d->handle(new Req('ping', ['a' => 1, 'b' => 2])), "\n";
$w = new Walker(fn(string $s): array => str_split($s));
echo $w->scan(new Box('abc')), "\n";
