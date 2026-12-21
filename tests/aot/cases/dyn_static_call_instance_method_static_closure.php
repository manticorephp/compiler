<?php
// `$cls::create()` in a static closure: a class whose create() is an instance method raises php's Error
final class Opt {
    public function __construct(public string $v) {}
    public static function create(): self { return new self('opt'); }
}
class Fac {
    /** @param array<string, mixed> $attributes */
    public function create($attributes = [], ?Opt $parent = null) { return $parent; }
}
$f = static function ($c) {
    return \is_string($c) ? $c::create() : new Opt('obj');
};
echo $f('Opt')->v, "\n";
echo $f(new Opt('x'))->v, "\n";
try {
    $f('Fac');
} catch (\Error $e) {
    echo \get_class($e), ': ', $e->getMessage(), "\n";
}
echo \get_class(new Fac()), "\n";
