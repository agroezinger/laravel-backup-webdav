<?php

namespace Agroezinger\BackupWebdav\Rotation;

use Agroezinger\BackupWebdav\Enums\RotationTier;
use Carbon\CarbonInterface;

/**
 * Decides which tier a backup belongs to. The tiers follow one another in time: the newest backups fill `daily`, what is
 * older than those fills `weekly`, then `monthly` and so on. Every tier keeps the newest backup of each of its periods.
 *
 * Periods without a backup do not count, so nothing expires while no new backups arrive. The newest backup is always
 * kept, as long as at least one tier is in use.
 */
final class RotationPlan
{
    /**
     * @param  array<string, CarbonInterface>  $archives  name => date
     * @param  array<string, int>  $keep  tier => number of backups, 0 = tier not used
     * @return array<string, RotationTier|null> name => tier, null = delete
     */
    public static function make(array $archives, array $keep): array
    {
        $tiers = array_filter(RotationTier::cases(), fn (RotationTier $tier) => ($keep[$tier->value] ?? 0) > 0);
        uasort($archives, fn (CarbonInterface $a, CarbonInterface $b) => $b <=> $a);

        $plan = array_fill_keys(array_keys($archives), null);
        $tier = array_shift($tiers);
        $periods = [];

        foreach ($archives as $name => $date) {
            // Tier full and a new period begins: this and everything older is up to the next tier
            while ($tier !== null && ! isset($periods[$tier->period($date)]) && count($periods) >= $keep[$tier->value]) {
                $tier = array_shift($tiers);
                $periods = [];
            }
            if ($tier === null) {
                break;
            }

            $period = $tier->period($date);
            if (! isset($periods[$period])) {
                $periods[$period] = true;
                $plan[$name] = $tier;
            }
        }

        return $plan;
    }
}
