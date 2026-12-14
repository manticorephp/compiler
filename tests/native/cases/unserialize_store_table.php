<?php
// @nbe-openssl
// unserialize's property store (native: the per-class store table): coercion and TypeErrors per declared type,
// uninitialized slots, readonly, private shadows, dynamic properties, __unserialize, refcounts, r: / R:. (Where native and php
// already differ — coercive vs strict conversion, an enum or `object` slot unchecked, readonly re-set, a name another class
// declares on a class without a bag, __set, __wakeup — the case is left out; see docs/design/native/unser-store-table.md.)
interface Shape {}
enum Suit: string { case H = 'h'; case S = 's'; }
class Pt implements Shape { public int $x = 0; }
class Other {}
class D { public function __construct(public string $n = '') {} public function __destruct() { echo "dtor ", $this->n, "\n"; } }

class A
{
    public int $i = 1;
    public float $f = 1.5;
    public bool $b = false;
    public string $s = 'def';
    public array $a = ['old'];
    public ?string $ns = 'x';
    public ?int $ni = 2;
    public ?array $na = null;
    public mixed $m = 'mm';
    public $u = 'untyped';
    public ?Pt $pt = null;
    public Pt $pt2;
    public Shape $sh;
    public ?Suit $suit = null;
    public object $obj;
    public int $late;
    protected string $prot = 'p';
    private string $priv = 'q';
    public function dump(): string
    {
        return \json_encode([$this->i, $this->f, $this->b, $this->s, $this->a, $this->ns, $this->ni, $this->na, $this->m, $this->u,
            $this->pt?->x, isset($this->pt2) ? $this->pt2->x : '-', isset($this->sh) ? \get_class($this->sh) : '-', $this->suit?->value,
            isset($this->obj) ? \get_class($this->obj) : '-', $this->prot, $this->priv]);
    }
    public function late(): string
    {
        try { return (string)$this->late; } catch (\Error $e) { return \get_class($e) . ': ' . $e->getMessage(); }
    }
}
class B extends A
{
    private string $priv = 'child';
    public string $s = 'bdef';
    public function both(): string { return $this->priv . '/' . parent::dump(); }
}
final class R
{
    public function __construct(public readonly int $id = 0, public readonly array $tags = []) {}
}
#[\AllowDynamicProperties]
class Dyn { public int $k = 0; }
class NoDyn { public int $k = 0; }
class Magic { public int $k = 0; public function __set($n, $v) { echo "__set $n\n"; } }
class Hooked { public string $h = '' { set => \strtoupper($value); } }
class Uns { public int $n = 0; public function __unserialize(array $d): void { echo "unser ", \json_encode($d), "\n"; $this->n = $d['n'] * 10; } }
class Holder { public ?D $d = null; public array $arr = []; public mixed $any = null; }

function o(string $cls, array $props): string
{
    $body = '';
    foreach ($props as $k => $v) {
        $body .= \serialize((string)$k) . (\is_string($v) && \str_starts_with($v, '@') ? \substr($v, 1) : \serialize($v));
    }
    return 'O:' . \strlen($cls) . ':"' . $cls . '":' . \count($props) . ':{' . $body . '}';
}
function try_u(string $label, string $data): mixed
{
    try {
        $r = \unserialize($data);
        echo $label, ': ', $r === false ? 'false' : 'ok', "\n";
        return $r;
    } catch (\Throwable $e) {
        echo $label, ': ', \get_class($e), ': ', $e->getMessage(), "\n";
        return null;
    }
}

// round trip of every slot kind
$a = new A();
$a->pt = new Pt(); $a->pt->x = 7; $a->pt2 = new Pt(); $a->sh = new Pt(); $a->suit = Suit::S; $a->obj = new Other();
$a->a = ['k' => [1, 2]]; $a->ns = null; $a->ni = null; $a->na = [3]; $a->m = 4.5; $a->u = [true];
$r = try_u('roundtrip', \serialize($a));
echo $r->dump(), "\n", $r->late(), "\n";

// each typed slot: the value php accepts, then ones it refuses
$cases = [
    ['i', 5], ['i', null], ['i', [1]],
    ['f', 3], ['f', 2.25],
    ['b', true],
    ['s', 'ok'], ['s', null], ['s', []],
    ['a', 'str'], ['a', [9]], ['a', null],
    ['ns', null], ['ni', null], ['ni', 7], ['na', null], ['na', 1], ['na', [1]],
    ['m', null], ['m', [1, 'x']], ['u', 1.25],
    ['pt', '@' . \serialize(new Pt())], ['pt', '@' . \serialize(new Other())], ['pt', null], ['pt', 3],
    ['pt2', null], ['pt2', '@' . \serialize(new Other())], ['sh', '@' . \serialize(new Pt())], ['sh', '@' . \serialize(new Other())],
    ['suit', '@' . \serialize(Suit::H)], ['obj', '@' . \serialize(new Pt())], 
    ['late', 9], ["\0*\0prot", 'pp'], ["\0A\0priv", 'pv'],
];
foreach ($cases as [$k, $v]) {
    $x = try_u('A.' . \str_replace("\0", '~', $k) . '=' . \json_encode(\is_string($v) && \str_starts_with($v, '@') ? \substr($v, 0, 12) : $v), o('A', [$k => $v]));
    if ($x instanceof A) { echo '  ', $x->dump(), ' late=', $x->late(), "\n"; }
}

