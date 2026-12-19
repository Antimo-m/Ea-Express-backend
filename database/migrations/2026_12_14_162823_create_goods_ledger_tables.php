<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro della merce: anticipi, contrassegni, fondi dei rider, riscossioni, versamenti, rimborsi e pagamenti ai negozi.
 *
 * Separato da `payment_entries` (tariffe) e dai Sospesi: il denaro dei negozi e il capitale anticipato non sono ricavi e non
 * entrano nel Bilancio. Operazioni e righe non si modificano né si cancellano: una correzione è una nuova operazione inversa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('slug')->unique();
            $table->string('kind', 40);
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('amount_cents');
            $table->string('money_source', 16)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('registered_by')->constrained('users')->restrictOnDelete();
            $table->string('operation_key', 150)->unique();
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('finance_operations')->restrictOnDelete();
            $table->date('effective_on');
            $table->timestamps();
            $table->index(['order_id', 'kind']);
            $table->index(['rider_id', 'created_at']);
            $table->index(['customer_id', 'created_at']);
        });
        Schema::create('finance_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('operation_id')->constrained('finance_operations')->restrictOnDelete();
            $table->string('account', 16);
            $table->foreignId('holder_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->timestamp('created_at')->nullable();
            $table->index(['account', 'holder_id']);
            $table->index(['account', 'order_id']);
            $table->index(['account', 'customer_id']);
            $table->index(['account', 'rider_id']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('goods_pickup_mode', 24)->nullable();
        });
    }

    public function down(): void
    {
        // Con movimenti registrati si perderebbe la traccia del denaro di negozi e rider: il rollback si ferma.
        if (DB::table('finance_operations')->exists()) {
            throw new RuntimeException('Il registro della merce contiene movimenti: rollback non consentito.');
        }
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('goods_pickup_mode'));
        Schema::dropIfExists('finance_entries');
        Schema::dropIfExists('finance_operations');
    }
};
