<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

use HomeSide\Outbox\Events\EntryApplied;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use HomeSide\Outbox\Transport\TransportUnavailable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Vacía la cola canal por canal, con el transporte que la app registró.
 *
 * No programa nada: el host decide cuándo llamar a `flush()` —al recuperar
 * conexión, al abrir la pantalla, desde un job.
 *
 * Cada resultado se registra en `outbox_sync_log` antes de aplicarlo, también
 * el `applied` que borra la fila. El log es observabilidad y no cambia el
 * resultado del flush: si está apagado no se escribe ni se toca la tabla.
 */
final class OutboxFlusher
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly Dispatcher $events,
        private readonly Config $config,
    ) {}

    public function flush(): OutboxFlushReport
    {
        $batchSize = max(1, (int) $this->config->get('outbox.batch_size', 50));

        $applied = 0;
        $failed = 0;
        $retried = 0;
        $dropped = 0;
        $skipped = 0;

        /** @var array<string, true> $done */
        $done = [];

        while (true) {
            $channels = array_values(array_filter(
                $this->outbox->pendingChannels(),
                fn (string $channel) => ! isset($done[$channel]),
            ));

            if ($channels === []) {
                break;
            }

            foreach ($channels as $channel) {
                $done[$channel] = true;

                $transport = $this->transport($channel);

                if ($transport === null) {
                    // El canal tiene filas pero ningún transporte registrado:
                    // la app puede no haber cargado todavía ese driver. Se
                    // saltea el ciclo y las filas quedan intactas.
                    $skipped++;

                    continue;
                }

                $batch = $this->batch($this->outbox->pendingBatch($channel, $batchSize));

                if ($batch === []) {
                    continue;
                }

                try {
                    $outcomes = $this->outcomes($transport->send($batch));
                } catch (TransportUnavailable) {
                    return new OutboxFlushReport($applied, $failed, $retried, $dropped, $skipped, true);
                }

                /** @var array<string, OutboxEntry> $byKey */
                $byKey = [];
                foreach ($batch as $entry) {
                    $byKey[$entry->idempotency_key] = $entry;
                }

                $progressed = 0;
                $retryLater = false;

                foreach ($outcomes as $outcome) {
                    $entry = $byKey[$outcome->key()] ?? null;

                    if ($entry === null) {
                        // Resultado de una clave que no estaba en el lote.
                        continue;
                    }

                    // La foto va antes de aplicar: para `applied` eso significa
                    // antes del evento y antes del delete, así la fila de log
                    // sobrevive a la fila de `outbox`.
                    $this->log($entry, $outcome);

                    switch ($outcome->kind()) {
                        case EntryOutcome::APPLIED:
                            $this->events->dispatch(new EntryApplied($entry, $outcome->response()));
                            $entry->delete();
                            $applied++;
                            $progressed++;
                            break;

                        case EntryOutcome::REJECTED:
                            $entry->forceFill([
                                'attempts' => (int) $entry->attempts + 1,
                                'last_error' => $outcome->error(),
                                'state' => 'failed',
                            ])->save();
                            $failed++;
                            $progressed++;
                            break;

                        case EntryOutcome::RETRY_LATER:
                            $entry->forceFill([
                                'attempts' => (int) $entry->attempts + 1,
                                'last_error' => $outcome->error(),
                            ])->save();
                            $retried++;
                            $retryLater = true;
                            break;

                        case EntryOutcome::DROPPED:
                            $entry->delete();
                            $dropped++;
                            $progressed++;
                            break;
                    }
                }

                // Un canal se procesa una sola vez por flush salvo que el lote
                // anterior se haya cerrado completo (todo aplicado, rechazado o
                // descartado) y todavía queden pendientes: ahí se le da otra
                // pasada, que es lo que permite vaciar más de un lote. Las
                // filas con retry_later nunca se reenvían en el mismo flush,
                // porque el servidor ya dijo que ahora no.
                if ($progressed > 0 && ! $retryLater) {
                    unset($done[$channel]);
                }
            }
        }

        return new OutboxFlushReport($applied, $failed, $retried, $dropped, $skipped);
    }

    /**
     * Registra el resultado en el log de sincronización, si está habilitado.
     *
     * El cap de bytes, el TTL y el interruptor viven en `outbox.sync_log`; el
     * log no participa del estado de la cola, así que no altera los contadores
     * del reporte.
     */
    private function log(OutboxEntry $entry, EntryOutcome $outcome): void
    {
        if (! (bool) $this->config->get('outbox.sync_log.enabled', true)) {
            return;
        }

        OutboxSyncLog::record($entry, $outcome->kind(), $outcome->response(), $outcome->error());
    }

    /**
     * Config puede nombrar la clase del transporte o el servicio del contenedor.
     */
    private function transport(string $channel): ?Transport
    {
        $configured = $this->config->get('outbox.channels.'.$channel);

        if ($configured instanceof Transport) {
            return $configured;
        }

        if (! is_string($configured) || $configured === '') {
            return null;
        }

        $container = Container::getInstance();

        if (! $container->bound($configured) && ! class_exists($configured)) {
            return null;
        }

        $resolved = $container->make($configured);

        return $resolved instanceof Transport ? $resolved : null;
    }

    /**
     * @param  iterable<int, OutboxEntry>  $entries
     * @return list<OutboxEntry>
     */
    private function batch(iterable $entries): array
    {
        return is_array($entries) ? array_values($entries) : array_values(iterator_to_array($entries));
    }

    /**
     * @param  iterable<int, EntryOutcome>  $outcomes
     * @return list<EntryOutcome>
     */
    private function outcomes(iterable $outcomes): array
    {
        $list = is_array($outcomes) ? array_values($outcomes) : array_values(iterator_to_array($outcomes));

        return array_values(array_filter(
            $list,
            fn ($outcome) => $outcome instanceof EntryOutcome,
        ));
    }
}
