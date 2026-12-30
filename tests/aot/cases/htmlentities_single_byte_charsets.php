<?php
// Every high byte of every single-byte charset htmlentities() knows, by each of its names.
$names = [
    ['ISO-8859-1', 'ISO8859-1', 'iso-8859-1'],
    ['ISO-8859-5', 'ISO8859-5'],
    ['ISO-8859-15', 'ISO8859-15'],
    ['cp866', '866', 'ibm866', 'CP866'],
    ['cp1251', 'Windows-1251', 'win-1251'],
    ['cp1252', 'Windows-1252', '1252'],
    ['KOI8-R', 'koi8-ru', 'koi8r'],
    ['MacRoman', 'macroman'],
];
foreach ($names as $aliases) {
    $first = '';
    foreach ($aliases as $charset) {
        $line = '';
        for ($b = 128; $b < 256; $b++) {
            $e = htmlentities(chr($b), ENT_QUOTES, $charset);
            if ($e !== chr($b)) { $line .= ' ' . dechex($b) . '=' . $e; }
        }
        if ($first === '') {
            $first = $line;
            echo $charset, ':', $line, "\n";
        } elseif ($line !== $first) {
            echo $charset, " differs\n";
        }
    }
}
$s = "caf\xe9 & \"th\xe9\" <\xa9> 'x' &eacute; \xe9";
echo bin2hex(htmlentities($s, ENT_NOQUOTES, 'ISO-8859-1')), "\n";
echo htmlentities($s, ENT_QUOTES, 'ISO-8859-1', false), "\n";
echo bin2hex(htmlentities($s, ENT_QUOTES | ENT_XML1, 'ISO-8859-1')), "\n";
echo htmlentities("é", ENT_QUOTES, null), htmlentities("é", encoding: null), htmlentities("é"), "\n";
