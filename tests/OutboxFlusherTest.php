<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Tests;

use HomeSide\Outbox\Events\EntryApplied;
use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\OutboxFlusher;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use Illuminate\Support\Facades\Event;

final class OutboxFlusherTest extends TestCase
{
    private function outbox(): Outbox
    {
        return $this->app->make(Outbox::class);
    }

    private function flusher(): OutboxFlusher
    {
        return $this->app->make(OutboxFlusher::class);
    }

    public function test_applied_entries_fire_the_event_before_being_deleted(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', ['title' => 'a']);

        $seen = [];
        Event::listen(EntryApplied::class, function (EntryApplied $event) use (&$seen): void {
            $seen[] = [
                'id' => (int) $event->entry->id,
                'stillThere' => OutboxEntry::query()->whereKey($event->entry->id)->exists(),
                'response' => $event->response,
            ];
        });

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::applied($batch[0]->idempotency_key, ['id' => 7]),
        ]));

        $report = $this->flusher()->flush();

        $this->assertSame([['id' => (int) $entry->id, 'stillThere' => true, 'response' => ['id' => 7]]], $seen);
        $this->assertDatabaseCount('outbox', 0);
        $this->assertSame(1, $report->applied);
        $this->assertFalse($report->unavailable);
    }

    public function test_rejected_entries_become_failed_and_keep_the_error(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::rejected($batch[0]->idempotency_key, 'validation failed'),
        ]));

        $report = $this->flusher()->flush();

        $fresh = $entry->fresh();
        $this->assertSame('failed', $fresh->state);
        $this->assertSame(1, (int) $fresh->attempts);
        $this->assertSame('validation failed', $fresh->last_error);
        $this->assertSame(1, $report->failed);
        $this->assertSame(0, $report->applied);
    }

    public function test_retry_later_keeps_the_entry_pending_and_is_not_resent_in_the_same_flush(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $transport = new FakeTransport(fn (array $batch) => [
            EntryOutcome::retryLater($batch[0]->idempotency_key, 'server busy'),
        ]);
        $this->useTransport('sync', $transport);

        $report = $this->flusher()->flush();

        $fresh = $entry->fresh();
        $this->assertSame('pending', $fresh->state);
        $this->assertSame(1, (int) $fresh->attempts);
        $this->assertSame('server busy', $fresh->last_error);
        $this->assertCount(1, $transport->batches);
        $this->assertSame(1, $report->retried);
        $this->assertSame(0, $report->applied);
    }

    public function test_dropped_entries_disappear_without_an_event(): void
    {
        $this->outbox()->enqueue('put', '/notes/1', []);

        $events = 0;
        Event::listen(EntryApplied::class, function () use (&$events): void {
            $events++;
        });

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::dropped($batch[0]->idempotency_key),
        ]));

        $report = $this->flusher()->flush();

        $this->assertDatabaseCount('outbox', 0);
        $this->assertSame(0, $events);
        $this->assertSame(1, $report->dropped);
    }

    public function test_outcomes_for_keys_outside_the_batch_are_ignored(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::applied('not-in-this-batch'),
        ]));

        $report = $this->flusher()->flush();

        $this->assertSame('pending', $entry->fresh()->state);
        $this->assertSame(0, $report->applied);
        $this->assertSame(1, $this->outbox()->pending());
    }

    public function test_a_transport_unavailable_stops_the_flush_leaving_remaining_rows_untouched(): void
    {
        $this->useTransport('a', FakeTransport::applyingAll());
        $this->useTransport('b', FakeTransport::throwing());

        $sent = $this->outbox()->enqueue('put', '/notes/1', [], 'a');
        $pending = $this->outbox()->enqueue('put', '/notes/2', [], 'b');

        $report = $this->flusher()->flush();

        $this->assertTrue($report->unavailable);
        $this->assertSame(1, $report->applied);
        $this->assertSame(1, $this->outbox()->pending());
        $this->assertDatabaseMissing('outbox', ['id' => $sent->id]);

        $untouched = $pending->fresh();
        $this->assertSame('pending', $untouched->state);
        $this->assertSame(0, (int) $untouched->attempts);
        $this->assertNull($untouched->last_error);
    }

    public function test_batches_respect_the_configured_size_and_id_order(): void
    {
        config(['outbox.batch_size' => 2]);

        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = (int) $this->outbox()->enqueue('put', '/notes/'.$i, [])->id;
        }

        $transport = FakeTransport::applyingAll();
        $this->useTransport('sync', $transport);

        $report = $this->flusher()->flush();

        $this->assertSame([[$ids[0], $ids[1]], [$ids[2], $ids[3]], [$ids[4]]], $transport->sentIds());
        $this->assertSame(5, $report->applied);
        $this->assertDatabaseCount('outbox', 0);
    }

    public function test_a_channel_with_a_null_transport_is_skipped_and_its_rows_untouched(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', [], 'sync');

        $report = $this->flusher()->flush();

        $this->assertSame(1, $report->skipped);
        $this->assertSame(0, $report->applied);
        $this->assertSame('pending', $entry->fresh()->state);
        $this->assertSame(0, (int) $entry->fresh()->attempts);
    }

    public function test_a_channel_whose_transport_service_is_not_bound_is_skipped(): void
    {
        config(['outbox.channels' => ['sync' => 'missing.transport.service']]);

        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $report = $this->flusher()->flush();

        $this->assertSame(1, $report->skipped);
        $this->assertSame('pending', $entry->fresh()->state);
    }

    public function test_two_channels_flush_independently_with_their_own_transports(): void
    {
        $syncTransport = FakeTransport::applyingAll();
        $mobileTransport = FakeTransport::applyingAll();
        $this->useTransport('sync', $syncTransport);
        $this->useTransport('mobile', $mobileTransport);

        $this->outbox()->enqueue('put', '/notes/1', [], 'sync');
        $this->outbox()->enqueue('put', '/notes/2', [], 'mobile');

        $report = $this->flusher()->flush();

        $this->assertSame(1, count($syncTransport->batches));
        $this->assertSame(1, count($mobileTransport->batches));
        $this->assertSame(2, $report->applied);
        $this->assertDatabaseCount('outbox', 0);
    }

    public function test_a_transport_service_name_from_the_container_is_resolved(): void
    {
        $transport = FakeTransport::applyingAll();
        $this->app->instance('outbox.test.transport', $transport);
        config(['outbox.channels' => ['sync' => 'outbox.test.transport']]);

        $this->outbox()->enqueue('put', '/notes/1', []);
        $report = $this->flusher()->flush();

        $this->assertSame(1, $report->applied);
        $this->assertCount(1, $transport->batches);
    }

    public function test_a_channel_is_flushed_again_when_its_batch_fully_completed(): void
    {
        config(['outbox.batch_size' => 2]);

        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $ids[] = (int) $this->outbox()->enqueue('put', '/notes/'.$i, [])->id;
        }

        $transport = FakeTransport::applyingAll();
        $this->useTransport('sync', $transport);

        $this->assertSame(4, $this->flusher()->flush()->applied);
        $this->assertSame([[$ids[0], $ids[1]], [$ids[2], $ids[3]]], $transport->sentIds());
    }

    private function useTransport(string $channel, Transport $transport): void
    {
        $channels = config('outbox.channels', []);
        $channels[$channel] = $transport;
        config(['outbox.channels' => $channels]);
    }
}
