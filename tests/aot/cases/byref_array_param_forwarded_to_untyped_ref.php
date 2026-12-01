<?php
// an `array &$refs` param forwarded to an untyped by-ref param (and read beside it in the same call) rides the caller's box
final class D {
    private static function resolve($value, $mask, $objects, &$refs, $allowed = null)
    {
        if (true === $mask) { return $value >= 0 ? $objects[$value] : $refs[-$value]; }
        if (false === $mask) { $refs[99] = 'seen'; return $refs[-$value]; }
        return $value;
    }
    public static function fin(array $deferred, array &$objects, array &$refs, array $refMasks, ?array $allowed): void
    {
        foreach ($refMasks as $k => $m) {
            if (isset($refs[$k]) || \array_key_exists($k, $refs)) {
                $refs[$k] = self::resolve($refs[$k], $m, $objects, $refs, $allowed);
            } else {
                self::resolve(null, $m, $objects, $refs, $allowed);
            }
        }
    }
}
$objects = [new stdClass, 'x'];
$refs = [1 => 1, 2 => -1, 3 => 'v'];
D::fin([], $objects, $refs, [1 => true, 2 => false, 3 => 0, 4 => 0], null);
var_dump($refs);
