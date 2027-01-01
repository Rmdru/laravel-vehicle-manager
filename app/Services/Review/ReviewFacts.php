<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Enums\FindingStatus;
use App\Models\Refueling;
use App\Models\Vehicle;
use App\Services\FuelCostInsights;
use App\Services\TollSections;
use App\Services\VehicleCostsService;
use App\Support\Cost;
use App\Support\Odometer;
use App\Support\ReviewPeriod;
use App\Support\VehiclePresenter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The facts of the review of a month or a year of a vehicle, in numbers: what
 * they are called and how they are written is up to ReviewPresenter. What
 * there is too little to tell of is null or left out.
 *
 * A year is compared with the year before (so far: with the same part of it),
 * a month with the average of the twelve months before it and with the same
 * month a year earlier. A month that is still going on is not compared.
 */
class ReviewFacts
{
    /** Months before a month, the average is of. */
    private const USUAL_MONTHS = 12;

    /** Months (of those) with data an average needs at least. */
    private const USUAL_AT_LEAST = 3;

    /** Costs that are there every month, whether or not the rest is recorded. */
    private const FIXED_COSTS = ['Insurance', 'Road tax'];

    /** The share of the months of a year with other costs, for its costs to be complete enough to compare with. */
    private const RECORDED_SHARE = 0.75;

    /** Days after the last odometer reading the distance is still estimated for. */
    private const ESTIMATE_DAYS = 60;

    /** Refuelings needed at least, to name the best and the worst. */
    private const REFUELINGS_AT_LEAST = 3;

    /** Kilometers of a tank at least, for its consumption to tell anything. */
    private const TANK_KM = 50;

    /** Visits at least, for a gas station or a section of toll road to be the favorite. */
    private const FAVORITE_AT_LEAST = 2;

    /** Earlier months and years needed at least, for a record. */
    private const RECORD_MONTHS = 5;

    private const RECORD_YEARS = 2;

    /** The steps of the odometer that are a milestone, the roundest first. */
    private const MILESTONES = [100000, 50000, 10000];

    public function __construct(
        private readonly FuelCostInsights $fuelCosts,
        private readonly TollSections $tollSections,
    ) {
        //
    }

    /**
     * @return array<string, mixed>
     */
    public function for(Vehicle $vehicle, ReviewPeriod $period): array
    {
        $vehicle->loadMissing(['refuelings', 'maintenances']);

        $odometer = Odometer::of($vehicle);
        $since = $this->drivenSince($vehicle);

        return [
            'vehicle' => $vehicle->full_name,
            'brand_logo' => VehiclePresenter::brandLogo(config('vehicles.brands')[$vehicle->brand] ?? (string) $vehicle->brand),
            'powertrain' => $vehicle->powertrain,
            'end' => $period->end->toDateString(),
            'distance' => $this->distance($odometer, $since, $period),
            'costs' => $this->costs($vehicle, $odometer, $since, $period),
            'fuel_costs' => $this->fuelCosts($vehicle, $since, $period),
            'refuelings' => $this->refuelings($vehicle, $since, $period),
            'road' => $this->road($vehicle, $period),
            'care' => $this->care($vehicle, $period),
            'milestone' => $this->milestone($odometer, $since, $period),
            'records' => $this->records($vehicle, $odometer, $since, $period),
        ];
    }

    /**
     * The first period there is something to look back on.
     */
    public function firstDay(Vehicle $vehicle): CarbonImmutable
    {
        $vehicle->loadMissing(['refuelings', 'maintenances']);

        return $this->firstCost($vehicle)->min($this->drivenSince($vehicle) ?? CarbonImmutable::today());
    }

