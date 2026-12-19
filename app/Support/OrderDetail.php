<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use App\UserRole;
use Illuminate\View\View;

class OrderDetail
{
    public function view(Order $order): View
    {
        /** @var User $user */
        $user = auth()->user();
        $admin = $user->role === UserRole::Admin;
        $readable = $order->recipientVisibleTo($user);
        $order->loadExists('messages');
        $data = [
            'receipt' => $order->receiptData(), 'goodsPosition' => app(GoodsPositions::class)->forOrder($order), 'progress' => app(LogisticsProgress::class)->forStaff($order, $user),
            'recipientRisk' => $readable ? app(RecipientRisk::class)->forOrders(collect([$order]))[$order->id] ?? ['count' => 0, 'last_at' => null] : null,
            'riders' => $admin ? app(OperationalAssignees::class)->query($user)->orderBy('name')->orderBy('id')->get(['id', 'slug', 'name']) : collect(),
            'transitions' => collect($order->allowedTransitions())->reject(fn (OrderStatus $status): bool => $status === OrderStatus::Cancelled && ! $admin)->values()->all(),
            'logisticsEvents' => $admin && $order->usesLogistics() ? $order->logisticsEvents()->with(['actor:id,slug,name', 'rider:id,slug,name', 'previousRider:id,slug,name', 'custodyRiderBefore:id,slug,name', 'custodyRiderAfter:id,slug,name'])->orderBy('id')->limit(200)->get() : collect(),
            'orderReturn' => $admin && $order->usesLogistics() ? $order->orderReturn()->with('rider:id,slug,name')->first() : null,
            // Le note possono citare il destinatario: il Rider di solo ritiro vede i passaggi, non i testi.
            'events' => $order->events()->whereNull('delay_action')->with('user')->oldest()->orderBy('id')->paginate(30, ['*'], 'events_page')
                ->through(fn ($event) => $readable ? $event : $event->setAttribute('note', null)->setAttribute('public_note', null)),
            'order' => $order->load(['customer:id,slug,name', 'creator:id,slug,name', 'rider', 'pickupRider:id,slug,name,closed_at', 'deliveryRider:id,slug,name,closed_at', 'custodyRider:id,slug,name,closed_at', 'priceProposals' => fn ($q) => $q->with(['proposer', 'responder'])->latest()]),
        ];
        RecipientPrivacy::apply($order, $user);

        return view('orders.show', $data);
    }
}
