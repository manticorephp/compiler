<?php
// A typed `\Closure` static with no default is unset (not int 0) until stored: `isset` is false, `??=` stores.
class C {
    protected array $factories = [];
    private static \Closure $make;
    public function get(string $id): ?object
    {
        return ($this->factories[$id] ?? self::$make ??= self::make(...))($this, $id);
    }
    public static function probe(): bool { return isset(self::$make); }
    private static function make(self $c, string $id): ?object { $o = new stdClass; $o->id = $id; return $o; }
}
$c = new C;
var_dump(C::probe());
echo json_encode($c->get('x')), json_encode($c->get('y')), "\n";
var_dump(C::probe());
