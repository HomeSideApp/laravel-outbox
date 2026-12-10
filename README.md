# homeside/laravel-outbox

Offline-first queue for Laravel clients: one table, per-entry transports,
idempotent retries.

Writes that happen offline are not lost and are not sent twice: the app enqueues
them, the flusher delivers them through the transport registered for their
channel, and every row carries an idempotency key the server can deduplicate on.

## Requirements

- PHP 8.3+
- `illuminate/support`, `illuminate/database`, `illuminate/events` 12 or 13

## Install

```bash
composer require homeside/laravel-outbox
php artisan vendor:publish --tag=outbox-config
php artisan migrate
```

The service provider is auto-discovered and loads the package migration. An
existing `outbox` table is adopted in place: the migration adds the `sender`
column and the missing indexes instead of failing.

## Configuration

`config/outbox.php`:

```php
return [
    'batch_size' => env('OUTBOX_BATCH_SIZE', 50),

    'channels' => [
        'sync' => null,
    ],

    'sync_log' => [
        'enabled' => env('OUTBOX_SYNC_LOG_ENABLED', true),
        'ttl_days' => env('OUTBOX_SYNC_LOG_TTL_DAYS', 7),
        'max_bytes' => env('OUTBOX_SYNC_LOG_MAX_BYTES', 10240),
    ],
];
```

`channels` maps a channel name to a `Transport` class-string or a container
service id. Entries store their channel in `sender`, and only that channel's
transport processes them.

`sync_log` is the observability switch: one row per flush outcome, snapshots
capped at `max_bytes` per row, pruned after `ttl_days`. `enabled = false` writes
nothing and does not need the table at all.

`null` means the channel is only reachable when the app registers it in code —
`sync` ships that way on purpose, so the package never picks an HTTP client or a
server contract for you.

## Usage

```php
use HomeSide\Outbox\Outbox;
use HomeSide\Outbox\OutboxFlusher;

$outbox = app(Outbox::class);

$outbox->enqueue(
    op: 'put',
    path: '/notes/1',          // leading slash added if missing; nothing else rewritten
    payload: ['title' => 'Hola'],
    sender: 'sync',            // channel
    entity: 'note',            // optional: enables coalescing and per-entity retry
    entityId: '1',
    baseVersion: '2026-12-08T09:59:00+00:00',  // optional: version the client edited
);

$outbox->pending();            // int
$outbox->failed();             // int
$outbox->all();                // [['id', 'op', 'path', 'state', 'attempts', 'last_error'], ...]
$outbox->failedIds('note');    // ['1', '2']
$outbox->retry('note', ['1']); // failed -> pending, attempts reset; returns affected rows
$outbox->clear();
$outbox->pruneSyncLog();       // drops sync-log rows older than sync_log.ttl_days

app(OutboxFlusher::class)->flush();  // the host decides when
```

**Coalescing.** When `entity` and `entityId` are both present, enqueuing the same
op for the same entity on the same channel replaces the payload of the pending
row that has not been attempted yet, instead of adding another one. Ticking and
unticking an item offline used to enqueue two competing PUTs. The coalesced row
keeps the newest `base_version` too, because it describes the newest content.

**Base version.** `baseVersion` is the version of the resource the client edited
— usually the server's `updated_at`. It is stored on the entry (`base_version`)
and travels with the push in `$entry->base_version`, so the server can
stale-check without the caller passing it again on every retry. `null` means the
client has no version.

**Flush report.** `flush()` returns an `OutboxFlushReport` with `applied`,
`failed`, `retried`, `dropped`, `skipped`, `unavailable` and `toArray()`.

## Sync log

The flusher writes one `outbox_sync_log` row per outcome — `applied`,
`rejected`, `retry_later`, `dropped` — *before* applying it, so an applied row
is logged before the entry is deleted. Each row keeps the channel, op, path,
entity and idempotency key, the attempt number, the outcome, the error, and
truncated `payload_snapshot` / `response_snapshot` (byte-capped by
`sync_log.max_bytes`; a cut snapshot is intentionally not valid JSON).

It is transport-agnostic on purpose: no status codes, no server contract. The
flush report is the same whether the log is on or off, and with the log disabled
the table is not needed. The host schedules pruning:

```php
$outbox->pruneSyncLog(); // int: rows deleted
```

## The Transport contract

```php
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;

final class ApiTransport implements Transport
{
    public function send(iterable $entries): iterable
    {
        $outcomes = [];

        foreach ($entries as $entry) {
            // $entry->op, $entry->path, $entry->body(), $entry->idempotency_key
            $outcomes[] = EntryOutcome::applied($entry->idempotency_key, ['id' => 42]);
        }

        return $outcomes;
    }
}
```

Return one outcome per entry, keyed by `idempotency_key`. Four kinds:

| Outcome | Effect |
|---|---|
| `applied($key, $response)` | `EntryApplied` fires, then the row is deleted |
| `rejected($key, $error)` | `state = failed`, `attempts + 1`, error kept |
| `retryLater($key, $error)` | stays pending, `attempts + 1`, error kept, not re-sent in this flush |
| `dropped($key)` | row deleted, no event |

Every outcome, including `applied`, is also written to the sync log before it is
applied.

Throwing `HomeSide\Outbox\Transport\TransportUnavailable` means the batch could
not be attempted at all (no network, device-level failure). It aborts the whole
flush and preserves every remaining row untouched — attempts are not consumed.

A channel with no transport registered is skipped for the cycle and its rows are
left as they are.

## The EntryApplied event

```php
use HomeSide\Outbox\Events\EntryApplied;

Event::listen(function (EntryApplied $event): void {
    // $event->entry still exists here
    // $event->response is what the transport passed to applied()
});
```

It fires before the row is deleted, so a listener can persist the server
response or update local state.

## What this package does not do

- **No server contract.** It does not build URLs beyond a leading slash, does
  not add API versions, and does not interpret responses beyond the transport's
  outcomes.
- **No path normalization.** That belongs to the app: only the leading slash is
  enforced.
- **No scheduling.** There is no cron, no queue job, no automatic trigger — the
  host app calls `flush()` when it knows it can (connection back, screen opened).
- **No HTTP client and no auth.** Both live in the transport you write.

## Testing

```bash
composer test        # phpunit
composer test:lint   # pint --test
```

## License

MIT. See [LICENSE](LICENSE).
