<?php
// a docblock-typed object local stored a cell (`$cell?->newInstance()`), beside receivers of a class nothing declares
// @allow-undefined-traps
#[Attribute] class AsCmd { public function __construct(public ?string $name = null) {} }
class Cmd { public static function getDefaultName(): ?string { return null; } }
class P {
    public function process(Missing\Builder $container): void
    {
        foreach ($container->findTagged('x', true) as $id => $tags) {
            $definition = $container->getDefinition($id);
            $class = $definition->getClass();
            if (!$r = $container->getReflectionClass($class)) {
                throw new InvalidArgumentException('nope');
            }
            if (!$r->isSubclassOf(Cmd::class)) {
                $definition = $container->register($id .= '.command', $class = Cmd::class)->addMethodCall('setCode', [1]);
            }
            /** @var AsCmd|null $attribute */
            $attribute = ($r->getAttributes(AsCmd::class)[0] ?? null)?->newInstance();
            $defaultName = $attribute?->name;
            echo $defaultName ?? '-', "\n";
        }
    }
}
try { (new P)->process(new Missing\Builder()); } catch (Error $e) { echo $e->getMessage(), "\n"; }
echo "done\n";
#[AsCmd('greet')] class Greet extends Cmd {}
function rc(string $c): mixed { return $c === '' ? null : new ReflectionClass($c); }
foreach (['Greet', 'Cmd'] as $c) {
    $r = rc($c);
    /** @var AsCmd|null $attribute */
    $attribute = ($r->getAttributes(AsCmd::class)[0] ?? null)?->newInstance();
    echo $c, ': ', $attribute?->name ?? '(none)', ' ', $attribute === null ? 'null' : get_class($attribute), "\n";
}
