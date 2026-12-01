<?php
// @allow-undefined-traps
// parent::m() whose parent chain reaches an uninstalled class (KernelBrowser over absent browser-kit): never run, typed cell
if ($argc > 9) {
    class Mid extends Absent\Browser\AbstractBrowser {
    }
    class KB extends Mid {
        public bool $profiler = true;
        public function go(object $request): Absent\Browser\Response
        {
            $response = parent::doRequestInProcess($request);
            $this->profiler = false;
            return $response;
        }
    }
    var_dump((new KB())->go(new stdClass()));
}
echo "ok\n";
