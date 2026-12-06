<?php
// a catch of a class nothing declares (an uninstalled package) never matches; its body reads a property of that class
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
