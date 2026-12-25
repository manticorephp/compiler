<?php
// A string's header remembers "valid UTF-8" / "ASCII only" (and its hash): every way to change the bytes in place forgets it.

/** What php says of the bytes. The check comes first (nothing has made the header forget since the change) and last (it remembers at the next one). */
function look(string $s): string
{
    $o = (mb_check_encoding($s, 'UTF-8') ? 'v' : '-') . mb_strlen($s) . '/' . strlen(mb_substr($s, 1, 2));
    $o .= (preg_match('/^.*$/su', $s) === 1 ? 'v' : '-') . md5($s);
    return $o . (mb_check_encoding($s, 'UTF-8') ? 'v' : '-') . ' ';
}

/** A sole-owned heap string of `$n` ASCII bytes, or of `$n` two-byte characters. */
function fresh(int $n, bool $ascii): string
{
    $s = '';
    for ($i = 0; $i < $n; $i++) { $s .= $ascii ? chr(97 + $i % 26) : 'é'; }
    return $s;
}

/** Every offset write of this file: into a string of its own (in place) whose header already remembers. */
function put(string $from, int $at, string $c): string
{
    $s = substr($from, 0, 1) . substr($from, 1);
    look($s);
    $s[$at] = $c;
    return $s;
}

class Box { public string $p = ''; public ?string $q = null; public static string $st = ''; /** @var string[] */ public array $l = []; }

/** @param array<string, int> $map */
function known(array $map, string $k): string { return isset($map[$k]) ? 'hit' : 'miss'; }

foreach ([1, 5, 20, 40, 100, 300] as $n) {
    foreach ([true, false] as $ascii) {
        echo "== $n ", $ascii ? 'ascii' : 'utf8', "\n";
        foreach (["\xFF", 'é', "\xC3"] as $add) {
            // append: in place, then through growth
            $s = fresh($n, $ascii);
            $was = look($s);
            $s .= $add;
            echo look($s), $was === look($s) ? ' SAME' : '', "\n";
            for ($i = 0; $i < 3; $i++) { $s .= $add; look($s); }
            echo look($s), "\n";
            // an offset write: in place, and past the end
            $s = fresh($n, $ascii);
            look($s);
            $s = put($s, 0, $add[0]);
            echo look($s), "\n";
            $s = fresh($n, $ascii);
            echo put($s, $n * 2 + 2, $add[0]) === $s ? "SAME" : "", look(put($s, $n * 2 + 2, $add[0])), "\n";
            // a shared string keeps its own answer
            $s = fresh($n, $ascii);
            $t = $s;
            look($s);
            $s .= $add;
            $t = put($t, 0, "\xFE");
            echo look($s), look($t), "\n";
        }
        // properties, static properties, elements, references
        $b = new Box();
        $b->p = fresh($n, $ascii);
        look($b->p);
        $b->p .= "\xFF";
        echo look($b->p), "\n";
        $b->q = fresh($n, $ascii);
        look($b->q);
        $b->q .= "\xFF";
        echo look($b->q), "\n";
        Box::$st = fresh($n, $ascii);
        look(Box::$st);
        Box::$st .= "\xFF";
        echo look(Box::$st), "\n";
        $b->l[0] = fresh($n, $ascii);
        look($b->l[0]);
        $b->l[0] .= "\xFF";
        echo look($b->l[0]), "\n";
        $s = fresh($n, $ascii);
        $r = &$s;
        look($s);
        $r .= "\xFF";
        echo look($s), "\n";
        unset($r);
        // the other way: an answer "not valid" is never remembered
        $s = fresh($n, $ascii) . "\xFF";
        look($s);
        echo look(put($s, strlen($s) - 1, 'z')), "\n";
    }
}

// the hash and the two bits share a word: key first then scan, scan first then key, then a change
$map = ['abcabcabc' => 1, 'ééé' => 2, "abcabcabc\xFF" => 3];
foreach ([['abc', 'abcabc'], ['é', 'éé']] as [$x, $y]) {
    $k = $x . $y;
    echo known($map, $k), ' ', look($k), known($map, $k), "\n";
    $k = $x . $y;
    echo look($k), known($map, $k), ' ', look($k), known($map, $k), "\n";
    $k .= "\xFF";
    echo known($map, $k), ' ', look($k), "\n";
    $k = $x . $y;
    $m2 = [$k => 1];
    look($k);
    $m2[$k]++;
    echo count($m2), $m2[$k], $k === $x . $y ? 'same' : 'differ', "\n";
}

// literals, one-character strings, the empty string
foreach (['', 'a', 'é', "\xFF", 'plain', "caf\xC3\xA9", "caf\xC3", chr(200), chr(65), "\xED\xA0\x80", "\xF4\x90\x80\x80", "\xF0\x9F\x98\x80", "\0"] as $l) {
    echo look($l), ' ';
    $l .= "\xFF";
    echo look($l), "\n";
}

// output buffers, implode, json and case mapping build in place
ob_start();
echo 'abc';
$a = ob_get_contents();
look($a);
echo "\xFF";
$c = ob_get_clean();
echo look($a), look($c), "\n";
$parts = [fresh(5, true), fresh(5, false), "\xFF"];
echo look(implode(',', $parts)), look(implode(',', [$parts[0], 'x'])), "\n";
$j = json_encode(['k' => fresh(9, false), 'a' => fresh(9, true)], JSON_UNESCAPED_UNICODE);
echo look($j), look(json_decode($j, true)['k']), look(json_decode('"a\u00e9\ud83d\ude00"')), "\n";
$j = put($j, 2, "\xFF");
echo look($j), var_export(json_decode($j), true), "\n";
echo look(strtoupper(fresh(5, true))), look(str_repeat("\xC3", 3)), look(substr(fresh(4, false), 1)), "\n";
