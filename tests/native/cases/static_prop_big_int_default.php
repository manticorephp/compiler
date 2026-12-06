<?php
// an untyped static property starting at a 64-bit int (symfony/polyfill-intl-icu's $int64Max)
class N {
    private static $max = 9223372036854775807;
    private static $min = -9223372036854775807;
    private static int $raw = 9223372036854775807;
    public static function show(): void { var_dump(self::$max, self::$min, self::$raw, self::$max > 5); }
}
N::show();
