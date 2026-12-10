<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Tamaño de lote
    |--------------------------------------------------------------------------
    |
    | Cuántas entradas pendientes se entregan por lote a cada canal en cada
    | pasada del flusher. Lotes chicos mantienen los reintentos baratos; lotes
    | grandes amortizan el costo de red. El transporte decide qué hacer con el
    | lote completo, así que no conviene agrandarlo sin medir.
    |
    */

    'batch_size' => env('OUTBOX_BATCH_SIZE', 50),

    /*
    |--------------------------------------------------------------------------
    | Canales
    |--------------------------------------------------------------------------
    |
    | Mapa canal => Transport::class o el nombre del servicio en el contenedor.
    | Cada entrada guarda su canal en `sender` y sólo la procesa el transporte
    | de ese canal.
    |
    | `sync` queda en null a propósito: null significa "este canal sólo es
    | alcanzable si la app lo registra en código". Así el paquete no elige un
    | transporte HTTP por vos ni inventa un contrato de servidor que no conoce.
    |
    */

    'channels' => [
        'sync' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Log de sincronización
    |--------------------------------------------------------------------------
    |
    | Observabilidad barata: una fila por resultado del flusher, con snapshots
    | del push y de la respuesta. El TTL es corto por defecto (el log es
    | diagnóstico, no historia) y `max_bytes` limita cada snapshot para que un
    | payload enorme no se lleve la tabla. Se puede desactivar del todo: apagado
    | no escribe nada y la tabla no hace falta. El host programa la poda con
    | `Outbox::pruneSyncLog()`; el paquete no programa nada.
    |
    */

    'sync_log' => [
        'enabled' => env('OUTBOX_SYNC_LOG_ENABLED', true),
        'ttl_days' => env('OUTBOX_SYNC_LOG_TTL_DAYS', 7),
        'max_bytes' => env('OUTBOX_SYNC_LOG_MAX_BYTES', 10240),
    ],

];
