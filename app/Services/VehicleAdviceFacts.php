<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ServiceType;
use App\Models\Maintenance;
use App\Models\Refueling;
use App\Models\Trip;
use App\Models\TripWaypoint;
use App\Models\Vehicle;
use App\Models\VehicleTip;
use App\Services\TripPlanner\TripNotices;
use BackedEnum;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Locale;
use Throwable;

/**
 * The facts the general advice of a vehicle is based on: everything the app
 * knows about it, calculated rather than left to the AI model. Days are given
 * as dates rather than as days from today, so that the facts only change when
 * something about the vehicle does (see fingerprint()).
 */
class VehicleAdviceFacts
{
    /** Maintenances the model gets to see, the most recent first. */
    private const MAINTENANCES = 15;

    /** Refuelings the recent fuel consumption is the average of. */
    private const RECENT_REFUELINGS = 5;

    /** Refuelings before those, the earlier fuel consumption is the average of. */
    private const EARLIER_REFUELINGS = 15;

    /** Years of accidents the model gets to see. */
    private const ACCIDENT_YEARS = 3;

    /** Characters of a description the model gets to see, at most. */
    private const DESCRIPTION = 200;

    /** Lines of the garage list the model gets to see, at most. */
    private const GARAGE_LIST = 15;

    /** Services of the past year the model gets to see, at most. */
    private const SERVICES = 10;

    /** Products of the past year the model gets to see, at most: the most recent. */
    private const PRODUCTS = 25;

    /** Sections, places or routes that recur the model gets to see, at most: the most costly. */
    private const RECURRING = 5;

    /** Fines of the past year the model gets to see, at most. */
    private const FINES = 10;

    /**
     * The most recent maintenances whose description the model gets to see
     * at more length: what the garage concluded tends to be at the end.
     */
    private const RECENT_MAINTENANCES = 3;

    /** Characters of the description of a recent maintenance, at most. */
    private const RECENT_DESCRIPTION = 800;

    /** The kilometers a mileage is rounded to in the fingerprint: driving on should not change it by the refueling. */
    private const FINGERPRINT_KM = 5000;

    /** Months ahead a component of the plan is due within to be given with its dates. */
    private const PLAN_DATES_WITHIN = 12;

    /** Days ahead the planned trips are of. */
    private const TRIPS_WITHIN = 60;

    /** Days of the weather forecast. */
    private const FORECAST_DAYS = 14;

    /** Degrees from which a day is a hot one: the air conditioning, the cooling. */
    private const HOT = 30;

    /** Days after which a recorded mileage is estimated for today. */
    private const MILEAGE_ESTIMATED_AFTER = 30;

    /** The kilometers an estimated mileage is rounded to: it should not change the facts by the day. */
    private const MILEAGE_ROUNDED_TO = 500;

    /**
     * The RDW data that says something about the vehicle, by the name the
     * model gets to see. Not its "inrichting": the RDW calls many a hatchback
     * a stationwagen, the body_type of the vehicle tells it better.
     */
    private const RDW = [
        'cylinders' => 'aantal_cilinders',
        'engine_capacity_cc' => 'cilinderinhoud',
        'curb_weight_kg' => 'massa_rijklaar',
        'catalog_price_eur' => 'catalogusprijs',
        'first_registration' => 'datum_eerste_toelating_dt',
        'odometer_judgement' => 'tellerstandoordeel',
        'odometer_last_registered_year' => 'jaar_laatste_registratie_tellerstand',
        'energy_label' => 'zuinigheidsclassificatie',
        'insured' => 'wam_verzekerd',
        'mot_expiry_date' => 'vervaldatum_apk_dt',
    ];

