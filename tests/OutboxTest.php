<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Tests;

use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxEntry;

final class OutboxTest extends TestCase
{
    private function outbox(): Outbox
    {
        return $this->app->make(Outbox::class);
    }

    public function test_enqueue_creates_a_pending_entry_with_the_expected_shape(): void
    {
        $entry = $this->outbox()->enqueue('POST', 'api/notes', ['title' => 'Hola']);

        $this->assertSame('post', $entry->op);
        $this->assertSame('/api/notes', $entry->path);
        $this->assertSame(['title' => 'Hola'], $entry->body());
        $this->assertSame('sync', $entry->sender);
        $this->assertSame('pending', $entry->state);
        $this->assertSame(0, (int) $entry->attempts);
        $this->assertNull($entry->last_error);
        $this->assertNull($entry->sent_at);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', (string) $entry->created_at);
        $this->assertNotEmpty($entry->idempotency_key);
        $this->assertDatabaseCount('outbox', 1);
    }

    public function test_enqueue_defaults_to_the_sync_channel(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->assertSame('sync', $entry->sender);
    }

    public function test_enqueue_keeps_exactly_one_leading_slash(): void
    {
        $outbox = $this->outbox();

        $this->assertSame('/api/notes', $outbox->enqueue('put', 'api/notes', [])->path);
        $this->assertSame('/api/notes', $outbox->enqueue('put', '/api/notes', [])->path);
        $this->assertSame('/api/notes', $outbox->enqueue('put', '//api/notes', [])->path);
    }

    public function test_every_new_entry_gets_its_own_idempotency_key(): void
    {
        $outbox = $this->outbox();

        $first = $outbox->enqueue('put', '/notes/1', ['title' => 'a']);
        $second = $outbox->enqueue('put', '/notes/2', ['title' => 'b']);

        $this->assertNotSame($first->idempotency_key, $second->idempotency_key);
        $this->assertDatabaseCount('outbox', 2);
    }

    public function test_enqueue_coalesces_a_pending_zero_attempt_entry_of_the_same_entity(): void
    {
        $this->travelTo(now()->startOfDay());

        $outbox = $this->outbox();
        $first = $outbox->enqueue('put', '/notes/1', ['checked' => false], 'sync', 'note', '1');

        $this->travel(30)->seconds();

        $second = $outbox->enqueue('PUT', '/notes/1', ['checked' => true], 'sync', 'note', '1');

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('outbox', 1);
        $this->assertSame(['checked' => true], $second->fresh()->body());
        $this->assertSame(now()->toIso8601String(), $second->fresh()->created_at);
    }

    public function test_enqueue_does_not_coalesce_a_row_that_already_attempted_a_send(): void
    {
        $outbox = $this->outbox();
        $first = $outbox->enqueue('put', '/notes/1', ['checked' => false], 'sync', 'note', '1');
        OutboxEntry::query()->whereKey($first->id)->update(['attempts' => 1]);

        $second = $outbox->enqueue('put', '/notes/1', ['checked' => true], 'sync', 'note', '1');

        $this->assertNotSame($first->id, $second->id);
        $this->assertDatabaseCount('outbox', 2);
    }

    public function test_enqueue_does_not_coalesce_a_row_that_is_no_longer_pending(): void
    {
        $outbox = $this->outbox();
        $first = $outbox->enqueue('put', '/notes/1', ['checked' => false], 'sync', 'note', '1');
        OutboxEntry::query()->whereKey($first->id)->update(['state' => 'failed']);

        $second = $outbox->enqueue('put', '/notes/1', ['checked' => true], 'sync', 'note', '1');

        $this->assertNotSame($first->id, $second->id);
        $this->assertDatabaseCount('outbox', 2);
    }

    public function test_enqueue_only_coalesces_when_both_entity_and_entity_id_are_present(): void
    {
        $outbox = $this->outbox();

        $first = $outbox->enqueue('put', '/notes/1', ['a' => 1], 'sync', 'note', null);
        $second = $outbox->enqueue('put', '/notes/1', ['a' => 2], 'sync', 'note', null);

        $this->assertNotSame($first->id, $second->id);
    }

    public function test_enqueue_does_not_coalesce_across_channels(): void
    {
        $outbox = $this->outbox();

        $first = $outbox->enqueue('put', '/notes/1', ['a' => 1], 'sync', 'note', '1');
        $second = $outbox->enqueue('put', '/notes/1', ['a' => 2], 'mobile', 'note', '1');

        $this->assertNotSame($first->id, $second->id);
        $this->assertDatabaseCount('outbox', 2);
    }

    public function test_failed_ids_returns_distinct_non_empty_ids_of_that_entity(): void
    {
        $this->markFailed('note', '1');
        $this->markFailed('note', '1');
        $this->markFailed('note', '2');
        $this->markFailed('note', null);
        $this->markFailed('note', '');
        $this->markFailed('other', '9');
        $this->outbox()->enqueue('put', '/notes/3', [], 'sync', 'note', '3');

        $this->assertSame(['1', '2'], $this->outbox()->failedIds('note'));
    }

