<?php
// Per-function stdlib microbenchmarks. php gen.php [name,name] > bench.php
// The generated program runs the case named in $BENCH_CASE and prints `name\tns_per_op`;
// with BENCH_CASE unset it prints nothing.  php gen.php --list [name,name] prints case names.

// name => expr over $s $l $u $U $a $m $w $rows $js $sr $o $f $i
$plain = [
'mb_strtolower'=>'mb_strtolower($U)',
'strpos'=>'strpos($l,"needle")','strrpos'=>'strrpos($l,"quick")','str_contains'=>'str_contains($l,"needle")','str_replace'=>'str_replace("o","0",$l)',
'str_ireplace'=>'str_ireplace("QUICK","slow",$l)','substr_count'=>'substr_count($l,"o")','substr_replace'=>'substr_replace($s,"XX",4,3)','explode'=>'explode(" ",$l)',
'implode'=>'implode(",",$w)','str_split'=>'str_split($s,3)','trim'=>'trim("   $s   ")','ucfirst'=>'ucfirst($s)',
'wordwrap'=>'wordwrap($l,72)','nl2br'=>'nl2br("$s\n$s\n")','strip_tags'=>'strip_tags("<p>$s<br/><b>x</b></p>")','htmlspecialchars'=>'htmlspecialchars("<a href=\'x\'>$l&</a>")',
'html_entity_decode'=>'html_entity_decode("&lt;a&gt;$s&amp;&copy;")','similar_text'=>'similar_text($s,$u)','soundex'=>'soundex("Manticore$i")','metaphone'=>'metaphone($s)',
'substr_compare'=>'substr_compare($s,"quick",4,5,true)','strcasecmp'=>'strcasecmp($l,$l."a")','strncmp'=>'strncmp($l,$s,8)','strnatcmp'=>'strnatcmp("img$i.png","img100.png")',
'strnatcasecmp'=>'strnatcasecmp("IMG$i.png","img100.png")','str_getcsv'=>'str_getcsv("a,b,\"c,d\",1,2,3,hello",",","\"","\\\\")','sprintf_ds'=>'sprintf("%d:%s",$i,$s)','sprintf_f'=>'sprintf("%.2f %05.1f",$i/7,$i/3)',
'sprintf_pad'=>'sprintf("%-10s|%08X",$s,$i)','number_format'=>'number_format($i*1234.567,2)','vsprintf'=>'vsprintf("%s-%s",["a","b"])','sscanf'=>'sscanf("age: $i name: bob","age: %d name: %s")',
'parse_url'=>'parse_url("https://u:p@host.example:8080/path/x?q=$i&b=2#f")','parse_str'=>'__ps("a=1&b[]=2&b[]=3&c=hello+world&i=$i")','http_build_query'=>'http_build_query($m)','md5'=>'md5($l)',
'sha1'=>'sha1($l)','sha256'=>'hash("sha256",$l)','xxh128'=>'hash("xxh128",$l)','crc32'=>'crc32($l)',
'hash_hmac'=>'hash_hmac("sha256",$s,"key")','dechex'=>'dechex($i*7919)','hexdec'=>'hexdec("1fa3c$i")','base_convert'=>'base_convert("ffab$i",16,36)',
'pack'=>'pack("NnCa4",$i,2,3,"abcd")','unpack'=>'unpack("Na/nb/Cc","\x00\x00\x01\x02\x00\x03\x04")','uniqid'=>'uniqid()','random_int'=>'random_int(1,1000)',
'mt_rand'=>'mt_rand(1,1000)','random_bytes'=>'random_bytes(16)','ctype_alnum'=>'ctype_alnum($l)','ctype_digit'=>'ctype_digit("1234567890$i")',
'ctype_space'=>'ctype_space("      ")','is_numeric'=>'is_numeric("12345.6e$i")','intval_base'=>'intval("0x1A$i",16)','mb_strlen'=>'mb_strlen($U)',
'mb_str_split'=>'mb_str_split($u)','iconv'=>'iconv("UTF-8","UTF-16BE",$U)','utf8_decode_iconv'=>'iconv("UTF-8","ISO-8859-1//IGNORE",$u)','preg_match'=>'preg_match("/(\d+)/","abc $i def")',
'preg_match_all'=>'preg_match_all("/\w+/",$l)','preg_replace'=>'preg_replace("/\s+/"," ",$l)','preg_replace_callback'=>'preg_replace_callback("/o/",fn($x)=>"0",$s)','preg_split'=>'preg_split("/[\s,]+/",$l)',
'preg_quote'=>'preg_quote($l)','preg_grep'=>'preg_grep("/^w1/",$w)','array_map'=>'array_map(fn($x)=>$x+1,$a)','array_filter'=>'array_filter($a,fn($x)=>($x&1)===0)',
'array_reduce'=>'array_reduce($a,fn($c,$x)=>$c+$x,0)','array_sum'=>'array_sum($a)','array_product'=>'array_product($a)','array_keys'=>'array_keys($m)',
'array_values'=>'array_values($m)','array_flip'=>'array_flip($w)','array_reverse'=>'array_reverse($a)','array_slice'=>'array_slice($a,10,50)',
'array_splice'=>'__spl($a)','array_merge'=>'array_merge($a,$a)','array_merge_assoc'=>'array_merge($m,["x"=>1])','array_replace'=>'array_replace($m,["w1"=>2])',
'array_combine'=>'array_combine($w,$a)','array_column'=>'array_column($rows,"name","id")','array_unique'=>'array_unique($w)','array_count_values'=>'array_count_values($w)',
'array_diff'=>'array_diff($w,["w1","w2"])','array_diff_key'=>'array_diff_key($m,["w1"=>1,"w2"=>1])','array_intersect'=>'array_intersect($w,["w1","w2"])','array_intersect_key'=>'array_intersect_key($m,["w1"=>1,"w2"=>1])',
'array_chunk'=>'array_chunk($a,7)','array_fill'=>'array_fill(0,100,0)','array_fill_keys'=>'array_fill_keys($w,0)','range'=>'range(0,99)',
'array_pad'=>'array_pad($a,150,0)','array_search'=>'array_search("w77",$w)','in_array'=>'in_array(77,$a)','array_key_exists'=>'array_key_exists("w5",$m)',
'compact_extract'=>'compact("s","i")','array_walk'=>'__walk($a)','array_merge_recursive'=>'array_merge_recursive($m,$m)','array_is_list'=>'array_is_list($a)',
'array_find'=>'array_find($a,fn($x)=>$x>90)','array_any'=>'array_any($a,fn($x)=>$x>90)','sort'=>'__sort($w)','sort_int'=>'__sort($a)',
'rsort'=>'__rsort($w)','usort'=>'__usort($w)','uasort'=>'__uasort($m)','ksort'=>'__ksort($m)',
'asort'=>'__asort($m)','array_multisort'=>'__ms($a)','natsort'=>'__nat($w)','shuffle'=>'__shuf($a)',
'array_rand'=>'array_rand($a,5)','min_arr'=>'min($a)','max_args'=>'max($i,500,3)','json_encode'=>'json_encode($rows)',
'json_decode'=>'json_decode($js,true)','serialize'=>'serialize($rows)','unserialize'=>'unserialize($sr)','var_export'=>'var_export($rows,true)',
'print_r'=>'print_r($rows,true)','var_dump_ob'=>'__vd($rows)','ob_cycle'=>'__ob($s)','date'=>'date("Y-m-d H:i:s",1700000000+$i)',
'strtotime'=>'strtotime("2024-03-15 12:34:56")','mktime'=>'mktime(1,2,3,4,5,2024)','datetime_fmt'=>'(new DateTimeImmutable("@$i"))->format("c")','datetime_mod'=>'(new DateTime("2024-01-01"))->modify("+1 day")->format("Y-m-d")',
'microtime'=>'microtime(true)','hrtime'=>'hrtime(true)','round'=>'round($i/7,2)','floor'=>'floor($i/7)',
'abs'=>'abs(-$i)','intdiv'=>'intdiv($i,7)','fmod'=>'fmod($i,7.5)','pow'=>'pow($i,2)',
'log'=>'log($i+1,2)','spl_object_id'=>'spl_object_id($o)','get_class'=>'get_class($o)','method_exists'=>'method_exists($o,"f")',
'call_user_func_array'=>'call_user_func_array([$o,"f"],[1])','func_get_args'=>'__fga(1,2,3)','iterator_to_array'=>'iterator_to_array(new ArrayIterator($a))','gettype'=>'gettype($i)',
'settype_get_debug'=>'get_debug_type($o)','get_object_vars'=>'get_object_vars($o)','file_get_contents'=>'file_get_contents($f)','file_lines'=>'file($f)',
'file_exists'=>'file_exists($f)','pathinfo'=>'pathinfo("/a/b/c.tar.gz")','basename'=>'basename("/a/b/c.tar.gz",".gz")','dirname'=>'dirname("/a/b/c/d",2)',
'realpath'=>'realpath($f)','str_starts_with'=>'str_starts_with($l,"The")',
];

