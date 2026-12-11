<?php
function g(string $type, string $nm, bool $ret): int {
    $write = $type !== '-read' && strlen($nm) > 1;
    $read = $type !== '-write' && strlen($nm) > 2 && ($ret || $write);
    return $read << 0 | ($nm[0] === 'g') << 1 | $ret << 2 | $write << 3 | ($type === '-deprecated') << 4;
}
echo g('', 'get', true), ' ', g('-read', 'sx', false), "\n";
