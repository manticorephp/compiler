<?php
// a bare-array static whose elements alias each other (`self::$c[$a] = &self::$c[$b]`): cell elements carry the REF
final class L {
    private static array $darwinCache = ['/' => ['/', []]];
    public static function add(string $k, string $dir): void {
        while (!isset(self::$darwinCache[$k])) {
            self::$darwinCache[$k] = [$dir, []];
            self::$darwinCache[$dir] = &self::$darwinCache[$k];
            $k = substr($k, 0, -1);
            $dir = substr($dir, 0, -1);
        }
    }
    public static function files(string $kDir, string $f): void {
        $dirFiles = self::$darwinCache[$kDir][1];
        $dirFiles[$f] = $f;
        self::$darwinCache[$kDir][1] = $dirFiles;
    }
    public static function dump(): void { foreach (self::$darwinCache as $k => $v) { echo $k, " ", $v[0], " ", implode(",", array_keys($v[1])), "\n"; } }
}
L::add('/ab', '/AB');
L::files('/ab', 'x.php');
L::dump();
