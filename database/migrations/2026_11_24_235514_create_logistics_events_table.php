<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storico logistico interno: assegnazioni e custodia del pacco. Non alimenta la cronologia pubblica dell'ordine
 * (order_events) né i conteggi dei passaggi; le righe non vengono mai aggiornate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('logistics_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('slug')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('type', 40);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('previous_rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status_before', 30)->nullable();
            $table->string('status_after', 30)->nullable();
            $table->string('custody_before', 20)->nullable();
            $table->string('custody_after', 20)->nullable();
            $table->foreignId('custody_rider_before_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('custody_rider_after_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['order_id', 'id'], 'logistics_events_order_index');
            $table->index(['rider_id', 'type', 'created_at'], 'logistics_events_rider_index');
            $table->index(['type', 'created_at'], 'logistics_events_type_index');
        });
        // Storico delle operazioni di un Rider: ritiri e consegne si leggono senza scorrere gli eventi di tutti.
        Schema::table('order_events', function (Blueprint $table): void {
            $table->index(['rider_id', 'status', 'created_at'], 'order_events_rider_history_index');
        });
    }

    public function down(): void
    {
        // MySQL richiede sempre un indice per la chiave esterna su rider_id.
        if (! Schema::hasIndex('order_events', 'order_events_rider_id_foreign') && Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::table('order_events', function (Blueprint $table): void {
                $table->index('rider_id', 'order_events_rider_id_foreign');
            });
        }
        Schema::table('order_events', function (Blueprint $table): void {
            $table->dropIndex('order_events_rider_history_index');
        });
        Schema::dropIfExists('logistics_events');
    }
};
