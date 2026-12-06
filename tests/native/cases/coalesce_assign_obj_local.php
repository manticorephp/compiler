<?php
class Req { function __construct(public string $p) {} }
class M {
  public ?Req $request = null;
  function mk(string $p): Req { return new Req($p); }
  /** @param int[] $items */
  function go(array $items): string {
    $out = '';
    foreach ($items as $i) {
      $got = $i > 0 ? $request ??= $this->request ?: $this->mk('p' . $i) : null;
      $out .= $got === null ? 'n' : $got->p;
    }
    return $out;
  }
}
echo (new M)->go([0, 1, 2, 0]), "\n";
