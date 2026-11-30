<?php
// A property only ever handed null elements (a set: `$this->files[$f] = null`) is a cell-element array (symfony ReflectionClassResource).
final class Res {
    private array $files = [];
    public function load(array $names): void
    {
        foreach ($names as $file) {
            if ($file) { $this->files[$file] = null; }
        }
    }
    public function keys(): array { return array_keys($this->files); }
    public function count(): int { return \count($this->files); }
}
$r = new Res(); $r->load(['a.php', '', 'b.php', 'a.php']);
echo implode(',', $r->keys()), ' ', $r->count(), "\n";
