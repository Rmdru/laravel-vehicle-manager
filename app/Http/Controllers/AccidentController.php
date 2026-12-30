<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccidentSituation;
use App\Enums\DamageKind;
use App\Enums\DamageRepair;
use App\Enums\VehicleStatus;
use App\Forms\AccidentForm;
use App\Models\Accident;
use App\Tables\AccidentsTable;
use Illuminate\Database\Eloquent\Model;

class AccidentController extends VehicleRecordController
{
    protected string $model = Accident::class;

    protected string $form = AccidentForm::class;

    protected string $table = AccidentsTable::class;

    protected string $routeName = 'accidents';

    protected string $dateAttribute = 'datetime';

    protected ?string $priceColumn = 'total_price';

    protected function prepare(array $data, ?Model $record): array
    {
        // What the form does not show for this kind of damage may still be filled in from before.
        $kind = DamageKind::from($data['kind']);

        if (! $kind->hasSides()) {
            $data = [...$data, 'type' => null, 'guilty' => false];
        }

        if (! $kind->hasOthers()) {
            $data = [...$data, 'damage_others' => null, 'damage_others_insured' => null];
        }

        if (! DamageRepair::tryFrom($data['repair'] ?? '')?->isDone()) {
            $data = [...$data, 'repaired_by' => null, 'repaired_on' => null];
        }

        $data['total_price'] = ((float) ($data['damage_own'] ?? 0) + (float) ($data['damage_others'] ?? 0))
            - ((float) ($data['damage_own_insured'] ?? 0) + (float) ($data['damage_others_insured'] ?? 0));

        // The description is optional in the form, but the column does not allow null.
        $data['description'] ??= '';

        return $data;
    }

    protected function duplicating(Model $replica): void
    {
        // The repair was of the damage that is copied.
        $replica->fill(['repair' => null, 'repaired_by' => null, 'repaired_on' => null]);
    }

    protected function saved(Model $record): void
    {
        if (in_array(AccidentSituation::VehicleNotRollable->value, (array) $record->getAttribute('situation'), true)) {
            $this->vehicle()->update(['status' => VehicleStatus::NotRollable->value]);
        }
    }

    protected function title(): string
    {
        return __('Accidents & damage');
    }

    protected function singularTitle(): string
    {
        return __('Accident or damage');
    }

    protected function description(): string
    {
        return __('Here you can add accidents and damages. You can add all costs of damage on you, your objects, your occupants and the vehicle as well as other involved vehicles, peoples, animals and objects.');
    }
}
