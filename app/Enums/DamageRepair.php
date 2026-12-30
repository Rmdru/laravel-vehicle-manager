<?php

declare(strict_types=1);

namespace App\Enums;

use App\Contracts\HasIcon;
use App\Contracts\HasLabel;

enum DamageRepair: string implements HasIcon, HasLabel
{
    case Repaired = 'repaired';
    case Replaced = 'replaced';
    case NotRepaired = 'not_repaired';

    /** The damage was dealt with: by someone, on a date. */
    public const DONE = [self::Repaired, self::Replaced];

    public function getLabel(): string
    {
        return match ($this) {
            self::Repaired => __('Repaired'),
            self::Replaced => __('Replaced'),
            self::NotRepaired => __('Not repaired'),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::Repaired => 'mdi:hammer-wrench',
            self::Replaced => 'mdi:reload',
            self::NotRepaired => 'ic:round-close',
        };
    }

    public function isDone(): bool
    {
        return in_array($this, self::DONE, true);
    }
}
