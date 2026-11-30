<?php

namespace Database\Factories;

use App\Custody;
use App\Models\Order;
use App\Models\User;
use App\OrderStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'slug' => (string) Str::uuid(), 'reference' => 'EA-'.Str::ulid(), 'tracking_token' => Str::random(64), 'created_by' => User::factory(), 'store_name' => fake()->company(), 'recipient_name' => fake()->name(), 'recipient_phone' => '+39 3331234567', 'pickup_address' => 'Via Test Partenza 10', 'pickup_city' => 'Napoli', 'delivery_address' => 'Via Test Arrivo 20', 'delivery_city' => 'Caserta', 'pickup_date' => now()->addDay()->toDateString(), 'pickup_from' => '09:00', 'pickup_to' => '12:00', 'parcel_count' => 1, 'category' => 'clothing', 'urgency' => 'standard', 'status' => OrderStatus::Received];
    }

    /** Ordine del flusso con Rider di ritiro e Rider di spedizione, con tariffa già concordata. */
    public function logistics(): static
    {
        return $this->state(fn (): array => ['logistics_version' => Order::LogisticsVersion, 'custody' => Custody::Sender, 'pricing_version' => 1, 'quoted_price_cents' => 500, 'price_cents' => 500, 'price_state' => 'agreed']);
    }

    public function acceptedBy(User $pickup, ?User $delivery = null): static
    {
        return $this->logistics()->state(fn (): array => ['status' => OrderStatus::Accepted, 'rider_id' => $pickup->id, 'pickup_rider_id' => $pickup->id, 'delivery_rider_id' => $delivery?->id, 'assigned_at' => now()]);
    }

    public function pickedUpBy(User $pickup, ?User $delivery = null): static
    {
        return $this->acceptedBy($pickup, $delivery)->state(fn (): array => ['status' => OrderStatus::PickedUp, 'custody' => Custody::Rider, 'custody_rider_id' => $pickup->id, 'picked_up_at' => now()]);
    }

    public function inWarehouse(User $pickup, ?User $delivery = null): static
    {
        return $this->pickedUpBy($pickup, $delivery)->state(fn (): array => ['custody' => Custody::Warehouse, 'custody_rider_id' => null, 'rider_id' => null, 'warehoused_at' => now()]);
    }

    public function inTransitWith(User $pickup, User $delivery): static
    {
        return $this->pickedUpBy($pickup, $delivery)->state(fn (): array => ['status' => OrderStatus::InTransit, 'custody_rider_id' => $delivery->id, 'rider_id' => $delivery->id, 'dispatched_at' => now(), 'tracking_started_at' => now()]);
    }
}
