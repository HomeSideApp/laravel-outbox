<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

use Illuminate\Database\Eloquent\Model;

/**
 * Una operación pendiente de enviar.
 *
 * `payload` y `last_error` son texto y las fechas son strings ISO-8601, igual
 * que en la app mobile: la fila sobrevive a un round-trip por sqlite sin
 * depender de casts de fecha del host.
 */
class OutboxEntry extends Model
{
    protected $table = 'outbox';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'op',
        'path',
        'payload',
        'idempotency_key',
        'entity',
        'entity_id',
        'base_version',
        'sender',
        'attempts',
        'last_error',
        'state',
        'created_at',
        'sent_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'attempts' => 'integer',
    ];

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $decoded = json_decode((string) $this->payload, true);

        return is_array($decoded) ? $decoded : [];
    }
}
