<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TankerkoenigService
{
    /** A day of prices is a day in Germany. */
    public const TIMEZONE = 'Europe/Berlin';

    /**
     * The median price of each fuel in Germany at this moment, by the fuel
     * types of the app. Null when the API gives none.
     *
     * @return array{date: Carbon, prices: array<string, float>}|null
     */
    public function medians(): ?array
    {
        $response = json_decode($this->fetchGermanFuelPrices(), true);

        if (! is_array($response) || ! isset($response['timestamp'])) {
            return null;
        }

        $prices = [];

        foreach (config('tankerkoenig.fuel_types') as $fuelType => $column) {
            if (! isset($response[$column]['median'])) {
                Log::channel('fuel-prices')->warning("Missing German fuel type data: {$fuelType}");

                continue;
            }

            $prices[$fuelType] = (float) $response[$column]['median'];
        }

        return $prices === [] ? null : ['date' => Carbon::parse($response['timestamp'])->setTimezone(self::TIMEZONE), 'prices' => $prices];
    }

    public function fetchGermanFuelPrices(): string
    {
        return $this->call('stats');
    }

    private function call(string $endpoint, array $params = []): string
    {
        // A failing request must not stop the prices of the other countries from being imported.
        try {
            $response = Http::timeout(5)
                ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36')
                ->retry(3, 100)
                ->get(config('tankerkoenig.base_url').$endpoint, $params);

            if ($response->ok()) {
                return $response->body();
            }
        } catch (\Exception $e) {
            Log::channel('fuel-prices')->warning('Tankerkoenig API call failed: '.$e->getMessage());
        }

        return '';
    }
}
