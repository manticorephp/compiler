<?php
// A list built from cells stored into an `array<string, bool[]>` slot reads back as bools.
final class P { public function __construct(public bool $byRef) {} }
final class A { public function __construct(public bool $byRef, public int $z = 0) {} }
final class Sigs { /** @var array<string, bool[]> */ public array $ref = []; }
/** @param list<mixed> $ps */
function build(array $ps, Sigs $s): void { $mask = []; foreach ($ps as $p) { $mask[] = $p->byRef; } $s->ref['f'] = $mask; }
$s = new Sigs();
build([new P(false), new A(true), new P(false)], $s);
$m = $s->ref['f'];
echo $m[0] ? 'T' : 'F', $m[1] ? 'T' : 'F', $m[2] ? 'T' : 'F', "\n";
