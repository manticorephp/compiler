<?php
interface Appl {}
class App implements ArrayAccess, Appl
{
    /** @var array<string,string> */
    private array $m = ['a' => 'x'];
    public function offsetExists(mixed $k): bool { return isset($this->m[$k]); }
    public function offsetGet(mixed $k): mixed { return $this->m[$k]; }
    public function offsetSet(mixed $k, mixed $v): void { $this->m[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->m[$k]); }
}
class Facade
{
    /** @var Appl|null */
    protected static $app;
    /** @var array<string,mixed> */
    protected static array $resolvedInstance = [];
    protected static $cached = true;
    public static function set($a): void { static::$app = $a; }
    public static function resolve($name)
    {
        if (isset(static::$resolvedInstance[$name])) {
            return static::$resolvedInstance[$name];
        }
        if (static::$app) {
            if (static::$cached) {
                return static::$resolvedInstance[$name] = static::$app[$name];
            }
            return static::$app[$name];
        }
    }
}
Facade::set(new App());
var_dump(Facade::resolve('a'), Facade::resolve('a'));
