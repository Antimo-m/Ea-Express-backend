<?php

namespace App\Models;

use App\OrderReturnState;
use App\Support\HasPublicSlug;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'cause', 'reason', 'requested_by'])]
class OrderReturn extends Model
{
    use HasPublicSlug;

    public const array Causes = ['store' => 'Annullato dal negozio', 'recipient' => 'Annullato dal destinatario', 'other' => 'Altro motivo'];

    protected $attributes = ['state' => 'pending', 'version' => 1];

    protected function casts(): array
    {
        return ['state' => OrderReturnState::class, 'assigned_at' => 'datetime', 'collected_at' => 'datetime', 'completed_at' => 'datetime', 'version' => 'integer'];
    }

    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('state', '!=', OrderReturnState::Completed);
    }

    public function causeLabel(): string
    {
        return self::Causes[$this->cause] ?? self::Causes['other'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rider_id');
    }
}
