<?php
// an arrow fn that assigns a name the enclosing scope never had, inside a condition, and reads it after the merge
final class C {
    /** @return string[] */
    private static function ciphers(): array { return ['aes', 'des']; }
    public static function check(mixed $v): bool {
        $f = static fn ($v) => null !== $v && ($ciphers = self::ciphers()) && !\in_array($v, $ciphers, true);
        return $f($v);
    }
}
var_dump(C::check('aes'), C::check('x'), C::check(null));
