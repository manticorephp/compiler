<?php
final class Conn { public int $n = 0; public function commit(): void { $this->n++; } }
function run(Conn $c): string {
    if ($c->commit() === false) { return 'false'; }
    if ($c->commit() !== false) { return 'ok' . $c->n; }
    return 'x';
}
echo run(new Conn()), "\n";
