<?php
final class Lit { public function __construct(public string $value) {} }
final class Item { public function __construct(public Lit $key, public ?Lit $alt = null, public string $tag = 't') {} }
function keys(array $items): string {
    $o = '';
    foreach ($items as $it) { $k = $it->key; $o .= $k->value . ($it->alt === null ? '-' : $it->alt->value) . $it->tag; }
    return $o;
}
echo keys([new Item(new Lit('a')), new Item(new Lit('b'), new Lit('c'), 'u')]), "\n";
