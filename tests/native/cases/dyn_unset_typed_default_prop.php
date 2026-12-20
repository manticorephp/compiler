<?php
// A runtime name can unset a typed slot even when it has a default.
class Box {
    public string $s = 'str';
    public string $other = 'kept';
}
function del(object $o, string $p): void { unset($o->$p); }
function readSlot(object $o, string $p): string {
    try { return var_export($o->$p, true); }
    catch (Error $e) { return $e->getMessage(); }
}

$b = new Box();
del($b, 's');
echo readSlot($b, 's'), "\n";
echo readSlot($b, 'other'), "\n";
$b->s = 'restored';
echo readSlot($b, 's'), "\n";
