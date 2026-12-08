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

    private function migration(): object
    {
        return require __DIR__.'/../database/migrations/2026_12_08_000001_create_outbox_table.php';
    }
}
