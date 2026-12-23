<?php
// A docblock type name follows the file's `use` imports, not a same-named class of the current namespace
namespace X { class Param { public int $pad = 0; public int $pad2 = 0; public string $name; } }
namespace Y { class Param { public string $name = "y"; } }
namespace X {
    use Y\Param;
    use Y\Param as Other;
    class Plan {
        /** @var Param[] */
        public array $params = [];
        /** @var array<string, Other> */
        public array $map = [];
        public function names(): string { $s = ""; foreach ($this->params as $p) { $s .= $p->name; } foreach ($this->map as $p) { $s .= $p->name; } return $s; }
        /** @param Param[] $list */
        public function join(array $list): string { $s = ""; foreach ($list as $p) { $s .= $p->name; } return $s; }
        /** @return list<Param> */
        public function all(): array { return $this->params; }
        /** @return \X\Param[] */
        public function own(): array { $p = new \X\Param; $p->name = "x"; return [$p]; }
    }
    /** @param Param[] $list */
    function first(array $list): string { return $list[0]->name; }
}
namespace A { class Item { public string $name = "a"; } }
namespace B { class Item { public int $p = 0; public int $q = 0; public string $name = "b"; } }
namespace T {
    use A\Item;
    trait Holds {
        /** @var Item[] */
        public array $items = [];
        public function names(): string { $s = ""; foreach ($this->items as $i) { $s .= $i->name; } return $s; }
        /** @param Item[] $l */
        public function join(array $l): string { $s = ""; foreach ($l as $i) { $s .= $i->name; } return $s; }
    }
}
namespace C {
    use B\Item;
    class K { use \T\Holds;
        /** @var Item[] */
        public array $own = [];
        public function mine(): string { return $this->own[0]->name; }
    }
}
namespace {
    $p = new X\Plan;
    $p->params[] = new Y\Param;
    $p->map["k"] = new Y\Param;
    echo $p->names(), " ", $p->join($p->params), " ", $p->all()[0]->name, " ", $p->own()[0]->name, " ", X\first($p->params), "\n";
    $k = new C\K; $k->items[] = new A\Item; $k->own[] = new B\Item; echo $k->names(), $k->join($k->items), $k->mine(), "\n";
}
