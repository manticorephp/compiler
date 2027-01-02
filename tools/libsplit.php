<?php

// An AOT case as a library and the application using it (docs/design/native/libraries.md, tools/libsplit.sh):
//   php tools/libsplit.php <case.php> <dir>
// moves the file's top-level functions, classes, interfaces, enums and constants into <dir>/lib/L.php; what runs stays in
// <dir>/app/main.php. Both keep the lines of the original. Exit code 3: the case declares nothing that can move.

[$_, $case, $dir] = $argv;
$src = (string)file_get_contents($case);
$t = PhpToken::tokenize($src);
$n = count($t);
$name = basename($case);
/** the token after the bracket closing the one at $i */
$close = static function (int $i) use ($t, $n): int {
    for ($d = 0; $i < $n; $i++) {
        if (in_array($t[$i]->text, ['{', '(', '[', '${'], true) || $t[$i]->is([T_CURLY_OPEN, T_ATTRIBUTE])) {
            $d++;
        } elseif (in_array($t[$i]->text, ['}', ')', ']'], true) && --$d === 0) {
            return $i + 1;
        }
    }
    return $n;
};
$lib = '';
$app = '';
$moved = 0;
$blank = static fn(string $s): string => str_repeat("\n", substr_count($s, "\n"));
$text = static function (int $a, int $b) use ($t): string {
    $s = '';
    for (; $a < $b; $a++) {
        $s .= $t[$a]->text;
    }
    return $s;
};
$mods = [T_FINAL, T_ABSTRACT, T_READONLY];
for ($i = 0; $i < $n;) {
    $k = $t[$i];
    if ($k->is([T_OPEN_TAG, T_NAMESPACE, T_USE, T_DECLARE])) {
        // shared context
        $j = $i + 1;
        while (!$k->is(T_OPEN_TAG) && $t[$j - 1]->text !== ';' && $t[$j - 1]->text !== '{') {
            $j++;
        }
        if ($k->is(T_USE)) {
            for ($j = $i + 1; $t[$j - 1]->text !== ';'; $j++);
        }
        $s = $text($i, $j);
        $lib .= $s;
        $app .= $s;
        $i = $j;
        continue;
    }
    if ($k->text === "}") {
        // (of a braced namespace)
        $lib .= "}";
        $app .= "}";
        $i++;
        continue;
    }
    // a declaration, with the attributes and comments before it
    $j = $i;
    while ($j < $n && ($t[$j]->isIgnorable() || $t[$j]->is($mods) || $t[$j]->is(T_ATTRIBUTE))) {
        $j = $t[$j]->is(T_ATTRIBUTE) ? $close($j) : $j + 1;
    }
    $next = $j + 1;
    while ($next < $n && $t[$next]->isIgnorable()) {
        $next++;
    }
    $fn = $j < $n && $t[$j]->is(T_FUNCTION) && $next < $n && ($t[$next]->is(T_STRING) || $t[$next]->text === '&');
    $cls = $j < $n && $t[$j]->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next < $n && $t[$next]->is(T_STRING);
    if ($fn || $cls || ($j < $n && $t[$j]->is(T_CONST))) {
        $e = $j;
        while ($t[$e]->text !== '{' && $t[$e]->text !== ';') {
            $e = $t[$e]->text === '(' || $t[$e]->text === '[' ? $close($e) : $e + 1;
        }
        $e = $t[$e]->text === '{' ? $close($e) : $e + 1;
        $s = $text($i, $e);
        $lib .= $s;
        $app .= $blank($s);
        $moved += $fn || $cls ? 1 : 0;
        $i = $e;
        continue;
    }
    // a statement: to its `;`, or its block
    if ($k->isIgnorable()) {
        $app .= $k->text;
        $lib .= $blank($k->text);
        $i++;
        continue;
    }
    $j = $i;
    while ($j < $n && $t[$j]->text !== ';' && !$t[$j]->is([T_CLOSE_TAG, T_INLINE_HTML])) {
        if ($t[$j]->text === '{') {
            $j = $close($j) - 1;
            break;
        }
        $j = in_array($t[$j]->text, ['(', '['], true) ? $close($j) : $j + 1;
    }
    $s = $text($i, min($n, $j + 1));
    $app .= $s;
    $lib .= $blank($s);
    $i = $j + 1;
}
if ($moved === 0) {
    exit(3);
}
@mkdir("$dir/lib", 0777, true);
@mkdir("$dir/app", 0777, true);
file_put_contents("$dir/lib/L.php", $lib);
file_put_contents("$dir/app/$name", $app);
file_put_contents("$dir/manticore.json", json_encode(['libraries' => [['name' => 'l', 'src' => 'lib', 'output' => 'l.o']],
    'applications' => [['name' => 'a', 'src' => 'app', 'entry' => "app/$name", 'output' => 'a.bin', 'libraries' => ['l']]]], JSON_UNESCAPED_SLASHES));
