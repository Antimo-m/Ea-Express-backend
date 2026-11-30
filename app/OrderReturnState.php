<?php

namespace App;

enum OrderReturnState: string
{
    case Pending = 'pending';
    case Assigned = 'assigned';
    case Collected = 'collected';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Da assegnare', self::Assigned => 'Da prendere in carico', self::Collected => 'In restituzione', self::Completed => 'Restituito',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'danger', self::Assigned => 'orange', self::Collected => 'teal', self::Completed => 'green',
        };
    }
}
