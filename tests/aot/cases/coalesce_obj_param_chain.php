<?php
// `($parent ?? $this->parent ?? $this)->getPath()` over nullable object params / properties (symfony BaseNode)
interface Node { public function getPath(): string; }
class Base implements Node {
    public function __construct(private string $name, protected ?Node $parent = null) {}
    public function getPath(): string { return ($this->parent?->getPath() ?? '') . '/' . $this->name; }
    public function message(?Node $parent = null): string { return 'at ' . ($parent ?? $this->parent ?? $this)->getPath(); }
}
$root = new Base('root');
$child = new Base('child', $root);
echo $root->message(), "\n", $child->message(), "\n", $child->message(new Base('other')), "\n";
$n = 0;
for ($i = 0; $i < 20000; $i++) { $n += strlen($child->message()) + strlen($root->message(null)); }
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { $n += strlen($child->message()) + strlen($root->message(null)); }
echo $n, ' ', memory_get_peak_usage() - $m0 < 200000 ? 'flat' : 'grows', "\n";
