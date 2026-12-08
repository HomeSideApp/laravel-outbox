<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Transport;

use HomeSide\Outbox\OutboxEntry;

/**
 * Entrega un lote de entradas de un canal.
 *
 * Devuelve un resultado por entrada. Tirar `TransportUnavailable` aborta el
 * flush completo —no ese lote— y conserva todas las filas como estaban: si el
 * dispositivo está sin red, no tiene sentido seguir intentando el resto de los
 * canales ni gastar intentos.
 */
interface Transport
{
    /**
     * @param  iterable<int, OutboxEntry>  $entries
     * @return iterable<int, EntryOutcome>
     *
     * @throws TransportUnavailable
     */
    public function send(iterable $entries): iterable;
}
