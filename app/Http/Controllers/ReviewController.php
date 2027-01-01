<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ReviewShare;
use App\Models\Vehicle;
use App\Services\Review\ReviewFacts;
use App\Services\Review\ReviewPresenter;
use App\Services\Review\ReviewShares;
use App\Services\Review\ReviewTrips;
use App\Support\CurrentVehicle;
use App\Support\ReviewPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The look back on a month or a year of the current vehicle.
 */
class ReviewController extends Controller
{
    public function __construct(
        private readonly ReviewFacts $facts,
        private readonly ReviewPresenter $presenter,
        private readonly ReviewTrips $trips,
    ) {
        //
    }

    public function show(?int $year = null, ?int $month = null): Response
    {
        $vehicle = CurrentVehicle::get();
        $period = $year === null ? ReviewPeriod::latest() : new ReviewPeriod($year, $month);

        abort_if($period->isFuture(), 404);

        $lines = $this->trips->lines($vehicle, $period);
        $link = fn (ReviewPeriod $period) => ['label' => $period->label(), 'url' => route('review', $period->parameters(), false)];
        $first = $this->facts->firstDay($vehicle);
        // The month to switch to from a year: its last one.
        $other = ReviewPeriod::of($period->end, $period->isYear());

        return Inertia::render('Review', [
            'review' => $this->presenter->present($this->facts->for($vehicle, $period), $period),
            'photo' => $vehicle->image_exists ? ['url' => $vehicle->image_url] : null,
            // As others would see them, when they are shared.
            'trips' => SharedReviewController::map($lines),
            'periods' => [
                'year' => $link($period->isYear() ? $period : $other),
                'month' => $link($period->isYear() ? $other : $period),
                'previous' => $period->start->gt($first) ? $link($period->previous()) : null,
                'next' => $period->next()->isFuture() ? null : $link($period->next()),
            ],
            'share' => [
                'storeUrl' => route('review-shares.store', $period->parameters(), false),
                'previewUrl' => route('review.preview', $period->parameters(), false),
                'days' => ReviewShare::DAYS,
                // Whether there is anything to put on a map.
                'hasTrips' => $lines !== [],
            ],
            'shares' => fn () => $this->shares($vehicle),
        ]);
    }

    /**
     * What others would see with a link, before it is made.
     */
    public function preview(Request $request, ReviewShares $shares, int $year, ?int $month = null): Response
    {
        $vehicle = CurrentVehicle::get();
        $period = new ReviewPeriod($year, $month);

        abort_if($period->isFuture(), 404);

        return Inertia::render('SharedReview', [
            'review' => $this->presenter->present($shares->visible($this->facts->for($vehicle, $period), $request->boolean('amounts')), $period),
            'photo' => $request->boolean('photo') && $vehicle->image_exists ? ['url' => $vehicle->image_url] : null,
            'trips' => SharedReviewController::map($request->boolean('trips') ? $this->trips->lines($vehicle, $period) : []),
            'expires' => null,
        ]);
    }

    /**
     * The links of the vehicle that still work.
     *
     * @return list<array<string, mixed>>
     */
    private function shares(Vehicle $vehicle): array
    {
        return array_values(ReviewShare::query()
            ->active()
            ->where('vehicle_id', $vehicle->id)
            ->latest()
            ->get()
            ->map(fn (ReviewShare $share) => [
                'id' => $share->id,
                'period' => $share->period()->label(),
                'expires' => CarbonImmutable::parse($share->expires_at)->isoFormat('ll'),
                'withAmounts' => $share->with_amounts,
                'withPhoto' => $share->with_photo,
                'withTrips' => $share->with_trips,
                'destroyUrl' => route('review-shares.destroy', $share, false),
            ])
            ->all());
    }
}
