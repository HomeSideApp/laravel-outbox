<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Tests;

use HomeSide\Outbox\Events\EntryApplied;
use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxFlusher;
use HomeSide\Outbox\OutboxSyncLog;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

final class OutboxSyncLogTest extends TestCase
{
    private function outbox(): Outbox
    {
        return $this->app->make(Outbox::class);
    }

    private function flusher(): OutboxFlusher
    {
        return $this->app->make(OutboxFlusher::class);
    }

    public function test_an_applied_outcome_is_logged_before_the_row_is_deleted(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', ['title' => 'a'], 'sync', 'note', '1');

        $logged = null;
        Event::listen(EntryApplied::class, function (EntryApplied $event) use (&$logged): void {
            $logged = OutboxSyncLog::query()
                ->where('idempotency_key', $event->entry->idempotency_key)
                ->first();
        });

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::applied($batch[0]->idempotency_key, ['id' => 7]),
        ]));

        $this->flusher()->flush();

        $this->assertInstanceOf(OutboxSyncLog::class, $logged);
        $this->assertSame('applied', $logged->outcome);
        $this->assertSame('sync', $logged->channel);
        $this->assertSame('put', $logged->op);
        $this->assertSame('/notes/1', $logged->path);
        $this->assertSame('note', $logged->entity);
        $this->assertSame('1', $logged->entity_id);
        $this->assertSame($entry->idempotency_key, $logged->idempotency_key);
        $this->assertSame(1, (int) $logged->attempts);
        $this->assertNull($logged->error);
        $this->assertSame(['id' => 7], json_decode((string) $logged->response_snapshot, true));
        $this->assertSame(['title' => 'a'], json_decode((string) $logged->payload_snapshot, true));
        $this->assertDatabaseMissing('outbox', ['id' => $entry->id]);
        $this->assertDatabaseCount('outbox_sync_log', 1);
    }

    public function test_a_rejected_outcome_is_logged_with_its_error(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::rejected($batch[0]->idempotency_key, 'validation failed'),
        ]));

        $this->flusher()->flush();

        $log = OutboxSyncLog::query()->sole();
        $this->assertSame('rejected', $log->outcome);
        $this->assertSame('validation failed', $log->error);
        $this->assertSame($entry->idempotency_key, $log->idempotency_key);
        $this->assertSame('failed', $entry->fresh()->state);
    }

    public function test_a_retry_later_outcome_is_logged(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::retryLater($batch[0]->idempotency_key, 'server busy'),
        ]));

        $this->flusher()->flush();

        $log = OutboxSyncLog::query()->sole();
        $this->assertSame('retry_later', $log->outcome);
        $this->assertSame('server busy', $log->error);
        $this->assertSame('pending', $entry->fresh()->state);
        $this->assertSame(1, (int) $entry->fresh()->attempts);
    }

    public function test_a_dropped_outcome_is_logged(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::dropped($batch[0]->idempotency_key),
        ]));

        $this->flusher()->flush();

        $log = OutboxSyncLog::query()->sole();
        $this->assertSame('dropped', $log->outcome);
        $this->assertSame($entry->idempotency_key, $log->idempotency_key);
        $this->assertDatabaseMissing('outbox', ['id' => $entry->id]);
    }

    public function test_snapshots_are_truncated_to_the_configured_max_bytes(): void
    {
        config(['outbox.sync_log.max_bytes' => 16]);

        $payload = ['title' => str_repeat('x', 100)];
        $response = ['body' => str_repeat('y', 100)];
        $this->outbox()->enqueue('put', '/notes/1', $payload);

        $this->useTransport('sync', new FakeTransport(fn (array $batch) => [
            EntryOutcome::applied($batch[0]->idempotency_key, $response),
        ]));

        $this->flusher()->flush();

        $log = OutboxSyncLog::query()->sole();
        $this->assertSame(substr((string) json_encode($payload), 0, 16), $log->payload_snapshot);
        $this->assertSame(substr((string) json_encode($response), 0, 16), $log->response_snapshot);
        $this->assertSame(16, strlen((string) $log->payload_snapshot));
        $this->assertSame(16, strlen((string) $log->response_snapshot));
    }

    public function test_disabling_the_sync_log_writes_no_rows_and_needs_no_table(): void
    {
        config(['outbox.sync_log.enabled' => false]);
        Schema::drop('outbox_sync_log');

        $this->outbox()->enqueue('put', '/notes/1', []);
        $this->useTransport('sync', FakeTransport::applyingAll());

        $report = $this->flusher()->flush();

        $this->assertSame(1, $report->applied);
        $this->assertDatabaseCount('outbox', 0);
        $this->assertFalse(Schema::hasTable('outbox_sync_log'));
    }

    public function test_prune_deletes_only_rows_older_than_the_ttl(): void
    {
        config(['outbox.sync_log.ttl_days' => 7]);

        $this->travelTo(now()->startOfDay());
        $old = $this->logRow('old-key');

        $this->travel(8)->days();
        $fresh = $this->logRow('fresh-key');

        $this->assertSame(1, $this->outbox()->pruneSyncLog());
        $this->assertDatabaseMissing('outbox_sync_log', ['id' => $old->id]);
        $this->assertDatabaseHas('outbox_sync_log', ['id' => $fresh->id]);
    }

    public function test_prune_is_a_no_op_without_the_log_table(): void
    {
        Schema::drop('outbox_sync_log');

        $this->assertSame(0, $this->outbox()->pruneSyncLog());
    }

    public function test_the_flush_report_is_the_same_with_the_log_enabled_or_disabled(): void
    {
        config(['outbox.sync_log.enabled' => false]);
        $this->outbox()->enqueue('put', '/notes/1', []);
        $this->useTransport('sync', FakeTransport::applyingAll());

        $withoutLog = $this->flusher()->flush()->toArray();
        $this->assertDatabaseCount('outbox_sync_log', 0);

        config(['outbox.sync_log.enabled' => true]);
        $this->outbox()->enqueue('put', '/notes/2', []);
        $withLog = $this->flusher()->flush()->toArray();

        $this->assertDatabaseCount('outbox_sync_log', 1);
        $this->assertSame($withoutLog, $withLog);
    }

    private function logRow(string $key): OutboxSyncLog
    {
        return OutboxSyncLog::query()->create([
            'channel' => 'sync',
            'op' => 'put',
            'path' => '/notes/'.$key,
            'entity' => 'note',
            'entity_id' => $key,
            'idempotency_key' => $key,
            'outcome' => 'applied',
            'response_snapshot' => '[]',
            'payload_snapshot' => '{}',
            'error' => null,
            'attempts' => 1,
            'created_at' => now()->toIso8601String(),
        ]);
    }

    private function useTransport(string $channel, Transport $transport): void
    {
        $channels = config('outbox.channels', []);
        $channels[$channel] = $transport;
        config(['outbox.channels' => $channels]);
    }
}
