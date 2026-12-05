<?php
// `$o->buf .= …` appends in place: a big buffer, a part that is the slot's own string borrowed from the caller, an uninitialized typed slot, readonly
final class W {
    public string $buf = '';
    public string $late;
    public function put(string $s): void { $this->buf .= $s; }
    public function put2(string $a, int $n): void { $this->buf .= $a . '-' . $n . ';'; }
    public function late(string $s): void { $this->late .= $s; }
}
final class R { public function __construct(public readonly string $s) {} public function add(): void { $this->s .= 'x'; } }
$w = new W;
for ($i = 0; $i < 300000; $i++) { $w->put('ab'); }
echo strlen($w->buf), "\n";
$w->buf = 'xy';
$w->put($w->buf);
$w->put($w->buf);
echo $w->buf, "\n";
$keep = $w->buf;
$w->put2('q', 7);
echo $keep, ' ', $w->buf, "\n";
try { $w->late('z'); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$w->late = 'L';
$w->late('z');
echo $w->late, "\n";
$r = new R('a');
try { $r->add(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
echo $r->s, "\n";
