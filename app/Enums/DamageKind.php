<?php

declare(strict_types=1);

namespace App\Enums;

use App\Contracts\HasIcon;
use App\Contracts\HasLabel;

enum DamageKind: string implements HasIcon, HasLabel
{
    case Collision = 'collision';
    case Glass = 'glass';
    case Parking = 'parking';
    case Vandalism = 'vandalism';
    case Weather = 'weather';
    case Animal = 'animal';
    case Other = 'other';

    /** One or several sides were involved, one of which can be guilty. */
    public const WITH_SIDES = [self::Collision, self::Parking, self::Other];

    /** Others can have damage as well. */
    public const WITH_OTHERS = [...self::WITH_SIDES, self::Animal];

    public function getLabel(): string
    {
        return match ($this) {
            self::Collision => __('Collision'),
            self::Glass => __('Glass damage'),
            self::Parking => __('Parking damage'),
            self::Vandalism => __('Vandalism or burglary'),
            self::Weather => __('Storm or hail'),
            self::Animal => __('Collision with an animal'),
            self::Other => __('Other'),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Collision => 'fa7-solid:car-burst',
            self::Glass => 'mdi:car-windshield-outline',
            self::Parking => 'mdi:parking',
            self::Vandalism => 'mdi:lock-open-alert',
            self::Weather => 'mdi:weather-pouring',
            self::Animal => 'tabler:deer',
            self::Other => 'mdi:help-circle-outline',
        };
    }

    public function hasSides(): bool
    {
        return in_array($this, self::WITH_SIDES, true);
    }

    public function hasOthers(): bool
    {
        return in_array($this, self::WITH_OTHERS, true);
    }
}
