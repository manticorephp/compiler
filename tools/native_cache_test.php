<?php
// Native compile cache (docs/design/native/cache.md):
//   php -d xdebug.mode=off tools/native_cache_test.php [--e2e]
// Always: the LIR / machine-code codec round-trips exactly. --e2e (needs bin/manticore): a few native cases compiled
// without the cache, cold, warm, -j 4 cold and -j 4 warm give the same object bytes (ELF arm64 and x86_64, Mach-O);
// a warm compile is all hits; --no-cache writes nothing.
foreach (['LirFunc', 'LirBlock', 'LirOp', 'Inst', 'InstList', 'PartCache', 'Inline'] as $c) {
    require __DIR__ . "/../src/Compile/Native/$c.php";
}
use Compile\Native\{LirFunc, LirBlock, LirOp, Inst, InstList, PartCache};

$bad = 0;
$check = function (bool $ok, string $what) use (&$bad): void {
    if (!$ok) {
        $bad++;
        echo "FAIL $what\n";
    }
};

$f = new LirFunc('A::f', 'php_A$$f');
$f->nextVreg = 9;
$f->nextBlock = 8;
$f->frameSlots = 2;
$f->file = '/x/a b.php';
$f->fpr = [3 => true, 1 => true];
$f->cellVregs = [5 => true];
$f->inlined = [2 => 'php_g'];
$f->scopes = [1 => ['php_g', 0, 7], 2 => ['php_h', 1, 9]];
$b = new LirBlock(0);
$b->ops[] = new LirOp('param', 0);
$o = new LirOp('fconst', 1, [], -4616189618054758400);
$o->line = 3;
$b->ops[] = $o;
$o = new LirOp('cbr', -1, [0], 0, true, '', 'lt', 1, 7);
$o->scope = 2;
$b->ops[] = $o;
$b->ops[] = new LirOp('calli', 4, [0, 1], 2, true, 'a,b,c');
$b->ops[] = new LirOp('adr', 6, [], 32, false, 's0123456789abcdef');
$b->ops[] = new LirOp('ret', -1, [4]);
$f->blocks = [$b, new LirBlock(7)];
$e = PartCache::encodeLir($f);
$g = new LirFunc('A::f', 'php_A$$f');
PartCache::decodeLir($e, $g);
$check(serialize($f) === serialize($g), 'LIR round trip');
$check(PartCache::encodeLir($g) === $e, 'LIR re-encoding');
$stub = new LirFunc('A::f', 'php_A$$f');
PartCache::decodeLir(PartCache::encodeStub($f), $stub);
$refs = [];
foreach ($stub->blocks[0]->ops as $op) {
    $refs[] = $op->op . ' ' . $op->sym;
}
$check($refs === ['call a', 'call b', 'call c', 'adr s0123456789abcdef', 'ret '] && $stub->scopes === $f->scopes && $stub->file === $f->file, 'stub: references and header');
$empty = new LirFunc('e', 'e');
$h = new LirFunc('e', 'e');
PartCache::decodeLir(PartCache::encodeLir($empty), $h);
$check(serialize($empty) === serialize($h), 'empty LIR round trip');
$insts = [new Inst('label', [], 0, '.L1'), new Inst('add', [1, 2, 3]), new Inst('movz', [0], -5), new Inst('loc', [2], 17),
    new Inst('cfi', [29, 30], 0, 'same'), new Inst('ret')];
$check(serialize(PartCache::decodeInsts(PartCache::encodeInsts(InstList::of($insts)))->toArray()) === serialize($insts), 'machine code round trip');
$check(PartCache::decodeInsts(PartCache::encodeInsts(new InstList()))->count() === 0, 'empty machine code');
echo "codec: " . ($bad === 0 ? "PASS" : "FAIL") . "\n";

if (in_array('--e2e', $argv, true)) {
    $root = dirname(__DIR__);
    $mc = getenv('MC') ?: $root . '/bin/manticore';
    $w = sys_get_temp_dir() . '/nbe-cache-test-' . getmypid();
    @mkdir($w);
    $run = function (string $env, string $args, string $src, string $out) use ($mc): string {
        $cmd = $env . ' NBE_TIME=1 ' . escapeshellarg($mc) . ' compile --backend=native --quiet --keep-ir ' . $args . ' '
            . escapeshellarg($src) . ' -o ' . escapeshellarg($out) . ' 2>&1';
        $log = (string)shell_exec($cmd);
        return preg_match('/native cache: (\d+) hits, (\d+) misses/', $log, $m) === 1 ? $m[1] . '/' . $m[2] : '-';
    };
    $obj = fn(string $out, string $args): string => str_contains($args, '--os linux') ? (string)@file_get_contents($out) : (string)@file_get_contents($out . '.native.o');
    foreach (['clo_stdlib', 'exc_nested_try', 'obj_enums', 'float_str'] as $case) {
        $src = "$root/tests/native/cases/$case.php";
        foreach (['', '--os linux', '--os linux --arch x86_64'] as $tgt) {
            $c1 = "MANTICORE_OBJ_CACHE_DIR=$w/c1/obj";
            $c2 = "MANTICORE_OBJ_CACHE_DIR=$w/c2/obj";
            $run("MANTICORE_OBJ_CACHE_DIR=$w/c0/obj", "--no-cache $tgt", $src, "$w/a");
            $check(!is_dir("$w/c0/native-parts"), "$case $tgt: --no-cache wrote entries");
            $base = $obj("$w/a", $tgt);
            $check($base !== '', "$case $tgt: compiled");
            $cold = $run($c1, $tgt, $src, "$w/b");
            $warm = $run($c1, $tgt, $src, "$w/c");
            $run($c2, "-j 4 $tgt", $src, "$w/d");
            $warmJ = $run($c2, "-j 4 $tgt", $src, "$w/e");
            foreach (['b' => 'cold', 'c' => 'warm', 'd' => '-j 4 cold', 'e' => '-j 4 warm'] as $x => $what) {
                $check($obj("$w/$x", $tgt) === $base, "$case $tgt: $what differs from --no-cache");
            }
            $check(str_ends_with($warm, '/0') && str_ends_with($warmJ, '/0'), "$case $tgt: warm compile missed ($warm, $warmJ; cold $cold)");
            shell_exec('rm -rf ' . escapeshellarg($w) . '/c0 ' . escapeshellarg($w) . '/c1 ' . escapeshellarg($w) . '/c2 ' . escapeshellarg($w) . '/?*');
        }
    }
    shell_exec('rm -rf ' . escapeshellarg($w));
    echo "e2e: " . ($bad === 0 ? "PASS" : "FAIL") . "\n";
}
exit($bad === 0 ? 0 : 1);