    /**
     * @return array<string, mixed>
     */
    public function for(Vehicle $vehicle): array
    {
        $vehicle->loadMissing(['maintenances', 'reconditionings', 'insurances', 'taxes', 'refuelings', 'user']);

        $facts = [
            'today' => today()->toDateString(),
            'month' => today()->englishMonth,
            'vehicle' => $this->vehicle($vehicle),
            'rdw' => $this->rdw($vehicle),
            'usage' => $usage = $this->usage($vehicle),
            'mileage' => $this->mileage($vehicle, $usage['average_km_per_month_past_year'] ?? null),
            'planned_trips' => $this->trips($vehicle),
            'weather_forecast' => $this->weather($vehicle),
            'next_maintenances' => $this->nextMaintenances($vehicle),
            'maintenance_plan' => $this->maintenancePlan($vehicle),
            'maintenance_history' => $this->maintenances($vehicle),
            'latest_reconditioning_by_type' => $vehicle->reconditionings
                ->sortByDesc('date')
                ->unique(fn ($reconditioning) => self::scalar($reconditioning->type))
                ->mapWithKeys(fn ($reconditioning) => [(string) self::scalar($reconditioning->type) => $reconditioning->date->toDateString()])
                ->all(),
            'insurance' => $this->insurance($vehicle),
            'road_tax' => $this->roadTax($vehicle),
            'open_findings' => $this->openFindings($vehicle),
            'top_ups' => app(TopUps::class)->facts($vehicle),
            'accidents' => $this->accidents($vehicle),
            'valid_vignettes_and_stickers' => $this->vignettes($vehicle),
            'services_past_year' => $this->services($vehicle),
            'products_past_year' => $this->products($vehicle),
            'garage_list' => $vehicle->garageListItems()->latest()->limit(self::GARAGE_LIST)->pluck('text')->map(fn ($text) => Str::limit(strip_tags((string) $text), self::DESCRIPTION))->all(),
            'recurring_tolls' => $this->recurringTolls($vehicle),
            'recurring_parking' => $this->recurringParking($vehicle),
            'ferries_past_year' => $this->ferries($vehicle),
            'fines_past_year' => $this->fines($vehicle),
            'average_monthly_costs_past_year_eur' => $this->costs($vehicle),
            'already_shown_notifications' => $this->notifications($vehicle),
            'news' => app(VehicleNewsService::class)->facts($vehicle),
            'previous_suggestions' => $this->previous($vehicle),
        ];

        return [...$facts, ...$this->handled($vehicle, $facts)];
    }

    /**
     * The tips the owner handled that are in force (a tip done long ago can
     * be relevant again), each with what changed since it was handled: only
     * one of those can make it come back. Of a tip that is not relevant, the
     * weather does not: the owner said it does not apply, whatever the season.
     *
     * @param  array<string, mixed>  $facts
     * @return array{handled_suggestions: list<array<string, mixed>>, changes_since_handled: list<array{id: string, date: string, what: string}>}
     */
    public function handled(Vehicle $vehicle, array $facts): array
    {
        $tips = VehicleTip::query()->where('vehicle_id', $vehicle->id)->recentlyHandled()->orderBy('updated_at')->get();
        $changes = $tips->isEmpty() ? [] : app(VehicleAdviceChanges::class)->since($vehicle, $tips->first()->updated_at, $facts);

        $handled = $tips->map(fn (VehicleTip $tip) => array_filter([
            'key' => $tip->key,
            'subject' => $tip->subject,
            'finding_id' => $tip->finding_id,
            'status' => $tip->status,
            'title' => $tip->title,
            'since' => $tip->updated_at->toDateString(),
            'changes_since' => collect($changes)
                ->filter(fn (array $change) => $change['at']->gt($tip->updated_at) && ! ($change['weather'] && $tip->status === VehicleTip::NOT_RELEVANT))
                ->pluck('id')
                ->values()
                ->all(),
        ], fn ($value) => $value !== null))->values()->all();

        // Only the changes a tip can come back for.
        $used = collect($handled)->pluck('changes_since')->flatten()->all();

        return [
            'handled_suggestions' => $handled,
            'changes_since_handled' => collect($changes)
                ->filter(fn (array $change) => in_array($change['id'], $used, true))
                ->map(fn (array $change) => Arr::only($change, ['id', 'date', 'what']))
                ->values()
                ->all(),
        ];
    }

