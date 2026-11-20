<?php
// stdClass and dynamic properties: stores, reads, isset / unset, clone (copy-on-write bag), (object) casts,
// (array) / get_object_vars / foreach, json_encode / json_decode, the printers, #[AllowDynamicProperties].
$o = new stdClass;
$o->a = 1;
$o->b = "x" . 2;
$o->c = [1, 2];
$o->a = 3.5;
echo $o->a, " ", $o->b, " ", count($o->c), "\n";
var_dump(isset($o->a), isset($o->zz), isset($o->c));
$o->n = null;
var_dump(isset($o->n));
unset($o->b);
var_dump($o);
$p = clone $o;
$p->a = "changed";
$p->extra = true;
echo $o->a, " ", $p->a, "\n";
print_r($p);
echo "\n";
$q = (object)['k' => 2, 'z' => [1, 2], 'name' => "n"];
echo $q->k, $q->name, "\n";
foreach ($q as $k => $v) {
    echo $k, "=", json_encode($v), "\n";
}
print_r(get_object_vars($q));
print_r((array)$q);
$t = (object)[1, 2];
var_dump($t);
echo json_encode($o), "\n";
echo json_encode([$q, new stdClass]), "\n";
$d = json_decode('{"q":1,"r":{"s":"deep","l":[1,{"m":2}]}}');
echo $d->q, " ", $d->r->s, " ", $d->r->l[1]->m, "\n";
var_export($q);
echo "\n";
function make(int $i): object
{
    $x = new stdClass;
    $x->i = $i;
    $x->s = "s" . $i;
    return $x;
}
$all = [];
for ($i = 0; $i < 3; $i++) {
    $all[] = make($i);
}
foreach ($all as $x) {
    echo $x->i, $x->s, " ";
}
echo "\n";

#[AllowDynamicProperties]
class Bag
{
    public int $declared = 7;
}
class SubBag extends Bag
{
    public string $more = "m";
}
$b = new Bag;
$b->dyn = "d";
$b->declared = 8;
echo $b->declared, $b->dyn, "\n";
var_dump($b);
$s = new SubBag;
$s->x = 1;
$s->y = "two";
print_r((array)$s);
echo "\n";
class Plain
{
    public int $v = 1;
}
$pl = new Plain;
$pl->nope = 2;
echo $pl->nope, " ", json_encode(get_object_vars($pl)), "\n";
echo json_encode($o->missing ?? "dflt"), "\n";
try {
    echo $o->missing;
} catch (Error $e) {
    echo get_class($e), ": ", $e->getMessage(), "\n";
}
