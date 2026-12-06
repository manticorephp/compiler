<?php
// ReflectionProperty::setValue of an enum-array property: the cases become ordinals, a misfit is php's TypeError
enum Level: int { case Error = 1; case Debug = 3; }
final class H
{
    private array $map = [16 => Level::Error];

    public function show(): string
    {
        $o = [];
        foreach ($this->map as $k => $l) {
            $o[] = $k . '=' . $l->name;
        }
        return implode(',', $o);
    }
}
$o = new H;
$p = new ReflectionProperty('H', 'map');
echo $o->show(), "\n";
$p->setValue($o, [1 => Level::Debug, 2 => Level::Error]);
echo $o->show(), "\n";
$p->setValue($o, []);
echo $o->show(), "|\n";
