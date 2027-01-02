<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ReviewShare;
use App\Services\Review\ReviewPresenter;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A review for who has the link. A link that expired, was withdrawn or never
 * was there is the same as a page that does not exist.
 */
class SharedReviewController extends Controller
{
    public function show(string $token, ReviewPresenter $presenter): Response
    {
        $share = ReviewShare::findByToken($token) ?? NotFoundController::answer();

        // In the language it was shared in.
        app()->setLocale($share->locale);

        return Inertia::render('SharedReview', [
            'review' => $presenter->present($share->snapshot, $share->period()),
            'photo' => $share->with_photo ? ['url' => route('shared-review.photo', $token, false)] : null,
            'trips' => self::map($share->snapshot['trips'] ?? []),
            'expires' => $share->expires_at->isoFormat('LL'),
        ]);
    }

    /**
     * The map of the trips; null without any.
     *
     * @param  list<string>  $lines
     * @return array<string, mixed>|null
     */
    public static function map(array $lines): ?array
    {
        return $lines === [] ? null : ['lines' => $lines, 'shields' => TripController::shields()];
    }

    public function photo(string $token): StreamedResponse
    {
        $share = ReviewShare::findByToken($token);
        $disk = Storage::disk('private');

        if ($share === null || ! $share->with_photo || ! $disk->exists($share->photoPath())) {
            NotFoundController::answer();
        }

        return $disk->response($share->photoPath(), 'photo.webp', ['Content-Type' => 'image/webp']);
    }
}
