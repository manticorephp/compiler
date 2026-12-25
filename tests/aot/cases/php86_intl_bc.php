<?php
// PHP 8.6 intl BC changes.
function t($f){ try { var_dump($f()); } catch(Throwable $e){ echo get_class($e),": ",$e->getMessage(),"\n"; } if(intl_get_error_code()) echo "  [",intl_get_error_message(),"]\n"; }
echo "--iter\n";
$i=IntlCalendar::getKeywordValuesForLocale("calendar","en",true); var_dump($i->current()); foreach($i as $x){} var_dump($i->current(),$i->valid());
$b=IntlBreakIterator::createWordInstance("en"); $b->setText("a b"); $p=$b->getPartsIterator(); var_dump($p->current()); foreach($p as $x){} var_dump($p->current());
echo "--brk\n";
t(fn()=>$b->getLocale(5)); t(fn()=>$b->getLocale(0));
t(fn()=>IntlBreakIterator::createCodePointInstance()->getLocale(5));
t(fn()=>$b->getPartsIterator(7)); t(fn()=>$b->getPartsIterator("1")->current()); t(fn()=>$b->getPartsIterator("x"));
echo "--msg\n";
t(fn()=>MessageFormatter::parseMessage("en_US","{0,number,integer}","-9,223,372,036,854,775,808"));
t(fn()=>msgfmt_parse_message("en_US","{0,number}","-9223372036854775808"));
echo "--coll\n";
$co=new Collator("en"); $a=["b","\xff","a"]; t(function()use($co,&$a){return $co->sort($a);}); var_dump($a, $co->getErrorMessage());
$a=["x"=>"b","y"=>"\xff","z"=>"a"]; t(function()use($co,&$a){return collator_asort($co,$a);}); var_dump($a, $co->getErrorMessage());
$a=["\xff"]; t(function()use($co,&$a){return $co->sort($a);});
$a=["b","\xff","a"]; t(function()use($co,&$a){return $co->sort($a,Collator::SORT_STRING);}); var_dump($a);
$a=[3,"\xff",1]; t(function()use($co,&$a){return $co->sort($a,Collator::SORT_NUMERIC);}); var_dump($a);
echo "--misc\n";
$f=new IntlDateFormatter("en_US",0,0,"UTC"); 
t(fn()=>UConverter::transcode("a","utf-8","latin1",["to_subst"=>str_repeat("a",128)]));
foreach ([1.0, true, [], "1", new stdClass, null] as $v) {
    foreach (["parse", "parseToCalendar", "localtime"] as $m) {
        $o = $v;
        try { var_dump($f->$m("x", $o)); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    }
}
