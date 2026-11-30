<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flusso logistico con Rider di ritiro e Rider di spedizione distinti.
 *
 * Solo colonne facoltative: gli ordini esistenti restano con logistics_version NULL e continuano con il flusso
 * precedente, senza aggiornamenti retroattivi. `rider_id` resta chi può operare adesso sull'ordine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedTinyInteger('logistics_version')->nullable();
            $table->foreignId('pickup_rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('delivery_rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('custody', 20)->nullable();
            $table->foreignId('custody_rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('warehoused_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->index(['custody', 'status', 'warehoused_at'], 'orders_custody_index');
            $table->index(['delivery_rider_id', 'custody', 'status'], 'orders_delivery_rider_index');
            $table->index(['pickup_rider_id', 'custody', 'status'], 'orders_pickup_rider_index');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['pickup_rider_id']);
            $table->dropForeign(['delivery_rider_id']);
            $table->dropForeign(['custody_rider_id']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_custody_index');
            $table->dropIndex('orders_delivery_rider_index');
            $table->dropIndex('orders_pickup_rider_index');
            $table->dropColumn(['logistics_version', 'pickup_rider_id', 'delivery_rider_id', 'custody', 'custody_rider_id', 'picked_up_at', 'warehoused_at', 'dispatched_at']);
        });
    }
};
