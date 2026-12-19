<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Riga del registro della merce: importo con segno (positivo in dare). Immutabile come la sua operazione. */
class FinanceEntry extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le righe del registro della merce non si modificano.'));
        static::deleting(fn () => throw new LogicException('Le righe del registro della merce non si cancellano.'));
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(FinanceOperation::class, 'operation_id');
    }
}
