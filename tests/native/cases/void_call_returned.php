<?php
interface Job { /** @return void */ public function delete(); }
class J implements Job { public function delete() { echo "deleted\n"; } }
trait T {
    protected $job;
    /** @return void */
    public function delete()
    {
        if ($this->job) {
            return $this->job->delete();
        }
    }
}
class Q { use T; public function __construct(?Job $j) { $this->job = $j; } }
class Q2 { /** @var Job|null */ protected $job; public function __construct(?Job $j) { $this->job = $j; }
    public function delete() { if ($this->job) { return $this->job->delete(); } } }
var_dump((new Q(new J()))->delete());
var_dump((new Q2(new J()))->delete());
var_dump((new Q2(null))->delete());
