<?php
// method_exists() with a run-time method name answers from a per-pair memo after the first scan: repeated asks, inherited and
// enum built-in methods, any case of either name, an unknown class, a closure, a non-object.
interface Resettable { public function reset(): void; }
class Base { public function reset(): void {} public function ping(): int { return 1; } }
class Child extends Base implements Resettable { public function extra(): void {} }
enum Suit: string { case H = 'h'; case S = 's'; public function label(): string { return $this->name; } }
final class Lone {}
function ask(mixed $x, string $m): string { return method_exists($x, $m) ? 'Y' : 'n'; }

$names = ['reset', 'RESET', 'ping', 'extra', 'label', 'cases', 'from', 'tryFrom', 'Cases', 'nope', ''];
$subjects = [new Base, new Child, Suit::H, new Lone, 'Child', 'child', '\\Child', 'Suit', 'Missing', function () {}];
for ($round = 0; $round < 3; $round++) {
    $line = '';
    foreach ($subjects as $s) {
        foreach ($names as $n) {
            $line .= ask($s, $n);
        }
        $line .= '|';
    }
    echo $line, "\n";
}
try {
    ask(42, 'reset');
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
for ($i = 0; $i < 6000; $i++) {
    $a = ask(new Lone, 'm' . $i);
}
echo ask(new Lone, 'm5999'), ask(new Child, 'reset'), ask(new Child, 'm17'), "\n";
echo ask(function () {}, '__construct'), ask('cLoSuRe', '__CoNsTrUcT'), "\n";
