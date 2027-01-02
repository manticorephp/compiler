<?php
class G {
    public int $n = 1; public ?string $s = 'dflt'; /** @var int[] */ public array $ids = [1]; public array $xs = [1, 'a']; public ?array $q = [1]; public mixed $m = [1];
    public int $a = 1;
    public function push(): void { $this->ids[] = 7; }
}
$rc = new ReflectionClass(G::class);
$mk = fn(): G => $rc->newLazyGhost(function (G $o) { echo 'init '; $o->n = 5; });
$raw = function (string $p, mixed $v) use ($mk, $rc): G { $g = $mk(); $rc->getProperty($p)->setRawValueWithoutLazyInitialization($g, $v); return $g; };
// given raw: a later unset or reference stands when the initializer runs, its default does not come back
$g = $raw('s', 'raw'); unset($g->s); echo $g->n, ' '; try { echo $g->s; } catch (Error $e) { echo $e->getMessage(); } echo "\n";
$g = $raw('a', 3); $r = &$g->a; $r = 4; echo $g->a, ' ', $g->n, ' ', $g->a; $r = 6; echo $g->a, "\n";
$g = $raw('s', 'raw'); echo $g->s, isset($g->s) ? ' set ' : ' unset '; $g->s = 'w'; echo $g->s, ' ', $g->n, $g->s, "\n";
