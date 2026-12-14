<?php
class Other {
    public function setValue(string $a, int $b): void {}
}
interface Writer { public function setValue(object|array &$o, string $p, mixed $v): void; }
class KeepingWriter implements Writer {
    public function setValue(object|array &$o, string $p, mixed $v): void {
        $z = ['v' => $o, 'r' => &$o];
        $z['r'] = ['changed' => $v];
        echo json_encode($z), "\n";
    }
}
interface Accessor { public function setValue(object|array &$d, mixed $v, string $f): void; }
class Forwarder implements Accessor {
    public function __construct(private Writer $w) {}
    public function setValue(object|array &$data, mixed $v, string $f): void {
        $this->w->setValue($data, $f, $v);
    }
}
class Mapper {
    public function __construct(private Accessor $a) {}
    public function map(mixed &$data): void {
        if ($data === null) {
            return;
        }
        $this->a->setValue($data, 5, 'x');
    }
}
(new Other)->setValue('a', 1);
$m = new Mapper(new Forwarder(new KeepingWriter));
$d = ['q' => 1];
$m->map($d);
echo json_encode($d), "\n";
