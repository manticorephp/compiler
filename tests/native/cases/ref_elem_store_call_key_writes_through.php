<?php
// `$this->p[$k] = &$a[f()]` writes the new reference through the old one instead of rebinding the slot
class H {
    /** @var mixed[] */
    public array $ptr = [];
    public function row(array &$result, int $n): void {
        $result[] = ['id' => $n, 's' => str_repeat('x', $n)];
        $this->upd($result);
    }
    public function upd(array &$coll): void { $this->ptr['p'] =& $coll[array_key_last($coll)]; }
}
$h = new H();
$result = [];
for ($i = 1; $i <= 4; $i++) { $h->row($result, $i); }
$h->ptr['p']['id'] = 40;
echo json_encode($result), "\n";
