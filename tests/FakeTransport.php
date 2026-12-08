<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Tests;

use Closure;
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use HomeSide\Outbox\Transport\TransportUnavailable;

final class FakeTransport implements Transport
{
    /** @var list<list<OutboxEntry>> */
    public array $batches = [];

    private Closure $responder;

    /**
     * @param  callable(list<OutboxEntry>): iterable<int, EntryOutcome>  $responder
     */
    public function __construct(callable $responder)
    {
        $this->responder = Closure::fromCallable($responder);
    }

    public static function applyingAll(): self
    {
        return new self(fn (array $batch) => array_map(
            fn (OutboxEntry $entry) => EntryOutcome::applied($entry->idempotency_key),
            $batch,
        ));
    }

    public static function throwing(): self
    {
        return new self(fn (array $batch) => throw new TransportUnavailable('offline'));
    }

    public function send(iterable $entries): iterable
    {
        $batch = is_array($entries) ? $entries : iterator_to_array($entries);
        $batch = array_values($batch);
        $this->batches[] = $batch;

        return ($this->responder)($batch);
    }

    /**
     * @return list<list<int>>
     */
    public function sentIds(): array
    {
        return array_map(
            fn (array $batch) => array_map(fn (OutboxEntry $entry) => (int) $entry->id, $batch),
            $this->batches,
        );
    }
}
