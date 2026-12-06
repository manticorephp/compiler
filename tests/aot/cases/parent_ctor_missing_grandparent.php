<?php
// @allow-undefined-traps
if ($argc > 5) {
    class Dbg extends \Missing\Command
    {
        protected function configure(): void {}
    }
    abstract class AbsCfg extends Dbg {}
    final class CfgDbg extends AbsCfg
    {
        public function __construct(private ?\Countable $procs = null) { parent::__construct(); }
    }
    new CfgDbg();
}
echo "ok\n";
