<?php
class G {
    public int $n = 1; /** @var int[] */ public array $ids = [1]; public array $xs = [1, 'a']; public ?array $q = [1]; public mixed $m = [1];
    public function push(): void { $this->ids[] = 7; }
}
$rc = new ReflectionClass(G::class);
$mk = fn(): G => $rc->newLazyGhost(function (G $o) { echo 'init '; $o->n = 5; });
// an element write into a pending ghost runs the initializer first
$g = $mk(); $g->ids[] = 7; echo '| ', json_encode($g->ids), $g->n, "\n";
$g = $mk(); $g->xs['k'] = 7; echo '| ', json_encode($g->xs), $g->n, "\n";
$g = $mk(); $g->q[] = 7; echo '| ', json_encode($g->q), $g->n, "\n";
$g = $mk(); $g->m[] = 7; echo '| ', json_encode($g->m), $g->n, "\n";
$g = $mk(); $g->push(); echo '| ', json_encode($g->ids), $g->n, "\n";
$g = $mk(); unset($g->ids[0]); echo '| ', json_encode($g->ids), $g->n, "\n";
$g = $mk(); array_unshift($g->ids, 3); echo '| ', json_encode($g->ids), $g->n, "\n";
$g = $mk(); array_push($g->xs, 3); echo '| ', json_encode($g->xs), $g->n, "\n";
