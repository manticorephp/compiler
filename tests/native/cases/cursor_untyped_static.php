<?php
// end / reset / next / key over an untyped static property (Carbon Mixin::context): the moving modes separate the array and box it back into the cell slot.
class M {
    protected static $macroContextStack = [];
    public static function push($o) { static::$macroContextStack[] = $o; }
    public static function pop() { array_pop(static::$macroContextStack); }
    protected static function context(): ?static { return end(static::$macroContextStack) ?: null; }
    protected static function this(): static { return end(static::$macroContextStack) ?: new static(); }
    public $n = 0;
    public static function show() {
        var_dump(static::context()?->n, static::this()->n);
        $copy = static::$macroContextStack;
        var_dump(reset(static::$macroContextStack) ?: null, key(static::$macroContextStack), next(static::$macroContextStack) ?: null, current($copy) ?: null);
    }
}
class N extends M {}
M::show();
$a = new M; $a->n = 1; $b = new M; $b->n = 2;
M::push($a); M::push($b); M::show();
N::pop(); M::show();
