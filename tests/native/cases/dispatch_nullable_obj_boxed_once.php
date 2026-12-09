<?php
// a `?C` method result dispatched over targets whose parameters differ, at a cell site: a null answer stays the null
// cell (boxed once), not an object cell over a null pointer
final class CfgA {}
final class CfgB {}
final class Bag { public array $res = []; public function add(object|string $o): void { $this->res[] = \is_object($o) ? $o::class : $o; } }
interface Ext { public function getConfiguration(array $config, Bag $c); }
interface Plain {}
final class A implements Ext, Plain { public function getConfiguration(array $config, Bag $c): ?CfgA { return \count($c->res) > 5 ? new CfgA() : null; } }
final class B implements Ext, Plain { public function getConfiguration(array $config, Bag|string $c, bool $deep = false): ?CfgB { return $deep ? null : new CfgB(); } }
final class P implements Plain {}
function run(Plain $e, Bag $b): void
{
    if ($e instanceof Ext && null !== $cfg = $e->getConfiguration([], $b)) {
        $b->add($cfg);
    }
}
$b = new Bag();
foreach ([new A(), new B(), new P(), new A()] as $e) { run($e, $b); }
echo \implode(',', $b->res), "\n";
