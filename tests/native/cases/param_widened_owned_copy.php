<?php
// @nbe-check
// a by-value array param the plan owns from entry (a by-ref constructor elsewhere makes `new Arg($values)` a ref-taking
// use) widened to a cell by `$values = process($values)`: the frame takes its own copy, the store drops that, never the caller's
final class Ref { public function __construct(public string $id) {} }
final class Arg { private array $values; public function __construct(array $values = []) { $this->values = $values; } public function getValues(): array { return $this->values; } }
abstract class AC {
    public static ?\Closure $pre = null;
    public static function processValue(mixed $value, bool $allow = false): mixed
    {
        if (\is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = static::processValue($v, $allow);
            }
            return self::$pre ? (self::$pre)($value, $allow) : $value;
        }
        return $value instanceof Ref ? new Ref($value->id . '!') : $value;
    }
}
/** @param mixed[] $values */
function service_locator(array $values): Arg
{
    $values = AC::processValue($values, true);
    return new Arg($values);
}
function ref(string $id): Ref { return new Ref($id); }
$all = [];
for ($i = 0; $i < 3; $i++) {
    $all[] = service_locator([\ReflectionType::class => ref('t' . $i), \ReflectionParameter::class => ref('p')]);
    $all[] = service_locator(['a' => ref('a'), 'b' => ref('b'), 'c' => ref('c')]);
    $all[] = service_locator(['x' => ref('x' . $i)]);
    $all[] = service_locator(['k' => 'v', 'r' => ref('r')]);
    $junk = [str_repeat('j', $i + 1), [1, 2, 3], ['k' => 'v']];
}
foreach ($all as $a) { foreach ($a->getValues() as $k => $v) { echo $k, '=', is_object($v) ? $v->id : $v, ' '; } echo "\n"; }
final class ByRefCtor { public function __construct(array &$s) { $s[] = 1; } }
$q = []; new ByRefCtor($q); echo count($q), "\n";
