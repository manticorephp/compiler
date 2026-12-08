<?php
final class Reader { public function read(string $path, array $i): string { return $path . implode(',', $i); } }
abstract class RB {
    private static ?Reader $r = null;
    abstract protected static function getPath(): string;
    final protected static function readEntry(array $i, ?string $l = null): mixed {
        self::$r ??= new Reader();
        return self::$r->read(static::getPath(), $i);
    }
}
final class Cn extends RB {
    protected static function getPath(): string { return '/cn'; }
    public static function names(): mixed { return self::readEntry(['a', 'b']); }
}
echo Cn::names(), "\n";
abstract class RB2 {
    abstract protected static function getPath(): string;
    public static function readEntry(array $i): string { return (new Reader())->read(static::getPath(), $i); }
}
final class Cn2 extends RB2 { protected static function getPath(): string { return '/cn2'; } }
echo Cn2::readEntry(['x']), "\n";
try { echo RB2::readEntry(['y']), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
