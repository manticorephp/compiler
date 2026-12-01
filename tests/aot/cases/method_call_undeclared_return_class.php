<?php
// a method call on the result of a function whose return hint names a class nothing declares: php's Error, typed cell
// @allow-undefined-traps
class H {
    public function run(array|Missing\Proc $cmd): Missing\Proc
    {
        if ($cmd instanceof Missing\Proc) { $cmd = [$cmd]; }
        if (\is_string($cmd[0] ?? null)) { $p = new Missing\Proc($cmd); } else { throw new InvalidArgumentException('bad'); }
        return $p;
    }
    public function mustRun(array|Missing\Proc $cmd): Missing\Proc
    {
        $p = $this->run($cmd);
        if (!$p->isSuccessful()) { throw new RuntimeException('failed'); }
        return $p;
    }
}
$h = new H;
try { $h->mustRun([1]); } catch (InvalidArgumentException $e) { echo $e->getMessage(), "\n"; }
try { $h->mustRun(['ls']); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
