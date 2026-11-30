<?php
final class Roots
{
    private static array $vendorRoots;
    public static function get(): array
    {
        if (!isset(self::$vendorRoots)) {
            echo "init\n";
            self::$vendorRoots = [];
            foreach (['a', 'b'] as $v) { self::$vendorRoots[] = $v . '/'; }
        }
        return self::$vendorRoots;
    }
}
echo implode(',', Roots::get()), "\n";
echo implode(',', Roots::get()), "\n";
