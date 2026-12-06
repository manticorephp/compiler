<?php
// instanceof: own class, parent, interface (direct and inherited), unrelated, null, final fold.
interface HasArea { public function area(): float; }
interface Named { public function name(): string; }
class Base { public function name(): string { return "base"; } }
class Sq extends Base implements HasArea { public function __construct(public float $s) {} public function area(): float { return $this->s * $this->s; } }
final class Big extends Sq implements Named { public function name(): string { return "big"; } }
class Other {}

function check(?Base $b): string
{
    if ($b === null) {
        return "null";
    }
    return ($b instanceof Base ? "B" : "-") . ($b instanceof Sq ? "S" : "-") . ($b instanceof Big ? "G" : "-")
        . ($b instanceof HasArea ? "A" : "-") . ($b instanceof Named ? "N" : "-");
}

echo check(new Base()), " ", check(new Sq(2)), " ", check(new Big(3)), " ", check(null), "\n";
$g = new Big(1.5);
echo $g instanceof Big ? "y" : "n", $g instanceof HasArea ? "y" : "n", "\n";
$o = new Other();
echo $o instanceof Other ? "y" : "n", "\n";
