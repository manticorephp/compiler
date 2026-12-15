<?php
// A static property docblock element claim (array<string, array>) that the stores contradict reads back a cached string as a garbage array.
// issue: #943
class T { public function __construct(public string $name = 'x') {} }
class M {
    /** @var array<string, array<string, mixed>> */
    protected static array $cache = [];
    public static function get(string $k, ?string $prop = null) {
        if (array_key_exists($k, static::$cache)) { return static::$cache[$k]; }
        if ($k === 'none') { return static::$cache[$k] = null; }
        $t = new T($k);
        return static::$cache[$k] = $prop ? $t->{$prop} : $t;
    }
}
var_dump(M::get('none') ?? [], M::get('a', 'name'), M::get('b'), M::get('none') ?? [], M::get('a', 'name'));
