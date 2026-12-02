<?php
class B { public int $n = 1; public string $s = 'x'; public $u = 0;
  /** @param array<string,mixed> $props */
  function hyd(array $props): void {
      foreach ($props as $name => &$v) {
        $this->$name = $v;
        $this->$name = &$v;
      }
  }
}
$e = new B;
$e->hyd(['s' => 'b', 'n' => 7, 'u' => [1]]);
echo $e->s, "|", $e->n, "|", count($e->u), "\n";
