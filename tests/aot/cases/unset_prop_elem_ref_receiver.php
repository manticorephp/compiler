<?php
// unset($c->p[$k]) where $c is a param a dynamic by-ref call boxed (symfony Container::make).
class Svc { public function __construct(public string $n) {} }
class Ctr {
    protected array $services = [];
    protected array $privates = [];
    protected array $loading = [];
    protected array $fileMap = ['f' => 'file.php', 'bad' => 'x'];
    protected array $methodMap = ['m' => 'getM'];
    protected function load(string $file) { if ($file === 'x') { throw new RuntimeException('boom'); } return $this->services[$file] = new Svc($file); }
    protected function getM(&$c): Svc { return $c->privates['m'] = new Svc('m'); }
    public function get(string $id, int $b = 1): ?object { return self::make($this, $id, $b); }
    public function count(): int { return count($this->services) + count($this->privates); }
    private static function make(self $container, string $id, int $invalidBehavior): ?object
    {
        $container->loading[$id] = true;
        try {
            if (isset($container->fileMap[$id])) {
                return 4 === $invalidBehavior ? null : $container->load($container->fileMap[$id]);
            } elseif (isset($container->methodMap[$id])) {
                return 4 === $invalidBehavior ? null : $container->{$container->methodMap[$id]}($container);
            }
        } catch (\Throwable $e) {
            unset($container->services[$id], $container->privates[$id]);
            throw $e;
        } finally {
            unset($container->loading[$id]);
        }
        return null;
    }
}
$c = new Ctr();
var_dump($c->get('f')->n, $c->get('m')->n, $c->get('x'), $c->count());
try { $c->get('bad'); } catch (RuntimeException $e) { echo $e->getMessage(), ' ', $c->count(), "\n"; }
class Other { public function touch(&$c): void { $c = 1; } }
$o = new Other(); $v = 0; $o->touch($v); echo $v, "\n";
