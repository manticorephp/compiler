<?php
// a by-ref element argument under concatenated keys (ExceptionCaster::traceUnshift($b[$x . "trace"], …))
final class Caster {
    private static function traceUnshift(array &$trace, ?string $class, string $file, int $line): void
    {
        array_unshift($trace, ['function' => $class ? 'new ' . $class : null, 'file' => $file, 'line' => $line]);
    }
    public static function cast(array $a): array
    {
        $xPrefix = "\0Exception\0";
        $prefix = "\0*\0";
        $b = $a;
        self::traceUnshift($b[$xPrefix . 'trace'], 'E', $b[$prefix . 'file'], $b[$prefix . 'line']);
        return $b[$xPrefix . 'trace'];
    }
}
echo json_encode(Caster::cast(["\0Exception\0trace" => [['function' => 'f']], "\0*\0file" => 'a.php', "\0*\0line" => 3])), "\n";
