<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ReviewShare;
use App\Services\Review\ReviewShares;
use App\Support\CurrentVehicle;
use App\Support\ReviewPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ReviewShareController extends Controller
{
    /**
     * Makes a link to the review. Its address is in the answer only: it is not
     * stored, not in the session either.
     */
    public function store(Request $request, ReviewShares $shares, int $year, ?int $month = null): JsonResponse
    {
        $data = $request->validate([
            'days' => ['required', 'integer', Rule::in(ReviewShare::DAYS)],
            'amounts' => ['required', 'boolean'],
            'photo' => ['required', 'boolean'],
            'trips' => ['required', 'boolean'],
        ]);
        $period = new ReviewPeriod($year, $month);

        abort_if($period->isFuture(), 404);

        $token = $shares->create(CurrentVehicle::get(), $period, (int) $data['days'], (bool) $data['amounts'], (bool) $data['photo'], (bool) $data['trips']);

        return response()->json(['url' => route('shared-review', $token)], 201)->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, ReviewShare $share): RedirectResponse
    {
        abort_unless($share->vehicle?->user_id === $request->user()->id, 404);

        $share->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The link no longer works.')]);

        return back();
    }
}
