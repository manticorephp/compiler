<?php
// `&$refs[-$rid]` into a dynamic property: a reference to an element under a computed int key
$silence = static fn () => true;
$hydrator = static function ($properties, $objects, $refSlots, &$refs) use ($silence) {
    foreach ($properties as $name => $values) {
        $slots = $refSlots[$name] ?? [];
        foreach ($values as $i => $v) {
            if (!isset($slots[$i])) {
                $objects[$i]->$name = $v;
            } elseif (0 < $rid = $slots[$i]) {
                $objects[$i]->$name = &$refs[$rid];
            } else {
                set_error_handler($silence, \E_DEPRECATED);
                try {
                    $objects[$i]->$name = &$refs[-$rid];
                } finally {
                    restore_error_handler();
                }
            }
        }
    }
};
$o = new stdClass; $p = new stdClass;
$refs = [1 => 'one', 2 => 'two'];
$hydrator(['a' => [0 => 'x', 1 => 'y'], 'b' => [0 => 'z', 1 => 'w']], [$o, $p], ['b' => [0 => 1, 1 => -2]], $refs);
$refs[1] = 'ONE'; $refs[2] = 'TWO';
echo $o->a, $o->b, $p->a, $p->b, "\n"; $refs[1] = "uno"; echo $o->b, $p->b, "\n";
