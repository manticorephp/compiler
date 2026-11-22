<?php
final class D { public string $n = 'd'; }
final class Stdio { public function run(D $d, $in = STDIN, $out = STDOUT): void { fwrite($out, 'stdio ' . $d->n . (is_resource($in) ? ' in' : '') . "\n"); } }
final class Tcp { public function run(D $d, int $port = 9): void { echo "tcp {$d->n} $port\n"; } }
function pick(string $k): mixed { return $k === 's' ? new Stdio() : ($k === 't' ? new Tcp() : null); }
foreach (['s', 't'] as $k) { $t = pick($k); $t->run(new D()); }
