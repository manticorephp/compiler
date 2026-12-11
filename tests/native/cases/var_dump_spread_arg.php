<?php
final class T {
    public static function dump(array $vars): string {
        ob_start();
        var_dump(...$vars);
        return ob_get_clean();
    }
}
echo T::dump([1, 'two']);
echo T::dump([[1], 2.5]);
