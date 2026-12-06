<?php
// Enum from / tryFrom on fresh strings, the ValueError path, enums boxed into cells and arrays: nothing leaks.
enum Code: string
{
    case Ok = 'ok';
    case Bad = 'bad';

    public function flip(): Code
    {
        return match($this) { Code::Ok => Code::Bad, Code::Bad => Code::Ok };
    }
}

function spin(int $i): int
{
    $n = 0;
    $s = ($i % 2 === 0 ? 'o' : 'ba') . ($i % 2 === 0 ? 'k' : 'd');
    $n += \strlen(Code::from($s)->flip()->value);
    $t = Code::tryFrom($s . 'x');
    $n += $t === null ? 1 : 0;
    try {
        Code::from('nope' . $i);
    } catch (\ValueError $e) {
        $n += \strlen($e->getMessage());
    }
    $all = Code::cases();
    $n += \count($all);
    return $n + \strlen(print_r(Code::Ok, true));
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += spin($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 300000; $i++) {
    $n += spin($i);
}
$after = memory_get_peak_usage();
echo $n > 0 ? "ok\n" : "bad\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
