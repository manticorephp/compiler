<?php
// json_encode of user objects written from their slots (typed, nullable, uninitialized, inherited, non-public skipped, a non-identifier key, nested, mixed) next to the view path (JsonSerializable, stdClass) under five flag sets
class P { public int $pid = 1; protected int $hid = 2; private string $sec = 's'; public ?string $ns = null; }
class Row extends P {
    public int $id;
    public string $name;
    public float $price;
    public bool $active;
    public ?Row $next = null;
    public array $tags = [];
    public mixed $any = null;
    public ?string $opt = "x/y";
    public $untyped = [1, 'a' => 2];
    public string $ünï = "é";
    public function __construct(int $i) { $this->id = $i; $this->name = "item\"$i\n"; $this->price = $i + 0.25; $this->active = $i % 2 === 0; $this->tags = ['t' . $i, 3.5]; }
}
class Lazy { public int $a; public int $b = 2; public string $c; }
class Empt {}
class Ser implements JsonSerializable { public int $x = 1; public function jsonSerialize(): mixed { return ['ser' => $this->x]; } }
class Nest { public Ser $s; public Empt $e; public Lazy $l; public function __construct() { $this->s = new Ser(); $this->e = new Empt(); $this->l = new Lazy(); } }
$r = new Row(2); $r->next = new Row(3); $r->any = new Lazy(); $r->ns = 'n';
$d = new stdClass(); $d->q = 1; $d->r = [new Lazy()];
$all = [$r, new Lazy(), new Empt(), new Nest(), $d, [new Ser(), new Row(5)]];
foreach ([0, JSON_PRETTY_PRINT, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE, JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION, JSON_FORCE_OBJECT] as $fl) {
    echo json_encode($all, $fl), "\n";
}
$l = new Lazy(); $l->c = "c"; echo json_encode($l), "\n";
