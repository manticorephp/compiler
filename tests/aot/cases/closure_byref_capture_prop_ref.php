<?php
// a by-ref closure capture of a local bound to a typed object property (`$p = &$this->proto; … use (&$p)`, Psr16Cache)
final class Item { public ?string $key = null; public mixed $value = null; }
final class Cache {
    private ?\Closure $createCacheItem = null;
    private ?Item $cacheItemPrototype = null;
    public function __construct()
    {
        $cacheItemPrototype = &$this->cacheItemPrototype;
        $this->createCacheItem = \Closure::bind(
            static function ($key, $value) use (&$cacheItemPrototype) {
                $item = clone $cacheItemPrototype;
                $item->key = $key;
                $item->value = $value;
                return $item;
            },
            null,
            Item::class
        );
    }
    public function get(string $k): Item
    {
        if (null === $this->cacheItemPrototype) {
            $this->cacheItemPrototype = new Item();
        }
        return ($this->createCacheItem)($k, strtoupper($k));
    }
}
$c = new Cache();
$a = $c->get('a'); $b = $c->get('b');
echo $a->key, $a->value, $b->key, $b->value, "\n";
