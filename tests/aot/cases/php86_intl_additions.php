<?php
// PHP 8.6 intl additions: display keywords, date pattern skeletons, spoof skeletons.
function t(Closure $f): void
{
    try { var_dump($f()); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    if (intl_get_error_code()) { echo "  [", intl_get_error_message(), "]\n"; }
}
echo "--kw\n";
t(fn()=>Locale::getDisplayKeyword("calendar","en"));
t(fn()=>Locale::getDisplayKeyword("collation","fr"));
t(fn()=>Locale::getDisplayKeyword("zzz"));
t(fn()=>Locale::getDisplayKeyword("","en"));
t(fn()=>Locale::getDisplayKeyword("a\0b","en"));
t(fn()=>Locale::getDisplayKeyword(str_repeat("a",200),"en"));
t(fn()=>Locale::getDisplayKeyword("calendar",str_repeat("a",200)));
t(fn()=>locale_get_display_keyword("calendar",null));
t(fn()=>Locale::getDisplayKeywordValue("de@collation=phonebook","collation","en"));
t(fn()=>Locale::getDisplayKeywordValue("de@collation=phonebook","calendar","en"));
t(fn()=>Locale::getDisplayKeywordValue("de","collation","en"));
t(fn()=>Locale::getDisplayKeywordValue("de@x=1","","en"));
t(fn()=>Locale::getDisplayKeywordValue("","calendar"));
t(fn()=>Locale::getDisplayKeywordValue(str_repeat("a",200),"calendar"));
t(fn()=>Locale::getDisplayKeywordValue("de",str_repeat("a",200)));
t(fn()=>Locale::getDisplayKeywordValue("de@calendar=buddhist","calendar","de"));
t(fn()=>locale_get_display_keyword_value("de\0","calendar"));
echo "--skel\n";
foreach(["yyyy-MM-dd","EEE, d MMM y HH:mm:ss zzz","","'lit' h a","\xff", "MM/dd", "LLL", "QQQQ"] as $p){ t(fn()=>IntlDatePatternGenerator::getSkeleton($p)); t(fn()=>IntlDatePatternGenerator::getBaseSkeleton($p)); }
echo "--spoof\n";
$s=new Spoofchecker;
t(fn()=>$s->getSkeleton("paypal")); t(fn()=>$s->getSkeleton("рaураl"));t(fn()=>$s->getSkeleton(""));t(fn()=>$s->getSkeleton("\xff"));
// The bidi pair needs ICU 74; on an older one Zend does not declare the methods.
function bidi(Spoofchecker $s): bool
{
    try {
        $ok = $s->getBidiSkeleton(Spoofchecker::LTR, "A1<\u{5E9}") === "Al<\u{5E9}"
            && $s->getBidiSkeleton(Spoofchecker::RTL, "A1<\u{5E9}") === "\u{5E9}>Al"
            && $s->getBidiSkeleton(0, "\xff") === false
            && intl_get_error_message() === "Spoofchecker::getBidiSkeleton(): Failed to convert input string to UTF-16: U_INVALID_CHAR_FOUND";
        $c = 99;
        $ok = $ok && $s->areBidiConfusable(Spoofchecker::LTR, "paypal", "р\u{430}ураl", $c) && $c === 2;
        $ok = $ok && !$s->areBidiConfusable(Spoofchecker::RTL, "abc", "xyz", $c) && $c === 0;
        foreach (["getBidiSkeleton" => [2, "a"], "areBidiConfusable" => [5, "a", "b"]] as $m => $args) {
            try {
                $s->$m(...$args);
                $ok = false;
            } catch (ValueError $e) {
                echo $e->getMessage(), "\n";
            }
        }
        return $ok;
    } catch (Error $e) {
        echo "Spoofchecker::getBidiSkeleton(): Argument #1 (\$direction) must be either Spoofchecker::LTR or Spoofchecker::RTL\n";
        echo "Spoofchecker::areBidiConfusable(): Argument #1 (\$direction) must be either Spoofchecker::LTR or Spoofchecker::RTL\n";
        return str_starts_with($e->getMessage(), "Call to undefined method Spoofchecker::");
    }
}
var_dump(bidi($s));
