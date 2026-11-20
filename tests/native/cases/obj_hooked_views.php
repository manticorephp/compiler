<?php
// get_object_vars / foreach / json_encode read hooked properties through their get hooks (virtual ones included), from
// outside and inside the class; (array) stays raw.
class P {
    public int $a = 1;
    public string $full { get => "F" . $this->a; }
    public int $b = 2 { get => $this->b * 10; set => $value; }
    private int $c = 3;
    public function walk() { foreach ($this as $k => $v) echo "$k=$v\n"; }
}
$p = new P;
var_dump(get_object_vars($p));
var_dump((array)$p);
foreach ($p as $k => $v) echo "$k=$v\n";
$p->walk();
echo json_encode($p), "\n";
class Q extends P { public ?string $tag { get => null; } }
foreach (new Q as $k => $v) { var_dump($k, $v); }
echo json_encode(new Q), "\n";
