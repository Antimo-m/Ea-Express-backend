<?php

namespace App\Http\Resources;

use App\OrderStatus;
use App\Support\OrderContent;
use App\Support\OrderProgress;
use App\Support\ShippingQuote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class CustomerOrderResource extends JsonResource
{
    /** @return array{price_label: string, price_tone: string, agreed_price_cents: int|null} */
    private function priceStatus(): array
    {
        $status = $this->resource->customerPriceStatus();

        return ['price_label' => $status['label'], 'price_tone' => $status['tone'], 'agreed_price_cents' => $status['agreed_price_cents']];
    }

    public function toArray(Request $request): array
    {
        return [
            'shipping_type' => $this->shipping_type, 'delivery_region' => $this->delivery_region, 'delivery_province' => $this->delivery_province, 'weight_kg' => $this->weight_kg, 'max_dimension_cm' => $this->max_dimension_cm, 'carrier_tracking' => $this->carrier_tracking, 'carrier_status' => $this->carrier_status, 'estimated_delivery_from' => $this->estimated_delivery_from?->toDateString(), 'estimated_delivery_to' => $this->estimated_delivery_to?->toDateString(),
            'display_name' => $this->resource->displayName(), 'slug' => $this->slug, 'reference' => $this->reference, 'status' => $this->status->value, 'status_label' => $this->status->label(), 'version' => $this->version,
            'store_name' => $this->store_name, 'sender_type' => $this->sender_type, 'business_type' => $this->business_type, 'business_description' => $this->business_description, 'parcel_value_cents' => $this->parcel_value_cents,
            'recipient_name' => $this->recipient_name, 'recipient_phone' => $this->recipient_phone,
            'pickup_address' => $this->pickup_address, 'pickup_city' => $this->pickup_city, 'delivery_address' => $this->delivery_address, 'delivery_city' => $this->delivery_city,
            'pickup_date' => $this->pickup_date->toDateString(), 'pickup_from' => substr($this->pickup_from, 0, 5), 'pickup_to' => substr($this->pickup_to, 0, 5),
            'pickup_street_number' => $this->pickup_street_number, 'pickup_postal_code' => $this->pickup_postal_code, 'delivery_street_number' => $this->delivery_street_number, 'delivery_postal_code' => $this->delivery_postal_code,
            'package_type' => $this->package_type, 'package_description' => $this->package_description,
            ...$this->priceStatus(),
            'pricing_version' => $this->pricing_version, 'quoted_price_cents' => $this->quoted_price_cents, 'price_state' => $this->price_state, 'rate_snapshot' => ShippingQuote::customerData($this->rate_snapshot),
            'price_proposals' => $this->whenLoaded('priceProposals', fn () => $this->priceProposals->map(fn ($p) => ['slug' => $p->slug, 'price_cents' => $p->price_cents, 'previous_price_cents' => $p->previous_price_cents, 'reason' => $p->reason, 'state' => $p->state, 'created_at' => $p->created_at->toIso8601String(), 'responded_at' => $p->responded_at?->toIso8601String()])),
            'delivery_window' => $this->delivery_window, 'parcel_count' => $this->parcel_count, 'packages' => $this->packages, 'category' => $this->category, 'content_description' => $this->content_description, 'category_label' => OrderContent::label($this->category, $this->content_description), 'urgency' => $this->urgency, 'customer_notes' => $this->customer_notes,
            // Per i nuovi ordini il totale è quanto paga il destinatario alla consegna, mai valore dichiarato più tariffa.
            'delivery_zone' => $this->delivery_zone, 'total_cents' => $this->resource->recipientCharge()['total_cents'] ?? $this->resource->totalCents(),
            'goods_payment' => $this->goods_payment?->value, 'cod_amount_cents' => $this->cod_amount_cents, 'shipping_payer' => $this->shipping_payer?->value,
            'recipient_charge' => $this->resource->recipientCharge(),
            'can_print' => $this->resource->customerCanPrintLabel(),
            'receipt' => $this->resource->receiptData(),
            'price_cents' => $this->price_cents, 'tracking_active' => $this->tracking_started_at !== null, 'estimated_at' => in_array($this->status->value, OrderStatus::closed(), true) ? null : $this->estimated_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(), 'created_at' => $this->created_at->toIso8601String(),
            'messages_count' => $this->whenCounted('messages'), 'unread_messages_count' => $this->whenCounted('unread_messages', default: fn () => $this->whenHas('unread_count', fn ($count) => (int) $count)),
            'messages_closed' => ! $this->resource->acceptsMessages(),
            'messages_close_at' => $this->resource->acceptsMessages() ? $this->resource->conversationClosesAt()?->toIso8601String() : null,
            'last_message' => $this->whenLoaded('latestMessage', fn () => $this->latestMessage ? ['body' => Str::limit($this->latestMessage->body, 140), 'sender' => $this->latestMessage->user_id ? 'team' : 'customer', 'created_at' => $this->latestMessage->created_at->toIso8601String()] : null),
            'can_edit' => $this->resource->customerEditable(), 'can_cancel' => $this->resource->customerEditable(),
            'rider' => $this->whenLoaded('rider', fn () => ($rider = $this->resource->customerRider()) ? ['slug' => $rider->slug, 'name' => $rider->name] : null),
            'progress' => $this->whenLoaded('events', fn () => app(OrderProgress::class)->forCustomer($this->resource)),
            'events' => $this->whenLoaded('events', fn () => $this->events->whereNull('delay_action')->values()->map(fn ($event) => ['slug' => $event->slug, 'status' => $event->status->value, 'label' => $event->label(), 'schedule_change' => $event->schedule_change, 'message' => $event->public_note, 'created_at' => $event->created_at->toIso8601String()])),
        ];
    }
}
