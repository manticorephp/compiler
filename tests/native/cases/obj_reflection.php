<?php
// @nbe-openssl
// Reflection over the native records: classes, parents, flags, methods (invoke, parameters, return types),
// properties (getValue / setValue, types, defaults), constructors (newInstance / newInstanceArgs), attributes,
// interfaces, constants, free functions.
#[Attribute]
final class Tag
{
    public function __construct(public string $name = "none") {}
}

interface Shape
{
    public function area(): float;
}

abstract class Base implements Shape
{
    public const KIND = "base";
    protected string $label = "b";
    public static int $count = 0;

    public function label(): string
    {
        return $this->label;
    }
}

#[Tag("circle")]
final class Circle extends Base
{
    public const KIND = "circle";

    public function __construct(private float $r = 1.0, public ?string $note = null)
    {
        self::$count++;
    }

    public function area(): float
    {
        return round(3.14159 * $this->r * $this->r, 2);
    }

    #[Tag("scale")]
    public function scale(float $by, int ...$rest): self
    {
        $this->r *= $by;
        return $this;
    }

    private function secret(): string
    {
        return "s";
    }
}

$rc = new ReflectionClass("Circle");
echo $rc->getName(), " ", $rc->getShortName(), " final=", var_export($rc->isFinal(), true), " abstract=", var_export($rc->isAbstract(), true), "\n";
echo "parent=", $rc->getParentClass()->getName(), " grand=", var_export($rc->getParentClass()->getParentClass(), true), "\n";
echo "subclass of Base: ", var_export($rc->isSubclassOf("Base"), true), ", implements Shape: ", var_export($rc->implementsInterface("Shape"), true), "\n";
echo "interfaces: ", implode(",", $rc->getInterfaceNames()), "\n";
echo "instantiable: ", var_export($rc->isInstantiable(), true), " / ", var_export((new ReflectionClass("Base"))->isInstantiable(), true), "\n";
foreach (["area", "scale", "secret", "label", "nope"] as $m) {
    echo $m, ": ", var_export($rc->hasMethod($m), true), "\n";
}
$names = [];
foreach ($rc->getMethods() as $mo) {
    $names[] = $mo->getName() . ($mo->isPublic() ? "+" : "-");
}
sort($names);
echo implode(" ", $names), "\n";
$scale = $rc->getMethod("scale");
echo "scale: params=", $scale->getNumberOfParameters(), " required=", $scale->getNumberOfRequiredParameters(), " variadic=", var_export($scale->isVariadic(), true), " returns ", $scale->getReturnType(), "\n";
foreach ($scale->getParameters() as $p) {
    echo "  $", $p->getName(), " type=", $p->getType(), " pos=", $p->getPosition(), " variadic=", var_export($p->isVariadic(), true), "\n";
}
$c = $rc->newInstance(2.0);
echo "area via invoke: ", $rc->getMethod("area")->invoke($c), "\n";
$scale->invoke($c, 2.0);
echo "area after scale: ", $c->area(), "\n";
$d = $rc->newInstanceArgs([3.0, "n3"]);
echo "note: ", $d->note, " count: ", Base::$count, "\n";
$ctor = $rc->getConstructor();
foreach ($ctor->getParameters() as $p) {
    echo "  ctor $", $p->getName(), " optional=", var_export($p->isOptional(), true), " default=", var_export($p->getDefaultValue(), true), " nullable=", var_export($p->allowsNull(), true), "\n";
}
$note = $rc->getProperty("note");
echo "note prop: type=", $note->getType(), " public=", var_export($note->isPublic(), true), " value=", var_export($note->getValue($d), true), "\n";
$note->setValue($d, "changed");
echo "after set: ", $d->note, "\n";
$label = new ReflectionProperty("Base", "label");
echo "label: protected=", var_export($label->isProtected(), true), " value=", $label->getValue($d), "\n";
echo "has r: ", var_export($rc->hasProperty("r"), true), " has zz: ", var_export($rc->hasProperty("zz"), true), "\n";
echo "consts: ", json_encode($rc->getConstants()), " KIND=", $rc->getConstant("KIND"), "\n";
foreach ($rc->getAttributes() as $a) {
    echo "attr ", $a->getName(), " ", json_encode($a->getArguments()), " -> ", $a->newInstance()->name, "\n";
}
foreach ($scale->getAttributes() as $a) {
    echo "method attr ", $a->getName(), " ", $a->newInstance()->name, "\n";
}
$ro = new ReflectionObject($c);
echo "object: ", $ro->getName(), "\n";
echo "exists: ", var_export(class_exists("Circle"), true), "\n";

function greet(string $who, int $times = 2): string
{
    return str_repeat("hi " . $who . " ", $times);
}
$rf = new ReflectionFunction("greet");
echo $rf->getName(), " params=", $rf->getNumberOfParameters(), " required=", $rf->getNumberOfRequiredParameters(), " returns ", $rf->getReturnType(), "\n";
echo trim($rf->invoke("bob", 1)), "|", trim($rf->invokeArgs(["amy"])), "\n";
try {
    new ReflectionClass("Missing");
} catch (ReflectionException $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
try {
    $rc->getMethod("nope");
} catch (ReflectionException $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
