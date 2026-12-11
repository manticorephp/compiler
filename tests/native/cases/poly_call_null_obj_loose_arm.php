<?php
namespace N {
interface Cfg {}
class RealCfg implements Cfg { public function __construct(public $x = null) {} }
interface CB2 {}
interface ConfExtI { public function getConfiguration(array $config, CB2 $c); }
interface ExtI { public function getAlias(): string; }
abstract class Ext implements ExtI, ConfExtI {
    public function getAlias(): string { return 'x'; }
    public function getConfiguration(array $config, CB2 $container): ?Cfg {
        $class = static::class;
        if (str_contains($class, "\0")) { return null; }
        $class = substr_replace($class, '\Configuration', strrpos($class, '\\'));
        $class = class_exists($class) ? new \ReflectionClass($class) : null;
        if (!$class) { return null; }
        if (!($constructor = $class->getConstructor()) || !$constructor->getNumberOfRequiredParameters()) { return $class->newInstance(); }
        return null;
    }
}
class Configuration implements Cfg {}
class Plain extends Ext {}
class SelfCfg extends Ext implements Cfg { public function getConfiguration(array $config, CB2 $container): ?Cfg { return $this; } }
class FwExt extends Ext { public function getConfiguration(array $config, CB2 $container): ?Cfg { return new RealCfg($container); } }
class Tmp implements CB2 {}
class Loose implements ConfExtI, ExtI { public function getAlias(): string { return "l"; } public function getConfiguration(array $config, CB2 $c) { return $config ? new RealCfg : null; } }
final class Pass {
    public function process(array $c, Tmp $tmp): void {
        foreach ($c as $name => $extension) {
            if ($extension instanceof ConfExtI && null !== $configuration = $extension->getConfiguration([], $tmp)) { echo $name, ' res ', $configuration::class, "\n"; } else { echo $name, " none\n"; }
        }
    }
}
}
namespace Other { class Stim extends \N\Ext {} }
namespace {
(new N\Pass)->process(['a' => new N\Plain, 'b' => new N\SelfCfg, 'c' => new N\FwExt, "d" => new Other\Stim, "e" => new N\Loose], new N\Tmp);
}
