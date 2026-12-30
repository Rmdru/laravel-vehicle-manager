<?php

declare(strict_types=1);

namespace App\Tables;

use App\Enums\AccidentSituation;
use App\Enums\AccidentType;
use App\Enums\DamageKind;
use App\Enums\DamageRepair;
use App\Models\Accident;
use App\Support\Html;
use Illuminate\Support\HtmlString;
use TranquilTools\TableBuilder\TableBuilder;

class AccidentsTable extends VehicleRecordTable
{
    protected string $model = Accident::class;

    protected string $dateColumn = 'datetime';

    public function configure(TableBuilder $table): void
    {
        $table
            ->defaultSort('-datetime')
            ->withGlobalSearch(columns: ['location', 'description', 'repaired_by'])
            ->column('datetime', __('Date and time'), sortable: true, as: fn ($value, Accident $accident) => $this->text($this->date($accident->datetime, 'DD-MM-YYYY HH:mm')))
            ->column('kind', __('Kind of damage'), sortable: true, as: fn ($value, Accident $accident) => $this->enumBadge(DamageKind::class, $accident->kind?->value))
            ->column('location', __('Location'), sortable: true, as: fn ($value) => $this->text($value))
            ->column('type', __('Type'), sortable: true, as: fn ($value) => $this->enumBadge(AccidentType::class, $value))
            ->column('situation', __('Situation'), as: fn ($value, Accident $accident) => $this->enumBadge(AccidentSituation::class, $accident->situation))
            ->column('repair', __('Repair of the damage'), sortable: true, as: fn ($value, Accident $accident) => new HtmlString($accident->repair ? Html::badge((string) $accident->repairLabel(), icon: $accident->repair->getIcon()) : ''))
            ->column('total_price', __('Total price'), sortable: true, as: fn ($value) => $this->amount($this->money($value)))
            ->paginate(25);

        $this->enumFilter($table, 'kind', __('Kind of damage'), DamageKind::class);
        $this->enumFilter($table, 'repair', __('Repair of the damage'), DamageRepair::class);
        $this->enumFilter($table, 'type', __('Type'), AccidentType::class);
        $this->enumFilter($table, 'situation', __('Situation'), AccidentSituation::class, json: true);
        $this->booleanFilter($table, 'guilty', __('Guilty'));
    }
}