// name => [expr, setup] over the subject $x (and $y, $n from setup); run as name@s and name@l
$sized = [
    'strpos_1' => ['strpos($x, "#")'],
    'substr_count_1' => ['substr_count($x, "o")'],
    'str_replace_1' => ['str_replace("o", "0", $x)'],
    'strrev' => ['strrev($x)'],
    'addslashes' => ['addslashes($y)', '$y = str_replace("o", chr(39) . chr(34) . chr(92), $x);'],
    'stripslashes' => ['stripslashes($y)', '$y = addslashes(str_replace(" ", "\' ", $x));'],
    'addcslashes' => ['addcslashes($x, "a..z")'],
    'quotemeta' => ['quotemeta($x)'],
    'quoted_printable_encode' => ['quoted_printable_encode($x)'],
    'base64_encode' => ['base64_encode($x)'],
    'base64_decode' => ['base64_decode($y)', '$y = base64_encode($x);'],
    'base64_decode_strict' => ['base64_decode($y, true)', '$y = base64_encode($x);'],
    'urlencode' => ['urlencode($x)'],
    'rawurlencode' => ['rawurlencode($x)'],
    'urldecode' => ['urldecode($y)', '$y = urlencode($x);'],
    'rawurldecode' => ['rawurldecode($y)', '$y = rawurlencode($x);'],
    'htmlspecialchars_decode' => ['htmlspecialchars_decode($y)', '$y = htmlspecialchars("<a href=\'x\'>$x&</a>");'],
    'htmlentities' => ['htmlentities($y)', '$y = "<b>\"$x\" & ü©</b>";'],
    'bin2hex' => ['bin2hex($x)'],
    'hex2bin' => ['hex2bin($y)', '$y = bin2hex($x);'],
    'str_rot13' => ['str_rot13($x)'],
    'strtr_3' => ['strtr($x, "abc", "xyz")'],
    'strtr_arr' => ['strtr($x, ["quick" => "slow", "dog" => "cat"])'],
    'convert_uuencode' => ['convert_uuencode($x)'],
    'rtrim' => ['rtrim($y, "g. ")', '$y = $x . str_repeat(" .", intdiv(strlen($x), 4));'],
    'ucwords' => ['ucwords($x)'],
    'str_repeat' => ['str_repeat($x, 4)'],
    'str_pad' => ['str_pad($x, $n, "-")', '$n = strlen($x) + 40;'],
    'str_word_count' => ['str_word_count($x)'],
    'levenshtein' => ['levenshtein($x, $y)', '$y = "The quick brown cat";'],
    'chunk_split' => ['chunk_split($x, 76)'],
    'count_chars' => ['count_chars($x, 1)'],
    'strtoupper' => ['strtoupper($x)'],
    'strtolower' => ['strtolower($x)'],
    'strcspn' => ['strcspn($x, "#@")'],
    'strspn' => ['strspn($x, "abcdefghijklmnopqrstuvwxyzT ,.")'],
    'stripos' => ['stripos($x, "NEEDLE")'],
    'strpbrk' => ['strpbrk($x, "#@")'],
    'mb_strtoupper' => ['mb_strtoupper($x)'],
    'mb_convert_case' => ['mb_convert_case($x, MB_CASE_TITLE)'],
    'mb_check_encoding' => ['mb_check_encoding($x, "UTF-8")'],
    'mb_convert_encoding' => ['mb_convert_encoding($x, "UTF-16LE", "UTF-8")'],
    'mb_detect_encoding' => ['mb_detect_encoding($x, ["UTF-8", "ISO-8859-1"], true)'],
    'mb_strwidth' => ['mb_strwidth($x)'],
    'mb_substr' => ['mb_substr($x, 10, 20)'],
    'mb_strpos' => ['mb_strpos($x, "кінець")'],
    'mb_substr_count' => ['mb_substr_count($x, "а")'],
    'mb_str_pad' => ['mb_str_pad($x, $n, "·")', '$n = mb_strlen($x) + 40;'],
    'mb_stripos' => ['mb_stripos($x, "КІНЕЦЬ")'],
];
$aliases = ['strtr' => ['strtr_3', 'strtr_arr']];

