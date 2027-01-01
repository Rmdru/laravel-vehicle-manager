<?php

declare(strict_types=1);

namespace App\Services\Review;

use App\Models\Trip;
use App\Models\TripWaypoint;
use App\Models\Vehicle;
use App\Services\TripPlanner\Geo;
use App\Support\ReviewPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The routes of the trips of a period, as lines on a map for others: of the
 * trips planned with the trip planner that are over by now, which are far
 * from all trips made. The surroundings of the home of the owner and of every
 * start and destination are left out, so that no line leads to an address.
 */
class ReviewTrips
{
    /** Meters around a place nothing is shown. */
    private const HIDDEN = 8000;

    /** Meters the middle of a hidden area is away from the place, at least and at most. */
    private const SHIFT = [1000, 4000];

    /** Meters between the points the hidden areas are cut out by. */
    private const STEP = 250;

    /** Meters the line may be off: it is for the whole of the route, not for its streets. */
    private const TOLERANCE = 150;

    /**
     * The lines, as encoded polylines. A route that passes a hidden area is
     * in parts; one that is within them altogether is not there.
     *
     * @return list<string>
     */
    public function lines(Vehicle $vehicle, ReviewPeriod $period): array
    {
        $trips = $this->trips($vehicle, $period);

        if ($trips->isEmpty()) {
            return [];
        }

        $home = $vehicle->user;
        $hidden = $trips
            ->flatMap(fn (array $trip) => $trip['places'])
            ->when($home?->latitude !== null && $home->longitude !== null, fn (Collection $places) => $places->push([(float) $home->latitude, (float) $home->longitude]))
            ->map(fn (array $place) => $this->shifted(...$place))
            ->unique(fn (array $place) => implode(',', $place))
            ->values()
            ->all();

        return array_values($trips
            ->flatMap(fn (array $trip) => $this->parts(Geo::decodePolyline($trip['geometry']), $hidden))
            ->map(fn (array $points) => Geo::encodePolyline(array_map(fn (int $index) => $points[$index], Geo::simplify($points, self::TOLERANCE))))
            ->unique()
            ->all());
    }

    /**
     * The chosen routes of the trips that left in the period and arrived by now.
     *
     * @return Collection<int, covariant array{geometry: string, places: list<array{float, float}>}>
     */
    private function trips(Vehicle $vehicle, ReviewPeriod $period): Collection
    {
        $trips = Trip::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('user_id', $vehicle->user_id)
            ->whereIn('status', [Trip::STATUS_ROUTED, Trip::STATUS_PLANNED])
            // The time can be that of the arrival, and is not in the time zone of the period.
            ->whereBetween('time_at', [$period->start->subDays(3), $period->end->addDays(4)])
            ->orderBy('time_at')
            ->get(['id', 'selected_route']);

        // Only the chosen route of the plan: with all the places along the routes it is large.
        return $trips
            ->groupBy('selected_route')
            ->flatMap(fn (Collection $trips, int $route) => Trip::query()
                ->whereKey($trips->modelKeys())
                ->with('waypoints')
                ->get(['id', 'time_mode', 'time_at', "plan->routes[{$route}]->geometry as geometry", "plan->routes[{$route}]->departure_at as departure_at", "plan->routes[{$route}]->arrival_at as arrival_at"]))
            ->map(function (Trip $trip) use ($period) {
                $value = fn (string $field) => $trip->getAttribute($field);

                if (! $value('geometry') || ! $value('departure_at') || ! $value('arrival_at')) {
                    return null;
                }

                // By the time of the trip itself: one added afterwards was planned as if it left at that moment.
                $time = CarbonImmutable::parse($trip->time_at)->setTimezone(config('trip_planner.timezone'));
                $seconds = (int) CarbonImmutable::parse($value('departure_at'))->diffInSeconds(CarbonImmutable::parse($value('arrival_at')), true);
                [$departure, $arrival] = $trip->time_mode === 'arrival' ? [$time->subSeconds($seconds), $time] : [$time, $time->addSeconds($seconds)];
                $day = $departure->toDateString();

                return $day < $period->start->toDateString() || $day > $period->end->toDateString() || $arrival->isFuture() ? null : [
                    'geometry' => (string) $value('geometry'),
                    'places' => array_values($trip->waypoints->map(fn (TripWaypoint $waypoint) => [(float) $waypoint->latitude, (float) $waypoint->longitude])->all()),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * The middle of the hidden area of a place: some way off, or else the
     * place would be the middle of where the lines end. Always the same for
     * a place, as several links would give it away otherwise.
     *
     * @return array{float, float}
     */
    private function shifted(float $latitude, float $longitude): array
    {
        $latitude = round($latitude, 2);
        $longitude = round($longitude, 2);
        $hash = hash_hmac('sha256', sprintf('%.2f,%.2f', $latitude, $longitude), (string) config('app.key'));
        $angle = hexdec(substr($hash, 0, 8)) / 0xFFFFFFFF * 2 * M_PI;
        [$least, $most] = self::SHIFT;
        $meters = $least + hexdec(substr($hash, 8, 8)) / 0xFFFFFFFF * ($most - $least);

        return [
            $latitude + $meters * sin($angle) / 111320,
            $longitude + $meters * cos($angle) / (111320 * max(0.1, cos(deg2rad($latitude)))),
        ];
    }

    /**
     * The parts of a line outside the hidden areas.
     *
     * @param  list<array{float, float}>  $line
     * @param  list<array{float, float}>  $hidden
     * @return list<list<array{float, float}>>
     */
    private function parts(array $line, array $hidden): array
    {
        $parts = [];
        $part = [];

        foreach ($this->dense($line) as $point) {
            foreach ($hidden as $place) {
                if (Geo::distance($point[0], $point[1], $place[0], $place[1]) < self::HIDDEN) {
                    $parts[] = $part;
                    $part = [];

                    continue 2;
                }
            }

            $part[] = $point;
        }

        return array_values(array_filter([...$parts, $part], fn (array $part) => count($part) > 1));
    }

    /**
     * The line with points at every step: a straight stretch has none of its
     * own, while it can lead through a hidden area.
     *
     * @param  list<array{float, float}>  $line
     * @return list<array{float, float}>
     */
    private function dense(array $line): array
    {
        $points = array_slice($line, 0, 1);

        for ($index = 1; $index < count($line); $index++) {
            [$from, $to] = [$line[$index - 1], $line[$index]];
            $steps = max(1, (int) ceil(Geo::distance(...$from, ...$to) / self::STEP));

            for ($step = 1; $step <= $steps; $step++) {
                $points[] = [$from[0] + ($to[0] - $from[0]) * $step / $steps, $from[1] + ($to[1] - $from[1]) * $step / $steps];
            }
        }

        return $points;
    }
}
