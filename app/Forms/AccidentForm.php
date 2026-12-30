<?php

declare(strict_types=1);

namespace App\Forms;

use App\Enums\AccidentAttributeType;
use App\Enums\AccidentSituation;
use App\Enums\AccidentType;
use App\Enums\DamageKind;
use App\Enums\DamageRepair;
use App\Forms\Fields\Heading;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use TranquilTools\FormBuilder\Fields\Checkbox;
use TranquilTools\FormBuilder\Fields\Radio;
use TranquilTools\FormBuilder\Fields\Repeater;
use TranquilTools\FormBuilder\Fields\Select;
use TranquilTools\FormBuilder\Fields\Submit;
use TranquilTools\FormBuilder\Fields\Text;
use TranquilTools\FormBuilder\Fields\Textarea;

class AccidentForm extends VehicleRecordForm
{
    public function fields(): array
    {
        $types = $this->enumOptions(AccidentType::class);
        $withSides = array_column(DamageKind::WITH_SIDES, 'value');
        $withOthers = array_column(DamageKind::WITH_OTHERS, 'value');
        $repaired = array_column(DamageRepair::DONE, 'value');

        return [
            Select::make('kind')
                ->label(__('Kind of damage'))
                ->options($this->iconEnumOptions(DamageKind::class))
                ->required()
                ->help(__('A chip or crack in the windshield, by a stone for instance, is glass damage.'))
                ->rules([Rule::enum(DamageKind::class)]),
            Heading::make(__('You, your vehicle, your passengers and your objects')),
            Radio::make('type')
                ->inline()
                ->label(__('Type'))
                ->options($types)
                ->rules(['nullable', 'required_if:kind,'.implode(',', $withSides), Rule::in(array_keys($types))])
                ->if($this->among('kind', $withSides)),
            $this->dateTime('datetime', __('Date and time'), required: true)
                ->default(now()->format('Y-m-d H:i')),
            Text::make('location')
                ->label(__('Location'))
                ->rules(['nullable', 'string'])
                ->maxLength(255),
            Textarea::make('description')
                ->label(__('Description'))
                ->rules(['nullable', 'string']),
            Checkbox::make('guilty')
                ->label(__('Guilty'))
                ->rules(['boolean'])
                ->if($this->among('kind', $withSides)),
            $this->choices('situation', __('Situation'), AccidentSituation::class)
                ->help(__('Select all that apply')),
            $this->money('damage_own', __('Own damage'))
                ->help(__('This includes all damage: damage to the vehicle, damage to objects in the vehicle and costs of the injury of occupants.')),
            $this->money('damage_own_insured', __('Own damage insured'))
                ->help(__('This includes the amount that the insurance has reimbursed to you for your damage.').' '.__('Fully reimbursed: fill in the same amount as the damage. With a deductible, that is the difference.')),
            $this->money('damage_others', __('Damage to others'))
                ->help(__('This includes all damage: damage to other vehicles or objects and costs of the injury of involved people.'))
                ->if($this->among('kind', $withOthers)),
            $this->money('damage_others_insured', __('Insured damage to others'))
                ->help(__('This includes the amount that the insurance has reimbursed to you for the damage of the others.'))
                ->if($this->among('kind', $withOthers)),

            Heading::make(__('Repair of the damage')),
            $this->choice('repair', __('What was done'), $this->iconEnumOptions(DamageRepair::class)),
            Text::make('repaired_by')
                ->label(__('Repaired by'))
                ->rules(['nullable', 'string'])
                ->maxLength(255)
                ->if($this->among('repair', $repaired)),
            $this->date('repaired_on', __('Repaired on'), notInFuture: true)
                ->rules([$this->notBeforeTheDamage()])
                ->if($this->among('repair', $repaired)),

            Heading::make(__('Other involved attributes, vehicles, people, witness, animals and objects')),
            Repeater::make('attributes')
                ->addActionLabel(__('Add'))
                ->fields([
                    Text::make('attribute_name')
                        ->label(__('Name'))
                        ->rules(['nullable', 'string', 'max:255']),
                    $this->choice('attribute_type', __('Type'), $this->enumOptions(AccidentAttributeType::class)),
                    Checkbox::make('attribute_guilty')->label(__('Guilty')),
                    Checkbox::make('attribute_witness')->label(__('Witness')),
                    $this->choices('attribute_situation', __('Situation'), AccidentSituation::class)
                        ->help(__('Select all that apply')),
                    Textarea::make('attribute_description')
                        ->label(__('Description'))
                        ->rules(['nullable', 'string']),
                ])
                ->rules(['nullable']),

            Submit::make()->label(__('Save')),
        ];
    }

    /**
     * The condition of a field that only applies to some values of another.
     *
     * @param  list<string>  $values
     */
    private function among(string $field, array $values): string
    {
        return "['".implode("', '", $values)."'].includes({$field})";
    }

    /**
     * Repaired the day of the damage at the earliest: the damage has a time, the repair has not.
     * Not a closure: Inertia would call it when the form is rendered.
     */
    private function notBeforeTheDamage(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                $damage = rescue(fn () => Carbon::parse(request()->input('datetime')), report: false);
                $repaired = rescue(fn () => Carbon::parse($value)->endOfDay(), report: false);

                if ($damage !== null && $repaired !== null && $repaired->lt($damage)) {
                    $fail(__('The damage cannot be repaired before it occurred.'));
                }
            }
        };
    }
}