$listOnly = ($argv[1] ?? '') === '--list';
$filter = array_filter(explode(',', $argv[$listOnly ? 2 : 1] ?? ''));
$want = [];
foreach ($filter as $k) {
    $names = $aliases[$k] ?? [preg_replace('/@[sl]$/', '', $k)];
    foreach ($names as $n) {
        if (!isset($plain[$n]) && !isset($sized[$n])) { fwrite(STDERR, "gen.php: unknown case $k\n"); exit(2); }
        $want[$n] = true;
    }
}
$pick = fn(array $t): array => $want ? array_intersect_key($t, $want) : $t;
$plain = $pick($plain);
$sized = $pick($sized);

$labels = array_keys($plain);
foreach ($sized as $n => $_) { $labels[] = "$n@s"; $labels[] = "$n@l"; }
if ($listOnly) { echo implode("\n", $labels), "\n"; exit(0); }

$out = "<?php\n" . <<<'P'
class O { public $a = 1; public $b = "x"; function f($x){return $x;} }
function __ps($q){ parse_str($q,$r); return $r; }
function __spl($a){ array_splice($a,10,5,[1,2]); return $a; }
function __walk($a){ array_walk($a,function(&$v){$v++;}); return $a; }
function __sort($a){ sort($a); return $a; } function __rsort($a){ rsort($a); return $a; }
function __usort($a){ usort($a,fn($x,$y)=>strcmp($x,$y)); return $a; } function __uasort($a){ uasort($a,fn($x,$y)=>$x<=>$y); return $a; }
function __ksort($a){ ksort($a); return $a; } function __asort($a){ asort($a); return $a; }
function __ms($a){ array_multisort($a); return $a; } function __nat($a){ natsort($a); return $a; } function __shuf($a){ shuffle($a); return $a; }
function __vd($x){ ob_start(); var_dump($x); return ob_get_clean(); } function __ob($s){ ob_start(); echo $s; return ob_get_clean(); }
function __fga(){ return func_get_args(); }

