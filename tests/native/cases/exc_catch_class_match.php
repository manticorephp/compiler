<?php
class AppError extends RuntimeException {}
final class DbError extends AppError {}
final class Other extends LogicException {}
function thrower(int $k): void {
    if ($k === 0) { throw new DbError("db"); }
    if ($k === 1) { throw new Other("other"); }
    if ($k === 2) { throw new InvalidArgumentException("ia"); }
    if ($k === 3) { throw new TypeError("te"); }
    throw new AppError("app");
}
for ($k = 0; $k < 5; $k++) {
    try {
        try {
            thrower($k);
        } catch (DbError $e) {
            echo "DbError ", $e->getMessage(), "\n";
        } catch (Other | InvalidArgumentException $e) {
            echo "Other|IA ", $e->getMessage(), "\n";
        } catch (AppError $e) {
            echo "AppError ", $e->getMessage(), "\n";
        }
    } catch (Throwable $t) {
        echo "outer ", $t->getMessage(), "\n";
    }
}
try {
    thrower(2);
} catch (LogicException $e) {
    echo "LogicException ", $e->getMessage(), "\n";
}
try {
    thrower(3);
} catch (Exception $e) {
    echo "no\n";
} catch (Error $e) {
    echo "Error ", $e->getMessage(), "\n";
}
