<?php

namespace App\Support;

use App\Custody;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\SenderType;
use App\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderSelection
{
    public function query(Request $request, string $section, bool $filtered = true): Builder
    {
        $filters = $request->validate(['customer_id' => ['nullable', 'uuid', 'exists:users,slug'], 'rider_id' => ['nullable', 'uuid', 'exists:users,slug'], 'shipping_type' => ['nullable', 'in:regional,external'], 'sender_type' => ['nullable', Rule::enum(SenderType::class)], 'q' => ['nullable', 'string', 'max:100'], 'zone' => ['nullable', 'string', 'max:100'], 'assignment' => ['nullable', 'in:missing'], 'status' => ['nullable', Rule::enum(OrderStatus::class)], 'urgency' => ['nullable', 'in:urgent,standard'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $filters = PublicReferences::ids($filters);
        if (! empty($filters['from']) && ! empty($filters['to']) && $filters['to'] < $filters['from']) {
            throw ValidationException::withMessages(['to' => 'La data finale precede quella iniziale.']);
        }
        // Un ordine chiuso non attende prese in carico: per lo storico del Rider basta il suo indice.
        $query = $section === 'orders.history' && $request->user()->role === UserRole::Rider
            ? Order::query()->where('rider_id', $request->user()->id)->where('status', '!=', OrderStatus::Rejected)
            : Order::visibleTo($request->user());
        if ($section === 'orders.incoming') {
            $query->where('status', OrderStatus::Received);
        } elseif ($section === 'orders.in-progress') {
            $query->whereNotIn('status', [...OrderStatus::closed(), OrderStatus::Received->value]);
        } else {
            $query->whereIn('status', OrderStatus::closed())->where('created_at', '>=', now()->subYear());
        }
        if (! $filtered) {
            return $query;
        }
        if (! empty($filters['q'])) {
            $query->where(fn ($q) => $q->where('store_name', 'like', '%'.$filters['q'].'%')->orWhere('reference', 'like', '%'.$filters['q'].'%')
                ->orWhere(fn ($recipient) => $this->recipientReadable($recipient, $request->user())->where('recipient_name', 'like', '%'.$filters['q'].'%'))->orWhereHas('customer', fn ($account) => $account->where('name', 'like', '%'.$filters['q'].'%')));
        }
        if (! empty($filters['zone'])) {
            $query->where(fn ($zone) => $this->recipientReadable($zone, $request->user()))->where(fn ($zone) => $zone->where('delivery_city', 'like', '%'.$filters['zone'].'%')->orWhere('delivery_zone', 'like', '%'.$filters['zone'].'%'));
        }
        if (! empty($filters['rider_id'])) {
            $query->where(fn ($riders) => $riders->where('rider_id', $filters['rider_id'])->orWhere('pickup_rider_id', $filters['rider_id'])->orWhere('delivery_rider_id', $filters['rider_id']));
        }
        if (! empty($filters['assignment'])) {
            $this->missingAssignment($query);
        }
        foreach (['status', 'customer_id', 'urgency', 'sender_type', 'shipping_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'Europe/Rome')->startOfDay()->utc());
        }
        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['to'], 'Europe/Rome')->endOfDay()->utc());
        }

        return $query;
    }

    /** Ordini a cui manca un incaricato per proseguire: nessun Rider di ritiro, nessun Rider di spedizione dopo il ritiro o pacco da recuperare. */
    private function missingAssignment(Builder $query): void
    {
        $query->where(fn ($missing) => $missing
            ->where(fn ($legacy) => $legacy->whereNull('logistics_version')->whereNull('rider_id'))
            ->orWhere(fn ($pickup) => $pickup->where('custody', Custody::Sender)->whereNull('pickup_rider_id'))
            ->orWhere(fn ($delivery) => $delivery->whereIn('custody', [Custody::Warehouse, Custody::Rider])->whereNull('delivery_rider_id')));
    }

    /** I dati del destinatario non si cercano negli ordini di cui il Rider cura soltanto il ritiro. */
    private function recipientReadable(Builder $query, User $user): Builder
    {
        return $user->role === UserRole::Admin ? $query : $query->where(fn ($readable) => $readable->whereNull('logistics_version')->orWhere('delivery_rider_id', $user->id));
    }
}
