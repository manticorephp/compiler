<?php
// php 8.6 SplFileObject line caching: next() reads an uncached line, fgets() no longer leaves it for current()
function st(SplFileObject $f): void { echo 'k=', $f->key(), ' '; }
function j(mixed $v): string { return json_encode($v); }
$paths = [];
foreach (["l1\nl2\n\nl4\n", "l1\nl2"] as $i => $body) { $paths[$i] = tempnam(sys_get_temp_dir(), 'spl'); file_put_contents($paths[$i], $body); }
foreach ($paths as $i => $p) foreach ([0, 1, 4, 6, 2 | 4, 8, 15] as $fl) {
    echo "== $i flags=$fl\n";
    $f = new SplFileObject($p); $f->setFlags($fl);
    echo j($f->current()), ' '; st($f); $f->next(); st($f); echo j($f->current()), "\n";
    $f = new SplFileObject($p); $f->setFlags($fl);
    $f->next(); st($f); echo j($f->current()), ' '; $f->next(); $f->next(); st($f); echo j($f->current()), "\n";
    $f = new SplFileObject($p); $f->setFlags($fl);
    echo j($f->fgets()); st($f); echo j($f->current()), ' '; echo j($f->fgets()); st($f); echo j($f->current()), ' '; $f->next(); st($f); echo j($f->current()), "\n";
    $f = new SplFileObject($p); $f->setFlags($fl);
    $n = 0; foreach ($f as $k => $l) { echo "$k:", j($l), ' '; if (++$n > 8) break; } st($f); $f->next(); st($f); $f->next(); $f->next(); st($f); echo (int)$f->valid(), "\n";
    $f = new SplFileObject($p); $f->setFlags($fl);
    for ($n = 0; $n < 8; $n++) { $x = $f->fgets(); echo j($x); st($f); if ($x === '') break; } echo j($f->current()), "\n";
    $f = new SplFileObject($p); $f->setFlags($fl); $f->seek(100); st($f); echo j($f->current()), ' '; $f->next(); st($f); echo "\n";
    $f = new SplFileObject($p); $f->setFlags($fl); $f->seek(1); st($f); echo j($f->current()), ' ', j($f->fgets()); st($f); echo j($f->current()), "\n";
}
foreach ($paths as $p) unlink($p);
