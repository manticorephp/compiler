<?php
// LLVM: a null stored into a bare-array property under a string|false key reads back as not null.
// issue: #855
final class Res {
    private array $files = [];
    private function name(string $n): string|false { return $n === '' ? false : $n . '.php'; }
    public function load(array $names): void
    {
        foreach ($names as $n) {
            $file = $this->name($n);
            if (false !== $file && $file !== 'x.php') {
                if ($file) { $this->files[$file] = null; }
            }
        }
    }
    public function keys(): array { $o = []; foreach ($this->files as $f => $v) { $o[] = $f . (null === $v ? '' : '!'); } return $o; }
}
$r = new Res(); $r->load(['a', '', 'b', 'a', 'x']);
echo implode(',', $r->keys()), "\n";
