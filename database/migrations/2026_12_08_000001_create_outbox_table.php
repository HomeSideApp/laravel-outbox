<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabla única de la cola.
 *
 * La forma es la de la app: payload y errores en texto, fechas ISO-8601 como
 * string, idempotency_key indexada y `state` indexado junto al id porque el
 * flusher siempre busca pendientes en orden de inserción.
 *
 * La migración es aditiva a propósito: instalaciones previas del paquete o una
 * app que adopta la tabla después no deben quedar sin la columna `sender` ni sin
 * los índices. En sqlite un CREATE INDEX repetido falla, así que cada índice se
 * comprueba antes de crearlo.
 *
 * `base_version` es la versión del recurso que el cliente editó (típicamente el
 * `updated_at` del servidor): viaja con el push para que el servidor pueda
 * stale-chequear sin que el llamador la pase de nuevo. Es nullable porque no
 * todas las entidades tienen versión. Instalaciones viejas la reciben desde la
 * migración aditiva `2026_12_08_000002`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outbox')) {
            Schema::create('outbox', function (Blueprint $table): void {
                $table->id();
                $table->string('op');
                $table->string('path');
                $table->text('payload')->nullable();
                $table->string('idempotency_key')->index();
                $table->string('entity')->nullable();
                $table->string('entity_id')->nullable();
                $table->string('base_version')->nullable();
                $table->string('sender')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->string('state')->default('pending');
                $table->string('created_at');
                $table->string('sent_at')->nullable();
                $table->index(['entity', 'entity_id']);
                $table->index(['state', 'id']);
            });

            return;
        }

        if (! Schema::hasColumn('outbox', 'sender')) {
            Schema::table('outbox', function (Blueprint $table): void {
                $table->string('sender')->nullable();
            });
        }

        $indexes = array_map(
            fn (array $index): string => (string) $index['name'],
            Schema::getIndexes('outbox'),
        );

        if (! in_array('outbox_idempotency_key_index', $indexes, true)) {
            Schema::table('outbox', function (Blueprint $table): void {
                $table->index('idempotency_key');
            });
        }

        if (! in_array('outbox_entity_entity_id_index', $indexes, true)) {
            Schema::table('outbox', function (Blueprint $table): void {
                $table->index(['entity', 'entity_id']);
            });
        }

        if (! in_array('outbox_state_id_index', $indexes, true)) {
            Schema::table('outbox', function (Blueprint $table): void {
                $table->index(['state', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