    /**
     * What tells whether the facts changed, apart from the day they are of
     * and the advice itself. Of the weather only whether frost, snow or heat
     * is coming: the forecast changes by the hour, that by the season.
     * Daily drifting metrics (rolling averages, costs) and handled tips are
     * excluded to prevent advice from refreshing every day.
     *
     * @param  array<string, mixed>  $facts
     */
    public function fingerprint(array $facts): string
    {
        unset(
            $facts['today'],
            $facts['month'],
            $facts['previous_suggestions'],
            $facts['handled_suggestions'],
            $facts['changes_since_handled'],
            $facts['average_monthly_costs_past_year_eur'],
        );

        // Of what recurs only where: the counts and amounts grow with every toll or parking.
        foreach (['recurring_tolls', 'recurring_parking'] as $recurring) {
            if (isset($facts[$recurring])) {
                $facts[$recurring] = array_column($facts[$recurring], 'where');
            }
        }

        if (isset($facts['usage']['average_km_per_month_past_year'])) {
            $facts['usage']['average_km_per_month_past_year'] = (int) (round($facts['usage']['average_km_per_month_past_year'] / 500) * 500);
        }

        // Every refueling: a new date, a new mileage and a slightly different
        // consumption. Only a real change of these counts.
        unset($facts['usage']['latest_refueling_date'], $facts['mileage']['latest_recorded_on']);

        foreach (['fuel_consumption_recent', 'fuel_consumption_before'] as $consumption) {
            if (isset($facts['usage'][$consumption])) {
                $facts['usage'][$consumption] = round($facts['usage'][$consumption] * 2) / 2;
            }
        }

        if (isset($facts['vehicle']['mileage_km'])) {
            $facts['vehicle']['mileage_km'] = (int) (round($facts['vehicle']['mileage_km'] / self::FINGERPRINT_KM) * self::FINGERPRINT_KM);
        }

        if (isset($facts['mileage']['estimated_today_km'])) {
            $facts['mileage']['estimated_today_km'] = (int) (round($facts['mileage']['estimated_today_km'] / self::FINGERPRINT_KM) * self::FINGERPRINT_KM);
        }

        // Of the plan its state, by component: a date due by distance moves
        // with the pace the vehicle is driven, and the plan is in order of it.
        if (isset($facts['maintenance_plan'])) {
            $facts['maintenance_plan'] = collect($facts['maintenance_plan'])
                ->map(fn (array $item) => Arr::except($item, ['next_due']))
                ->sortBy('component')
                ->values()
                ->all();
        }

        // Of the notifications what they are about: their text can tell a number of days.
        if (isset($facts['already_shown_notifications'])) {
            $facts['already_shown_notifications'] = array_map(fn (array $notification) => Arr::only($notification, ['key', 'type']), $facts['already_shown_notifications']);
        }

        if (isset($facts['weather_forecast'])) {
            $facts['weather_forecast'] = array_map(
                fn ($date) => $date !== null,
                Arr::only($facts['weather_forecast'], ['first_frost_date', 'first_snow_date', 'first_hot_day_date']),
            );
        }

        return hash('sha256', (string) json_encode($facts));
    }

    /**
     * The tips of the latest advice the owner did nothing with yet, so that
     * the model keeps their keys rather than making them up anew each time.
     *
     * @return list<array{key: string, title: string}>
     */
    private function previous(Vehicle $vehicle): array
    {
        $advice = $vehicle->vehicleAdvices()->latest()->first();

        if ($advice === null) {
            return [];
        }

        $inForce = VehicleTip::inForce($vehicle);

        return collect($advice->suggestions ?? [])
            ->reject(fn (array $suggestion) => VehicleTip::hides($suggestion, $advice->created_at, $inForce))
            ->map(fn (array $suggestion) => ['key' => (string) $suggestion['key'], 'title' => (string) ($suggestion['title'] ?? '')])
            ->values()
            ->all();
    }

    /**
     * When the mileage was recorded last and, when that is a while ago, an
     * estimate of today's. Null when no record tells.
     *
     * @return array<string, mixed>|null
     */
    private function mileage(Vehicle $vehicle, ?int $perMonth): ?array
    {
        $latest = collect([
            ...$vehicle->refuelings->map(fn (Refueling $refueling) => ['km' => (int) $refueling->mileage_end, 'date' => $refueling->date]),
            ...$vehicle->maintenances->map(fn (Maintenance $maintenance) => ['km' => (int) $maintenance->mileage, 'date' => $maintenance->date]),
        ])
            ->filter(fn (array $reading) => $reading['km'] > 0)
            ->sortByDesc(fn (array $reading) => $reading['date']->toDateString())
            ->first();

        if ($latest === null) {
            return null;
        }

        $km = max($latest['km'], (int) $vehicle->mileage_latest);
        $days = (int) $latest['date']->diffInDays(today());

        return array_filter([
            'latest_recorded_on' => $latest['date']->toDateString(),
            'estimated_today_km' => $perMonth && $days >= self::MILEAGE_ESTIMATED_AFTER
                ? (int) (round(($km + $perMonth * $days / 30.44) / self::MILEAGE_ROUNDED_TO) * self::MILEAGE_ROUNDED_TO)
                : null,
        ]);
    }

