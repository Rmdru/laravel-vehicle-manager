<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\FuelPriceSample;
use App\Services\TankerkoenigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Measures the prices of Germany, which go up and down over the day: run a
 * few times a day, the import of the night keeps the average.
 */
class SampleGermanFuelPrices extends Command
{
    /** Days the measurements are kept, for a night the import fails. */
    private const KEEP_DAYS = 7;

    protected $signature = 'sample:german-fuel-prices';

    protected $description = 'Measure the fuel prices of Germany, for the average of the day';

    public function handle(TankerkoenigService $tankerkoenig): int
    {
        FuelPriceSample::query()->whereDate('date', '<', today()->subDays(self::KEEP_DAYS))->delete();

        $measured = $tankerkoenig->medians();

        if ($measured === null) {
            Log::channel('fuel-prices')->warning('The German fuel prices could not be measured');
            $this->error('The German fuel prices could not be measured');

            return self::FAILURE;
        }

        foreach ($measured['prices'] as $fuelType => $price) {
            FuelPriceSample::create([
                'date' => $measured['date']->toDateString(),
                'country' => 'germany',
                'fuel_type' => $fuelType,
                'price' => $price,
            ]);
        }

        $this->info('German fuel prices measured');

        return self::SUCCESS;
    }
}
