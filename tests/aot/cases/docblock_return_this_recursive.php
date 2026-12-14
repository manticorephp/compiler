<?php
// `@return $this` declares the method's class: a mutually recursive chain whose inference never settles still types
class Event {
    /** @var list<Closure> */
    public array $after = [];
    /** @return $this */
    public function after(Closure $cb) { return $this->then($cb); }
    /** @return $this */
    public function then(Closure $cb)
    {
        if (\count($this->after) > 3) { return $this->thenOut($cb); }
        $this->after[] = $cb;
        return $this;
    }
    /** @return $this */
    public function thenOut(Closure $cb) { return $this->then(fn() => $cb() . '!'); }
    public function run(): string { $s = ''; foreach ($this->after as $f) { $s .= $f(); } return $s; }
}
$e = new Event();
echo $e->after(fn() => 'a')->after(fn() => 'b')->then(fn() => 'c')->run(), "\n";
echo \get_class($e->after(fn() => 'd')), "\n";
