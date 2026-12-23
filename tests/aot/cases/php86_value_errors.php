<?php
// PHP 8.6: new ValueErrors (modes, NUL bytes, ranges), setlocale() candidate lists, ini_get_all() builtin_default_value
function t(string $label, Closure $f) { try { $r = $f(); echo "$label = "; var_export($r); echo "\n"; } catch (\Throwable $e) { echo "$label ! ", get_class($e), ": ", $e->getMessage(), "\n"; } }
t('array_filter', fn() => array_filter([1], fn($x) => true, 7));
t('array_change_key_case', fn() => array_change_key_case(['a'=>1], 9));
t('pathinfo', fn() => pathinfo('/a/b.c', 99));
t('pathinfo0', fn() => pathinfo('/a/b.c', 0));
t('scandir', fn() => scandir('.', 9) !== false);
t('getenv', fn() => getenv("a\0b"));
t('putenv', fn() => putenv("a\0b=1"));
t('parse_str', function () { parse_str("a\0b=1", $o); return $o; });
t('proc_open', fn() => proc_open(['true'], [], $p, "/\0") !== false);
t('openlog', fn() => openlog("a\0", 0, LOG_USER));
t('file_exists', fn() => file_exists("a\0")); t('is_file', fn() => is_file("a\0")); t('is_dir', fn() => is_dir("a\0")); t('is_link', fn() => is_link("a\0"));
t('is_readable', fn() => is_readable("a\0")); t('is_writable', fn() => is_writable("a\0")); t('is_writeable', fn() => is_writeable("a\0")); t('is_executable', fn() => is_executable("a\0"));
t('filesize', fn() => filesize("a\0")); t('filemtime', fn() => filemtime("a\0")); t('fileatime', fn() => fileatime("a\0")); t('filectime', fn() => filectime("a\0"));
t('fileperms', fn() => fileperms("a\0")); t('fileinode', fn() => fileinode("a\0")); t('fileowner', fn() => fileowner("a\0")); t('filegroup', fn() => filegroup("a\0"));
t('filetype', fn() => filetype("a\0")); t('stat', fn() => stat("a\0")); t('lstat', fn() => lstat("a\0"));
t('number_format-', fn() => number_format(1.5, -2)); t('number_format+', fn() => number_format(1.5, 5000000000)); t('number_format-big', fn() => number_format(15.0, PHP_INT_MIN));
t('linkinfo', fn() => linkinfo(''));
t('setlocale_nul', fn() => setlocale(LC_ALL, "C\0"));
// musl accepts any locale name, so which candidate wins differs by libc
t('setlocale_arr', fn() => in_array(setlocale(LC_ALL, ['xx', 'C']), ['xx', 'C'], true));
class S { public function __construct(private string $v) {} public function __toString(): string { echo "[{$this->v}]"; return $this->v; } }
t('array_intersect', fn() => count(array_intersect([new S('a'), new S('b'), new S('c')], [new S('c'), new S('a')])));
t('ini_get_all', fn() => array_keys(ini_get_all(null, true)['precision'] ?? []));
foreach ([3, 5, 16, -1] as $f) { t("pathinfo $f", fn() => pathinfo('/a/b.c', $f)); }
foreach ([1, 2, 4, 8] as $f) { t("pathinfo $f", fn() => pathinfo('/a/b.c', $f)); }
t('filter_nullcb', fn() => array_filter([], null, 7));
t('sleepbig', fn() => sleep(4294967296));
t('setlocale_emptyarr', fn() => setlocale(LC_ALL, []));
t('ini_precision', fn() => ini_get_all(null, true)['precision']);
t('file_exists_ok', fn() => file_exists('.'));
t('getenv_ok', function () { putenv('MC_T=1'); return getenv('MC_T'); });
t('file_put_full', fn() => file_exists('/dev/full') ? file_put_contents('/dev/full', 'x') : false);
