<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DamageKind;
use App\Enums\DamageRepair;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Accident extends Model
{
    use HasFactory;
    use HasUuids;
    use SoftDeletes;

    protected $fillable = [
        'vehicle_id',
        'kind',
        'datetime',
        'location',
        'type',
        'description',
        'guilty',
        'situation',
        'damage_own',
        'damage_own_insured',
        'damage_others',
        'damage_others_insured',
        'total_price',
        'attributes',
        'repair',
        'repaired_by',
        'repaired_on',
    ];

    protected $casts = [
        'kind' => DamageKind::class,
        'repair' => DamageRepair::class,
        'repaired_on' => 'date:Y-m-d',
        'datetime' => 'datetime:Y-m-d H:i:s',
        'situation' => 'json',
        'attributes' => 'json',
    ];

    /**
     * What became of the damage, such as "Repaired · Carglass".
     */
    public function repairLabel(): ?string
    {
        return $this->repair === null ? null : collect([$this->repair->getLabel(), $this->repaired_by])->filter()->implode(' · ');
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
