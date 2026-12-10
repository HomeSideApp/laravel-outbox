<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Cola offline: la app encola lo que no pudo mandar y el flusher lo entrega
 * cuando el transporte del canal puede.
 *
 * La tabla es una sola para todas las entidades y canales; el contrato del
 * servidor no vive acá, vive en cada transporte.
 */
final class Outbox
{
    /**
     * @param  class-string<OutboxEntry>  $model
     */
    public function __construct(
        private readonly string $model = OutboxEntry::class,
    ) {}

    /**
     * Encola una entrada.
     *
     * Coalescing: cuando llegan entidad e id de entidad, se busca una fila
     * pendiente del mismo canal, entidad y op (sin importar mayúsculas) que
     * todavía no se intentó enviar y se le reemplaza el payload y el
     * `created_at`, en vez de crear otra. Un ítem tildado y destildado offline
     * encolaba dos PUT que competían entre sí, y el que llegaba último ganaba
     * por azar.
     *
     * `path` sólo se normaliza a una barra inicial. El paquete no reescribe la
     * ruta, no antepone prefijos de versión y no toca query strings: no conoce
     * el contrato del servidor, así que cada app arma la URL que su API espera.
     *
     * `baseVersion` es la versión —típicamente el `updated_at` del servidor— del
     * recurso que el cliente editó al encolar. Se guarda en la fila y el
     * transporte la recibe con la entrada, así el servidor puede stale-chequear
     * sin que el llamador tenga que pasarla otra vez al reintentar. Al
     * coalescer gana la versión nueva: la versión nueva describe el contenido
     * nuevo.
     */
    public function enqueue(
        string $op,
        string $path,
        array $payload,
        string $sender = 'sync',
        ?string $entity = null,
        ?string $entityId = null,
        ?string $baseVersion = null,
    ): OutboxEntry {
        $op = strtolower($op);
        $path = '/'.ltrim($path, '/');
        $encoded = json_encode($payload) ?: '[]';
        $now = now()->toIso8601String();

        if ($entity !== null && $entityId !== null) {
            $existing = $this->query()
                ->where('sender', $sender)
                ->where('entity', $entity)
                ->where('entity_id', $entityId)
                ->where('state', 'pending')
                ->where('attempts', 0)
                ->whereRaw('LOWER(op) = ?', [$op])
                ->orderByDesc('id')
                ->first();

            if ($existing !== null) {
                $existing->forceFill([
                    'payload' => $encoded,
                    'base_version' => $baseVersion,
                    'created_at' => $now,
                ])->save();

                return $existing;
            }
        }

        return $this->query()->create([
            'op' => $op,
            'path' => $path,
            'payload' => $encoded,
            'idempotency_key' => (string) Str::uuid(),
            'entity' => $entity,
            'entity_id' => $entityId,
            'base_version' => $baseVersion,
            'sender' => $sender,
            'attempts' => 0,
            'last_error' => null,
            'state' => 'pending',
            'created_at' => $now,
            'sent_at' => null,
        ]);
    }

    /**
     * Ids de entidad distintos que quedaron fallados para esta entidad.
     *
     * @return list<string>
     */
    public function failedIds(string $entity): array
    {
        return $this->query()
            ->where('entity', $entity)
            ->where('state', 'failed')
            ->whereNotNull('entity_id')
            ->where('entity_id', '!=', '')
            ->distinct()
            ->orderBy('entity_id')
            ->pluck('entity_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Devuelve a pendiente las entradas falladas de esas entidades.
     *
     * @param  list<string>  $entityIds
     * @return int filas afectadas
     */
    public function retry(string $entity, array $entityIds): int
    {
        $ids = array_values(array_filter(
            $entityIds,
            fn ($id) => $id !== null && $id !== '',
        ));

        if ($ids === []) {
            return 0;
        }

        return $this->query()
            ->where('entity', $entity)
            ->where('state', 'failed')
            ->whereIn('entity_id', $ids)
            ->update([
                'state' => 'pending',
                'attempts' => 0,
                'last_error' => null,
            ]);
    }

    public function pending(): int
    {
        return (int) $this->query()->where('state', 'pending')->count();
    }

    public function failed(): int
    {
        return (int) $this->query()->where('state', 'failed')->count();
    }

    /**
     * Vista plana para la UI: id, op, path, state, attempts y last_error.
     *
     * @return list<array{id: int, op: string, path: string, state: string, attempts: int, last_error: string|null}>
     */
    public function all(): array
    {
        return $this->query()
            ->orderBy('id')
            ->get(['id', 'op', 'path', 'state', 'attempts', 'last_error'])
            ->map(fn (OutboxEntry $entry) => [
                'id' => (int) $entry->id,
                'op' => (string) $entry->op,
                'path' => (string) $entry->path,
                'state' => (string) $entry->state,
                'attempts' => (int) $entry->attempts,
                'last_error' => $entry->last_error,
            ])
            ->all();
    }

    public function clear(): void
    {
        $this->query()->delete();
    }

    /**
     * Borra las filas del log de sincronización más viejas que el TTL.
     *
     * Es sólo un pasamanos: el host decide cuándo llamarlo (el paquete no
     * programa nada). Devuelve las filas borradas.
     */
    public function pruneSyncLog(): int
    {
        return (new OutboxSyncLog)->prune();
    }

    /**
     * Primer lote pendiente de un canal, en orden de inserción.
     *
     * El canal `sync` también alcanza a las filas con `sender` en null: son de
     * apps que adoptaron la tabla después y nunca escribieron el canal.
     *
     * @return iterable<int, OutboxEntry>
     */
    public function pendingBatch(string $sender, int $limit): iterable
    {
        return $this->query()
            ->where('state', 'pending')
            ->where(function (Builder $query) use ($sender): void {
                $query->where('sender', $sender);

                if ($sender === 'sync') {
                    $query->orWhereNull('sender');
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Canales con al menos una entrada pendiente, en orden alfabético.
     *
     * @return list<string>
     */
    public function pendingChannels(): array
    {
        $channels = $this->query()
            ->where('state', 'pending')
            ->distinct()
            ->pluck('sender')
            ->map(fn ($sender) => $sender === null ? 'sync' : (string) $sender)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return array_values($channels);
    }

    /**
     * @return Builder<OutboxEntry>
     */
    private function query(): Builder
    {
        $model = $this->model;

        return $model::query();
    }
}
