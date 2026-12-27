<?php
// a method with an enum variadic is callable by a computed name
enum Reason: string { case Missing = 'm'; case Broken = 'b'; }
final class Oops {
    public static function dueTo(string $msg, Reason ...$reasons): string {
        $out = $msg;
        foreach ($reasons as $r) $out .= ':' . $r->value . ':' . $r->name;
        return $out;
    }
}
$m = implode('', ['due', 'To']);
$names = ['dueTo'];
echo Oops::$m('a'), "\n";
echo call_user_func([Oops::class, $names[0]], 'b', Reason::Missing, Reason::Broken), "\n";
echo [Oops::class, $m]('c', ...[Reason::Broken]), "\n";
