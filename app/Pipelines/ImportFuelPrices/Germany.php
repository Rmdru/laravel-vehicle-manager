<?php

declare(strict_types=1);

namespace App\Pipelines\ImportFuelPrices;

use App\Models\FuelPriceSample;
use App\Services\TankerkoenigService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The prices of Germany go up and down over the day: the average of what was
 * measured over the last whole day, or else the price of the moment.
 */
class Germany
{
    public function handle($data, $next): array
    {
        $averages = $this->averages();

        if ($averages !== []) {
            return $next([...$data, ...$averages]);
        }

        $measured = (new TankerkoenigService)->medians();

        if ($measured === null) {
            Log::channel('fuel-prices')->warning('Failed to fetch German fuel prices: Invalid API response');

            return $next($data);
        }

        foreach ($measured['prices'] as $fuelType => $price) {
            $data[] = [
                'date' => $measured['date'],
                'country' => 'germany',
                'fuel_type' => $fuelType,
                'price' => $price,
            ];
        }

        return $next($data);
    }

    /**
     * Of yesterday only: an older day says less than the price of the moment.
     *
     * @return list<array{date: string, country: string, fuel_type: string, price: float, samples: int}>
     */
    private function averages(): array
    {
        $yesterday = now(TankerkoenigService::TIMEZONE)->subDay()->toDateString();

        return FuelPriceSample::query()
            ->where('country', 'germany')
            ->whereDate('date', $yesterday)
            ->get(['fuel_type', 'price'])
            ->groupBy('fuel_type')
            ->map(fn (Collection $samples, string $fuelType) => [
                'date' => $yesterday,
                'country' => 'germany',
                'fuel_type' => $fuelType,
                'price' => round((float) $samples->avg('price'), 3),
                'samples' => $samples->count(),
            ])
            ->values()
            ->all();
    }
}
