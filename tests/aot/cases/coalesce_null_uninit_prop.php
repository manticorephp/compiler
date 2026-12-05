<?php
// `$o->p ?? null` over an int property left uninitialized is php's null, not 0
final class Late { public int $n; }
$l = new Late();
var_dump($l->n ?? null);
$l->n = 0;
var_dump($l->n ?? null);
