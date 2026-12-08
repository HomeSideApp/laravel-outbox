<?php

declare(strict_types=1);

namespace HomeSide\Outbox;

/**
 * Resumen de una pasada del flusher.
 *
 * `skipped` cuenta canales que tenían filas pero ningún transporte registrado;
 * `unavailable` indica que un transporte tiró `TransportUnavailable` y el flush
 * se cortó sin tocar el resto.
 */
final readonly class OutboxFlushReport
{
    public function __construct(
        public int $applied = 0,
        public int $failed = 0,
        public int $retried = 0,
        public int $dropped = 0,
        public int $skipped = 0,
        public bool $unavailable = false,
    ) {}

    /**
     * @return array{applied: int, failed: int, retried: int, dropped: int, skipped: int, unavailable: bool}
     */
    public function toArray(): array
    {
        return [
            'applied' => $this->applied,
            'failed' => $this->failed,
            'retried' => $this->retried,
            'dropped' => $this->dropped,
            'skipped' => $this->skipped,
            'unavailable' => $this->unavailable,
        ];
    }
}
