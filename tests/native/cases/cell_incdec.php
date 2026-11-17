<?php
function show(mixed $v): string {
    if ($v === null) return "null";
    if (is_bool($v)) return $v ? "true" : "false";
    if (is_string($v)) return "'" . $v . "'";
    if (is_int($v)) return "int(" . $v . ")";
    return "float(" . $v . ")";
}
function pre(mixed $x, bool $dec): mixed { if ($dec) { --$x; } else { ++$x; } return $x; }
function post(mixed $x, bool $dec): mixed { $o = $dec ? $x-- : $x++; return $o; }
function t(mixed $v): void {
    echo show($v), " ++ ", show(pre($v, false)), " -- ", show(pre($v, true)), " post ", show(post($v, false)), "\n";
}
t(null); t(true); t(false); t(5); t(PHP_INT_MAX); t(PHP_INT_MIN); t(140737488355327); t(-140737488355328);
t(1.5); t("a"); t("Az"); t("zz"); t("Zz"); t("a9"); t(""); t("5"); t(" 5"); t("5 "); t("5 apples");
t("1e2"); t("0x1"); t("-"); t("9"); t("9z"); t("-5"); t(".5"); t("abc"); t("Zz9"); t("z9");
function loop(): void { $i = null; for ($k = 0; $k < 5; $k++) { $i++; } echo $i, "\n"; $s = "x"; $s++; $s++; echo $s, "\n"; }
loop();
function err(mixed $x): void {
    try { $x++; echo "no\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { $x--; echo "no\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
err([]); err([1,2]); err(new Bar);
err(new Foo);
class Foo {} class Bar {}