    /**
     * The trips planned with the vehicle in the coming weeks: what it should
     * be ready for. The trip planner gives the travel tips themselves.
     *
     * @return list<array<string, mixed>>
     */
    private function trips(Vehicle $vehicle): array
    {
        $country = fn (string $code) => extension_loaded('intl') ? (Locale::getDisplayRegion('-'.$code, 'en') ?: $code) : $code;

        return Trip::query()
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [Trip::STATUS_ROUTED, Trip::STATUS_PLANNED])
            ->whereBetween('time_at', [today(), today()->addDays(self::TRIPS_WITHIN)->endOfDay()])
            ->with('waypoints')
            ->orderBy('time_at')
            ->get()
            ->map(function (Trip $trip) use ($country) {
                $route = $trip->plan['routes'][$trip->selected_route] ?? $trip->plan['routes'][0] ?? [];

                return array_filter([
                    'departure_date' => Carbon::parse($route['departure_at'] ?? $trip->time_at)->toDateString(),
                    'destinations' => $trip->waypoints->skip(1)->map(fn (TripWaypoint $waypoint) => trim(explode(',', $waypoint->label)[0]))->values()->all(),
                    'distance_km' => isset($route['distance']) ? (int) round($route['distance'] / 1000) : null,
                    'countries' => array_map($country, $route['countries'] ?? []),
                    'vignette_countries' => array_map($country, $route['vignettes'] ?? []),
                    // What the trip planner tells the driver already, by its own rules: vignettes, stickers, winter tires, papers.
                    'notices_of_the_trip_planner' => $this->tripNotices($route['notices'] ?? []),
                ], fn ($value) => $value !== null && $value !== []);
            })
            ->values()
            ->all();
    }

    /**
     * The notices of a route in English: what the model reads should not
     * depend on the language of the user.
     *
     * @param  list<array{level: string, key: string, params: array<string, string|int>}>  $notices
     * @return list<string>
     */
    private function tripNotices(array $notices): array
    {
        $locale = App::getLocale();
        App::setLocale('en');

        try {
            return array_column(TripNotices::translate($notices), 'message');
        } finally {
            App::setLocale($locale);
        }
    }

    /**
     * What the weather of the coming weeks asks for where the driver lives:
     * the first frost, snow and heat. Null when the place, or the forecast,
     * is not known.
     *
     * @return array<string, mixed>|null
     */
    private function weather(Vehicle $vehicle): ?array
    {
        $user = $vehicle->user;

        if ($user?->latitude === null || $user->longitude === null) {
            return null;
        }

        $days = collect(app(OpenMeteoService::class)->forecast($user->latitude, $user->longitude, self::FORECAST_DAYS));

        if ($days->isEmpty()) {
            return null;
        }

        $frost = $days->filter(fn (array $day) => $day['min'] <= 0);

        return [
            'days' => $days->count(),
            'lowest_temperature_c' => (int) round($days->min('min')),
            'highest_temperature_c' => (int) round($days->max('max')),
            'first_frost_date' => $frost->first()['date'] ?? null,
            'frost_days' => $frost->count(),
            'first_snow_date' => $days->first(fn (array $day) => $day['snow_cm'] > 0)['date'] ?? null,
            'first_hot_day_date' => $days->first(fn (array $day) => $day['max'] >= self::HOT)['date'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vehicle(Vehicle $vehicle): array
    {
        return array_filter([
            // The brand is kept as its index in the list of brands.
            'brand' => config('vehicles.brands')[$vehicle->brand] ?? $vehicle->brand,
            'model' => $vehicle->model,
            'version' => $vehicle->version,
            'engine' => $vehicle->engine,
            'body_type' => $vehicle->body_type,
            'transmission' => $vehicle->transmission->value,
            'powertrain' => $vehicle->powertrain,
            'fuel_types' => $vehicle->fuel_types ?: null,
            'tank_capacity_liters' => $vehicle->tank_capacity ?: null,
            'construction_date' => $vehicle->construction_date?->toDateString(),
            'age_years' => $vehicle->construction_date ? (int) $vehicle->construction_date->diffInYears(today()) : null,
            'purchase_date' => $vehicle->purchase_date?->toDateString(),
            'purchase_price_eur' => $vehicle->purchase_price ?: null,
            'mileage_at_purchase_km' => $vehicle->mileage_start ?: null,
            'mileage_km' => $vehicle->mileage_latest ?: null,
            'country_of_registration' => $vehicle->country_registration,
            'status' => $vehicle->status,
            'maintenance_intervals' => $vehicle->maintenanceIntervals() ?: null,
            'driver_city' => $vehicle->user?->city,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * What the RDW (the Dutch vehicle authority) knows; null for a vehicle it does not.
     *
     * @return array<string, mixed>|null
     */
    private function rdw(Vehicle $vehicle): ?array
    {
        $data = (array) $vehicle->rdw_data;

        if ($data === []) {
            return null;
        }

        $fuel = collect((array) ($data['fuel'] ?? []))->firstWhere('brandstof_volgnummer', '1') ?? [];
        $inspection = $data['inspection'] ?? null;

        return array_filter([
            ...collect(self::RDW)->map(fn (string $key) => $data[$key] ?? null)->all(),
            'emission_class' => $fuel['uitlaatemissieniveau'] ?? null,
            'power_kw' => $fuel['nettomaximumvermogen'] ?? null,
            'open_recalls' => collect((array) ($data['open_recalls'] ?? []))
                ->map(fn ($recall) => is_array($recall) ? Str::limit((string) ($recall['description'] ?? $recall['omschrijving_defect'] ?? json_encode($recall)), self::DESCRIPTION) : (string) $recall)
                ->values()
                ->all(),
            'latest_inspection' => empty($inspection['date']) ? null : [
                'date' => Carbon::parse($inspection['date'])->toDateString(),
                'type' => $inspection['type'] ?? null,
                'defects' => collect((array) ($inspection['defects'] ?? []))->pluck('description')->filter()->values()->all(),
            ],
        ], fn ($value) => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * How the vehicle is driven, from its refuelings.
     *
     * @return array<string, mixed>|null
     */
    private function usage(Vehicle $vehicle): ?array
    {
        $refuelings = $vehicle->refuelings->sortByDesc(fn (Refueling $refueling) => $refueling->date->toDateString().' '.$refueling->created_at)->values();

        if ($refuelings->isEmpty()) {
            return null;
        }

        $pastYear = $refuelings->filter(fn (Refueling $refueling) => $refueling->date->gte(today()->subYear()));
        $first = $pastYear->last();
        $months = $first ? max(1, (int) $first->date->diffInMonths(today())) : null;
        $distance = $pastYear->sum(fn (Refueling $refueling) => max(0, (int) $refueling->mileage_end - (int) $refueling->mileage_begin));
        $consumption = fn ($refuelings) => ($average = $refuelings->pluck('fuel_consumption')->filter(fn ($value) => (float) $value > 0)->avg()) ? round((float) $average, 2) : null;

        return array_filter([
            'average_km_per_month_past_year' => $months && $distance > 0 ? (int) round($distance / $months) : null,
            'fuel_consumption_recent' => $consumption($refuelings->take(self::RECENT_REFUELINGS)),
            'fuel_consumption_before' => $consumption($refuelings->slice(self::RECENT_REFUELINGS, self::EARLIER_REFUELINGS)),
            'consumption_unit' => trans('powertrains')[$vehicle->powertrain]['consumption_unit'] ?? null,
            'latest_refueling_date' => $refuelings->first()->date->toDateString(),
            'tires_at_latest_refueling' => self::scalar($refuelings->first()->tires),
            'usual_driving_style' => $this->mostCommon($refuelings->take(self::EARLIER_REFUELINGS), 'driving_style'),
            'usual_routes' => $this->mostCommon($refuelings->take(self::EARLIER_REFUELINGS), 'routes'),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * A text of at most so many characters, as plain text: of a longer one the
     * beginning and the end, as the end tends to say how it turned out (what
     * the garage concluded).
     */
    private static function excerpt(string $text, int $limit): string
    {
        // A tag between words, such as of a new paragraph, as a space.
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace('/<[^>]+>/', ' $0', $text))));

        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $head = (int) floor($limit * 0.4);
        $tail = $limit - $head - 3;

        return rtrim(mb_substr($text, 0, $head)).' … '.ltrim(mb_substr($text, -$tail));
    }

    /**
     * The value of an enum, or the value itself: not every column is cast.
     */
    private static function scalar(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private function mostCommon($refuelings, string $attribute): ?string
    {
        $value = $refuelings
            ->map(fn (Refueling $refueling) => $refueling->{$attribute})
            ->map(fn ($value) => is_array($value) ? implode(',', $value) : self::scalar($value))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        return $value === null ? null : (string) $value;
    }

    /**
     * Per maintenance interval when it is due. The date only by time: one by
     * distance moves by the day, and the facts should not.
     *
     * @return list<array<string, mixed>>
     */
    private function nextMaintenances(Vehicle $vehicle): array
    {
        return array_map(fn (array $next) => array_filter([
            'maintenance_types' => $next['types'],
            'last_done' => $next['maintenance']->date->toDateString(),
            'due_date' => $next['months'] !== null ? $next['date']->toDateString() : null,
            'due_at_km' => $next['dueKm'],
        ]), $vehicle->nextMaintenances());
    }

    /**
     * The components the maintenance plan of the app tracks, with their state
     * as the plan shows it (overdue, due, soon, ok, check, unknown or
     * no_interval): it changes only when a component crosses a threshold.
     * One never recorded has no due date: counted from new it says nothing
     * but "check"; one due beyond a year only its interval.
     *
     * @return list<array<string, mixed>>
     */
    private function maintenancePlan(Vehicle $vehicle): array
    {
        $later = today()->addMonths(self::PLAN_DATES_WITHIN)->toDateString();

        return collect(app(MaintenancePlanService::class)->plan($vehicle))
            ->map(function (array $item) use ($later) {
                $notKnown = $item['assumed_since'] !== null;
                $farOff = $item['state'] === MaintenancePlanService::OK && $item['due_date'] !== null && $item['due_date'] > $later;

                return array_filter([
                    'component' => $item['key'],
                    'state' => $item['state'],
                    'interval_km' => $item['interval_km'],
                    'interval_months' => $item['interval_months'],
                    'last_done' => $item['done']['date'] ?? null,
                    'last_done_km' => $item['done']['km'] ?? null,
                    'last_done_km_estimated' => ($item['done']['km_estimated'] ?? false) ?: null,
                    'last_done_not_known' => $notKnown ?: null,
                    // Checked by the owner and found in order, without being replaced.
                    'last_checked' => $item['checked']['date'] ?? null,
                    'last_checked_km' => $item['checked']['km'] ?? null,
                    'next_due' => $notKnown || $farOff ? null : $item['due_date'],
                    // Of one never recorded: the mileage it is due at counted from new.
                    'next_due_km' => $farOff ? null : $item['due_km'],
                ], fn ($value) => $value !== null);
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function maintenances(Vehicle $vehicle): array
    {
        return $vehicle->maintenances
            ->sortByDesc('date')
            ->take(self::MAINTENANCES)
            ->values()
            ->map(fn (Maintenance $maintenance, int $index) => array_filter([
                'date' => $maintenance->date->toDateString(),
                'mileage_km' => $maintenance->mileage ?: null,
                'types' => $maintenance->type_maintenance ?: null,
                'mot' => $maintenance->apk ?: null,
                'airco_check' => $maintenance->airco_check ?: null,
                'garage' => $maintenance->garage ?: null,
                'description' => filled($maintenance->description)
                    ? self::excerpt((string) $maintenance->description, $index < self::RECENT_MAINTENANCES ? self::RECENT_DESCRIPTION : self::DESCRIPTION)
                    : null,
                'tasks' => collect($maintenance->tasks ?? [])->pluck('task')->filter()->values()->all() ?: null,
                'total_price_eur' => $maintenance->total_price ?: null,
            ], fn ($value) => $value !== null && $value !== ''))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function insurance(Vehicle $vehicle): ?array
    {
        $insurance = $vehicle->insurances->where('start_date', '<=', today())->sortByDesc('start_date')->first();

        if ($insurance === null) {
            return null;
        }

        return array_filter([
            'company' => $insurance->insurance_company,
            'type' => self::scalar($insurance->type),
            'price_eur' => $insurance->price ?: null,
            'start_date' => $insurance->start_date?->toDateString(),
            'end_date' => $insurance->end_date?->toDateString(),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The road tax now: until when it is paid, and what it costs.
     *
     * @return array<string, mixed>|null
     */
    private function roadTax(Vehicle $vehicle): ?array
    {
        $tax = $vehicle->taxes->where('start_date', '<=', today())->sortByDesc('start_date')->first();

        return $tax === null ? null : array_filter([
            'paid_until' => $tax->end_date?->toDateString(),
            'price_eur' => $tax->price ? round((float) $tax->price, 2) : null,
            'start_date' => $tax->start_date?->toDateString(),
        ], fn ($value) => $value !== null);
    }

    /**
     * The services of the past year that say something about the vehicle: a
     * breakdown or a salvage (how reliable it is), the tire pressure.
     *
     * @return list<array<string, mixed>>
     */
    private function services(Vehicle $vehicle): array
    {
        return $vehicle->services()
            ->whereIn('type', [ServiceType::RoadsideAssistance->value, ServiceType::Salvage->value, ServiceType::TirePressure->value])
            ->where('date', '>=', today()->subYear())
            ->orderByDesc('date')
            ->limit(self::SERVICES)
            ->get()
            ->map(fn ($service) => array_filter([
                'date' => $service->date->toDateString(),
                'type' => self::scalar($service->type),
                'what' => filled($service->name) ? Str::limit((string) $service->name, self::DESCRIPTION) : null,
                'comments' => filled($service->comments) ? Str::limit(strip_tags((string) $service->comments), self::DESCRIPTION) : null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all();
    }

    /**
     * The products bought in the past year: what the owner has already.
     *
     * @return list<array<string, mixed>>
     */
    private function products(Vehicle $vehicle): array
    {
        return $vehicle->products()
            ->where('date', '>=', today()->subYear())
            ->orderByDesc('date')
            ->limit(self::PRODUCTS)
            ->get()
            ->map(fn ($product) => array_filter([
                'date' => $product->date->toDateString(),
                'category' => self::scalar($product->category),
                'name' => filled($product->name) ? Str::limit((string) $product->name, self::DESCRIPTION) : null,
                'component' => $product->component ?: null,
                'quantity' => $product->quantity ?: null,
                'price_eur' => $product->price ? round((float) $product->price, 2) : null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all();
    }

    /**
     * The toll paid more than once in the past year, by section: where a
     * subscription or another way of paying may save.
     *
     * @return list<array<string, mixed>>
     */
    private function recurringTolls(Vehicle $vehicle): array
    {
        return $this->recurring(
            $vehicle->tolls()->where('start_date', '>=', today()->subYear())->orderBy('start_date')->get(),
            fn ($toll) => trim(implode(' ', array_filter([$toll->country, implode(' ', (array) $toll->road), $toll->start_location && $toll->end_location ? "{$toll->start_location} – {$toll->end_location}" : null, $toll->toll_company]))),
            fn ($toll) => array_filter(['latest_price_eur' => round((float) $toll->price, 2), 'payment_method' => self::scalar($toll->payment_method), 'type' => self::scalar($toll->type)]),
            2,
        );
    }

    /**
     * The places parked at often in the past year: where a permit or a
     * subscription may save.
     *
     * @return list<array<string, mixed>>
     */
    private function recurringParking(Vehicle $vehicle): array
    {
        return $this->recurring(
            $vehicle->parkings()->where('start_time', '>=', today()->subYear())->get(),
            fn ($parking) => trim(implode(' ', array_filter([$parking->location, $parking->company]))),
            fn ($parking) => array_filter(['payment_method' => self::scalar($parking->payment_method), 'type' => self::scalar($parking->type)]),
            3,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $records
     * @param  callable(TModel): string  $where
     * @param  callable(TModel): array<string, mixed>  $usually
     * @return list<array<string, mixed>>
     */
    private function recurring(Collection $records, callable $where, callable $usually, int $atLeast): array
    {
        return $records
            ->groupBy(fn (Model $record) => $where($record))
            ->reject(fn (Collection $group, string $where) => $where === '' || $group->count() < $atLeast)
            ->map(fn (Collection $group, string $where) => [
                'where' => $where,
                'times' => $group->count(),
                'total_eur' => round((float) $group->sum('price'), 2),
                ...$usually($group->last()),
            ])
            ->sortByDesc('total_eur')
            ->take(self::RECURRING)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ferries(Vehicle $vehicle): array
    {
        return $vehicle->ferries()
            ->where('start_date', '>=', today()->subYear())
            ->get()
            ->groupBy(fn ($ferry) => "{$ferry->start_location} – {$ferry->end_location}")
            ->map(fn (Collection $group, string $route) => ['route' => $route, 'times' => $group->count(), 'total_eur' => round((float) $group->sum('price'), 2)])
            ->sortByDesc('total_eur')
            ->take(self::RECURRING)
            ->values()
            ->all();
    }

    /**
     * The fines of the past year: something avoidable may recur, such as an
     * environmental zone or the same place to park.
     *
     * @return list<array<string, mixed>>
     */
    private function fines(Vehicle $vehicle): array
    {
        return $vehicle->fines()
            ->where('date', '>=', today()->subYear())
            ->orderByDesc('date')
            ->limit(self::FINES)
            ->get()
            ->map(fn ($fine) => array_filter([
                'date' => $fine->date->toDateString(),
                'type' => self::scalar($fine->type),
                'offense' => $fine->fact ?: null,
                'description' => filled($fine->description) ? Str::limit(strip_tags((string) $fine->description), self::DESCRIPTION) : null,
                'country' => $fine->country ?: null,
                'where' => trim(implode(' ', array_filter([$fine->road, $fine->location]))) ?: null,
                'price_eur' => $fine->price ? round((float) $fine->price, 2) : null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function accidents(Vehicle $vehicle): array
    {
        return $vehicle->accidents()
            ->where('datetime', '>=', today()->subYears(self::ACCIDENT_YEARS))
            ->orderByDesc('datetime')
            ->get()
            ->map(fn ($accident) => array_filter([
                'date' => Carbon::parse($accident->datetime)->toDateString(),
                'kind' => $accident->kind?->value,
                'type' => self::scalar($accident->type),
                'repair' => $accident->repair?->value,
                'repaired_by' => $accident->repaired_by,
                'repaired_on' => $accident->repaired_on?->toDateString(),
                'description' => filled($accident->description) ? Str::limit(strip_tags((string) $accident->description), self::DESCRIPTION) : null,
            ], fn ($value) => $value !== null && $value !== ''))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function vignettes(Vehicle $vehicle): array
    {
        $valid = fn ($query) => $query->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', today()))->get();

        return collect([
            ...$valid($vehicle->vignettes())->map(fn ($vignette) => ['kind' => 'vignette', 'country' => $vignette->country, 'valid_until' => $vignette->end_date?->toDateString()]),
            ...$valid($vehicle->environmentalStickers())->map(fn ($sticker) => ['kind' => 'environmental_sticker', 'country' => $sticker->country, 'valid_until' => $sticker->end_date?->toDateString()]),
        ])->values()->all();
    }

    /**
     * @return array<string, float>
     */
    private function costs(Vehicle $vehicle): array
    {
        return rescue(
            fn () => collect($vehicle->calculateAverageMonthlyCostsByType(today()->subYear()->toDateString(), today()->toDateString()))
                ->filter(fn ($amount) => (float) $amount > 0)
                ->map(fn ($amount) => round((float) $amount, 2))
                ->all(),
            [],
            false,
        );
    }

    /**
     * The notifications the dashboard already shows, so that the advice does
     * not repeat them. In English: what the model reads should not depend on
     * the language of the user, nor change the fingerprint.
     *
     * @return list<array{key: string, type: string, text: string}>
     */
    private function notifications(Vehicle $vehicle): array
    {
        $locale = App::getLocale();
        App::setLocale('en');

        try {
            $notifications = (new VehicleStatusService)->getNotifications($vehicle);
        } catch (Throwable $exception) {
            // Some statuses consult external services; the advice does without them.
            Log::warning('The notifications could not be added to the facts of the vehicle advice', [
                'vehicle' => $vehicle->id,
                'message' => $exception->getMessage(),
            ]);

            return [];
        } finally {
            App::setLocale($locale);
        }

        return collect($notifications)
            ->reject(fn (array $notification) => $notification['type'] === 'success')
            ->map(fn (array $notification) => [
                'key' => $notification['key'],
                'type' => $notification['type'],
                'text' => $notification['text'],
            ])
            ->values()
            ->all();
    }

    /**
     * The open findings for the advice: findings that are already on the
     * garage list and have already been advised/handled are suppressed to avoid
     * repetitive suggestions about an already-planned repair.
     *
     * @return list<array<string, mixed>>
     */
    private function openFindings(Vehicle $vehicle): array
    {
        $findings = app(FindingService::class)->facts($vehicle);
        $handledTips = VehicleTip::query()->where('vehicle_id', $vehicle->id)->get();
        $withTip = $handledTips->pluck('finding_id')->filter()->all();
        // A tip from before tips named their finding: going by its words.
        $untied = $handledTips->whereNull('finding_id');

        return collect($findings)
            ->reject(fn (array $finding) => ! empty($finding['on_the_list_for_the_garage'])
                && (in_array($finding['id'], $withTip, true) || ($untied->isNotEmpty() && $this->isFindingAlreadyAdvised($finding, $untied))))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $finding
     * @param  Collection<int, VehicleTip>  $handledTips
     */
    private function isFindingAlreadyAdvised(array $finding, $handledTips): bool
    {
        $title = strtolower($finding['title'] ?? '');
        $components = (array) ($finding['components'] ?? []);

        $stopWords = ['voor', 'naar', 'door', 'over', 'tijdens', 'lichte', 'soort', 'graag', 'deze', 'meer', 'open', 'geen'];
        preg_match_all('/[a-z0-9]{4,}/', $title, $matches);
        $keywords = array_diff($matches[0], $stopWords);

        $translations = [
            'wielkuip' => 'wheel_well',
            'voortrein' => 'front_suspension',
            'ophanging' => 'suspension',
            'rammel' => 'rattle',
            'geluid' => 'sound',
            'uitlaat' => 'exhaust',
            'lekkage' => 'leak',
            'rem' => 'brake',
            'band' => 'tire',
        ];

        foreach ($handledTips as $tip) {
            foreach ($components as $component) {
                if ($tip->subject === $component || str_contains(strtolower($tip->key), strtolower($component))) {
                    return true;
                }
            }

            $tipText = strtolower($tip->key.' '.$tip->title.' '.$tip->body);
            foreach ($keywords as $keyword) {
                if (str_contains($tipText, $keyword)) {
                    return true;
                }

                $translation = $translations[$keyword] ?? null;
                if ($translation !== null && str_contains($tipText, $translation)) {
                    return true;
                }
            }
        }

        return false;
    }
}
