<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\ReviewPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A link that shows the review of a month or a year of a vehicle to anyone who
 * has it, until it expires or is withdrawn. It shows what was chosen to be
 * shared, as it was when the link was made.
 *
 * @property CarbonImmutable $expires_at
 * @property array<string, mixed> $snapshot
 */
class ReviewShare extends Model
{
    use HasUuids;

    // Not MassPrunable: the photo goes with it, see booted().
    use Prunable;

    /** The days a link can be valid for. */
    public const DAYS = [1, 7, 30];

    protected $fillable = [
        'vehicle_id',
        'token_hash',
        'year',
        'month',
        'locale',
        'with_amounts',
        'with_photo',
        'with_trips',
        'snapshot',
        'expires_at',
    ];

    protected $hidden = [
        'token_hash',
        'snapshot',
    ];

    protected $casts = [
        'year' => 'integer',
        'month' => 'integer',
        'with_amounts' => 'boolean',
        'with_photo' => 'boolean',
        'with_trips' => 'boolean',
        'snapshot' => 'encrypted:array',
        'expires_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        static::deleted(fn (self $share) => Storage::disk('private')->delete($share->photoPath()));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The valid share of a link, of a vehicle that is still there.
     */
    public static function findByToken(string $token): ?self
    {
        return self::query()->active()->where('token_hash', self::hash($token))->whereHas('vehicle.user')->first();
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function period(): ReviewPeriod
    {
        return new ReviewPeriod($this->year, $this->month);
    }

    /** The copy of the photo of the vehicle. */
    public function photoPath(): string
    {
        return "review-shares/{$this->id}.webp";
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<=', now());
    }
}
