<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The month or the year a review looks back on.
 */
final readonly class ReviewPeriod
{
    public CarbonImmutable $start;

    /** The last day: today for the period that is still going on. */
    public CarbonImmutable $end;

    /** Whether the period is over. */
    public bool $complete;

    public function __construct(public int $year, public ?int $month = null)
    {
        $this->start = CarbonImmutable::create($year, $month ?? 1)->startOfDay();
        $last = ($month === null ? $this->start->endOfYear() : $this->start->endOfMonth())->startOfDay();
        $today = CarbonImmutable::today();
        $this->complete = $last->lt($today);
        $this->end = $last->min($today);
    }

    public static function of(CarbonImmutable $day, bool $month): self
    {
        return new self($day->year, $month ? $day->month : null);
    }

    /**
     * The period that ended last: in January the year, else the month.
     */
    public static function latest(): self
    {
        $day = CarbonImmutable::today()->startOfMonth()->subDay();

        return self::of($day, $day->month !== 12);
    }

    public function isYear(): bool
    {
        return $this->month === null;
    }

    public function previous(): self
    {
        return self::of($this->start->subDay(), ! $this->isYear());
    }

    public function next(): self
    {
        return self::of($this->isYear() ? $this->start->addYear() : $this->start->addMonth(), ! $this->isYear());
    }

    public function isFuture(): bool
    {
        return $this->start->isFuture();
    }

    public function label(): string
    {
        return $this->isYear()
            ? (string) $this->year
            : (string) str($this->start->locale(app()->getLocale())->isoFormat('MMMM YYYY'))->ucfirst();
    }

    /**
     * The parameters of the routes of a review.
     *
     * @return array{year: int, month?: int}
     */
    public function parameters(): array
    {
        return $this->month === null ? ['year' => $this->year] : ['year' => $this->year, 'month' => $this->month];
    }
}
