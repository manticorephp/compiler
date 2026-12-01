<?php
// `$class::getLoader() === $want` when no class declares getLoader (composer's autoloader class not compiled in): php's
// Error when it runs (its message: the front end's ponytail), the comparison never made
class ComposerAutoloaderInitX {}
function f(object $want, string $prefix): ?string {
    $file = null;
    foreach (get_declared_classes() as $class) {
        if (str_starts_with($class, $prefix) && $class::getLoader() === $want) {
            $file = $class;
        }
    }
    return $file;
}
var_dump(f(new stdClass, 'NoSuchPrefix'));
try { f(new stdClass, 'ComposerAutoloaderInit'); } catch (Error $e) { echo get_class($e), "\n"; }
