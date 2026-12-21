<?php
// $this->m() of a rebound closure goes through a shared helper: inline, every class's arm re-lowered the arguments and a nested
// call multiplied them (Laravel Connection::select's closure exceeded the block limit, GET / trapped)
class Conn {
    protected function prep($x) { return $x . 'p'; }
    private function wrap($x) { return '[' . $x . ']'; }
    public function run(Closure $f) { return $f(); }
    public function select($q) {
        return $this->run(function () use ($q) { return $this->wrap($this->prep($this->wrap($this->prep($this->wrap($q))))); });
    }
    public function maker() { return function () { return $this->prep('m') . $this->wrap('w'); }; }
}
// a bind site of a closure no type names: every closure with `$this` may be rebound
function rebind(Closure $f, object $o) { return Closure::bind($f, $o, get_class($o)); }
class C0 { public function __call($n, $a) { return 'C0:' . $n . count($a); } }
class C1 { public function __call($n, $a) { return 'C1:' . $n . count($a); } }
class C2 { public function __call($n, $a) { return 'C2:' . $n . count($a); } }
class C3 { public function __call($n, $a) { return 'C3:' . $n . count($a); } }
class C4 { public function __call($n, $a) { return 'C4:' . $n . count($a); } }
class C5 { public function __call($n, $a) { return 'C5:' . $n . count($a); } }
class C6 { public function __call($n, $a) { return 'C6:' . $n . count($a); } }
class C7 { public function __call($n, $a) { return 'C7:' . $n . count($a); } }
class C8 { public function __call($n, $a) { return 'C8:' . $n . count($a); } }
class C9 { public function __call($n, $a) { return 'C9:' . $n . count($a); } }
class C10 { public function __call($n, $a) { return 'C10:' . $n . count($a); } }
class C11 { public function __call($n, $a) { return 'C11:' . $n . count($a); } }
class C12 { public function __call($n, $a) { return 'C12:' . $n . count($a); } }
class C13 { public function __call($n, $a) { return 'C13:' . $n . count($a); } }
class C14 { public function __call($n, $a) { return 'C14:' . $n . count($a); } }
class C15 { public function __call($n, $a) { return 'C15:' . $n . count($a); } }
class C16 { public function __call($n, $a) { return 'C16:' . $n . count($a); } }
class C17 { public function __call($n, $a) { return 'C17:' . $n . count($a); } }
class C18 { public function __call($n, $a) { return 'C18:' . $n . count($a); } }
class C19 { public function __call($n, $a) { return 'C19:' . $n . count($a); } }
class C20 { public function __call($n, $a) { return 'C20:' . $n . count($a); } }
class C21 { public function __call($n, $a) { return 'C21:' . $n . count($a); } }
class C22 { public function __call($n, $a) { return 'C22:' . $n . count($a); } }
class C23 { public function __call($n, $a) { return 'C23:' . $n . count($a); } }
class C24 { public function __call($n, $a) { return 'C24:' . $n . count($a); } }
class C25 { public function __call($n, $a) { return 'C25:' . $n . count($a); } }
class C26 { public function __call($n, $a) { return 'C26:' . $n . count($a); } }
class C27 { public function __call($n, $a) { return 'C27:' . $n . count($a); } }
class C28 { public function __call($n, $a) { return 'C28:' . $n . count($a); } }
class C29 { public function __call($n, $a) { return 'C29:' . $n . count($a); } }
class C30 { public function __call($n, $a) { return 'C30:' . $n . count($a); } }
class C31 { public function __call($n, $a) { return 'C31:' . $n . count($a); } }
class C32 { public function __call($n, $a) { return 'C32:' . $n . count($a); } }
class C33 { public function __call($n, $a) { return 'C33:' . $n . count($a); } }
class C34 { public function __call($n, $a) { return 'C34:' . $n . count($a); } }
class C35 { public function __call($n, $a) { return 'C35:' . $n . count($a); } }
class C36 { public function __call($n, $a) { return 'C36:' . $n . count($a); } }
class C37 { public function __call($n, $a) { return 'C37:' . $n . count($a); } }
class C38 { public function __call($n, $a) { return 'C38:' . $n . count($a); } }
class C39 { public function __call($n, $a) { return 'C39:' . $n . count($a); } }
class C40 { public function __call($n, $a) { return 'C40:' . $n . count($a); } }
class C41 { public function __call($n, $a) { return 'C41:' . $n . count($a); } }
class C42 { public function __call($n, $a) { return 'C42:' . $n . count($a); } }
class C43 { public function __call($n, $a) { return 'C43:' . $n . count($a); } }
class C44 { public function __call($n, $a) { return 'C44:' . $n . count($a); } }
class C45 { public function __call($n, $a) { return 'C45:' . $n . count($a); } }
class C46 { public function __call($n, $a) { return 'C46:' . $n . count($a); } }
class C47 { public function __call($n, $a) { return 'C47:' . $n . count($a); } }
class C48 { public function __call($n, $a) { return 'C48:' . $n . count($a); } }
class C49 { public function __call($n, $a) { return 'C49:' . $n . count($a); } }
class C50 { public function __call($n, $a) { return 'C50:' . $n . count($a); } }
class C51 { public function __call($n, $a) { return 'C51:' . $n . count($a); } }
class C52 { public function __call($n, $a) { return 'C52:' . $n . count($a); } }
class C53 { public function __call($n, $a) { return 'C53:' . $n . count($a); } }
class C54 { public function __call($n, $a) { return 'C54:' . $n . count($a); } }
class C55 { public function __call($n, $a) { return 'C55:' . $n . count($a); } }
class C56 { public function __call($n, $a) { return 'C56:' . $n . count($a); } }
class C57 { public function __call($n, $a) { return 'C57:' . $n . count($a); } }
class C58 { public function __call($n, $a) { return 'C58:' . $n . count($a); } }
class C59 { public function __call($n, $a) { return 'C59:' . $n . count($a); } }
$objs = [new C0, new C1, new C2, new C3, new C4, new C5, new C6, new C7, new C8, new C9, new C10, new C11, new C12, new C13, new C14, new C15, new C16, new C17, new C18, new C19, new C20, new C21, new C22, new C23, new C24, new C25, new C26, new C27, new C28, new C29, new C30, new C31, new C32, new C33, new C34, new C35, new C36, new C37, new C38, new C39, new C40, new C41, new C42, new C43, new C44, new C45, new C46, new C47, new C48, new C49, new C50, new C51, new C52, new C53, new C54, new C55, new C56, new C57, new C58, new C59, ];
$c = new Conn;
echo $c->select('q'), "\n";
echo rebind($c->maker(), $objs[7])(), "\n";
echo rebind($c->maker(), new Conn)(), "\n";
echo count($objs), "\n";
