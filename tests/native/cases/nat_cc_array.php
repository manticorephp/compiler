<?php
// @nbe-check
// Cycle collector: cycles through array properties (typed and untyped elements, nested), a shared array not entered.
class Leaf { public function __construct(public string $t) {} public function __destruct() { echo "bye {$this->t}\n"; } }
class Node { public ?Node $next = null; /** @var Leaf[] */ public array $bag = []; public array $any = []; }
function typed(): void { $a = new Node(); $b = new Node(); $a->next = $b; $b->next = $a; $l = new Leaf('L'); $a->bag[] = $l; $b->bag[] = $l; }
function untyped(): void { $a = new Node(); $a->any[] = $a; $a->any['k'] = 'v'; }
function nested(): void { $a = new Node(); $a->any = ['x' => ['y' => [$a]]]; }
typed(); echo 'typed=', gc_collect_cycles() > 0 ? 'y' : 'n', "\n";
untyped(); echo 'untyped=', gc_collect_cycles() > 0 ? 'y' : 'n', "\n";
nested(); echo 'nested=', gc_collect_cycles() > 0 ? 'y' : 'n', "\n";
$a = new Node(); $keep = [$a]; $a->any = $keep; unset($a);
echo 'shared=', gc_collect_cycles(), ' ', count($keep[0]->any), "\n";
echo "end\n";
