<?php
// constant() and defined() read a class constant from the calling scope: `self::`, `static::`
// and `parent::` in the name, private and protected constants, and a trait's constants.
interface I { const IFACE = 'iface'; }
trait T {
    private const Z = 'z';
    public const P = 'p';
    static function t() {
        $r = [];
        foreach (['Z', 'P'] as $c) { $r[] = constant(self::class . '::' . $c) . constant('self::' . $c) . constant("static::$c"); }
        return implode(' ', $r);
    }
}
trait T2 { use T; }
class U { use T; }
class U2 { use T2; }
class A implements I {
    private const Y = 'y';
    protected const PROT = 'prot';
    const PUB = 'a-pub';
    static function literal() { return constant('self::Y') . constant('SELF::Y') . constant('A::Y') . constant('\A::Y') . constant('a::Y'); }
    static function late() { return constant('static::PUB') . ' ' . constant('self::PUB') . ' ' . static::class; }
    function inst(string $n) { return constant($n); }
    function closure() { $f = fn($n) => constant("static::$n"); return $f('PUB') . constant('static::PUB'); }
    static function get(string $n) { try { return constant($n); } catch (Error $e) { return $e->getMessage(); } }
    static function has(string $n) { try { return var_export(defined($n), true); } catch (Error $e) { return $e->getMessage(); } }
}
class B extends A {
    const PUB = 'b-pub';
    static function getB(string $n) { try { return constant($n); } catch (Error $e) { return $e->getMessage(); } }
    static function hasB(string $n) { try { return var_export(defined($n), true); } catch (Error $e) { return $e->getMessage(); } }
    static function up() { return constant('parent::PUB') . ' ' . constant('parent::IFACE'); }
}
enum Suit: string {
    case H = 'h';
    const Wild = self::H;
    private const Secret = 'secret';
    static function x(string $n) { $c = constant('self::' . $n); return $c instanceof self ? $c->name : $c; }
}
function get(string $n) { try { return constant($n); } catch (Error $e) { return $e->getMessage(); } }
function has(string $n) { try { return var_export(defined($n), true); } catch (Error $e) { return $e->getMessage(); } }

echo U::t(), ' ', U2::t(), "\n", A::literal(), "\n", A::late(), ', ', B::late(), "\n";
echo (new B)->inst('static::PUB'), ' ', (new B)->inst('self::Y'), ' ', (new B)->closure(), "\n", B::up(), "\n";
echo Suit::x('H'), ' ', Suit::x('Wild'), ' ', Suit::x('Secret'), "\n";
$names = ['self::Y', 'static::Y', 'parent::Y', 'self::NOPE', 'A::Y', 'A::PROT', 'A::PUB', 'B::Y', 'B::PROT', 'B::IFACE', 'B::PUB',
    'I::IFACE', 'U::Z', 'U::P', 'Nope::X', 'b::PROT', 'NOPE', 'Suit::Secret', 'PHP_INT_SIZE'];
foreach ($names as $n) {
    echo $n, "\n  global: ", get($n), ' | ', has($n), "\n  in A:   ", A::get($n), ' | ', A::has($n), "\n  in B:   ", B::getB($n), ' | ', B::hasB($n), "\n";
}
