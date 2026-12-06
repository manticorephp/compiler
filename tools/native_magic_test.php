<?php
// Zend-hosted check of MagicDiv (smulh oracle vs GMP, magic constants vs intdiv):
//   php -d xdebug.mode=off tools/native_magic_test.php
require __DIR__ . '/../src/Compile/Native/MagicDiv.php';
use Compile\Native\MagicDiv as M;
// smulh vs gmp
$vals = [0,1,-1,2,-2,3,7,PHP_INT_MAX,PHP_INT_MIN,PHP_INT_MIN+1,PHP_INT_MAX-1,123456789012345,-987654321098765,1<<62,-(1<<62)];
mt_srand(1); for($i=0;$i<300;$i++){$vals[]=mt_rand(PHP_INT_MIN,PHP_INT_MAX)>>mt_rand(0,60);}
$bad=0;
foreach($vals as $a)foreach($vals as $b){ $g=gmp_intval(gmp_div_q(gmp_mul($a,$b), gmp_pow(2,64),GMP_ROUND_MINUSINF)); if(M::smulh($a,$b)!==$g){$bad++; if($bad<5)echo "smulh $a $b\n";}}
echo "smulh bad=$bad\n";
// magic: verify division
$ds=[2,3,5,6,7,9,10,11,12,13,25,60,100,641,1000,1000000007,PHP_INT_MAX,PHP_INT_MAX-1,3037000499,(1<<62)+1,(1<<62)-1, 4095, 4097];
foreach(array_merge($ds,array_map(fn($x)=>-$x,$ds)) as $d){
 if (abs($d)<2) continue;
 [$m,$s]=M::magic($d);
 foreach($vals as $n){
  $q=M::smulh($m,$n);
  if($d>0&&$m<0)$q=M::wadd($q,$n); if($d<0&&$m>0)$q=M::wsub($q,$n);
  $q>>=$s; $q=M::wadd($q,($q>>63)&1);
  $e=intdiv($n,$d);
  if($q!==$e){$bad++; if($bad<10)echo "div $n / $d => $q expected $e (m=$m s=$s)\n";}
 }
}
echo $bad === 0 ? "PASS\n" : "FAIL bad=$bad\n";
