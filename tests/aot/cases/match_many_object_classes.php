<?php
// a match whose arms build more object classes than a static union carries: their common base (or interface), not unknown
interface Shape { public function name(): string; }
abstract class Ex extends RuntimeException { public function __construct(public int $status, string $m = '') { parent::__construct($m); } }
final class E400 extends Ex {} final class E403 extends Ex {} final class E404 extends Ex {} final class E406 extends Ex {}
final class E409 extends Ex {} final class E410 extends Ex {} final class E411 extends Ex {} final class E500 extends Ex {}
final class Sq implements Shape { public function name(): string { return 'sq'; } }
final class Ci implements Shape { public function name(): string { return 'ci'; } }
final class Tr implements Shape { public function name(): string { return 'tr'; } }
final class Pe implements Shape { public function name(): string { return 'pe'; } }
final class He implements Shape { public function name(): string { return 'he'; } }
final class Oc implements Shape { public function name(): string { return 'oc'; } }
final class St implements Shape { public function name(): string { return 'st'; } }
function ex(int $s): Ex {
    return match ($s) { 400 => new E400($s), 403 => new E403($s), 404 => new E404($s, 'nf'), 406 => new E406($s),
        409 => new E409($s), 410 => new E410($s), 411 => new E411($s), default => new E500($s) };
}
function shape(int $i): Shape {
    return match ($i) { 0 => new Sq, 1 => new Ci, 2 => new Tr, 3 => new Pe, 4 => new He, 5 => new Oc, default => new St };
}
foreach ([400, 404, 411, 999] as $s) { $e = ex($s); echo get_class($e), ' ', $e->status, ' ', $e->getMessage(), "\n"; }
$o = '';
for ($i = 0; $i < 8; $i++) { $o .= shape($i)->name(); }
echo $o, "\n";
