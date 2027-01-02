<?php

namespace Tests\Feature;

use App\Models\Accident;
use App\Models\Fine;
use App\Models\Maintenance;
use App\Models\Parking;
use App\Models\PushMessage;
use App\Models\PushSubscription;
use App\Models\Refueling;
use App\Models\ReviewShare;
use App\Models\Toll;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Services\Push\PushOutbox;
use App\Services\Review\ReviewFacts;
use App\Services\Review\ReviewShares;
use App\Services\Review\ReviewTrips;
use App\Services\TripPlanner\Geo;
use App\Support\ReviewPeriod;
use App\Support\VehiclePresenter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-01 12:00:00');
        Storage::fake('private');
    }

    /**
     * Driven 1.000 km a month in 2025 and 1.200 km a month in 2026, refueled
     * at the end of each month.
     */
    private function vehicle(): Vehicle
    {
        $vehicle = $this->signInWithVehicle([
            'brand' => array_search('Volkswagen', config('vehicles.brands'), true),
            'license_plate' => 'GEHEIM-1',
            'purchase_date' => '2024-12-31',
            'construction_date' => '2015-01-01',
            'mileage_start' => 90000,
        ]);
        $km = 90000;

        foreach ([2025 => [1000, 6.0, 1.8], 2026 => [1200, 5.0, 2.0]] as $year => [$distance, $consumption, $price]) {
            foreach (range(1, 12) as $month) {
                Refueling::factory()->for($vehicle)->create([
                    'date' => CarbonImmutable::create($year, $month)->endOfMonth()->toDateString(),
                    'country' => $month === 7 ? 'germany' : 'netherlands',
                    'gas_station' => 'Shell Favoriet',
                    'fuel_type' => 'Unleaded 95 (E10)',
                    'mileage_begin' => $km,
                    'mileage_end' => $km += $distance,
                    'fuel_consumption' => $consumption,
                    'amount' => $distance * $consumption / 100,
                    'unit_price' => $price,
                    'total_price' => $distance * $consumption / 100 * $price,
                    'costs_per_kilometer' => $consumption / 100 * $price,
                    'percentage' => 100,
                    'charge_time' => null,
                ]);
            }
        }

        return $vehicle->fresh();
    }

    private function share(Vehicle $vehicle, bool $amounts = false, bool $photo = false, int $days = 7, int $year = 2026): string
    {
        return app(ReviewShares::class)->create($vehicle, new ReviewPeriod($year), $days, $amounts, $photo);
    }

    public function test_the_year_is_compared_with_the_year_before()
    {
        $vehicle = $this->vehicle();
        $facts = app(ReviewFacts::class)->for($vehicle, new ReviewPeriod(2026));

        $this->assertSame(14400, $facts['distance']['km']);
        $this->assertSame(12000, $facts['distance']['year_before']);
        $this->assertFalse($facts['distance']['estimated']);
        $this->assertCount(12, $facts['distance']['months']);
        $this->assertSame(1440.0, $facts['costs']['total']);
        $this->assertSame(1296.0, $facts['costs']['year_before']);
        $this->assertSame(['now' => 0.1, 'before' => 0.108], $facts['costs']['per_km']);
        $this->assertSame(5.0, $facts['refuelings']['consumption']);
        $this->assertSame(6.0, $facts['refuelings']['consumption_before']);
        $this->assertSame(['NL', 'DE'], $facts['road']['countries']);
        $this->assertSame(['km' => 110000, 'month' => '2026-07'], $facts['milestone']);

        // The parts add up to the difference.
        $fuel = $facts['fuel_costs'];
        $this->assertEqualsWithDelta($fuel['now'] - $fuel['before'], $fuel['price'] + $fuel['distance'] + $fuel['consumption'], 0.03);
        $this->assertGreaterThan(0, $fuel['price']);
        $this->assertLessThan(0, $fuel['consumption']);
    }

    public function test_the_first_year_is_not_compared_and_counts_from_the_purchase()
    {
        $facts = app(ReviewFacts::class)->for($this->vehicle(), new ReviewPeriod(2025));

        $this->assertSame(12000, $facts['distance']['km']);
        $this->assertNull($facts['distance']['year_before']);
        $this->assertNull($facts['costs']['year_before']);
        $this->assertNull($facts['fuel_costs']);
        // Before the purchase someone else drove it.
        $this->assertNull(app(ReviewFacts::class)->for(Vehicle::first(), new ReviewPeriod(2023))['distance']);
    }

    public function test_a_year_that_was_recorded_in_part_is_not_compared_with()
    {
        $vehicle = $this->vehicle();
        $vehicle->taxes()->create(['start_date' => '2024-01-01', 'end_date' => '2027-12-31', 'price' => 50, 'invoice_day' => 1]);
        $vehicle->refuelings()->whereDate('date', '<', '2025-10-01')->forceDelete();

        $costs = app(ReviewFacts::class)->for($vehicle->fresh(), new ReviewPeriod(2026))['costs'];

        $this->assertNull($costs['year_before']);
        $this->assertNull($costs['per_km']['before']);
    }

    public function test_a_month_is_compared_with_an_average_month()
    {
        $facts = app(ReviewFacts::class)->for($this->vehicle(), new ReviewPeriod(2026, 1));

        $this->assertSame(1200, $facts['distance']['km']);
        $this->assertEqualsWithDelta(1000, $facts['distance']['usual'], 5);
        $this->assertSame(1000, $facts['distance']['year_before']);
        $this->assertSame(108.0, $facts['costs']['usual']);
        $this->assertSame(['most_km', 'thriftiest'], $facts['records']);
        // One refueling has no best and worst.
        $this->assertNull($facts['refuelings']['thriftiest']);
    }

    public function test_the_last_kilometers_are_an_estimate_until_the_next_refueling()
    {
        $vehicle = $this->vehicle();
        $vehicle->refuelings()->whereDate('date', '2026-12-31')->forceDelete();

        $facts = app(ReviewFacts::class)->for($vehicle->fresh(), new ReviewPeriod(2026, 12));

        $this->assertTrue($facts['distance']['estimated']);
        $this->assertSame([], $facts['records']);
    }

    public function test_the_page_opens_at_the_period_that_ended_last()
    {
        $this->vehicle();

        $this->get(route('review'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Review')
            ->where('review.period', '2026')
            ->where('review.headline', 'You drove 20% more than the year before.')
            ->where('review.conclusion', 'A kilometer was 7% cheaper.')
            ->where('periods.previous.label', '2025')
            ->where('periods.next.label', '2027')
            ->etc());

        $this->travelTo('2027-03-05 12:00:00');
        $this->get(route('review'))->assertInertia(fn (Assert $page) => $page->where('review.period', 'February 2027')->etc());
    }

    public function test_periods_without_records_or_in_the_future()
    {
        $this->signInWithVehicle(['purchase_date' => null]);

        $this->get(route('review', [2026]))->assertOk()->assertInertia(fn (Assert $page) => $page->where('review.cards', [])->etc());
        $this->get(route('review', [2026, 5]))->assertOk();
        $this->get(route('review', [2027]))->assertOk();
        $this->get(route('review', [2028]))->assertNotFound();
        $this->get('/review/2026/13')->assertNotFound();
    }

    public function test_every_powertrain_has_a_review()
    {
        $vehicle = $this->vehicle();

        foreach (array_keys(trans('powertrains')) as $powertrain) {
            $vehicle->update(['powertrain' => $powertrain]);
            $this->get(route('review', [2026]))->assertOk();
        }
    }

    public function test_a_link_shows_the_review_without_an_account()
    {
        $vehicle = $this->vehicle();
        $url = $this->postJson(route('review-shares.store', [2026]), ['days' => 7, 'amounts' => false, 'photo' => false, 'trips' => false])
            ->assertCreated()
            ->json('url');
        auth()->logout();

        $this->get($url)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive, noimageindex')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertInertia(fn (Assert $page) => $page
                ->component('SharedReview')
                ->where('review.km', '14.400')
                ->where('review.brandLogo', VehiclePresenter::brandLogo('Volkswagen'))
                ->where('photo', null)
                ->missing('auth')
                ->missing('currentVehicle')
                ->missing('vehicles')
                ->missing('navigation')
                ->etc());
        $this->assertStringContainsString('no-store', $this->get($url)->headers->get('Cache-Control'));

        // The token itself is not stored.
        $this->assertDatabaseMissing('review_shares', ['token_hash' => basename($url)]);
        $this->assertSame(hash('sha256', basename($url)), $vehicle->hasMany(ReviewShare::class)->sole()->token_hash);
    }

    public function test_what_is_private_is_nowhere_on_the_shared_page()
    {
        $vehicle = $this->vehicle();
        Toll::factory()->for($vehicle)->count(3)->create(['start_date' => '2026-05-05', 'country' => 'netherlands', 'road_type' => 'highway', 'road' => ['A24'], 'start_location' => 'Toltunnel', 'end_location' => null, 'price' => 2]);
        Parking::factory()->for($vehicle)->create(['end_time' => '2026-05-05 12:00:00', 'location' => 'Geheimplein', 'price' => 5]);
        Fine::factory()->for($vehicle)->create(['date' => '2026-05-05', 'price' => 777]);
        Accident::factory()->for($vehicle)->create(['datetime' => '2026-05-05 12:00:00', 'total_price' => 100]);
        $vehicle = $vehicle->fresh();

        foreach ([false, true] as $amounts) {
            $html = $this->get(route('shared-review', $this->share($vehicle, $amounts)))->assertOk()->getContent();
            // The strings of the interface are on every page.
            $review = json_encode($this->get(route('shared-review', $this->share($vehicle, $amounts)))->inertiaProps('review'), JSON_UNESCAPED_UNICODE);

            foreach (['GEHEIM', 'Geheim', $vehicle->id, $vehicle->user->email] as $private) {
                $this->assertStringNotContainsString($private, $html);
            }

            // The favorite station is, also without the amounts.
            $this->assertStringContainsString('Shell Favoriet', $review);
            // So are the most driven toll road, and how often was parked.
            $this->assertStringContainsString('Toltunnel', $review);
            $this->assertStringContainsString('A24', $review);
            $this->assertStringContainsString('Paid parking', $review);

            foreach (['Fine', 'Accident', '777'] as $private) {
                $this->assertStringNotContainsString($private, $review);
            }

            $amounts
                ? $this->assertStringContainsString('€', $review)
                : $this->assertStringNotContainsString('€', $review);
        }

        // The owner does see them.
        $this->get(route('review', [2026]))->assertSee('Toltunnel')->assertSee('Fines');
    }

    public function test_the_most_driven_toll_road_tells_its_country_and_road_numbers()
    {
        $vehicle = $this->vehicle();
        Toll::factory()->for($vehicle)->count(3)->create(['start_date' => '2026-05-05', 'country' => 'netherlands', 'road_type' => 'highway', 'road' => ['A24', 'A15'], 'start_location' => 'Blankenburg', 'end_location' => null, 'price' => 2]);

        $row = collect($this->get(route('review', [2026]))->inertiaProps('review.cards'))->firstWhere('key', 'road')['rows'][1];

        $this->assertSame('Blankenburg', $row['detail']);
        $this->assertSame('NL', $row['country']['isoCode']);
        $this->assertSame(['A24', 'A15'], array_column($row['roads'], 'label'));
    }

    public function test_only_named_facts_are_shared()
    {
        $facts = app(ReviewFacts::class)->for($this->vehicle(), new ReviewPeriod(2026));
        $facts['new'] = 'secret';
        $facts['road']['new'] = 'secret';
        $facts['care']['new'] = 'secret';
        $facts['refuelings']['new'] = 'secret';
        $facts['costs']['new'] = 'secret';
        $facts['distance']['new'] = 'secret';

        $this->assertStringNotContainsString('secret', json_encode(app(ReviewShares::class)->visible($facts, true)));
    }

    public function test_a_link_shows_what_was_there_when_it_was_made()
    {
        $vehicle = $this->vehicle();
        $token = $this->share($vehicle);
        Refueling::query()->forceDelete();

        $this->get(route('shared-review', $token))->assertInertia(fn (Assert $page) => $page->where('review.km', '14.400')->etc());
        // Encrypted in the database.
        $this->assertStringNotContainsString('distance', ReviewShare::query()->toBase()->value('snapshot'));
    }

    public function test_an_expired_withdrawn_or_unknown_link_is_not_found()
    {
        $vehicle = $this->vehicle();
        $expired = $this->share($vehicle, days: 1);
        $withdrawn = $this->share($vehicle, days: 30);
        $this->delete(route('review-shares.destroy', ReviewShare::query()->where('token_hash', ReviewShare::hash($withdrawn))->sole()))->assertRedirect();
        $deleted = $this->share($vehicle, days: 30);

        $this->get(route('shared-review', $expired))->assertOk();
        $this->travel(25)->hours();

        $this->get(route('shared-review', $expired))->assertNotFound()->assertHeader('X-Robots-Tag');
        $this->get(route('shared-review', $withdrawn))->assertNotFound();
        $this->get(route('shared-review', str_repeat('a', 48)))->assertNotFound();
        $this->get('/shared/short')->assertNotFound();

        $this->get(route('shared-review', $deleted))->assertOk();
        $vehicle->delete();
        $this->get(route('shared-review', $deleted))->assertNotFound();
    }

    public function test_a_link_that_does_not_work_looks_like_a_page_that_does_not_exist()
    {
        // As in production: without the trace of an error.
        config(['app.debug' => false]);
        $expired = $this->share($this->vehicle(), days: 1);
        $this->travel(25)->hours();

        $answer = function (string $url, string $method = 'get') {
            // Each as a new visitor.
            $this->flushSession();
            cache()->flush();
            $response = $this->{$method}($url);
            $headers = $response->headers->all();
            $cookies = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
            unset($headers['set-cookie']);

            return [$response->getStatusCode(), $headers, $cookies, $response->getContent()];
        };
        $links = [
            route('shared-review', $expired),
            route('shared-review.photo', $expired),
            route('shared-review', str_repeat('a', 48)),
            '/shared/short',
            '/shared',
        ];

        // Signed in: not found.
        foreach ($links as $url) {
            $this->get($url)->assertNotFound();
        }

        auth()->logout();
        $this->get('/does-not-exist')->assertRedirect(route('login'))->assertSessionMissing('url.intended');

        foreach (['get', 'getJson', 'post'] as $method) {
            $unknown = $answer('/does-not-exist', $method);

            foreach ($links as $url) {
                $this->assertSame($unknown, $answer($url, $method), "{$method} {$url}");
            }
        }
    }

    public function test_only_the_owner_makes_and_withdraws_links()
    {
        $vehicle = $this->vehicle();
        $this->share($vehicle);
        $share = ReviewShare::query()->sole();

        $this->signInWithVehicle();
        $this->delete(route('review-shares.destroy', $share))->assertNotFound();
        $this->get(route('review', [2026]))->assertInertia(fn (Assert $page) => $page->where('shares', [])->etc());
        $this->assertModelExists($share);

        auth()->logout();
        $this->delete(route('review-shares.destroy', $share))->assertRedirect(route('login'));
        $this->postJson(route('review-shares.store', [2026]))->assertUnauthorized();
        $this->get(route('review.preview', [2026]))->assertRedirect(route('login'));
    }

    public function test_a_link_cannot_be_valid_for_longer_than_allowed()
    {
        $this->vehicle();

        $this->postJson(route('review-shares.store', [2026]), ['days' => 365, 'amounts' => false, 'photo' => false, 'trips' => false])->assertUnprocessable();
    }

    public function test_the_photo_is_only_shared_when_chosen_and_goes_with_the_link()
    {
        $vehicle = $this->vehicle();
        $image = imagecreatetruecolor(20, 10);
        ob_start();
        imagejpeg($image);
        // As a camera would write where it was taken in the file.
        $jpeg = (string) ob_get_clean();
        $comment = 'GPS-GEHEIM';
        Storage::disk('private')->put("vehicles/{$vehicle->id}.jpg", substr($jpeg, 0, 2)."\xFF\xFE".pack('n', strlen($comment) + 2).$comment.substr($jpeg, 2));

        $without = $this->share($vehicle);
        $this->get(route('shared-review.photo', $without))->assertNotFound();

        $with = $this->share($vehicle, photo: true);
        $share = ReviewShare::query()->where('with_photo', true)->sole();
        auth()->logout();
        $photo = $this->get(route('shared-review.photo', $with))->assertOk()->assertHeader('Content-Type', 'image/webp')->streamedContent();
        $this->assertNotSame('', $photo);
        $this->assertStringNotContainsString($comment, $photo);

        $this->travel(8)->days();
        $this->get(route('shared-review.photo', $with))->assertRedirect(route('login'));
        $this->artisan('model:prune', ['--model' => [ReviewShare::class]])->assertSuccessful();
        $this->assertDatabaseCount('review_shares', 0);
        Storage::disk('private')->assertMissing($share->photoPath());
    }

    public function test_the_preview_is_what_others_would_see()
    {
        $this->vehicle();

        $shown = $this->get(route('review.preview', [2026]))->assertOk();
        $shown->assertInertia(fn (Assert $page) => $page->component('SharedReview')->missing('auth')->etc());
        $this->assertStringNotContainsString('€', json_encode($shown->inertiaProps('review'), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('€', json_encode($this->get(route('review.preview', [2026, 'amounts' => 1]))->inertiaProps('review'), JSON_UNESCAPED_UNICODE));
    }

    public function test_the_notification_of_the_month_opens_the_review_and_after_december_that_of_the_year()
    {
        $vehicle = $this->vehicle();
        PushSubscription::query()->create([
            'user_id' => $vehicle->user_id,
            'endpoint' => 'https://push.example/1',
            'endpoint_hash' => hash('sha256', 'https://push.example/1'),
            'public_key' => 'key',
            'auth_token' => 'token',
            'content_encoding' => 'aes128gcm',
        ]);

        $year = app(PushOutbox::class)->summary($vehicle, CarbonImmutable::parse('2026-12-01'));
        $month = app(PushOutbox::class)->summary($vehicle, CarbonImmutable::parse('2026-11-01'));

        $this->assertSame('Your car in 2026', $year->title);
        $this->assertSame(route('review', [2026]), $year->url);
        $this->assertSame('Your car in November', $month->title);
        $this->assertSame(route('review', [2026, 11]), $month->url);
        $this->assertSame(2, PushMessage::query()->where('kind', PushMessage::SUMMARY)->count());
    }

    public function test_the_maintenance_counts_as_care()
    {
        $vehicle = $this->vehicle();
        Maintenance::factory()->for($vehicle)->create(['date' => '2026-03-31', 'mileage' => 105600, 'total_price' => 300]);

        $facts = app(ReviewFacts::class)->for($vehicle->fresh(), new ReviewPeriod(2026));

        $this->assertSame(1, $facts['care']['maintenances']);
        $this->assertSame(['type' => 'Maintenance', 'amount' => 300.0, 'month' => '2026-03'], $facts['costs']['biggest']);
    }

    /**
     * A trip straight east along a line of latitude, over the home of the owner halfway.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function trip(Vehicle $vehicle, string $departure = '2026-05-05T08:00:00+02:00', string $arrival = '2026-05-05T12:00:00+02:00', array $attributes = []): Trip
    {
        $route = fn (float $latitude) => [
            'geometry' => Geo::encodePolyline([[$latitude, 4.0], [$latitude, 8.0]]),
            'departure_at' => $departure,
            'arrival_at' => $arrival,
        ];
        $trip = Trip::create([
            'user_id' => $vehicle->user_id,
            'vehicle_id' => $vehicle->id,
            'name' => 'Geheime reis',
            'time_mode' => 'departure',
            'time_at' => CarbonImmutable::parse($departure)->utc(),
            'fuel_level' => 100,
            'status' => Trip::STATUS_PLANNED,
            'plan' => ['routes' => [$route(50.0), $route(52.0)]],
            'selected_route' => 1,
            ...$attributes,
        ]);
        $trip->waypoints()->createMany([
            ['position' => 0, 'label' => 'Geheimstraat 1', 'latitude' => 52.0, 'longitude' => 4.0],
            ['position' => 1, 'label' => 'Geheimplein 2', 'latitude' => 52.0, 'longitude' => 8.0],
        ]);

        return $trip;
    }

    public function test_the_lines_of_the_trips_stay_away_from_home_and_the_places_of_the_trips()
    {
        $vehicle = $this->vehicle();
        $vehicle->user->update(['latitude' => 52.0, 'longitude' => 6.0]);
        $this->trip($vehicle);

        $lines = app(ReviewTrips::class)->lines($vehicle->fresh(), new ReviewPeriod(2026));

        // In two parts: the home is in the middle. Of the route that was chosen.
        $this->assertCount(2, $lines);

        foreach ($lines as $line) {
            $points = Geo::decodePolyline($line);
            $this->assertGreaterThan(100000, Geo::distance(...$points[0], ...end($points)));

            foreach ($points as [$latitude, $longitude]) {
                $this->assertEqualsWithDelta(52.0, $latitude, 0.00001);

                foreach ([4.0, 6.0, 8.0] as $place) {
                    $this->assertGreaterThan(3000, Geo::distance($latitude, $longitude, 52.0, $place));
                }
            }
        }
    }

    public function test_only_trips_of_the_vehicle_that_are_over_are_on_the_map()
    {
        $vehicle = $this->vehicle();
        $lines = fn () => app(ReviewTrips::class)->lines($vehicle->fresh(), new ReviewPeriod(2026));

        $this->trip($vehicle, '2025-12-31T23:00:00+01:00', '2026-01-01T03:00:00+01:00');
        $this->trip($vehicle, '2026-12-31T20:00:00+01:00', '2027-01-02T03:00:00+01:00');
        $this->trip($vehicle, attributes: ['status' => Trip::STATUS_FAILED]);
        $this->trip($vehicle, attributes: ['vehicle_id' => Vehicle::factory()->create()->id]);
        $this->assertSame([], $lines());

        $this->trip($vehicle);
        $this->assertCount(1, $lines());
        // Planned twice: the same line.
        $this->trip($vehicle);
        $this->assertCount(1, $lines());
    }

    public function test_a_trip_added_afterwards_belongs_to_the_period_it_was_made_in()
    {
        $vehicle = $this->vehicle();
        // Planned as if it left at the moment it was added.
        $planned = [now()->toIso8601String(), now()->addHours(4)->toIso8601String()];
        $this->trip($vehicle, ...$planned, attributes: ['time_at' => '2026-05-05 06:00:00']);
        $lines = fn (ReviewPeriod $period) => app(ReviewTrips::class)->lines($vehicle->fresh(), $period);

        $this->assertCount(1, $lines(new ReviewPeriod(2026)));
        $this->assertCount(1, $lines(new ReviewPeriod(2026, 5)));
        $this->assertSame([], $lines(new ReviewPeriod(2026, 6)));
    }

    public function test_the_trips_are_only_shared_when_chosen()
    {
        $vehicle = $this->vehicle();
        $this->get(route('review', [2026]))->assertInertia(fn (Assert $page) => $page->where('share.hasTrips', false)->where('trips', null)->etc());
        $this->trip($vehicle);
        $this->get(route('review', [2026]))->assertInertia(fn (Assert $page) => $page->where('share.hasTrips', true)->has('trips.lines', 1)->has('trips.shields')->etc());
        $this->get(route('review.preview', [2026]))->assertInertia(fn (Assert $page) => $page->where('trips', null)->etc());
        $this->get(route('review.preview', [2026, 'trips' => 1]))->assertInertia(fn (Assert $page) => $page->has('trips.lines', 1)->etc());

        $link = fn (bool $trips) => $this->postJson(route('review-shares.store', [2026]), ['days' => 7, 'amounts' => false, 'photo' => false, 'trips' => $trips])->json('url');
        [$without, $with] = [$link(false), $link(true)];
        Trip::query()->delete();
        auth()->logout();

        $this->get($without)->assertInertia(fn (Assert $page) => $page->where('trips', null)->etc());
        $this->get($with)
            ->assertDontSee('Geheim')
            ->assertInertia(fn (Assert $page) => $page->has('trips.lines', 1)->has('trips.shields')->etc());
    }
}