    /**
     * The day from which the kilometers are those of the owner: the purchase,
     * when the odometer was known then, else the first reading. Before it, it
     * was someone else who drove.
     */
    private function drivenSince(Vehicle $vehicle): ?CarbonImmutable
    {
        $purchase = $vehicle->purchase_date ? CarbonImmutable::parse($vehicle->purchase_date)->startOfDay() : null;
        $new = $purchase !== null && $vehicle->construction_date !== null && $vehicle->construction_date->diffInMonths($purchase) <= 3;

        if ($purchase !== null && ((int) $vehicle->mileage_start > 0 || $new)) {
            return $purchase;
        }

        $first = collect([
            $vehicle->refuelings->filter(fn (Refueling $refueling) => $refueling->mileage_end > 0)->min('date'),
            $vehicle->maintenances->filter(fn ($maintenance) => $maintenance->mileage > 0)->min('date'),
        ])->filter()->min();

        return $first === null ? null : CarbonImmutable::parse($first)->startOfDay();
    }

    private function firstCost(Vehicle $vehicle): CarbonImmutable
    {
        return CarbonImmutable::parse((new VehicleCostsService($vehicle))->getMonths($vehicle->id)['startDate'])->startOfDay();
    }

    /**
     * The kilometers driven from the start of a day to the end of another.
     * Estimated for the days after the last reading, as long as it is not
     * too long ago. Null when they cannot be told.
     *
     * @return array{km: float, estimated: bool}|null
     */
    private function driven(Odometer $odometer, ?CarbonImmutable $since, CarbonImmutable $from, CarbonImmutable $until): ?array
    {
        $last = $odometer->lastDay();

        if ($since === null || $last === null) {
            return null;
        }

        if ($until->gt($last->addDays(self::ESTIMATE_DAYS))) {
            $until = $last;
        }

        $from = $from->subDay()->max($since);

        if ($until->lte($from)) {
            return null;
        }

        [$begin] = $odometer->at($from);
        [$end, $estimated] = $odometer->at($until);

        return $begin === null || $end === null ? null : ['km' => max(0, $end - $begin), 'estimated' => $estimated];
    }

    /**
     * The same period a year earlier, as far as this one got.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function yearBefore(ReviewPeriod $period): array
    {
        $start = $period->start->subYear();

        return [$start, match (true) {
            ! $period->complete => $period->end->subYearNoOverflow(),
            $period->isYear() => $start->endOfYear()->startOfDay(),
            default => $start->endOfMonth()->startOfDay(),
        }];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function distance(Odometer $odometer, ?CarbonImmutable $since, ReviewPeriod $period): ?array
    {
        $driven = $this->driven($odometer, $since, $period->start, $period->end);

        if ($driven === null || $driven['km'] < 1) {
            return null;
        }

        $compare = $period->isYear() || $period->complete;
        [$from, $until] = $this->yearBefore($period);
        $before = $compare && $since->lte($from) ? $this->driven($odometer, $since, $from, $until) : null;
        $usual = null;

        if (! $period->isYear() && $compare) {
            $start = $period->start->subMonthsNoOverflow(self::USUAL_MONTHS)->max($since);
            $months = $start->diffInDays($period->start) / 30.44;
            $earlier = $months >= self::USUAL_AT_LEAST ? $this->driven($odometer, $since, $start, $period->start->subDay()) : null;
            $usual = $earlier === null ? null : (int) round($earlier['km'] / $months);
        }

        // By month, those the vehicle was driven by the owner in.
        $months = $period->isYear()
            ? $this->months($period)
                ->map(function (CarbonImmutable $month) use ($odometer, $since, $period) {
                    $driven = $this->driven($odometer, $since, $month, $month->endOfMonth()->startOfDay()->min($period->end));

                    return ['month' => $month->format('Y-m'), 'km' => (int) round($driven['km'] ?? 0), 'estimated' => $driven['estimated'] ?? false];
                })
                ->all()
            : [];

        return [
            'km' => (int) round($driven['km']),
            'estimated' => $driven['estimated'],
            'year_before' => $before === null || $before['km'] < 1 ? null : (int) round($before['km']),
            'usual' => $usual ?: null,
            'months' => $months,
        ];
    }

    /**
     * The months of a year, up to the current one.
     *
     * @return Collection<int, CarbonImmutable>
     */
    private function months(ReviewPeriod $period): Collection
    {
        return collect(range(1, $period->end->month))->map(fn (int $month) => CarbonImmutable::create($period->year, $month)->startOfDay());
    }

