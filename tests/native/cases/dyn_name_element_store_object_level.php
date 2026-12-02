<?php
// `$this->{$name}[$k][] = v`: the arm for a declared name whose slot is an object is php's Error, never a refusal
class Svc {}
class H {
    public Svc $container;
    public array $items = [];
    public string $label = "lbl";
    public int $n = 0;
    public bool $flag = true;
    public ?array $maybe = null;
    function __construct() { $this->container = new Svc; }
    function put(string $name, string $k, int $v): void {
        $this->{$name}[$k][] = $v;
    }
}
$h = new H;
$h->put('items', 'a', 1);
$h->put('items', 'a', 2);
echo json_encode($h->items), "\n";
try { $h->put('container', 'a', 3); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
foreach (["label", "n", "flag", "maybe"] as $p) {
    try { $h->put($p, 'a', 4); echo $p, ": ok\n"; } catch (Error $e) { echo $p, ' ', get_class($e), ': ', $e->getMessage(), "\n"; }
}
echo json_encode($h->maybe), "\n";
