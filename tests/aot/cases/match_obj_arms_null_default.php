<?php
// a match(true) of interface objects and a null default (PhpConfigReferenceDumpPass::getConfiguration)
interface Ext { public function name(): string; }
interface Conf { public function tree(): string; }
interface ConfExt { public function getConfiguration(): ?Conf; }
final class A implements Ext, Conf { public function name(): string { return 'a'; } public function tree(): string { return 'ta'; } }
final class CC implements Conf { public function tree(): string { return 'tc'; } }
final class B implements Ext, ConfExt { public function name(): string { return 'b'; } public function getConfiguration(): ?Conf { return new CC(); } }
final class D implements Ext { public function name(): string { return 'd'; } }
function getConfiguration(Ext $extension): ?Conf {
    return match (true) {
        $extension instanceof Conf => $extension,
        $extension instanceof ConfExt => $extension->getConfiguration(),
        default => null,
    };
}
foreach ([new A(), new B(), new D()] as $e) { echo $e->name(), '=', getConfiguration($e)?->tree() ?? 'none', "\n"; }
