<?php
// A subclass's getHash() decides which objects SplObjectStorage takes as the same.
class Item { public function __construct(public string $key, public string $label) {} }

class ByKey extends SplObjectStorage
{
    public function getHash(object $object): string { return $object->key; }
}

class Plain extends SplObjectStorage {}

function show(string $title, SplObjectStorage $s): void
{
    echo $title, ": ", count($s), "\n";
    foreach ($s as $i => $o) {
        echo "  ", $i, " ", $o->label, " => ", var_export($s[$o], true), "\n";
    }
}

$a = new Item('x', 'first');
$b = new Item('x', 'second');
$c = new Item('7', 'third');

$s = new ByKey;
$s[$a] = 1;
$s[$b] = 2;
$s[$c] = 3;
show('same hash', $s);
var_dump(isset($s[new Item('x', 'other')]), isset($s[new Item('y', 'other')]));
var_dump($s[new Item('7', 'other')]);
try {
    $s[new Item('y', 'other')];
} catch (UnexpectedValueException $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}

unset($s[new Item('x', 'other')]);
show('after unset', $s);
$s[$b] = 4;
show('added again', $s);

// An object whose hash changes is stored under both.
$c->key = '8';
$s[$c] = 5;
show('changed hash', $s);

$from = new SplObjectStorage;
$from[new Item('x', 'plain x')] = 'px';
$from[new Item('z', 'plain z')] = 'pz';
$t = new ByKey;
$t[$a] = 'a';
var_dump($t->addAll($from));
show('addAll', $t);
$drop = new SplObjectStorage;
$drop[new Item('z', 'other')] = null;
var_dump($t->removeAll($drop));
show('removeAll', $t);

$keep = new ByKey;
$keep[new Item('x', 'other')] = null;
$u = new SplObjectStorage;
$u[$a] = 1;
$u[$c] = 2;
var_dump($u->removeAllExcept($keep));
show('removeAllExcept', $u);

$copy = clone $t;
$copy[new Item('n', 'only in the copy')] = 9;
echo count($t), " ", count($copy), "\n";

$p = new Plain;
$p[$a] = 1;
$p[$b] = 2;
$p[$a] = 3;
show('no override', $p);
unset($p[$a]);
show('no override, after unset', $p);