    /**
     * The costs by month and by type.
     *
     * @return array<string, array<string, float|int>>
     */
    private function costsByMonth(Vehicle $vehicle, CarbonImmutable $from, CarbonImmutable $until): array
    {
        return $vehicle->calculateMonthlyCosts($from->toDateString(), $until->endOfDay()->toDateTimeString())['monthlyCosts'];
    }

    /**
     * @param  array<string, array<string, float|int>>  $months
     */
    private function total(array $months): float
    {
        return round(array_sum(array_map(array_sum(...), $months)), 2);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function costs(Vehicle $vehicle, Odometer $odometer, ?CarbonImmutable $since, ReviewPeriod $period): ?array
    {
        $months = $this->costsByMonth($vehicle, $period->start, $period->end);
        $total = $this->total($months);

        if ($total <= 0) {
            return null;
        }

        $compare = $period->isYear() || $period->complete;
        [$from, $until] = $this->yearBefore($period);
        $yearBefore = $compare ? $this->costsByMonth($vehicle, $from, $until) : [];
        // A year of which only the last months were recorded would make this one look expensive.
        $before = $yearBefore !== [] && count($this->recorded($yearBefore)) >= count($yearBefore) * self::RECORDED_SHARE ? $this->total($yearBefore) : 0;
        $usual = null;

        if (! $period->isYear() && $compare) {
            $earlier = $this->costsByMonth($vehicle, $period->start->subMonthsNoOverflow(self::USUAL_MONTHS), $period->start->subDay());
            $recorded = $this->recorded($earlier);

            // From the first month that was recorded; months without costs after it count as well.
            if (count($recorded) >= self::USUAL_AT_LEAST) {
                $earlier = array_filter($earlier, fn (string $month) => $month >= $recorded[0], ARRAY_FILTER_USE_KEY);
                $usual = round($this->total($earlier) / count($earlier), 2);
            }
        }

        $types = collect(array_keys(Cost::types($vehicle)))
            ->map(fn (string $type) => ['type' => $type, 'amount' => round(array_sum(array_column($months, $type)), 2)])
            ->filter(fn (array $type) => $type['amount'] > 0)
            ->sortByDesc('amount')
            ->values()
            ->all();

        return [
            'total' => $total,
            'year_before' => $before > 0 ? $before : null,
            'usual' => $usual ?: null,
            'types' => $types,
            'months' => $period->isYear() ? collect($months)->map(fn (array $month, string $key) => ['month' => $key, 'amount' => round(array_sum($month), 2)])->values()->all() : [],
            'biggest' => $this->biggest($vehicle, $period),
            'per_km' => $this->perKm($vehicle, $odometer, $since, $period, $total, $before),
        ];
    }

    /**
     * The months other costs than the fixed ones were recorded in.
     *
     * @param  array<string, array<string, float|int>>  $months
     * @return list<string>
     */
    private function recorded(array $months): array
    {
        return array_keys(array_filter($months, fn (array $month) => array_sum(array_diff_key($month, array_flip(self::FIXED_COSTS))) > 0));
    }

    /**
     * What a kilometer cost: of a year everything, of a month the fuel only,
     * as what else was paid in it says little about the kilometers of it.
     *
     * @return array{now: float, before: float|null}|null
     */
    private function perKm(Vehicle $vehicle, Odometer $odometer, ?CarbonImmutable $since, ReviewPeriod $period, float $total, float $before): ?array
    {
        if (! $period->isYear()) {
            $fuel = fn (CarbonImmutable $from, CarbonImmutable $until) => $this->weighted($this->tanks($vehicle, $from, $until), 'costs_per_kilometer');
            $now = $fuel($period->start, $period->end);

            return $now === null ? null : [
                'now' => round($now, 3),
                'before' => ($usual = $fuel($period->start->subYear(), $period->start->subDay())) === null ? null : round($usual, 3),
            ];
        }

        $driven = $this->driven($odometer, $since, $period->start, $period->end);

        // Costs made before the kilometers are known (or long after) do not go with them.
        if ($driven === null || $driven['km'] < 100 || $since->gt($period->start->addMonth()) || $period->end->gt($odometer->lastDay()->addDays(self::ESTIMATE_DAYS))) {
            return null;
        }

        [$from, $until] = $this->yearBefore($period);
        $earlier = $before > 0 && $since->lte($from) ? $this->driven($odometer, $since, $from, $until) : null;

        return [
            'now' => round($total / $driven['km'], 3),
            'before' => $earlier === null || $earlier['km'] < 100 ? null : round($before / $earlier['km'], 3),
        ];
    }

    /**
     * The biggest single expense, other than the fixed costs.
     *
     * @return array{type: string, amount: float, month: string}|null
     */
    private function biggest(Vehicle $vehicle, ReviewPeriod $period): ?array
    {
        return collect(Cost::types($vehicle))
            ->reject(fn (array $config) => $config['monthly'] ?? false)
            ->map(function (array $config, string $type) use ($vehicle, $period) {
                $record = $config['model']::query()
                    ->where('vehicle_id', $vehicle->id)
                    ->whereBetween($config['dateColumn'], [$period->start, $period->end->endOfDay()])
                    ->orderByDesc($config['priceField'])
                    ->first();

                return $record === null ? null : [
                    'type' => $type,
                    'amount' => (float) $record->{$config['priceField']},
                    'month' => CarbonImmutable::parse($record->{$config['dateColumn']})->format('Y-m'),
                ];
            })
            ->filter(fn (?array $expense) => $expense !== null && $expense['amount'] > 0)
            ->sortByDesc('amount')
            ->first();
    }

    /**
     * Why the fuel cost more or less than the year before, per month.
     *
     * @return array<string, float>|null
     */
    private function fuelCosts(Vehicle $vehicle, ?CarbonImmutable $since, ReviewPeriod $period): ?array
    {
        [$from, $until] = $this->yearBefore($period);

        return $period->isYear() && $since !== null && $since->lte($from)
            ? $this->fuelCosts->between($vehicle, $period->start, $period->end, $from, $until)
            : null;
    }

    /**
     * The refuelings (or the charging) of what the consumption is told in.
     *
     * @return Collection<int, Refueling>
     */
    private function tanks(Vehicle $vehicle, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $electric = $vehicle->powertrain === 'electricity';

        return $vehicle->refuelings
            ->filter(fn (Refueling $refueling) => $refueling->date->between($from, $until)
                && $electric === str_starts_with((string) $refueling->fuel_type, 'Electricity')
                && $refueling->fuel_type !== 'Adblue')
            ->values();
    }

    private function km(Refueling $refueling): int
    {
        return max(0, (int) $refueling->mileage_end - (int) $refueling->mileage_begin);
    }

    /**
     * The average of a figure of refuelings, weighted by distance. Null without any.
     *
     * @param  Collection<int, Refueling>  $tanks
     */
    private function weighted(Collection $tanks, string $attribute): ?float
    {
        $tanks = $tanks->filter(fn (Refueling $refueling) => $this->km($refueling) > 0 && (float) $refueling->{$attribute} > 0);
        $km = $tanks->sum($this->km(...));

        return $km > 0 ? $tanks->sum(fn (Refueling $refueling) => (float) $refueling->{$attribute} * $this->km($refueling)) / $km : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function refuelings(Vehicle $vehicle, ?CarbonImmutable $since, ReviewPeriod $period): ?array
    {
        $tanks = $this->tanks($vehicle, $period->start, $period->end);

        if ($tanks->isEmpty()) {
            return null;
        }

        [$from, $until] = $period->isYear()
            ? $this->yearBefore($period)
            : [$period->start->subYear(), $period->start->subDay()];
        $consumption = $this->weighted($tanks, 'fuel_consumption');
        // A part of the year before, such as its winter, says little about a whole year.
        $before = ! $period->isYear() || ($since !== null && $since->lte($from)) ? $this->weighted($this->tanks($vehicle, $from, $until), 'fuel_consumption') : null;
        $tank = fn (?Refueling $refueling) => $refueling === null ? null : ['consumption' => (float) $refueling->fuel_consumption, 'month' => $refueling->date->format('Y-m')];
        $price = fn (?Refueling $refueling) => $refueling === null ? null : ['price' => (float) $refueling->unit_price, 'month' => $refueling->date->format('Y-m')];

        // A tank of LPG always takes more than one of petrol: not a matter of driving thriftily.
        $single = $tanks->every(fn (Refueling $refueling) => in_array($refueling->fuel_type, ['LPG', 'CNG'], true) === in_array($tanks[0]->fuel_type, ['LPG', 'CNG'], true));
        $driven = $tanks->filter(fn (Refueling $refueling) => $this->km($refueling) >= self::TANK_KM && (float) $refueling->fuel_consumption > 0)->sortBy('fuel_consumption')->values();
        $compared = $single && $driven->count() >= self::REFUELINGS_AT_LEAST && (float) $driven->first()->fuel_consumption < (float) $driven->last()->fuel_consumption;

        // The prices of the fuel refueled most.
        $usual = $tanks->groupBy('fuel_type')->sortByDesc(fn (Collection $tanks) => $tanks->count())->first();
        $prices = $usual->filter(fn (Refueling $refueling) => (float) $refueling->unit_price > 0)->sortBy('unit_price')->values();
        $priced = $prices->count() >= self::REFUELINGS_AT_LEAST && (float) $prices->first()->unit_price < (float) $prices->last()->unit_price;

        return [
            'count' => $tanks->count(),
            'amount' => round((float) $tanks->sum('amount'), 1),
            'consumption' => $consumption === null ? null : round($consumption, 2),
            'consumption_before' => $before === null ? null : round($before, 2),
            'thriftiest' => $tank($compared ? $driven->first() : null),
            'thirstiest' => $tank($compared ? $driven->last() : null),
            'cheapest' => $price($priced ? $prices->first() : null),
            'dearest' => $price($priced ? $prices->last() : null),
            'station' => $this->favorite($tanks->pluck('gas_station')),
        ];
    }

    /**
     * What is in the list most, when it is in it more than once.
     *
     * @param  Collection<int, mixed>  $names
     * @return array{name: string, times: int}|null
     */
    private function favorite(Collection $names): ?array
    {
        $times = $names->filter(fn ($name) => filled($name))->countBy()->sortDesc();

        return ($times->first() ?? 0) >= self::FAVORITE_AT_LEAST
            ? ['name' => (string) $times->keys()->first(), 'times' => (int) $times->first()]
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function road(Vehicle $vehicle, ReviewPeriod $period): array
    {
        $range = [$period->start, $period->end->endOfDay()];
        $tolls = $vehicle->tolls()->whereBetween('start_date', $range)->get();
        $countries = $vehicle->refuelings
            ->filter(fn (Refueling $refueling) => $refueling->date->between(...$range))
            ->pluck('country')
            ->concat($tolls->pluck('country'))
            ->filter(fn ($country) => isset(config('countries')[$country]))
            ->countBy()
            ->sortDesc()
            ->keys()
            ->map(fn ($country) => (string) config('countries')[$country]['iso_code'])
            ->all();
        $section = $tolls->isEmpty() ? null : collect($this->tollSections->overview($vehicle, $period->start->toDateString(), $period->end->toDateString()))
            ->sortByDesc('passages')
            ->first();

        return [
            'countries' => $countries,
            'tolls' => $tolls->count(),
            'toll_section' => $section !== null && $section['passages'] >= self::FAVORITE_AT_LEAST ? [
                'name' => $section['label'],
                'times' => $section['passages'],
                'country' => $section['isoCode'],
                'roads' => $section['roads'],
            ] : null,
            'parkings' => $vehicle->parkings()->whereBetween('end_time', $range)->count(),
            'ferries' => $vehicle->ferries()->whereBetween('start_date', $range)->count(),
            'fines' => $vehicle->fines()->whereBetween('date', $range)->count(),
        ];
    }

    /**
     * @return array{maintenances: int, washes: int, findings: int}
     */
    private function care(Vehicle $vehicle, ReviewPeriod $period): array
    {
        $range = [$period->start, $period->end->endOfDay()];

        return [
            'maintenances' => $vehicle->maintenances->filter(fn ($maintenance) => $maintenance->date->between(...$range))->count(),
            'washes' => $vehicle->reconditionings()->whereBetween('date', $range)->where(fn ($query) => $query->where('type', 'like', '%carwash%')->orWhere('type', 'like', '%exterior_cleaning%'))->count(),
            'findings' => $vehicle->findings()->whereBetween('resolved_date', $range)->where('status', FindingStatus::Resolved->value)->count(),
        ];
    }

    /**
     * The roundest mileage that was passed, by the readings only.
     *
     * @return array{km: int, month: string}|null
     */
    private function milestone(Odometer $odometer, ?CarbonImmutable $since, ReviewPeriod $period): ?array
    {
        $last = $odometer->lastDay();

        if ($since === null || $last === null || $last->lt($period->start)) {
            return null;
        }

        [$begin] = $odometer->at($period->start->subDay()->max($since));
        [$end] = $odometer->at($period->end->min($last));

        foreach ($begin === null || $end === null ? [] : self::MILESTONES as $step) {
            $km = (int) floor($end / $step) * $step;

            if ($km > $begin) {
                return ['km' => $km, 'month' => $odometer->dayOf($km)[0]?->format('Y-m') ?? $period->end->format('Y-m')];
            }
        }

        return null;
    }

    /**
     * What was never higher (or lower) in a month or a year before, as far as
     * there are enough of those to compare with.
     *
     * @return list<string>
     */
    private function records(Vehicle $vehicle, Odometer $odometer, ?CarbonImmutable $since, ReviewPeriod $period): array
    {
        if (! $period->complete || $since === null) {
            return [];
        }

        $figures = function (ReviewPeriod $period) use ($vehicle, $odometer, $since) {
            $driven = $this->driven($odometer, $since, $period->start, $period->end);

            return [
                'km' => $driven === null || $driven['estimated'] ? null : $driven['km'],
                'consumption' => $this->weighted($this->tanks($vehicle, $period->start, $period->end), 'fuel_consumption'),
            ];
        };

        $now = $figures($period);
        $earlier = collect();

        for ($before = $period->previous(); $before->start->gte($since->startOfMonth()); $before = $before->previous()) {
            $earlier->push($figures($before));
        }

        $atLeast = $period->isYear() ? self::RECORD_YEARS : self::RECORD_MONTHS;
        $km = $earlier->pluck('km')->filter();
        $consumption = $earlier->pluck('consumption')->filter();

        return array_values(array_filter([
            $now['km'] !== null && $km->count() >= $atLeast && $now['km'] > $km->max() ? 'most_km' : null,
            $now['consumption'] !== null && $consumption->count() >= $atLeast && $now['consumption'] < $consumption->min() ? 'thriftiest' : null,
        ]));
    }
}
