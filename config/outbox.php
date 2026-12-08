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

];
