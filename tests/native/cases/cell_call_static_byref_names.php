<?php
// a method name some class declares static / by-ref / variadic must not stop the other classes' calls from working through a cell receiver
class S { public static function esc(string $s): string { return "S:$s"; } public static function get(array $a, string $k = 'x') { return "Sget$k"; } }
class I { public function esc(string $s, string $m = 'html'): string { return "I:$s:$m"; } public function get(string $k, ?array &$meta = null) { $meta = ['m' => $k]; return "Iget$k"; } }
class V { public function info(...$sections): string { return 'V' . count($sections); } }
class W { public function info($a = 0): string { return 'W' . $a; } }
function run(array $os): void {
    foreach ($os as $o) {
        echo $o->esc('a'), ' ', $o->esc('b', 'xml'), "\n";
    }
}
run([new I, new S, new I]);
foreach ([new V, new W] as $o) { echo $o->info(), ' ', $o->info(1), ' ', $o->info(1, 2), "\n"; }
$i = new I; $objs = [$i];
foreach ($objs as $o) { $r = $o->get('k', $meta); echo $r, ' ', json_encode($meta), "\n"; }
