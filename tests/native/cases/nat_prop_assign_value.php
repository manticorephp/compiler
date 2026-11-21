<?php
// `$c = $this->p = f()` where f() answers a cell (implementers with narrower returns): the assignment's value.
interface Cn {}
interface Dr { public function con(): Cn; }
final class CA implements Cn {}
final class CB implements Cn {}
final class DA implements Dr { public function con(): CA { return new CA; } }
final class DB implements Dr { public function con(): CB { return new CB; } }
class Conn { protected ?Cn $_c = null; public function __construct(private Dr $d) {}
  public function connect(): Cn { if ($this->_c !== null) { return $this->_c; } $c = $this->_c = $this->d->con(); return $c; } }
$a = new Conn(new DA);
echo get_class($a->connect()), get_class($a->connect()), get_class((new Conn(new DB))->connect()), "\n";
