<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A price measured at some time of the day, for a country whose prices go up
 * and down over the day: the average of the day becomes its FuelPrice.
 */
class FuelPriceSample extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'date',
        'country',
        'fuel_type',
        'price',
    ];

    protected $casts = [
        'date' => 'date',
    ];
}
