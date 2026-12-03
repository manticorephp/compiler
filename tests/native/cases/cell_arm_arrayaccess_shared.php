<?php
// ArrayAccess arms keyed by implementing method: classes sharing offsetGet / offsetSet / offsetExists / offsetUnset
// behind one erased receiver, a subclass overriding one of them, a class with its own, and a non-ArrayAccess object.
abstract class Base implements ArrayAccess
{
    public array $log = [];
    public function offsetGet(mixed $k): mixed { return static::class . ':get:' . $k; }
    public function offsetExists(mixed $k): bool { return $k === 'yes'; }
    public function offsetSet(mixed $k, mixed $v): void { $this->log[] = static::class . ":set:$k=" . json_encode($v); }
    public function offsetUnset(mixed $k): void { $this->log[] = static::class . ":unset:$k"; }
}
class Three extends Base {}
final class ThreeSub extends Three
{
    public function offsetGet(mixed $k): mixed { return 'sub:' . $k; }
}
final class One extends Base {}
final class Two extends Base {}
final class Own implements ArrayAccess
{
    public array $log = [];
    public function offsetGet(mixed $k): mixed { return 42; }
    public function offsetExists(mixed $k): bool { return false; }
    public function offsetSet(mixed $k, mixed $v): void { $this->log[] = "own:set"; }
    public function offsetUnset(mixed $k): void { $this->log[] = "own:unset"; }
}
final class Plain { public int $x = 1; }
final class Fourth extends Base
{
    public function offsetSet(mixed $k, mixed $v): void { $this->log[] = "fourth:set:$k"; }
}

function go(mixed $o): void
{
    try {
        echo get_debug_type($o), ' get=', var_export($o['a'], true), "\n";
        echo ' isset=', var_export(isset($o['yes']), true), var_export(isset($o['no']), true), "\n";
        echo ' coalesce=', var_export($o['b'] ?? 'dflt', true), "\n";
        $o['k'] = [1, 2];
        $o['z'] = 'v';
        unset($o['q']);
        echo ' log=', json_encode($o->log), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([new One, new Two, new Three, new ThreeSub, new Own, new Fourth, new Plain, new One] as $o) {
    go($o);
}
