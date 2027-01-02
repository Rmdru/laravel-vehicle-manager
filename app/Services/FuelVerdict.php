<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Whether to refuel in a country now or later, by fixed rules rather than
 * left to the AI model, which only puts it into words: so that an advice
 * never says "now" while the prices are going down and the tank allows to wait.
 */
class FuelVerdict
{
    /** Euros per liter a price has to change in a week to count as going up or down. */
    private const TREND = 0.01;

    /** Days to wait for lower prices, at most: the advice looks again every day. */
    private const WAIT_DAYS = 3;

    /** At least this full there is no use in refueling before the prices go up. */
    private const FULL = 75;

    /**
     * The verdict, one of FuelAdvice::VERDICTS, what it is because of, and the
     * day to refuel when there is one to name.
     *
     * @param  array<string, mixed>  $country  The facts of the country.
     * @param  array<string, mixed>|null  $next  The facts of the next refueling.
     * @return array{verdict: string, verdict_because: string, verdict_date: string|null}
     */
    public static function of(array $country, bool $home, ?array $next, bool $oldFuel): array
    {
        if (! $home && ! ($country['worth_the_detour'] ?? false)) {
            return is_numeric($country['distance_from_driver_km'] ?? null)
                ? self::verdict('not_worth_it', 'the detour costs more than it saves')
                : self::verdict('only_if_there', 'where the driver lives is unknown');
        }

        $tank = $next['estimated_tank_percentage_now'] ?? null;
        $expected = isset($next['expected_date']) ? Carbon::parse($next['expected_date']) : null;

        if ($expected?->lte(today()->addDay()) || ($tank !== null && $tank <= config('fuel_advice.low_tank_percentage'))) {
            return self::verdict('refuel_now', 'the tank is due for refueling, whatever the prices do', today());
        }

        if ($oldFuel) {
            return self::verdict('refuel_now', 'the fuel in the tank is getting old, whatever the prices do');
        }

        $week = $country['change_7_days'] ?? null;
        // The last days must not go against the week: prices that turned are no trend.
        $days = $country['change_3_days'] ?? 0.0;

        if ($week !== null && $week <= -self::TREND && $days <= 0) {
            $until = today()->addDays(self::WAIT_DAYS);

            return self::verdict('wait', 'the prices are going down and the tank allows to wait', $expected?->lt($until) ? $expected : $until);
        }

        if ($week !== null && $week >= self::TREND && $days >= 0) {
            return $tank !== null && $tank >= self::FULL
                ? self::verdict('anytime', 'the prices are going up, but the tank is still quite full')
                : self::verdict('refuel_now', 'the prices are going up');
        }

        return self::verdict('anytime', $week === null ? 'too few prices are known to tell a trend' : 'the prices are about stable');
    }

    /**
     * @return array{verdict: string, verdict_because: string, verdict_date: string|null}
     */
    private static function verdict(string $verdict, string $because, ?CarbonInterface $date = null): array
    {
        return ['verdict' => $verdict, 'verdict_because' => $because, 'verdict_date' => $date?->toDateString()];
    }
}
