<?php
// an array slot that can hold null keeps null and `[]` apart (natively `[]` is the null buffer, #846):
// Laravel Route::$parameters = [] read unset, "Route is not bound."
class Route {
    /** @var array|null */ public $parameters;
    public ?array $q = null;
    /** @var array|null */ public static $s;
    public static ?array $t = null;
    public function bind() { $this->parameters = $this->bindPathParameters(); return $this; }
    /** @return array<string, string> */
    protected function bindPathParameters(): array { $m = []; if (\count($_SERVER) < 0) { $m['a'] = 'b'; } return $m; }
    public function parameters() { if (isset($this->parameters)) { return $this->parameters; } throw new LogicException('Route is not bound.'); }
}
function show(string $l, $v) { echo $l, ': ', var_export($v, true), "\n"; }
$r = new Route;
show('null', [isset($r->parameters), $r->parameters ?? 'd', $r->parameters === null, is_null($r->parameters)]);
$r->bind();
show('[]', [isset($r->parameters), $r->parameters ?? 'd', $r->parameters === null, is_null($r->parameters), count($r->parameters)]);
show('parameters()', $r->parameters());
$r->q = [];
show('?array []', [isset($r->q), $r->q ?? 'd', $r->q === null, is_null($r->q), count($r->q)]);
$r->q = null;
show('?array null', [isset($r->q), $r->q ?? 'd', $r->q === null]);
show('static null', [isset(Route::$s), Route::$s === null, isset(Route::$t), Route::$t === null]);
Route::$s = [];
Route::$t = [];
show('static []', [isset(Route::$s), Route::$s ?? 'd', Route::$s === null, is_null(Route::$t), isset(Route::$t), count(Route::$t)]);
Route::$s[] = 5;
Route::$t = null;
show('static after', [Route::$s, isset(Route::$t)]);
// an untyped static holding an object is not one of them (Laravel Container::$instance)
class Container {
    /** @var static */ protected static $instance;
    public static function setInstance($c = null) { return static::$instance = $c; }
    public static function getInstance() { return static::$instance ??= new static; }
}
Container::setInstance(new Container);
Container::setInstance(new Container);
var_dump(Container::getInstance() instanceof Container);
