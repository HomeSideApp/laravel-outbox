<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log de sincronización: una foto por resultado del flusher.
 *
 * Queda fuera de `outbox` a propósito. La cola tiene que ser chica y el log es
 * observabilidad: se recorta por fila, se poda por TTL y se puede apagar del
 * todo. Guardado por hasTable para que la migración pueda correr dos veces sin
 * romper en sqlite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outbox_sync_log')) {
            return;
        }

        Schema::create('outbox_sync_log', function (Blueprint $table): void {
            $table->id();
            $table->string('channel');
            $table->string('op');
            $table->string('path');
            $table->string('entity')->nullable();
            $table->string('entity_id')->nullable();
            $table->string('idempotency_key')->index();
            $table->string('outcome');
            $table->text('response_snapshot')->nullable();
            $table->text('payload_snapshot')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('created_at');
            $table->index(['channel', 'created_at']);
            $table->index('outcome');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_sync_log');
    }
};
