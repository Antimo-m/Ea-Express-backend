<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pacco di un ordine annullato dopo il ritiro: resta tracciato finché non viene restituito al mittente.
 * Nessun importo: le regole economiche delle restituzioni non fanno parte di questo flusso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_returns', function (Blueprint $table): void {
            $table->id();
            $table->uuid('slug')->unique();
            $table->foreignId('order_id')->unique()->constrained()->restrictOnDelete();
            $table->string('cause', 20);
            $table->string('state', 20)->default('pending');
            $table->string('reason', 500);
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('rider_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['state', 'created_at']);
            $table->index(['rider_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_returns');
    }
};
