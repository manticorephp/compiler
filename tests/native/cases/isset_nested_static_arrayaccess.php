<?php
// isset over a nested static array level while the program has an ArrayAccess object: a missing outer key is false, not a throw
class AA implements ArrayAccess
{
    public function offsetExists(mixed $o): bool { return $o === 'x'; }
    public function offsetGet(mixed $o): mixed { return 1; }
    public function offsetSet(mixed $o, mixed $v): void {}
    public function offsetUnset(mixed $o): void {}
}
class Cache
{
    public static $c = [];
    public static function put($k, $d, $v)
    {
        if (isset(static::$c[$k][$d])) { return static::$c[$k][$d]; }
        return static::$c[$k][$d] = $v;
    }
}
$o = new AA;
var_dump(isset($o['x']), isset($o['y']));
echo Cache::put('a', '_', 'x'), Cache::put('a', '_', 'z'), Cache::put('b', '_', 'y'), "\n";
var_dump(isset(Cache::$c['q']['r']), isset(Cache::$c['a']['_']), isset(Cache::$c['a']['no']['deeper']));
