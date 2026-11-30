<?php
final class Ctl { public function act(): string { return 'acted'; } public static function st(): string { return 'static'; } }
final class Ev
{
    private string|array|object $controller;
    private \ReflectionFunctionAbstract $controllerReflector;
    public function set(callable $controller): void
    {
        if (isset($this->controller) && ($controller instanceof \Closure ? $controller == $this->controller : $controller === $this->controller)) {
            $this->controller = $controller;
            return;
        }
        $this->controllerReflector = match (true) {
            \is_array($controller) && method_exists(...$controller) => new \ReflectionMethod(...$controller),
            \is_string($controller) && str_contains($controller, '::') => new \ReflectionMethod(...explode('::', $controller, 2)),
            default => new \ReflectionFunction($controller(...)),
        };
        $this->controller = $controller;
    }
    public function name(): string { return $this->controllerReflector->getName(); }
}
$e = new Ev();
$e->set([new Ctl(), 'act']);
echo $e->name(), "\n";
$e->set([Ctl::class, 'st']);
echo $e->name(), "\n";
$e->set('Ctl::st');
echo $e->name(), "\n";