    public function test_retry_moves_failed_entries_back_to_pending_and_resets_them(): void
    {
        $first = $this->markFailed('note', '1', 'boom');
        $second = $this->markFailed('note', '2', 'boom');
        $other = $this->markFailed('other', '9', 'boom');

        $count = $this->outbox()->retry('note', ['1', '2']);

        $this->assertSame(2, $count);
        $this->assertSame([], $this->outbox()->failedIds('note'));

        foreach ([$first, $second] as $entry) {
            $fresh = $entry->fresh();
            $this->assertSame('pending', $fresh->state);
            $this->assertSame(0, (int) $fresh->attempts);
            $this->assertNull($fresh->last_error);
        }

        $untouched = $other->fresh();
        $this->assertSame('failed', $untouched->state);
        $this->assertSame('boom', $untouched->last_error);
    }

    public function test_retry_with_an_empty_list_changes_nothing(): void
    {
        $entry = $this->markFailed('note', '1', 'boom');

        $this->assertSame(0, $this->outbox()->retry('note', []));
        $this->assertSame('failed', $entry->fresh()->state);
        $this->assertSame(1, $this->outbox()->failed());
    }

    public function test_pending_and_failed_count_only_their_own_state(): void
    {
        $this->outbox()->enqueue('put', '/notes/1', []);
        $this->outbox()->enqueue('put', '/notes/2', []);
        $this->markFailed('note', '3');

        $this->assertSame(2, $this->outbox()->pending());
        $this->assertSame(1, $this->outbox()->failed());
    }

    public function test_all_lists_the_entries_in_insertion_order(): void
    {
        $first = $this->outbox()->enqueue('put', '/notes/1', []);
        $second = $this->markFailed('note', '2', 'boom');

        $rows = $this->outbox()->all();

        $this->assertSame([
            ['id' => (int) $first->id, 'op' => 'put', 'path' => '/notes/1', 'state' => 'pending', 'attempts' => 0, 'last_error' => null],
            ['id' => (int) $second->id, 'op' => 'put', 'path' => '/note/2', 'state' => 'failed', 'attempts' => 1, 'last_error' => 'boom'],
        ], $rows);
    }

    public function test_clear_removes_every_entry(): void
    {
        $this->outbox()->enqueue('put', '/notes/1', []);
        $this->markFailed('note', '2');

        $this->outbox()->clear();

        $this->assertDatabaseCount('outbox', 0);
    }

    public function test_pending_batch_is_limited_and_ordered_by_id(): void
    {
        $outbox = $this->outbox();
        $ids = [];

        for ($i = 1; $i <= 4; $i++) {
            $ids[] = (int) $outbox->enqueue('put', '/notes/'.$i, [], 'sync')->id;
        }

        $batch = $outbox->pendingBatch('sync', 2);
        $batch = is_array($batch) ? $batch : iterator_to_array($batch);

        $this->assertSame([$ids[0], $ids[1]], array_map(fn (OutboxEntry $entry) => (int) $entry->id, array_values($batch)));
    }

    public function test_pending_batch_skips_other_channels_and_non_pending_rows(): void
    {
        $outbox = $this->outbox();
        $wanted = $outbox->enqueue('put', '/notes/1', [], 'sync');
        $outbox->enqueue('put', '/notes/2', [], 'mobile');
        $this->markFailed('note', '3');

        $batch = $outbox->pendingBatch('sync', 10);
        $batch = is_array($batch) ? $batch : iterator_to_array($batch);

        $this->assertSame([(int) $wanted->id], array_map(fn (OutboxEntry $entry) => (int) $entry->id, array_values($batch)));
    }

    public function test_enqueue_stores_the_base_version_of_the_edited_resource(): void
    {
        $entry = $this->outbox()->enqueue(
            'put',
            '/notes/1',
            ['title' => 'Hola'],
            'sync',
            'note',
            '1',
            '2026-12-08T10:00:00+00:00',
        );

        $this->assertSame('2026-12-08T10:00:00+00:00', $entry->fresh()->base_version);
    }

    public function test_coalescing_replaces_the_base_version_with_the_newest_one(): void
    {
        $outbox = $this->outbox();
        $first = $outbox->enqueue('put', '/notes/1', ['checked' => false], 'sync', 'note', '1', 'v1');

        $second = $outbox->enqueue('put', '/notes/1', ['checked' => true], 'sync', 'note', '1', 'v2');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('v2', $second->fresh()->base_version);
        $this->assertSame(['checked' => true], $second->fresh()->body());
    }

    public function test_base_version_is_optional_and_defaults_to_null(): void
    {
        $entry = $this->outbox()->enqueue('put', '/notes/1', []);

        $this->assertNull($entry->fresh()->base_version);
    }

    private function markFailed(string $entity, ?string $entityId, string $error = 'boom'): OutboxEntry
    {
        $entry = $this->outbox()->enqueue('put', '/'.($entity ?? 'null').'/'.($entityId ?? 'null'), [], 'sync', $entity, $entityId);
        OutboxEntry::query()->whereKey($entry->id)->update([
            'state' => 'failed',
            'attempts' => 1,
            'last_error' => $error,
        ]);

        return $entry->fresh();
    }
}
