<?php

namespace Compile\Native;

/**
 * LIR → LIR optimization pipeline, every pass linear in the op count:
 * frame slots → registers → CFG clean → constant-condition threading → const-prop / strength reduction / CSE → value ranges (overflow checks) → DCE → global CSE → copy retargeting → CFG clean → if-conversion → DCE → constants out of loops.
 * `$off` (pass name → true) disables a pass; `compile --backend=native` fills it from NBE_OFF for A/B timing.
 */
final class Optimize
{
    /** @var array<string, bool> */
    public static array $off = [];
    /** NBE_TIME=1: each pass's time goes to {@see Program::addUs} as `o.<pass>` */
    public static bool $time = false;
    private static int $t = 0;

    public static function run(LirFunc $f): void
    {
        self::$t = self::$time ? \hrtime(true) : 0;
        if (!isset(self::$off['slotpromote'])) {
            SlotPromote::run($f);
            self::lap('o.slotpromote');
        }
        if (!isset(self::$off['cfg'])) {
            CfgClean::run($f);
            self::lap('o.cfg');
        }
        if (!isset(self::$off['thread'])) {
            Thread::run($f);
            self::lap('o.thread');
        }
        if (!isset(self::$off['local'])) {
            LocalOpt::run($f, !isset(self::$off['cse']), !isset(self::$off['strength']));
            self::lap('o.local');
        }
        if (!isset(self::$off['range'])) {
            ValueRange::run($f);
            self::lap('o.range');
        }
        if (!isset(self::$off['dce'])) {
            Dce::run($f);
            self::lap('o.dce');
        }
        if (!isset(self::$off['gcse'])) {
            Gcse::run($f);
            self::lap('o.gcse');
        }
        if (!isset(self::$off['sink'])) {
            Sink::run($f);
            self::lap('o.sink');
        }
        if (!isset(self::$off['retarget'])) {
            Retarget::run($f);
            self::lap('o.retarget');
        }
        if (!isset(self::$off['cfg'])) {
            CfgClean::run($f);
            self::lap('o.cfg');
        }
        if (!isset(self::$off['ifconv'])) {
            if (IfConvert::run($f)) {
                CfgClean::run($f);
            }
            self::lap('o.ifconv');
        }
        if (!isset(self::$off['dce'])) {
            Dce::run($f);
            self::lap('o.dce');
        }
        if (!isset(self::$off['licm'])) {
            Licm::run($f);
            self::lap('o.licm');
        }
    }

    private static function lap(string $k): void
    {
        if (self::$time) {
            $t = \hrtime(true);
            Program::addUs($k, \intdiv($t - self::$t, 1000));
            self::$t = $t;
        }
    }
}
