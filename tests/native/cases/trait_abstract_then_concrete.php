<?php
trait Common { abstract protected function close(): void; public function done(): void { $this->close(); } }
trait Transport { protected function close(): void { echo "closed\n"; } }
final class Resp { use Common; use Transport; }
$c = "Resp";
$o = new $c;
$o->done();
