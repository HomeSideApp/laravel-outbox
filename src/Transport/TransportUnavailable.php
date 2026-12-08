<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Transport;

use RuntimeException;

/**
 * Falla de red o del dispositivo: el lote ni siquiera pudo intentarse.
 *
 * El flusher corta ahí y no toca ninguna fila —ni intentos ni estado—: sumar
 * un intento por algo que no llegó al servidor gasta los reintentos del usuario
 * sin haber probado nada.
 */
class TransportUnavailable extends RuntimeException {}
