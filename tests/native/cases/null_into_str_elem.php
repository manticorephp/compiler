<?php
// A null stored into a string-element array (Eloquent Model::resolveClassAttribute caching a missing attribute property): the null string.
class R {
    /** @var array<string, string> */
    protected static $cache = [];
    /** @var array<string, array> */
    protected static $lists = [];
    public static function get(string $k) {
        if (array_key_exists($k, static::$cache)) { return static::$cache[$k]; }
        if ($k === 'a') { return static::$cache[$k] = "v$k"; }
        return static::$cache[$k] = null;
    }
    public static function lst(string $k) {
        if (array_key_exists($k, static::$lists)) { return static::$lists[$k]; }
        if ($k === 'a') { return static::$lists[$k] = [$k]; }
        return static::$lists[$k] = null;
    }
}
var_dump(R::get('a'), R::get('b'), R::get('b') ?? 'dflt', R::get('a'));
var_dump(R::lst('a'), R::lst('b'), R::lst('b') ?? 'dflt', R::lst('a'));
