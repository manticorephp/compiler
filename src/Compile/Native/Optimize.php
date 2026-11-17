<?php

namespace Compile\Native;

/**
 * LIR → LIR optimization pipeline, every pass linear in the op count:
 * frame slots → registers → CFG clean → const-prop / strength reduction / CSE → DCE → global CSE → copy retargeting → CFG clean → DCE.
 * `$off` (pass name → true) disables a pass; `compile --backend=native` fills it from NBE_OFF for A/B timing.
 */
final class Optimize
{
    /** @var array<string, bool> */
    public static array $off = [];

    public static function run(LirFunc $f): void
    {
        if (!isset(self::$off['slotpromote'])) {
            SlotPromote::run($f);
        }
        if (!isset(self::$off['cfg'])) {
            CfgClean::run($f);
        }
        if (!isset(self::$off['local'])) {
            LocalOpt::run($f, !isset(self::$off['cse']), !isset(self::$off['strength']));
        }
        if (!isset(self::$off['dce'])) {
            Dce::run($f);
        }
        if (!isset(self::$off['gcse'])) {
            Gcse::run($f);
        }
        if (!isset(self::$off['sink'])) {
            Sink::run($f);
        }
        if (!isset(self::$off['retarget'])) {
            Retarget::run($f);
        }
        if (!isset(self::$off['cfg'])) {
            CfgClean::run($f);
        }
        if (!isset(self::$off['dce'])) {
            Dce::run($f);
        }
        if (!isset(self::$off['licm'])) {
            Licm::run($f);
        }
    }
}
