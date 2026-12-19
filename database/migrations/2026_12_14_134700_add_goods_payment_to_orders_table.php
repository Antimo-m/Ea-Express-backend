<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pagamento della merce (già pagata o alla consegna) e pagatore della spedizione.
 *
 * Solo colonne facoltative: gli ordini esistenti restano NULL e mantengono etichetta e riepiloghi storici.
 * L'importo da riscuotere per la merce è distinto dal valore dichiarato e viene confermato dall'admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('goods_payment', 16)->nullable();
            $table->unsignedBigInteger('cod_amount_cents')->nullable();
            $table->timestamp('cod_confirmed_at')->nullable();
            $table->foreignId('cod_confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('shipping_payer', 16)->nullable();
        });
    }

    public function down(): void
    {
        // Con ordini già creati in questa modalità si perderebbe l'importo da riscuotere: il rollback si ferma.
        if (DB::table('orders')->whereNotNull('goods_payment')->exists()) {
            throw new RuntimeException('Esistono ordini con il pagamento della merce: rollback non consentito.');
        }
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropForeign(['cod_confirmed_by']);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn(['goods_payment', 'cod_amount_cents', 'cod_confirmed_at', 'cod_confirmed_by', 'shipping_payer']);
        });
    }
};
