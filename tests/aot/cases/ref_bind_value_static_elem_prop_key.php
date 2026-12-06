<?php
// `null !== $e = &self::$cache[$this->resource]`: a reference binding as a value, into a bare-array static (ClassExistenceResource)
final class Res {
    private static array $existsCache = [];
    public function __construct(private string $resource) {}
    public function isFresh(int $timestamp): bool
    {
        $loaded = class_exists($this->resource, false);
        if (null !== $exists = &self::$existsCache[$this->resource]) {
            if ($loaded) { $exists = [true, null]; }
            elseif (0 >= $timestamp && !$exists[0] && null !== $exists[1]) { throw new \ReflectionException($exists[1]); }
        } elseif ([false, null] === $exists = [$loaded, null]) {
            $exists[1] = 'missing';
        }
        return self::$existsCache[$this->resource][0] === $loaded;
    }
    public static function dump(): string { return json_encode(self::$existsCache); }
}
var_dump((new Res('Res'))->isFresh(1), (new Res('Nope'))->isFresh(1), (new Res('Nope'))->isFresh(1));
echo Res::dump(), "\n";
