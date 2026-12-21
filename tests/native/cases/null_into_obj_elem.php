<?php
// A null stored into an object-element array (Eloquent Model::resolveClassAttribute caching null): the null object.
class T { public function __construct(public string $name = 'x') {} }
class R {
    /** @var array<string, T> */
    protected static $cache = [];
    /** @var array<string, string> */
    protected $names = [];
    public static function get(string $k) {
        if (array_key_exists($k, static::$cache)) { return static::$cache[$k]; }
        if ($k === 'a') { return static::$cache[$k] = new T($k); }
        return static::$cache[$k] = null;
    }
    public function name(string $k) { return $this->names[$k] = $k === 'z' ? null : $k; }
}
var_dump(R::get('a'), R::get('b'), R::get('b'), R::get('a'));
$r = new R; var_dump($r->name('q'), $r->name('z'));
