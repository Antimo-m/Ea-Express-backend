<?php

namespace App\Models;

use App\Support\HasPublicSlug;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Operazione del registro della merce. Immutabile: si scrive solo da App\Support\GoodsLedger e si corregge con
 * un'operazione inversa collegata (`reverses_id`), mai modificandola o cancellandola.
 */
class FinanceOperation extends Model
{
    use HasPublicSlug;

    public const Kinds = [
        'fund_assigned' => 'Fondo aziendale consegnato al rider', 'fund_returned' => 'Fondo aziendale restituito in sede',
        'advance_paid' => 'Merce pagata al negozio al ritiro', 'consignment_taken' => 'Merce ritirata in contrassegno',
        'goods_collected' => 'Merce riscossa dal destinatario', 'deposit_received' => 'Versamento ricevuto in sede',
        'rider_reimbursed' => 'Anticipo rimborsato al rider', 'store_paid' => 'Pagamento al negozio',
        'advance_recovered' => 'Anticipo restituito dal negozio', 'reversal' => 'Rettifica di una registrazione',
    ];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'effective_on' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le operazioni del registro della merce non si modificano: registra una rettifica.'));
        static::deleting(fn () => throw new LogicException('Le operazioni del registro della merce non si cancellano.'));
    }

    public function label(): string
    {
        return self::Kinds[$this->kind] ?? $this->kind;
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FinanceEntry::class, 'operation_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }
}
