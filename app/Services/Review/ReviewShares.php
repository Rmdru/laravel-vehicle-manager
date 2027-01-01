<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Models\ReviewShare;
use App\Models\Vehicle;
use App\Support\ReviewPeriod;
use App\Support\VehicleImage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Sharing a review by a link: what of it may be seen by others, and the link.
 */
class ReviewShares
{
    /** Cost types others do not see by name; their amount is part of the total. */
    private const PRIVATE_COSTS = ['Fine', 'Accident'];

    public const TOKEN_LENGTH = 48;

    public function __construct(
        private readonly ReviewFacts $facts,
        private readonly ReviewTrips $trips,
    ) {
        //
    }

    /**
     * Makes a link, and gives its token: the only time it is known.
     */
    public function create(Vehicle $vehicle, ReviewPeriod $period, int $days, bool $withAmounts, bool $withPhoto, bool $withTrips = false): string
    {
        $token = Str::random(self::TOKEN_LENGTH);
        $trips = $withTrips ? $this->trips->lines($vehicle, $period) : [];
        $photo = $withPhoto ? VehicleImage::withoutMetadata($vehicle) : null;

        $share = new ReviewShare([
            'vehicle_id' => $vehicle->id,
            'token_hash' => ReviewShare::hash($token),
            'year' => $period->year,
            'month' => $period->month,
            'locale' => app()->getLocale(),
            'with_amounts' => $withAmounts,
            'with_photo' => $photo !== null,
            'with_trips' => $trips !== [],
            'snapshot' => [...$this->visible($this->facts->for($vehicle, $period), $withAmounts), 'trips' => $trips],
            'expires_at' => now()->addDays($days),
        ]);
        $share->save();

        if ($photo !== null) {
            Storage::disk('private')->put($share->photoPath(), $photo);
        }

        return $token;
    }

    /**
     * The facts others may see. Every one is named here, so that a fact added
     * to the review is not shared until it is added here as well. Left out:
     * the license plate, where was parked (only how often; the favorite gas station and toll road are shown), fines
     * and damage (the trips are apart, see ReviewTrips), and without amounts everything in euros.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function visible(array $facts, bool $withAmounts): array
    {
        return [
            ...Arr::only($facts, ['vehicle', 'brand_logo', 'powertrain', 'end', 'milestone', 'records']),
            'distance' => $facts['distance'] === null ? null : Arr::only($facts['distance'], ['km', 'estimated', 'year_before', 'usual', 'months']),
            'costs' => $withAmounts && $facts['costs'] !== null ? $this->visibleCosts($facts['costs']) : null,
            'fuel_costs' => $withAmounts ? $facts['fuel_costs'] : null,
            'refuelings' => $facts['refuelings'] === null ? null : Arr::only($facts['refuelings'], [
                'count', 'amount', 'consumption', 'consumption_before', 'thriftiest', 'thirstiest', 'station',
                ...($withAmounts ? ['cheapest', 'dearest'] : []),
            ]),
            'road' => Arr::only($facts['road'], ['countries', 'tolls', 'toll_section', 'parkings', 'ferries']),
            'care' => Arr::only($facts['care'], ['maintenances', 'washes', 'findings']),
        ];
    }

    /**
     * @param  array<string, mixed>  $costs
     * @return array<string, mixed>
     */
    private function visibleCosts(array $costs): array
    {
        [$private, $types] = collect($costs['types'])->partition(fn (array $type) => in_array($type['type'], self::PRIVATE_COSTS, true));

        if ($private->isNotEmpty()) {
            $types->push(['type' => 'Other', 'amount' => round($private->sum('amount'), 2)]);
        }

        return [
            ...Arr::only($costs, ['total', 'year_before', 'usual', 'months', 'per_km']),
            'types' => $types->values()->all(),
            'biggest' => in_array($costs['biggest']['type'] ?? null, self::PRIVATE_COSTS, true) ? null : $costs['biggest'],
        ];
    }
}
