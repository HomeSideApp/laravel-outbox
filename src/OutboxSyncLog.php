<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Foto de lo que el flusher decidió por una entrada, escrita antes de aplicarla.
 *
 * Es observabilidad barata y transport-agnóstica: el outcome es el mismo
 * concepto de `EntryOutcome` y no se guarda código HTTP ni contrato de servidor.
 * La tabla vive fuera de `outbox`, se recorta por fila (`max_bytes`), se poda por
 * TTL y se puede apagar desde configuración. El log no participa del estado de la
 * cola: el reporte del flush no cambia por tenerlo prendido o apagado.
 *
 * Los snapshots son texto para mirar, no para volver a decodificar; si se
 * recortan, el JSON queda inválido a propósito. El corte es por bytes
 * (`substr`) sobre el JSON ya codificado, así el cap es el mismo en cualquier
 * encoding de columna y no depende de `mbstring`.
 */
class OutboxSyncLog extends Model
{
    protected $table = 'outbox_sync_log';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'channel',
        'op',
        'path',
        'entity',
        'entity_id',
        'idempotency_key',
        'outcome',
        'response_snapshot',
        'payload_snapshot',
        'error',
        'attempts',
        'created_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'attempts' => 'integer',
    ];

    /**
     * Escribe la fila de log de un resultado, recortando los snapshots.
     *
     * `attempts` es el número de intento al que pertenece el resultado (1-based):
     * la fila de `outbox` todavía no sumó el intento cuando el flusher registra
     * un rechazo o un retry_later.
     *
     * @param  array<string, mixed>  $response
     */
    public static function record(
        OutboxEntry $entry,
        string $outcome,
        array $response = [],
        ?string $error = null,
    ): self {
        $maxBytes = (int) config('outbox.sync_log.max_bytes', 10240);
        $channel = $entry->sender;

        return static::query()->create([
            'channel' => $channel === null || $channel === '' ? 'sync' : (string) $channel,
            'op' => (string) $entry->op,
            'path' => (string) $entry->path,
            'entity' => $entry->entity,
            'entity_id' => $entry->entity_id,
            'idempotency_key' => (string) $entry->idempotency_key,
            'outcome' => $outcome,
            'response_snapshot' => self::truncate(json_encode($response) ?: '[]', $maxBytes),
            'payload_snapshot' => self::truncate((string) $entry->payload, $maxBytes),
            'error' => $error,
            'attempts' => (int) $entry->attempts + 1,
            'created_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Corta el string ya codificado a `maxBytes` bytes.
     */
    public static function truncate(?string $value, int $maxBytes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($maxBytes < 1) {
            return '';
        }

        return strlen($value) > $maxBytes ? substr($value, 0, $maxBytes) : $value;
    }

    /**
     * Borra las filas más viejas que `ttl_days`, comparando `created_at` como
     * string ISO-8601. Devuelve cuántas borró.
     *
     * Si la tabla todavía no existe (log apagado sin migrar) devuelve 0 en vez
     * de explotar: el host puede programar la poda sin preguntar antes.
     */
    public function prune(): int
    {
        if (! Schema::hasTable($this->getTable())) {
            return 0;
        }

        $ttlDays = (int) config('outbox.sync_log.ttl_days', 7);
        $cutoff = now()->subDays(max(0, $ttlDays))->toIso8601String();

        return (int) $this->newQuery()
            ->where('created_at', '<', $cutoff)
            ->delete();
    }
}