P;

// timing loop: best of 5 rounds of at least 15 ms each; $acc keeps every result live
$loop = fn(string $e, string $label): string => " \$acc=0; \$i=0; \$min=1e18;\n for(\$round=0;\$round<5;\$round++){ \$k=0; \$t=hrtime(true);\n do { for(\$j=0;\$j<20;\$j++){ \$i=(\$i+1)&1023; \$r=$e; \$acc+=\$r?1:0; } \$k+=20; \$el=hrtime(true)-\$t; } while(\$el<15000000);\n \$ns=\$el/\$k; if(\$ns<\$min){\$min=\$ns;} }\n echo $label, \"\\t\", sprintf('%.1f', \$min), \"\\t\", \$acc, \"\\n\";\n}\n";
foreach ($plain as $n => $e) {
    $out .= "function b_$n(string \$s,string \$l,string \$u,string \$U,array \$a,array \$m,array \$w,array \$rows,string \$js,string \$sr,O \$o,string \$f): void {\n" . $loop($e, "'$n'");
}
foreach ($sized as $n => $c) {
    $out .= "function x_$n(string \$x,string \$label): void {\n " . ($c[1] ?? '') . "\n" . $loop($c[0], '$label');
}
$out .= <<<'P'
$s = "The quick brown fox jumps over the lazy dog";
$l = str_repeat("$s, then runs away. ", 100) . "needle";
$u = "Швидка бура лисиця стрибає через ледачого пса — üñí";
$U = str_repeat("$u. ", 64) . "кінець";
$a = []; $m = []; $w = []; $rows = [];
for ($i=0;$i<100;$i++){ $a[] = ($i*37)%100; $w[] = "w".(($i*37)%100); $m["w$i"] = ($i*53)%100; }
for ($i=0;$i<20;$i++){ $rows[] = ["id"=>$i,"name"=>"user$i","score"=>$i*1.5,"tags"=>["a","b"],"on"=>true]; }
$js = json_encode($rows); $sr = serialize($rows); $o = new O();
$f = __FILE__ . ".dat"; file_put_contents($f, str_repeat("line of text\n", 200));
$case = (string) getenv('BENCH_CASE');

P;
foreach ($plain as $n => $_) $out .= "if (\$case === '$n') b_$n(\$s,\$l,\$u,\$U,\$a,\$m,\$w,\$rows,\$js,\$sr,\$o,\$f);\n";
foreach ($sized as $n => $_) {
    [$short, $long] = str_starts_with($n, 'mb_') ? ['$u', '$U'] : ['$s', '$l'];
    $out .= "if (\$case === '$n@s') x_$n($short, '$n@s');\nif (\$case === '$n@l') x_$n($long, '$n@l');\n";
}
$out .= "unlink(\$f);\n";
echo $out;
