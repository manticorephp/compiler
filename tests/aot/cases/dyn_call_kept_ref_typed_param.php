<?php
// A typed by-value param a dynamic call may hand a reference-keeping target is boxed into its cell slot at entry (symfony Container::make).
class Svc { public function __construct(public string $n) {} }
class Keeper { public $r; public function keep(&$x): void { $this->r = &$x; } }
class Ctr {
    protected array $services = [];
    protected array $methodMap = ['m' => 'getM'];
    protected function getM(self $c): Svc { return $c->services['m'] = new Svc('m'); }
    public function get(string $id): ?object { return self::make($this, $id); }
    private static function make(self $container, string $id): ?object
    {
        try {
            if (isset($container->methodMap[$id])) {
                return $container->{$container->methodMap[$id]}($container);
            }
        } catch (\Throwable $e) {
            unset($container->services[$id]);
            throw $e;
        }
        return null;
    }
}
$c = new Ctr();
var_dump($c->get('m')->n, $c->get('x'));
$k = new Keeper(); $v = 1; $k->keep($v); $v = 2; echo $k->r, "\n";
