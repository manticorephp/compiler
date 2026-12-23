<?php
// PHP 8.6: form feed in the default trim set; `<` `>` endianness modifiers in pack()/unpack()
$s = "\f \v x \v \f";
echo bin2hex(trim($s)), " ", bin2hex(ltrim($s)), " ", bin2hex(rtrim($s)), " ", bin2hex(chop($s)), "\n";
echo bin2hex(implode(",", array_map('trim', ["\fa\f", "\fb"]))), "\n";
foreach (['s', 'S', 'l', 'L', 'q', 'Q'] as $c) {
    foreach (['<', '>'] as $m) {
        echo "$c$m ", bin2hex(pack("$c$m", -2)), " ", bin2hex(pack("{$c}{$m}2", 1, 258)), " ";
        echo json_encode(unpack("$c$m", pack("$c$m", -2))), " ", json_encode(unpack("{$c}{$m}2v", pack("$c$m*", 1, 258))), "\n";
    }
}
foreach (['f', 'd'] as $c) {
    foreach (['<', '>'] as $m) {
        echo "$c$m ", bin2hex(pack("$c$m", 1.5)), " ", json_encode(unpack("$c{$m}x", pack("$c$m", -2.25))), "\n";
    }
}
echo json_encode(unpack("s>a/S<b/nc", pack("s>S<n", 1, 2, 3))), "\n";
foreach ([["pack", "C>"], ["pack", "n<"], ["pack", "s<>"], ["pack", "s2>"], ["unpack", "C>name"], ["unpack", "n<"], ["unpack", "s<>"], ["unpack", "s2>"], ["unpack", "a>"]] as [$fn, $f]) {
    try {
        $r = $fn === "pack" ? bin2hex(pack($f, 1, 2)) : json_encode(unpack($f, "\x01\x02\x03\x04"));
        echo "$fn $f $r\n";
    } catch (ValueError $e) {
        echo "$fn $f ", $e->getMessage(), "\n";
    }
}
echo bin2hex(unpack("A*", "x\f \v\t")[1]), "\n";
