<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Transport;

/**
 * Qué pasó con una entrada del lote.
 *
 * El `key` es el `idempotency_key` de la entrada: el transporte puede reordenar
 * el lote o responder con resultados parciales, y el flusher empareja por esa
 * clave.
 */
final readonly class EntryOutcome
{
    public const APPLIED = 'applied';

    public const REJECTED = 'rejected';

    public const RETRY_LATER = 'retry_later';

    public const DROPPED = 'dropped';

    /**
     * @param  array<string, mixed>  $response
     */
    private function __construct(
        private string $key,
        private string $kind,
        private array $response = [],
        private ?string $error = null,
    ) {}

    /**
     * El servidor aceptó la entrada y no hay que volver a mandarla.
     *
     * @param  array<string, mixed>  $response
     */
    public static function applied(string $key, array $response = []): self
    {
        return new self($key, self::APPLIED, $response);
    }

    /**
     * El servidor la rechazó de forma definitiva: reintentarla no va a servir.
     */
    public static function rejected(string $key, ?string $error = null): self
    {
        return new self($key, self::REJECTED, [], $error);
    }

    /**
     * Falló por algo transitorio (5xx, timeout): sigue pendiente y suma intento.
     */
    public static function retryLater(string $key, ?string $error = null): self
    {
        return new self($key, self::RETRY_LATER, [], $error);
    }

    /**
     * Ya no tiene sentido mandarla (la entidad local se borró, por ejemplo).
     */
    public static function dropped(string $key): self
    {
        return new self($key, self::DROPPED);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * @return array<string, mixed>
     */
    public function response(): array
    {
        return $this->response;
    }

    public function error(): ?string
    {
        return $this->error;
    }
}
