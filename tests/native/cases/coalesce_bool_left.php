<?php
function calc(string $n, ?array $d): string {
    $dir = $d && isset($d['td']) ? $d['td'] : 'components';
    if ($d && $d['name_prefix'] ?? null) {
        $n = substr($n, \strlen($d['name_prefix']) + 1);
    }
    return sprintf('%s/%s', rtrim($dir, '/'), str_replace(':', '/', $n));
}
echo calc('ab:cd', ['name_prefix' => 'ab', 'td' => 'x/']), "\n";
echo calc('ab:cd', null), "\n";
echo calc('ab:cd', ['name_prefix' => '']), "\n";
