<?php
// Native compile cache (docs/design/native/cache.md):
//   php -d xdebug.mode=off tools/native_cache_test.php [--e2e]
// Always: the LIR / machine-code codec round-trips exactly, and the compiler's backend id covers what link reaches. --e2e (needs bin/manticore): a few native cases compiled
// without the cache, cold, warm, -j 4 cold and -j 4 warm give the same object bytes (ELF arm64 and x86_64, Mach-O);
// a warm compile is all hits; --no-cache writes nothing.
foreach (['LirFunc', 'LirBlock', 'LirOp', 'PartCache', 'Inline'] as $c) {
    require __DIR__ . "/../src/Compile/Native/$c.php";
}
spl_autoload_register(function (string $c): void {
    $p = __DIR__ . '/../src/' . str_replace('\\', '/', $c) . '.php';
    if (is_file($p)) {
        require_once $p;
    }
});
use Compile\Native\{BackendId, CodePiece, Inst, LirFunc, LirBlock, LirOp, Lower, PartCache, Program, Runtime};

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
// The identity of the compiler's code generation (BackendId): what link reaches counts, nothing else does
$id = function (array $code, array $data = ['tab' => 'T'], int $mark = 0): string {
    $wires = [];
    foreach ($code + ['link' => 'L', 'emitObjects' => 'E', 'help' => 'H', 'front' => 'F', '__main' => 'M'] as $fn => $bytes) {
        $sym = Lower::symbol(in_array($fn, ['link', 'emitObjects'], true) ? "Compile\\Native\\Program__$fn" : $fn);
        $refs = ['link' => [Lower::symbol('help'), 'tab', 'nrt_ctab0', 'memcpy'], '__main' => [Lower::symbol('front')]][$fn] ?? [];
        $wires[$sym] = (new CodePiece($bytes, array_keys($refs), $refs, [$mark], [new Inst('loc', [], $mark, '')], 1))->wire();
    }
    (new ReflectionProperty(Program::class, 'idWire'))->setValue(null, $wires);
    $p = new Program();
    $p->data = $data;
    $p->relocs = ['tab' => [0 => Lower::symbol('viaData')]];
    return BackendId::digest($p);
};
$base = $id([]);
$check(preg_match('/^[0-9a-f]{40}$/', $base) === 1 && $id([]) === $base, 'backend id: stable');
$check($id(['front' => 'F2'], mark: 7) === $base, 'backend id: code link does not reach, debug marks');
$check($id(['help' => 'H2']) !== $base, 'backend id: a callee of link');
$check($id([], ['tab' => 'T2']) !== $base, 'backend id: a table link reads');
$check($id(['viaData' => 'V']) !== $base, 'backend id: a function a table names');
$byName = fn(string $fn): array => ['tab' => 'T', 'nrt_ctab0' => $fn];
$check($id([], $byName('a')) === $id([], $byName('b')), 'backend id: a by-name table');
$check($id(['__main' => 'M2']) !== $base, 'backend id: static initialisers');
$mark = str_repeat('@', 40);
$slot = 's' . substr(sha1($mark), 0, 16);
$check(BackendId::$code === $mark && BackendId::slot([$slot => Runtime::literal($mark)]) === $slot && BackendId::slot([]) === '', 'backend id: the placeholder');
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
        $ch = preg_match('/native chunk cache: (\d+) of (\d+) chunks hit/', $log, $m) === 1 ? ' chunks ' . $m[1] . '/' . $m[2] : '';
        return (preg_match('/native cache: (\d+) hits, (\d+) misses/', $log, $m) === 1 ? $m[1] . '/' . $m[2] : '-') . $ch;
    };
    // the program object, then every chunk object (object-chunks.md; --keep-ir leaves them at `<object>.c<n>.o`), each removed once read
    $obj = function (string $out, string $args): string {
        $o = str_contains($args, '--os linux') ? $out : $out . '.native.o';
        $all = (string)@file_get_contents($o);
        for ($n = 0; is_file("$o.c$n.o"); $n++) {
            $all .= "\0chunk $n\0" . file_get_contents("$o.c$n.o");
            unlink("$o.c$n.o");
        }
        return $all;
    };
    $whole = fn(string $r): bool => preg_match('/^\d+\/0( chunks (\d+)\/\2)?$/', $r) === 1;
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
            $run("NBE_PAR_MIN=0 $c2", "-j 4 $tgt", $src, "$w/d");
            $warmJ = $run("NBE_PAR_MIN=0 $c2", "-j 4 $tgt", $src, "$w/e");
            foreach (['b' => 'cold', 'c' => 'warm', 'd' => '-j 4 cold', 'e' => '-j 4 warm'] as $x => $what) {
                $check($obj("$w/$x", $tgt) === $base, "$case $tgt: $what differs from --no-cache");
            }
            $check($whole($warm) && $whole($warmJ), "$case $tgt: warm compile missed ($warm, $warmJ; cold $cold)");
            // an edit that adds a literal to the main script: only `__main` misses (literals are named by content,
            // module-cache.md), and the warm object is the cold one
            // (in place: the script's path is itself a literal of the program)
            $ed = "$w/edited.php";
            copy($src, $ed);
            $run($c1, $tgt, $ed, "$w/f");
            file_put_contents($ed, file_get_contents($src) . "\necho \"edited-$case\\n\";\n");
            $run("MANTICORE_OBJ_CACHE_DIR=$w/c0/obj", "--no-cache $tgt", $ed, "$w/f");
            $edit = $run($c1, $tgt, $ed, "$w/g");
            $check($obj("$w/g", $tgt) === $obj("$w/f", $tgt), "$case $tgt: warm after an edit differs from --no-cache");
            $check(preg_match('/^\d+\/1( chunks (\d+)\/\2)?$/', $edit) === 1, "$case $tgt: an edit of __main missed more than __main ($edit)");
            shell_exec('rm -rf ' . escapeshellarg($w) . '/c0 ' . escapeshellarg($w) . '/c1 ' . escapeshellarg($w) . '/c2 ' . escapeshellarg($w) . '/?*');
        }
    }
    shell_exec('rm -rf ' . escapeshellarg($w));
    echo "e2e: " . ($bad === 0 ? "PASS" : "FAIL") . "\n";
}
exit($bad === 0 ? 0 : 1);
