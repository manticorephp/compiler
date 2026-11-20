<?php
// get_class of a non-final object, a local that only holds null under instanceof, a mixed value into an enum
// @nbe-openssl
// property (TypeError on a misfit), a `? : throw` object arm, an untyped `new $c` returned and dropped
enum Suit { case H; case S; }
class Base {}
class Kid extends Base {}
class Hand
{
    public Suit $s = Suit::H;
    public function set(mixed $v): void { $this->s = $v; }
}
function cls(Base $b): string { return get_class($b); }
echo cls(new Base()), ' ', cls(new Kid()), "\n";
$n = null;
$k = 'Kid';
var_dump($n instanceof $k);
$h = new Hand();
$h->set(Suit::S);
var_dump($h->s === Suit::S);
try {
    $h->set('S');
} catch (TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
function pick(bool $ok, string $c): Base { return $ok ? new $c() : throw new RuntimeException('no ' . $c); }
echo get_class(pick(true, 'Kid')), "\n";
try {
    pick(false, 'Kid');
} catch (RuntimeException $e) {
    echo $e->getMessage(), "\n";
}
class Res { public function __construct(public string $n = 'r') {} public function __destruct() { echo "drop {$this->n}\n"; } }
function d($c) { return new $c(); }
d('Res');
$x = d('Res');
echo "kept\n";
unset($x);
echo "end\n";
