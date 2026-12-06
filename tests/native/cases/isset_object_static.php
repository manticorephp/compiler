<?php
// isset(self::$obj) before a lazy init
class R { public int $n = 3; }
class S {
    private static ?R $r = null;
    public static function get(): R
    {
        if (!isset(self::$r)) {
            echo "init\n";
            self::$r = new R();
        }
        return self::$r;
    }
}
echo S::get()->n, S::get()->n, "\n";
