<?php
// an untyped property whose docblock says string|null and that is never written holds the word 0: is_null / is_string must read it as null
class RouteProvider {
    /**
     * @var string|null
     */
    protected $namespace;
    /**
     * @var string|null
     */
    protected $prefix;
    public function setPrefix(string $p): void { $this->prefix = $p; }
    public function report(): void {
        var_dump(is_null($this->namespace), is_string($this->namespace), $this->namespace === null);
        if (! is_null($this->namespace)) {
            echo "namespace set\n";
        }
        var_dump(is_null($this->prefix), is_string($this->prefix));
    }
}
$p = new RouteProvider();
$p->report();
$p->setPrefix('api');
$p->report();
