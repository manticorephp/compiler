<?php
final class P {
    const VALUE = 0; const REF = 1;
    const RESULT_PROTO = [self::VALUE => null];
    public function readIndex(array $zval, string|int $index): array {
        $result = self::RESULT_PROTO;
        if (isset($zval[self::VALUE][$index])) {
            $result[self::VALUE] = $zval[self::VALUE][$index];
            if (!isset($zval[self::REF])) {
            } elseif (is_array($zval[self::VALUE])) {
                $result[self::REF] = &$zval[self::REF][$index];
            } elseif (is_object($result[self::VALUE])) {
                $result[self::REF] = $result[self::VALUE];
            }
        }
        return $result;
    }
}
$arr = ['k' => 5];
$p = new P;
$r = $p->readIndex([0 => $arr, 1 => &$arr], 'k');
$r[1] = 9;
echo json_encode($r), json_encode($arr), "\n";
