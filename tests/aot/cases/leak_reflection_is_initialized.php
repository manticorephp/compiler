<?php
// ReflectionProperty::isInitialized() reads the property to answer: the value it read is given back.
class Item { public string $s = ''; }
class Owner { private Item $item; private string $name; private array $list; }
function run(int $n): string
{
    $item = new ReflectionProperty(Owner::class, 'item');
    $name = new ReflectionProperty(Owner::class, 'name');
    $list = new ReflectionProperty(Owner::class, 'list');
    $yes = 0;
    $no = 0;
    for ($i = 0; $i < $n; $i++) {
        $o = new Owner();
        foreach ([$item, $name, $list] as $p) { $p->isInitialized($o) ? $yes++ : $no++; }
        $it = new Item();
        $it->s = str_repeat('s', 300) . $i;
        $item->setValue($o, $it);
        $name->setValue($o, str_repeat('n', 300) . $i);
        $list->setValue($o, [str_repeat('l', 300) . $i]);
        foreach ([$item, $name, $list] as $p) { $p->isInitialized($o) ? $yes++ : $no++; }
    }
    return "$yes $no";
}
echo run(300), "\n";
$m = memory_get_peak_usage();
echo run(20000), ' ', memory_get_peak_usage() - $m < 4000000 ? 'flat' : 'grows', "\n";
