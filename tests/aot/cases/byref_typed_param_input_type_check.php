<?php
// A user function's non-nullable scalar by-ref parameter takes its INPUT through php's type check.
function inc(int &$n): void { $n++; }
class K {
    public function bump(int &$n): void { $n++; }
    public static function sbump(int &$n): void { $n++; }
}
$m = [];
try { inc($m[2]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
var_dump(array_key_exists(2, $m));
$m = ["7", "x", null, 5];
try { inc($m[0]); var_dump($m[0]); } catch (TypeError $e) { echo "TypeError\n"; }
try { inc($m[1]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
try { inc($m[2]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
try { inc($m[3]); var_dump($m[3]); } catch (TypeError $e) { echo "TypeError\n"; }
$k = new K;
try { $k->bump($m[2]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
try { K::sbump($m[2]); echo "no error\n"; } catch (TypeError $e) { echo "TypeError\n"; }
preg_match('/a/', 'a', $out);
echo count($out), "\n";
