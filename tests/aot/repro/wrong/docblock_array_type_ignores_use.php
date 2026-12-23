<?php
// A docblock T[] ignores the file use import and takes a same-named class of the current namespace
// issue: #1026
namespace X { class Param { public int $pad = 0; public int $pad2 = 0; public string $name; } }
namespace Y { class Param { public string $name = "y"; } }
namespace X {
    use Y\Param;
    class Plan { /** @var Param[] */ public array $params = [];
        public function names(): string { $s = ""; foreach ($this->params as $p) { $s .= $p->name; } return $s; } }
}
namespace { $p = new X\Plan; $p->params[] = new Y\Param; echo $p->names(), "\n"; }
