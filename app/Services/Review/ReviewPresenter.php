<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Models\Vehicle;
use App\Support\Cost;
use App\Support\ReviewPeriod;
use Carbon\CarbonImmutable;
use Locale;

/**
 * Puts the facts of a review (see ReviewFacts) into words, in the language of
 * the request: an opening with a conclusion, and a card per subject. Facts
 * that are not there, such as what is not shared, leave out their card.
 */
class ReviewPresenter
{
    /** From this share of a difference it is told, in percent. */
    private const NOTABLE = 3;

    /** Cost types that get a line of their own. */
    private const TYPES = 5;

    /** Kilometers around the earth, along the equator. */
    private const EARTH = 40075;

    /** About the kilometers by road, the longest first. */
    private const DISTANCES = ['Amsterdam – Rome' => 1650, 'Amsterdam – Paris' => 500];

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function present(array $facts, ReviewPeriod $period): array
    {
        $ended = CarbonImmutable::parse($facts['end']);
        // As it was when it was shared: the period may be over by now.
        $complete = $ended->gte(($period->isYear() ? $period->start->endOfYear() : $period->start->endOfMonth())->startOfDay());
        $than = match (true) {
            ! $period->isYear() => __('than in an average month'),
            $complete => __('than the year before'),
            default => __('than in the same period a year before'),
        };

        // The wide ones first: what comes after them is put in two columns.
        $cards = collect([
            $this->distance($facts, $period),
            $this->costs($facts, $period, $than),
            $this->costsByMonth($facts),
            $this->fuelCosts($facts),
            $this->refuelings($facts, $period),
            $this->road($facts),
            $this->care($facts),
            $this->records($facts, $period),
        ])->filter()->sortByDesc('wide')->values()->all();

        return [
            'vehicle' => $facts['vehicle'],
            // Not in what was shared before there was a logo.
            'brandLogo' => $facts['brand_logo'] ?? null,
            'period' => $period->label(),
            'isYear' => $period->isYear(),
            'headline' => $this->headline($facts, $period, $than),
            'conclusion' => $this->conclusion($facts, $period),
            'km' => $facts['distance'] === null ? null : $this->number($facts['distance']['km']),
            'asFarAs' => $facts['distance'] === null ? null : $this->asFarAs($facts['distance']['km']),
            'notes' => array_values(array_filter([
                $complete ? null : __('So far, until :date.', ['date' => $ended->isoFormat('LL')]),
                ($facts['distance']['estimated'] ?? false) ? __('The last kilometers are an estimate, until the next refueling.') : null,
            ])),
            'cards' => $cards,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function headline(array $facts, ReviewPeriod $period, string $than): string
    {
        $distance = $facts['distance'];

        if ($distance === null) {
            return $facts['costs'] === null && $facts['refuelings'] === null
                ? __('Little was recorded in this period.')
                : __('A look back at :period.', ['period' => $period->isYear() ? $period->label() : $period->start->isoFormat('MMMM YYYY')]);
        }

        $percent = $this->change($distance['km'], $distance[$period->isYear() ? 'year_before' : 'usual']);

        return match (true) {
            $percent === null => __('You drove :km.', ['km' => $this->number($distance['km']).' km']),
            abs($percent) < self::NOTABLE => __('You drove about as much as usual.'),
            default => __($percent > 0 ? 'You drove :percent more :than.' : 'You drove :percent less :than.', ['percent' => $this->percent($percent), 'than' => $than]),
        };
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function conclusion(array $facts, ReviewPeriod $period): ?string
    {
        $perKm = $facts['costs']['per_km'] ?? null;
        $percent = $perKm === null ? null : $this->change($perKm['now'], $perKm['before']);

        return match (true) {
            $percent === null => null,
            abs($percent) < self::NOTABLE => $period->isYear() ? __('A kilometer cost about the same.') : __('The fuel for a kilometer cost about the same.'),
            $period->isYear() => __($percent < 0 ? 'A kilometer was :percent cheaper.' : 'A kilometer was :percent more expensive.', ['percent' => $this->percent($percent)]),
            default => __($percent < 0 ? 'The fuel for a kilometer was :percent cheaper.' : 'The fuel for a kilometer was :percent more expensive.', ['percent' => $this->percent($percent)]),
        };
    }

    private function asFarAs(int $km): ?string
    {
        if ($km >= self::EARTH) {
            return __('That is :times times around the earth.', ['times' => $this->number($km / self::EARTH, 1)]);
        }

        if ($km >= self::EARTH / 5) {
            return __('That is :percent of the way around the earth.', ['percent' => $this->percent($km / self::EARTH * 100)]);
        }

        foreach (self::DISTANCES as $route => $length) {
            if ($km >= $length) {
                return __('That is about :times times :route.', ['times' => $this->number($km / $length, 1), 'route' => __($route)]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function distance(array $facts, ReviewPeriod $period): ?array
    {
        $distance = $facts['distance'];

        if ($distance === null) {
            return null;
        }

        $km = fn (float|int $value) => $this->number($value).' km';

        if (! $period->isYear()) {
            $rows = array_values(array_filter([
                $distance['usual'] === null ? null : $this->row(__('Average month'), $km($distance['usual'])),
                $distance['year_before'] === null ? null : $this->row(__('Same month a year before'), $km($distance['year_before'])),
            ]));

            return $rows === [] ? null : $this->card('distance', 'road', 'mdi:map-marker-distance', __('Distance driven'), $km($distance['km']), rows: $rows);
        }

        $driven = collect($distance['months'])->filter(fn (array $month) => $month['km'] > 0);
        // The month that is still going on, or partly estimated, is not the quietest.
        $whole = $driven->reject(fn (array $month) => $month['estimated'] || str_starts_with($facts['end'], $month['month']) && ! CarbonImmutable::parse($facts['end'])->isLastOfMonth());
        $busiest = $driven->sortByDesc('km')->first();
        $quietest = $whole->sortBy('km')->first();

        return $this->card('distance', 'road', 'mdi:map-marker-distance', __('Kilometers by month'),
            $driven->isEmpty() ? null : __('Average :km a month', ['km' => $km($distance['km'] / $driven->count())]),
            rows: $driven->count() < 2 ? [] : array_values(array_filter([
                $this->row(__('Busiest month'), $km($busiest['km']), $this->month($busiest['month'])),
                $quietest === null || $quietest['month'] === $busiest['month'] ? null : $this->row(__('Quietest month'), $km($quietest['km']), $this->month($quietest['month'])),
            ])),
            bars: $this->bars($distance['months'], 'km', $km),
            wide: true,
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function costs(array $facts, ReviewPeriod $period, string $than): ?array
    {
        $costs = $facts['costs'];

        if ($costs === null) {
            return null;
        }

        $icons = array_map(fn (array $type) => $type['icon'], $this->costTypes());
        $types = collect($costs['types'])->where('type', '!=', 'Other')->values();
        $other = $types->slice(self::TYPES)->sum('amount') + collect($costs['types'])->where('type', 'Other')->sum('amount');
        $percent = $this->change($costs['total'], $costs[$period->isYear() ? 'year_before' : 'usual']);
        $line = fn (string $label, float $amount, string $icon) => [
            ...$this->row($label, $this->money($amount), icon: $icon),
            'share' => round($amount / $costs['total'] * 100, 1),
        ];

        return $this->card('costs', 'fixed', 'mdi:cash-multiple', __('Costs'), $this->money($costs['total']),
            detail: $this->compared($percent, $than),
            tone: $percent === null || abs($percent) < self::NOTABLE ? 'neutral' : ($percent < 0 ? 'success' : 'warning'),
            rows: [
                ...$types->take(self::TYPES)->map(fn (array $type) => $line(__($type['type']), $type['amount'], $icons[$type['type']] ?? 'mdi:cash-multiple'))->all(),
                ...($other > 0 ? [$line(__('Other'), $other, 'mdi:plus')] : []),
            ],
        );
    }

    /**
     * What stands out in the costs: for a year by month.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function costsByMonth(array $facts): ?array
    {
        $costs = $facts['costs'];

        if ($costs === null) {
            return null;
        }

        $year = $costs['months'] !== [];
        $dearest = collect($costs['months'])->sortByDesc('amount')->first();
        $biggest = $costs['biggest'];
        $perKm = $costs['per_km'];
        $rows = array_values(array_filter([
            $dearest === null || $dearest['amount'] <= 0 ? null : $this->row(__('Most expensive month'), $this->money($dearest['amount']), $this->month($dearest['month'])),
            $biggest === null ? null : $this->row(__('Biggest expense'), $this->money($biggest['amount']), $year ? __($biggest['type']).' · '.$this->month($biggest['month']) : __($biggest['type'])),
            $perKm === null ? null : $this->row($year ? __('Cost per km') : __('Fuel per km'), '€ '.$this->number($perKm['now'], 2), $perKm['before'] === null ? null : __('was :amount', ['amount' => '€ '.$this->number($perKm['before'], 2)])),
        ]));

        return $rows === [] ? null : $this->card('cost_highlights', 'fixed', 'ic:round-show-chart', $year ? __('Costs by month') : __('What stood out'),
            rows: $rows,
            bars: $this->bars($costs['months'], 'amount', $this->money(...)),
            wide: $year,
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function fuelCosts(array $facts): ?array
    {
        $costs = $facts['fuel_costs'];

        if ($costs === null) {
            return null;
        }

        $part = fn (string $label, string $icon, float $amount) => [
            ...$this->row($label, (['−', '', '+'][(round($amount) <=> 0.0) + 1]).$this->money(abs($amount)), icon: $icon),
            'tone' => match (round($amount) <=> 0.0) {
                1 => 'warning',
                -1 => 'success',
                default => 'neutral',
            },
        ];

        return $this->card('fuel_costs', 'road', 'mdi:scale-balance', __('Why the fuel costs changed'), $this->money($costs['before']).' → '.$this->money($costs['now']),
            detail: __('per month'),
            rows: [
                $part(__('Fuel price'), 'ic:round-local-gas-station', $costs['price']),
                $part(__('Distance driven'), 'mdi:map-marker-distance', $costs['distance']),
                $part(__('Consumption'), 'mdi:engine', $costs['consumption']),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function refuelings(array $facts, ReviewPeriod $period): ?array
    {
        $refuelings = $facts['refuelings'];

        if ($refuelings === null) {
            return null;
        }

        $powertrain = trans('powertrains')[$facts['powertrain']] ?? [];
        $unit = $powertrain['unit_short'] ?? 'l';
        $consumption = fn (float $value) => $this->number($value, 1).' '.($powertrain['consumption_unit'] ?? 'l/100km');
        $price = fn (float $value) => '€ '.$this->number($value, 3).'/'.$unit;
        // In a month the month goes without saying.
        $month = fn (array $of) => $period->isYear() ? $this->month($of['month']) : null;
        $line = fn (string $key, string $label, string $figure, callable $format) => ($refuelings[$key] ?? null) === null
            ? null
            : $this->row($label, $format($refuelings[$key][$figure]), $month($refuelings[$key]));
        $station = $refuelings['station'] ?? null;

        return $this->card('refuelings', 'road', 'ic:round-local-gas-station', $facts['powertrain'] === 'electricity' ? __('Charging') : __('Refuelings'),
            $refuelings['consumption'] === null ? null : $consumption($refuelings['consumption']),
            detail: trans_choice(':count refueling, :amount|:count refuelings, :amount', $refuelings['count'], ['amount' => $this->number($refuelings['amount']).' '.$unit]),
            rows: array_values(array_filter([
                $refuelings['consumption_before'] === null || $refuelings['consumption'] === null ? null : $this->row($period->isYear() ? __('A year before') : __('Average of the year before'), $consumption($refuelings['consumption_before'])),
                $line('thriftiest', __('Lowest consumption'), 'consumption', $consumption),
                $line('thirstiest', __('Highest consumption'), 'consumption', $consumption),
                $line('cheapest', __('Lowest price'), 'price', $price),
                $line('dearest', __('Highest price'), 'price', $price),
                $station === null ? null : $this->row(__('Favorite station'), $station['times'].'×', $station['name']),
            ])),
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function road(array $facts): ?array
    {
        $road = $facts['road'];
        $section = $road['toll_section'] ?? null;
        $count = fn (string $key, string $label, string $icon) => ($road[$key] ?? 0) > 0 ? $this->row($label, $this->number($road[$key]).'×', icon: $icon) : null;
        $rows = array_values(array_filter([
            $count('tolls', __('Toll passages'), 'mdi:boom-gate'),
            $section === null ? null : [
                ...$this->row(__('Most driven toll road'), $section['times'].'×', $section['name'], 'mdi:road-variant'),
                'country' => $section['country'] === null ? null : $this->country($section['country']),
                'roads' => $section['roads'],
            ],
            $count('parkings', __('Paid parking'), 'fa7-solid:square-parking'),
            $count('ferries', __('Transport trains & ferry services'), 'mdi:train-car-flatbed-car'),
            $count('fines', __('Fines'), 'maki:police'),
        ]));

        if ($rows === [] && $road['countries'] === []) {
            return null;
        }

        return $this->card('road', 'road', 'ic:baseline-route', __('On the road'),
            $road['countries'] === [] ? null : trans_choice(':count country|:count countries', count($road['countries'])),
            detail: $road['countries'] === [] ? null : __('where you refueled or paid toll'),
            rows: $rows,
            countries: array_map($this->country(...), $road['countries']),
        );
    }

    /**
     * @return array{isoCode: string, name: string}
     */
    private function country(string $iso): array
    {
        return [
            'isoCode' => $iso,
            'name' => extension_loaded('intl') ? (Locale::getDisplayRegion('-'.$iso, app()->getLocale()) ?: $iso) : $iso,
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function care(array $facts): ?array
    {
        $care = $facts['care'];
        $rows = array_values(array_filter([
            $care['maintenances'] > 0 ? $this->row(__('Maintenance & repairs'), $care['maintenances'].'×', icon: 'mdi:car-wrench') : null,
            $care['washes'] > 0 ? $this->row(__('Washed'), $care['washes'].'×', icon: 'mdi:car-wash') : null,
            $care['findings'] > 0 ? $this->row(__('Findings resolved'), $care['findings'].'×', icon: 'mdi:clipboard-check-outline') : null,
        ]));

        return $rows === [] ? null : $this->card('care', 'maintenance', 'mdi:car-wrench', __('Care for your car'), rows: $rows);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>|null
     */
    private function records(array $facts, ReviewPeriod $period): ?array
    {
        $milestone = $facts['milestone'];
        $labels = $period->isYear()
            ? ['most_km' => __('Most kilometers in a year until then'), 'thriftiest' => __('Lowest consumption in a year until then')]
            : ['most_km' => __('Most kilometers in a month until then'), 'thriftiest' => __('Lowest consumption in a month until then')];
        $icons = ['most_km' => 'mdi:map-marker-distance', 'thriftiest' => 'ic:round-trending-down'];

        $rows = [
            ...($milestone === null ? [] : [$this->row(__('Passed :km', ['km' => $this->number($milestone['km']).' km']), '', $period->isYear() ? $this->month($milestone['month']) : null, 'mdi:flag-checkered')]),
            ...array_map(fn (string $record) => $this->row($labels[$record], '', icon: $icons[$record]), $facts['records']),
        ];

        return $rows === [] ? null : $this->card('records', 'record', 'mdi:star', __('Records and milestones'), rows: $rows);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $bars
     * @param  list<array{isoCode: string, name: string}>  $countries
     * @return array<string, mixed>
     */
    private function card(string $key, string $group, string $icon, string $title, ?string $value = null, ?string $detail = null, string $tone = 'neutral', array $rows = [], array $bars = [], array $countries = [], bool $wide = false): array
    {
        return compact('key', 'group', 'icon', 'title', 'value', 'detail', 'tone', 'rows', 'bars', 'countries', 'wide');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $label, string $value, ?string $detail = null, ?string $icon = null): array
    {
        return ['label' => $label, 'value' => $value, 'detail' => $detail, 'icon' => $icon, 'share' => null, 'tone' => 'neutral', 'country' => null, 'roads' => []];
    }

    /**
     * @param  list<array<string, mixed>>  $months
     * @return list<array<string, mixed>>
     */
    private function bars(array $months, string $figure, callable $format): array
    {
        $highest = max([0, ...array_column($months, $figure)]);

        return $highest <= 0 ? [] : array_map(fn (array $month) => [
            'label' => $this->month($month['month']),
            'short' => CarbonImmutable::parse($month['month'].'-01')->isoFormat('MMM'),
            'value' => $format($month[$figure]),
            'height' => round($month[$figure] / $highest * 100, 1),
            'highest' => $month[$figure] === $highest,
            'estimated' => $month['estimated'] ?? false,
        ], $months);
    }

    /**
     * The icons of the cost types: of any powertrain the same.
     *
     * @return array<string, array<string, mixed>>
     */
    private function costTypes(): array
    {
        return Cost::types(new Vehicle(['powertrain' => 'gasoline']));
    }

    private function compared(?float $percent, string $than): ?string
    {
        return match (true) {
            $percent === null => null,
            abs($percent) < self::NOTABLE => __('About as much as usual'),
            default => __($percent > 0 ? ':percent more :than' : ':percent less :than', ['percent' => $this->percent($percent), 'than' => $than]),
        };
    }

    /**
     * The difference in percent. Null without something to compare with.
     */
    private function change(float|int $now, float|int|null $before): ?float
    {
        return $before === null || $before <= 0 ? null : ($now / $before - 1) * 100;
    }

    private function percent(float $percent): string
    {
        return $this->number(abs($percent)).'%';
    }

    private function month(string $month): string
    {
        return CarbonImmutable::parse($month.'-01')->isoFormat('MMMM');
    }

    private function money(float|int $amount): string
    {
        return '€ '.$this->number($amount);
    }

    private function number(float|int $value, int $decimals = 0): string
    {
        return number_format((float) $value, $decimals, ',', '.');
    }
}
