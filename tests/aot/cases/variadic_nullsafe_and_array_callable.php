<?php
// `$x?->m(...)`, `[$o, 'm'](...)`: written arguments, packed per receiver class
interface LogI { public function info(string $m, array $c = []): void; }
class Log implements LogI { public function info(string $m, array $c = []): void { echo $m, json_encode($c), "\n"; } }
class Redis_ { public function info(...$sections) { echo 'R', json_encode($sections), "\n"; return 1; } }
class Two { public function info($a, ...$r) { echo '2', json_encode([$a, $r]), "\n"; } }
class Mag { public function __call($n, $a) { echo $n, json_encode($a), "\n"; } }
class Fa { public function info() { echo func_num_args(), json_encode(func_get_args()), "\n"; } }
class S { public function __construct(private $l = null, private ?Redis_ $r = null) {}
  public function go() { $this->l?->info('s', ['e' => 1]); $this->r?->info('t', ['e' => 2]); $this->r?->info(); return fn() => $this->l?->info('c', ['x' => 1]); } }
function any($i) { return [new Log, new Redis_, new Two, new Mag, new Fa, null][$i]; }
for ($i = 0; $i < 6; $i++) {
    any($i)?->info('q', ['z' => $i]); any($i)?->info('one');
    ((new S(any($i), new Redis_))->go())();
    if ($i < 5) { $o = any($i); [$o, 'info']('ac', ['k' => 1]); $cb = [$o, 'info']; $cb('cb', ['k' => 2]); }
}
$t = new Two; $t?->info(1, 2, 3); $t?->info(1); $xs = ['a', ['b' => 1]]; any(1)?->info(...$xs); any(0)?->info(...$xs);