// private shadow: the parent's private slot and the child's under one name
$b = new B();
$s = \serialize($b);
echo \str_replace("\0", '~', $s), "\n";
$rb = try_u('shadow', o('B', ["\0A\0priv" => 'P', "\0B\0priv" => 'C', 's' => 'bs']));
echo $rb->both(), "\n";
$rb = try_u('shadow-plain', o('B', ['priv' => 'plain']));
echo $rb->both(), "\n";

// readonly
$ro = try_u('readonly', \serialize(new R(3, ['t'])));
echo $ro->id, \json_encode($ro->tags), "\n";
try_u('readonly-bad', o('R', ['id' => 'x']));
$ro2 = try_u('readonly-missing', o('R', ['tags' => ['t']]));
echo \json_encode($ro2->tags), "\n";

// dynamic properties
$d = try_u('dyn-allowed', o('Dyn', ['k' => 1, 'extra' => 2, 'i' => 3]));
echo \json_encode(\get_object_vars($d)), "\n";
$d = try_u('std-class', 'O:8:"stdClass":2:{s:1:"i";i:1;s:1:"q";s:1:"w";}');
echo \json_encode($d), "\n";
$d = try_u('magic-declared', o('Magic', ['k' => 4]));
echo \json_encode(\get_object_vars($d)), "\n";
$d = try_u('hooked', o('Hooked', ['h' => 'abc']));
echo $d->h, "\n";

// __unserialize
$w = try_u('unserialize', o('Uns', ['n' => 4]));
echo $w->n, "\n";

// refcounts: the overwritten slot value is released, the stored one kept
$h = try_u('dup-obj', 'O:6:"Holder":2:{s:1:"d";O:1:"D":1:{s:1:"n";s:5:"first";}s:1:"d";O:1:"D":1:{s:1:"n";s:6:"second";}}');
echo "after dup\n";
$h = null;
echo "after drop\n";
$h = try_u('dup-arr', 'O:6:"Holder":3:{s:3:"arr";a:1:{i:0;O:1:"D":1:{s:1:"n";s:2:"a1";}}s:3:"arr";a:0:{}s:3:"any";s:1:"z";}');
echo "after dup-arr\n";
$keep = new D('kept');
$h = new Holder();
$h->d = $keep; $h->arr = [$keep, $keep]; $h->any = $keep;
$h2 = try_u('shared', \serialize($h));
$h = null;
echo \json_encode([$h2->d === $h2->arr[0], $h2->arr[0] === $h2->any]), "\n";
$h2 = null;
echo "after shared\n";

// r: (object identity) and R: (a reference)
$p = new Pt(); $p->x = 1;
$h = new Holder(); $h->any = $p; $h->arr = [$p];
$h3 = try_u('r-ref', \serialize($h));
$h3->any->x = 99;
echo $h3->arr[0]->x, "\n";
$h4 = try_u('R-ref', 'O:6:"Holder":2:{s:3:"arr";a:1:{i:0;i:5;}s:3:"any";R:3;}');
echo \json_encode([$h4->arr, $h4->any]), "\n";

// many objects through one class: the store stays balanced
$list = [];
for ($i = 0; $i < 200; $i++) { $q = new A(); $q->i = $i; $q->s = \str_repeat('s', $i % 5); $q->pt2 = new Pt(); $q->sh = $q->pt2; $q->obj = $q; $list[] = $q; }
$back = \unserialize(\serialize($list));
$sum = 0;
foreach ($back as $q) { $sum += $q->i + \strlen($q->s); }
echo $sum, ' ', \count($back), ' ', \json_encode($back[5]->obj === $back[5]), "\n";

// enum slot, enum array, typed-element arrays
enum Lvl: int { case A = 1; case B = 2; }
class EnumHolder { public ?Suit $ns = Suit::S; public Lvl $lv = Lvl::A; /** @var Lvl[] */ public array $lvs = []; /** @var int[][] */ public array $deep = []; }
$e = new EnumHolder(); $e->ns = null; $e->lv = Lvl::B; $e->deep = [[1, 2], [3]];
$x = try_u('enum-roundtrip', \serialize($e));
echo \json_encode([$x->ns, $x->lv, $x->deep]), "\n";
$e->ns = Suit::H;
echo \json_encode(try_u('enum-nullable', \serialize($e))->ns), "\n";
try_u('enum-other', 'O:10:"EnumHolder":1:{s:2:"lv";E:6:"Suit:H";}');
try_u('enum-int', 'O:10:"EnumHolder":1:{s:2:"lv";i:1;}');
try_u('enum-null', 'O:10:"EnumHolder":1:{s:2:"lv";N;}');
$x = try_u('enum-array', 'O:10:"EnumHolder":1:{s:3:"lvs";a:2:{i:0;E:5:"Lvl:A";i:1;E:5:"Lvl:B";}}');
echo \json_encode($x->lvs), "\n";
echo "end\n";
