<?php

namespace App\Http\Controllers\Api;

use App\GoodsPayment;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Support\GoodsPositions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Portale · Pagamenti merce: le spedizioni del negozio con pagamento alla consegna e il denaro che EA-Express deve
 * ancora restituirgli. Solo ordini del cliente autenticato; mai casse dei rider, fondi o dati interni.
 */
class CustomerGoodsController extends Controller
{
    /** Stati in parole semplici, con il motivo per cui la somma non è ancora arrivata. */
    private const Labels = [
        'awaiting_pickup' => ['In attesa del ritiro', 'Il rider non ha ancora ritirato il pacco.'],
        'awaiting_delivery' => ['In attesa di consegna', 'Il pacco non è ancora stato consegnato al destinatario.'],
        'awaiting_registration' => ['Consegnato, pagamento in registrazione', 'Il pacco è consegnato: EA-Express sta registrando il pagamento del destinatario.'],
        'to_settle' => ['Pagamento ricevuto, da restituirti', 'Il destinatario ha pagato: EA-Express ti restituirà la somma.'],
        'partially_settled' => ['Restituito in parte', 'EA-Express ti ha già restituito una parte della somma.'],
        'settled' => ['Pagato', 'La somma ti è stata restituita.'],
        'advance_open' => ['Pagato al ritiro', 'Il rider ti ha pagato la merce al momento del ritiro.'],
        'advance_recovered' => ['Pagato al ritiro', 'Il rider ti ha pagato la merce al momento del ritiro.'],
        'advance_to_recover' => ['Merce non consegnata', 'Il pacco non è stato consegnato: EA-Express ti contatterà per la restituzione della merce e dell’anticipo.'],
        'returned' => ['Merce restituita', 'Il pacco è tornato a te: nessuna somma da ricevere.'],
        'cancelled' => ['Annullato', 'La spedizione è stata annullata prima del ritiro.'],
    ];

    public function index(Request $request, GoodsPositions $positions): JsonResponse
    {
        $customer = $request->user('customer');
        $orders = Order::where('customer_id', $customer->id)->where('goods_payment', GoodsPayment::CashOnDelivery->value)->whereNotNull('goods_pickup_mode')
            ->latest('picked_up_at')->orderByDesc('id')->paginate(12);
        $rows = $orders->getCollection()->map(function (Order $order) use ($positions): array {
            $position = $positions->forOrder($order);
            [$label, $reason] = self::Labels[$position['state']];

            return [
                'slug' => $order->slug, 'reference' => $order->reference, 'recipient_name' => $order->recipient_name,
                'goods_cents' => $position['goods_cents'], 'state' => $position['state'], 'state_label' => $label, 'reason' => $reason,
                'paid_at_pickup' => $position['mode']?->isAdvance() ?? false,
                'delivered_at' => $order->delivered_at?->toIso8601String(), 'collected' => $position['collected_cents'] > 0,
                'due_cents' => $position['store_due_cents'], 'returned_cents' => $position['store_paid_cents'],
                'settled_at' => $position['store_paid_at']?->toIso8601String(),
            ];
        })->values();

        return response()->json(['data' => $rows, 'totals' => $positions->consignmentTotals($customer->id), 'meta' => ['current_page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'total' => $orders->total()]]);
    }
}
