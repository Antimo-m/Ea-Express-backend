<?php

namespace App\Models;

use App\Custody;
use App\LogisticsEventType;
use App\OrderStatus;
use App\Support\HasPublicSlug;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Evento dello storico logistico: si scrive una sola volta e non si modifica. */
class LogisticsEvent extends Model
{
    use HasPublicSlug;

    public const ?string UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lo storico logistico non si modifica.'));
        static::deleting(fn () => throw new LogicException('Lo storico logistico non si elimina.'));
    }

    protected function casts(): array
    {
        return ['type' => LogisticsEventType::class, 'status_before' => OrderStatus::class, 'status_after' => OrderStatus::class, 'custody_before' => Custody::class, 'custody_after' => Custody::class];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function previousRider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'previous_rider_id');
    }

    public function custodyRiderBefore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custody_rider_before_id');
    }

    public function custodyRiderAfter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'custody_rider_after_id');
    }
}
