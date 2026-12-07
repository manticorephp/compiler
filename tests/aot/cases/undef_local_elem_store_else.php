<?php
final class Lang {
    /** @return string[] */
    public static function codes(): array { return ['en', 'uk', 'xx']; }
    public static function name(string $c, ?string $loc = null): string { if ($c === 'xx') { throw new RuntimeException('missing'); } return strtoupper($c) . ($loc ?? ''); }
    public static function a3(string $c): string { return $c . '3'; }
    /** @return array<string, string> */
    public static function names(?string $loc = null): array { return ['en' => 'English', 'uk' => 'Ukrainian']; }
    /** @return array<string, string> */
    public static function a3names(?string $loc = null): array { return ['eng' => 'English']; }
}
function mk(bool $self, bool $a3, ?string $loc): Closure {
    return static function () use ($self, $a3, $loc) {
        if (true === $self) {
            foreach (Lang::codes() as $c) {
                try {
                    $code = $a3 ? Lang::a3($c) : $c;
                    $list[$code] = Lang::name($c, $c);
                } catch (RuntimeException) {
                }
            }
        } else {
            $list = $a3 ? Lang::a3names($loc) : Lang::names($loc);
        }
        return array_flip($list);
    };
}
foreach ([[true, false], [false, true], [false, false]] as [$s, $a]) { echo json_encode(mk($s, $a, null)()), "\n"; }
