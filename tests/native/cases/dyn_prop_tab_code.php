<?php
// `$o->$name` over a class whose slots the property-name table serves but a few (enum, union): those rows keep
// their class arms, the rest of the class reads, tests, stores and unsets through the table
// @nbe-ptab-all
enum Suit: string { case H = 'h'; case S = 's'; }
class Mixed1 {
    public int $n = 1;
    public Suit $suit = Suit::H;
    public int|string $u = 'u';
    public string $s = 'str';
    private int $hid = 5;
    public static function rd(mixed $o, string $p): string { try { return var_export($o->$p, true); } catch (\Error $e) { return $e->getMessage(); } }
}
class Plain { public $a = 1; public $b = 2; }
function rd(mixed $o, string $p): string { try { return var_export($o->$p, true); } catch (\Error $e) { return $e->getMessage(); } }
function has(mixed $o, string $p): string { return isset($o->$p) ? 'Y' : 'N'; }
function st(mixed $o, string $p, mixed $v): string { try { $o->$p = $v; return var_export($o->$p, true); } catch (\Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }
function del(mixed $o, string $p): string { try { unset($o->$p); return isset($o->$p) ? 'set' : 'gone'; } catch (\Error $e) { return $e->getMessage(); } }
$m = new Mixed1();
$p = new Plain();
foreach (['n', 'suit', 'u', 's', 'hid'] as $k) {
    echo $k, ': ', rd($m, $k), ' ', Mixed1::rd($m, $k), ' ', has($m, $k), "\n";
}
foreach (['a', 'b'] as $k) {
    echo $k, ': ', rd($p, $k), ' ', has($p, $k), "\n";
}
echo st($m, 'u', 7), ' ', st($m, 'suit', Suit::S), ' ', st($m, 'n', '12'), ' ', st($m, 'suit', 'x'), ' ', st($m, 'hid', 1), "\n";
echo del($p, 'a'), ' ', rd($p, 'b'), ' ', del($m, 'hid'), "\n";
