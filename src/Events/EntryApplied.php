<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Events;

use HomeSide\Outbox\OutboxEntry;

/**
 * Se dispara cuando el servidor aplicó una entrada, antes de borrarla.
 *
 * El listener todavía ve la fila: sirve para guardar la respuesta del servidor
 * o para actualizar la UI sin que el registro ya no exista.
 */
final class EntryApplied
{
    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(
        public readonly OutboxEntry $entry,
        public readonly array $response,
    ) {}
}
