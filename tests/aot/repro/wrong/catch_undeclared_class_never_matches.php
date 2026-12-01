<?php
// a catch of an undeclared class catches every exception instead of none
// issue: #870
function run(int $k): string {
    try {
        if ($k === 1) { throw new RuntimeException('rt'); }
        return 'none';
    } catch (\Absent\Serializer\UnexpectedPropertyException $e) {
        return 'absent ' . $e->property;
    } catch (RuntimeException $e) {
        return 'caught ' . $e->getMessage();
    }
}
echo run(0), "\n", run(1), "\n";
