<?php
// PHP 8.6 IntlNumberRangeFormatter.
function t($f){ try { var_dump($f()); } catch(Throwable $e){ echo get_class($e),": ",$e->getMessage(),"\n"; } if(intl_get_error_code()) echo "  [",intl_get_error_message(),"]\n"; }
echo "--nr\n";
foreach([0,1,2,3] as $col) foreach([0,1,2,3] as $id){ $n=IntlNumberRangeFormatter::createFromSkeleton("currency/USD","en_US",$col,$id); echo "$col$id ",$n->format(3,5)," | ",$n->format(3,3)," | ",$n->format(2.999,3.001),"\n";}
$n=IntlNumberRangeFormatter::createFromSkeleton("measure-unit/length-meter","de_DE",0,0); echo $n->format(1.5,PHP_INT_MAX),"\n";
echo $n->format(-INF,INF)," ",$n->format(NAN,1),"\n"; var_dump($n->getErrorCode(),$n->getErrorMessage()); print_r($n);
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("bogus","en",0,0));
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("percent","en",9,0));
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("percent","en",0,9));
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("percent","",0,0)->format(1,2));
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("percent",str_repeat("a",200),0,0));
t(fn()=>IntlNumberRangeFormatter::createFromSkeleton("per\xffcent","en",0,0));
t(fn()=>clone $n);
t(fn()=>serialize($n));
$f = IntlNumberRangeFormatter::createFromSkeleton("precision-integer", "en_US", 0, 0); echo $f->format("3", 4.6), " ", $f->format(PHP_INT_MIN, 1.0E+25), "
";
try { new IntlNumberRangeFormatter; } catch (Error $e) { echo $e->getMessage(), "
"; }
