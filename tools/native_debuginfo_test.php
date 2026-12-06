<?php
// Debug info and tooling of the native backend (docs/design/native/debuginfo.md), end to end through the compiler:
// symbol names (nm), --strip, DWARF line tables and inlined frames read by lldb through the debug map (object kept)
// and through a dSYM (-g), dwarfdump --verify, compact unwind seen by lldb, the same on x86_64 (Rosetta). With
// --linux, the ELF objects are linked in the lima VM ($LIMA_VM, default docker): readelf --debug-dump clean, gdb bt
// with the inlined frames (arm64), the x86_64 binary run under qemu.
//   php -d xdebug.mode=off tools/native_debuginfo_test.php [--linux]      (env MC: the compiler, default bin/manticore)
// Needs macOS, cc, lldb, nm, dwarfdump, dsymutil; the repo mounted in the VM at the same path for --linux.

$root = \dirname(__DIR__);
$mc = \getenv('MC') ?: $root . '/bin/manticore';
$linux = \in_array('--linux', $argv, true);
$dir = $root . '/.nbe-debuginfo';
@\mkdir($dir);
$fail = 0;

function check(bool $ok, string $what, string $detail = ''): void
{
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail++;
        if ($detail !== '') {
            echo '     ' . \str_replace("\n", "\n     ", \rtrim(\substr($detail, 0, 1500))) . "\n";
        }
    }
}

function sh(string $cmd): string
{
    return (string)\shell_exec($cmd . ' 2>&1');
}

\file_put_contents("$dir/d.php", <<<'PHP'
<?php
function sq(int $x): int {
    return $x * $x + 1;
}
class P {
    public function walk(int $n): int {
        $s = 0;
        for ($i = 0; $i < $n; $i++) {
            $s += sq($i);
        }
        return $s;
    }
    public static function rec(int $n): int {
        return $n <= 0 ? 0 : $n + self::rec($n - 1);
    }
}
function top(int $n): int {
    $p = new P();
    return $p->walk($n) + P::rec(3);
}
echo top(5), "\n";

PHP);
\file_put_contents("$dir/b.lldb", "breakpoint set --file d.php --line 3\nrun\nbt\nimage show-unwind -n P::rec\nquit\n");
$want = ['sq at d.php:3 [inlined]', 'P::walk at d.php:9 [inlined]', 'top at d.php:19', '{main} at d.php:21'];

foreach (['arm64', 'x86_64'] as $arch) {
    $a = "--arch $arch";
    $out = sh("cd $dir && $mc compile --backend=native $a --quiet --keep-ir d.php -o d");
    check(\is_file("$dir/d.native.o") && \trim(sh("$dir/d")) === '41', "$arch: compiles, runs, keeps the object", $out);
    $nm = sh("nm $dir/d");
    check(\str_contains($nm, ' t _top') && \str_contains($nm, ' t _P::rec') && \str_contains($nm, ' t _{main}')
        && \str_contains($nm, ' T _main') && !\str_contains($nm, 'php_top'), "$arch: nm lists PHP names, local; main global", $nm);
    $dw = sh("dwarfdump --verify $dir/d.native.o");
    check(\str_contains($dw, 'No errors.'), "$arch: dwarfdump --verify of the object", $dw);
    $bt = sh("cd $dir && lldb --batch -s b.lldb ./d");
    // the default build has no subprograms: the inlined frames need -g, the line table does not
    check(\str_contains($bt, 'top at d.php:3') && \str_contains($bt, '{main} at d.php:21'), "$arch: lldb reads the line table through the debug map", $bt);
    check(\str_contains($bt, 'compact unwind info') && \str_contains($bt, $arch === 'arm64' ? 'CFA=fp+16' : 'CFA=rbp+16'),
        "$arch: compact unwind (frame mode) for P::rec", $bt);
    \unlink("$dir/d.native.o");
    $out = sh("cd $dir && $mc compile --backend=native $a --quiet -g d.php -o d");
    check(\is_dir("$dir/d.dSYM"), "$arch: -g writes d.dSYM", $out);
    $dw = sh("dwarfdump --verify $dir/d.dSYM");
    check(\str_contains($dw, 'No errors.'), "$arch: dwarfdump --verify of the dSYM", $dw);
    $bt = sh("cd $dir && lldb --batch -s b.lldb ./d");
    $okBt = true;
    foreach ($want as $w) {
        $okBt = $okBt && \str_contains($bt, $w);
    }
    check($okBt, "$arch: lldb bt through the dSYM shows PHP names, file:line, inlined frames", $bt);
    sh("rm -rf $dir/d.dSYM");
    sh("cd $dir && $mc compile --backend=native $a --quiet --strip d.php -o d");
    $nm = sh("nm $dir/d");
    check(!\str_contains($nm, '_top') && \str_contains($nm, ' T _main') && \trim(sh("$dir/d")) === '41', "$arch: --strip drops local symbols", $nm);
}

if ($linux) {
    $vm = \getenv('LIMA_VM') ?: 'docker';
    foreach (['arm64' => 'cc', 'x86_64' => 'x86_64-linux-gnu-gcc'] as $arch => $cc) {
        $out = sh("cd $dir && $mc compile --backend=native --os linux --arch $arch --quiet -g d.php -o d-$arch.o");
        check(\is_file("$dir/d-$arch.o"), "linux $arch: ELF object", $out);
        $run = $arch === 'arm64' ? '/tmp/nbe-d' : 'qemu-x86_64 -L /usr/x86_64-linux-gnu /tmp/nbe-d';
        $r = sh("limactl shell $vm -- bash -c " . \escapeshellarg("cd $dir && $cc d-$arch.o -o /tmp/nbe-d && $run && "
            . 'readelf --debug-dump=line,info,frames /tmp/nbe-d > /tmp/nbe-re.txt 2>&1; grep -ciE "warning|error" /tmp/nbe-re.txt; '
            . 'grep -c "DW_TAG_inlined_subroutine" /tmp/nbe-re.txt; grep -c "DW_CFA_def_cfa: r29\|DW_CFA_def_cfa: r6" /tmp/nbe-re.txt'));
        $l = \array_values(\array_filter(\explode("\n", \trim($r)), static fn(string $x): bool => $x !== ''));
        check(($l[0] ?? '') === '41' && ($l[1] ?? '') === '0' && (int)($l[2] ?? 0) > 0 && (int)($l[3] ?? 0) > 0,
            "linux $arch: links, runs; readelf line/info/frames clean, inlined subroutines, fp-based CFA", $r);
        if ($arch === 'arm64') {
            $g = sh("limactl shell $vm -- bash -c " . \escapeshellarg("cd $dir && cc d-arm64.o -o /tmp/nbe-d && "
                . "gdb -batch -ex 'set debuginfod enabled off' -ex 'break d.php:3' -ex run -ex bt /tmp/nbe-d"));
            check(\str_contains($g, 'sq () at') && \str_contains($g, 'P::walk () at') && \str_contains($g, 'top () at')
                && \str_contains($g, 'd.php:19') && \str_contains($g, '{main} () at'), 'linux arm64: gdb bt shows PHP names, file:line, inlined frames', $g);
        }
    }
}
sh("rm -rf $dir");
echo $fail === 0 ? "native debuginfo: all passed\n" : "native debuginfo: $fail failed\n";
exit($fail === 0 ? 0 : 1);
