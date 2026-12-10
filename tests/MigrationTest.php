<?php

declare(strict_types=1);

namespace HomeSide\Outbox\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class MigrationTest extends TestCase
{
    private const INDEXES = [
        'outbox_idempotency_key_index',
        'outbox_entity_entity_id_index',
        'outbox_state_id_index',
    ];

    public function test_the_fresh_migration_creates_the_outbox_shape(): void
    {
        $this->assertTrue(Schema::hasTable('outbox'));
        $this->assertTrue(Schema::hasColumns('outbox', [
            'id',
            'op',
            'path',
            'payload',
            'idempotency_key',
            'entity',
            'entity_id',
            'sender',
            'attempts',
            'last_error',
            'state',
            'created_at',
            'sent_at',
        ]));

        foreach (self::INDEXES as $index) {
            $this->assertContains($index, $this->indexNames(), "Missing index {$index}");
        }
    }

    public function test_the_migration_adopts_a_pre_existing_table_without_sender_and_indexes(): void
    {
        Schema::drop('outbox');

        Schema::create('outbox', function (Blueprint $table): void {
            $table->id();
            $table->string('op');
            $table->string('path');
            $table->text('payload')->nullable();
            $table->string('idempotency_key');
            $table->string('entity')->nullable();
            $table->string('entity_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('state')->default('pending');
            $table->string('created_at')->nullable();
            $table->string('sent_at')->nullable();
        });

        $this->assertFalse(Schema::hasColumn('outbox', 'sender'));

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('outbox', 'sender'));
        foreach (self::INDEXES as $index) {
            $this->assertContains($index, $this->indexNames(), "Missing index {$index}");
        }
    }

    public function test_the_migration_can_run_twice_without_failing(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('outbox'));
        $this->assertTrue(Schema::hasColumn('outbox', 'sender'));
        foreach (self::INDEXES as $index) {
            $this->assertContains($index, $this->indexNames(), "Missing index {$index}");
        }
    }

    public function test_the_fresh_migrations_create_the_base_version_column_and_the_sync_log_table(): void
    {
        $this->assertTrue(Schema::hasColumn('outbox', 'base_version'));
        $this->assertTrue(Schema::hasTable('outbox_sync_log'));
        $this->assertTrue(Schema::hasColumns('outbox_sync_log', [
            'id',
            'channel',
            'op',
            'path',
            'entity',
            'entity_id',
            'idempotency_key',
            'outcome',
            'response_snapshot',
            'payload_snapshot',
            'error',
            'attempts',
            'created_at',
        ]));

        $indexes = array_map(
            fn (array $index) => (string) $index['name'],
            Schema::getIndexes('outbox_sync_log'),
        );

        foreach ([
            'outbox_sync_log_idempotency_key_index',
            'outbox_sync_log_channel_created_at_index',
            'outbox_sync_log_outcome_index',
        ] as $index) {
            $this->assertContains($index, $indexes, "Missing index {$index}");
        }
    }

    public function test_the_base_version_migration_adds_the_column_to_an_adopted_table(): void
    {
        Schema::drop('outbox');

        Schema::create('outbox', function (Blueprint $table): void {
            $table->id();
            $table->string('op');
            $table->string('path');
            $table->text('payload')->nullable();
            $table->string('idempotency_key');
            $table->string('entity')->nullable();
            $table->string('entity_id')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('state')->default('pending');
            $table->string('created_at')->nullable();
            $table->string('sent_at')->nullable();
        });

        $this->migration()->up();
        $this->assertFalse(Schema::hasColumn('outbox', 'base_version'));

        $baseVersion = $this->migration('2026_12_08_000002_add_base_version_to_outbox_table.php');
        $baseVersion->up();
        $baseVersion->up();

        $this->assertTrue(Schema::hasColumn('outbox', 'base_version'));
    }

    public function test_the_sync_log_migration_can_run_twice_without_failing(): void
    {
        $migration = $this->migration('2026_12_08_000003_create_outbox_sync_log_table.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasTable('outbox_sync_log'));
    }

    /**
     * @return list<string>
     */
    private function indexNames(): array
    {
        return array_map(
            fn (array $index) => (string) $index['name'],
            Schema::getIndexes('outbox'),
        );
    }

    private function migration(string $file = '2026_12_08_000001_create_outbox_table.php'): object
    {
        return require __DIR__.'/../database/migrations/'.$file;
    }
}
