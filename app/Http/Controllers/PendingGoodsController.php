<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\OrderStatus;
use App\Support\GoodsPositions;
use App\Support\PublicReferences;
use App\UserRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Sospesi · Contrassegni: merce ritirata senza pagare il negozio. Sono posizioni del registro della merce, distinte dai
 * Sospesi manuali e fuori dal Bilancio (il denaro è del negozio, non un ricavo né una spesa di EA-Express).
 */
class PendingGoodsController extends Controller
{
    public function index(Request $request, GoodsPositions $positions): View
    {
        $data = $request->validate(['state' => ['nullable', 'in:open,awaiting,to_settle,settled,all'], 'customer_id' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:150']]);
        $state = $data['state'] ?? 'open';
        $customerId = isset($data['customer_id']) ? PublicReferences::ids(['customer_id' => $data['customer_id']])['customer_id'] : null;
        $closed = [OrderStatus::Cancelled->value, OrderStatus::Rejected->value];
        $query = $positions->consignments()->with(['customer:id,slug,name', 'pickupRider:id,slug,name', 'deliveryRider:id,slug,name'])
            ->when($customerId, fn (Builder $q, int $id) => $q->where('customer_id', $id))
            ->when($data['q'] ?? null, fn (Builder $q, string $term) => $q->where(fn (Builder $q) => $q->where('reference', 'like', '%'.$term.'%')->orWhere('store_name', 'like', '%'.$term.'%')->orWhere('recipient_name', 'like', '%'.$term.'%')));
        $due = '(SELECT COALESCE(-SUM(amount_cents), 0) FROM finance_entries WHERE finance_entries.order_id = orders.id AND account = \'store_debt\')';
        $collected = 'EXISTS (SELECT 1 FROM finance_operations o WHERE o.order_id = orders.id AND o.kind = \'goods_collected\' AND NOT EXISTS (SELECT 1 FROM finance_operations r WHERE r.reverses_id = o.id))';
        match ($state) {
            'awaiting' => $query->whereRaw("NOT {$collected}")->whereNotIn('status', $closed),
            'to_settle' => $query->whereRaw("{$due} > 0"),
            'settled' => $query->whereRaw("{$collected}")->whereRaw("{$due} = 0"),
            'all' => null,
            default => $query->where(fn (Builder $q) => $q->whereRaw("{$due} > 0")->orWhere(fn (Builder $q) => $q->whereRaw("NOT {$collected}")->whereNotIn('status', $closed))),
        };
        $orders = $query->latest('orders.picked_up_at')->orderByDesc('orders.id')->paginate(20)->withQueryString();
        // Solo i negozi con posizioni aperte compaiono nel filtro, non tutti i clienti registrati.
        $stores = User::where('role', UserRole::Customer)->whereIn('id', $positions->consignments()->where(fn (Builder $q) => $q->whereRaw("{$due} > 0")->orWhere(fn (Builder $q) => $q->whereRaw("NOT {$collected}")->whereNotIn('status', $closed)))->select('customer_id'))->orderBy('name')->get(['id', 'slug', 'name']);

        return view('pending.goods', ['orders' => $orders, 'state' => $state, 'stores' => $stores, 'totals' => $positions->consignmentTotals($customerId), 'positions' => $positions]);
    }
}
